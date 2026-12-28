<?php

use App\Actions\MarkOrderPaid;
use App\Enums\HandOverReason;
use App\Enums\OrderStatus;
use App\Enums\ProductKey;
use App\Enums\ReadingStatus;
use App\Mail\OrderPaid;
use App\Mail\ReadingOnItsWay;
use App\Mail\ReadingToWrite;
use App\Models\Card;
use App\Models\Customer;
use App\Models\Gift;
use App\Models\Order;
use App\Models\Product;
use App\Models\Reading;
use App\Models\ReadingLink;
use App\Services\Reveal\FullFilmRevealVideo;
use App\Support\DeckShuffler;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/*
| Settlement mints a One Card line's reading link and its fixed deck, #142.
|
| Epic #139, ADR 0007 (#140). Until this ticket a One Card line was
| `ManualPdf`, so settling it created a reading written by hand and mailed
| Jennifer. Now it holds a link and a deck, and the reading starts existing at
| the pick (#145). Settlement creates a reading for it in one case only: when
| no card had a film, so there is nothing to pick and Jennifer writes it.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Mail::fake();
});

/**
 * Cards a One Card deck can hold: on the website in `en`, with a film.
 *
 * @return Collection<int, Card>
 */
function drawableCards(int $count): Collection
{
    return Card::factory()->watchable()->count($count)->create();
}

/**
 * A pending order holding the given products, one line each.
 */
function aPendingOrderOf(Product ...$products): Order
{
    $factory = Order::factory()->for(Customer::factory()->create([
        'name' => 'Sam Rivers',
        'email' => 'sam@example.com',
    ]));

    foreach ($products as $product) {
        $factory = $factory->forProduct($product);
    }

    return $factory->create();
}

function settleIt(Order $order): bool
{
    return app(MarkOrderPaid::class)($order);
}

/**
 * A shuffler with a known answer, so positions can be asserted.
 *
 * Deals the pool backwards, so a deck in pool order would be caught, and turns
 * every other card over starting with the first.
 */
function dealBackwardsTurningEveryOther(): void
{
    app()->instance(DeckShuffler::class, new class extends DeckShuffler
    {
        private int $dealt = 0;

        public function shuffle(array $cardIds): array
        {
            return array_reverse($cardIds);
        }

        protected function reversed(): bool
        {
            return $this->dealt++ % 2 === 0;
        }
    });
}

/**
 * A film source playing only card number 0, to prove the pool is asked of the
 * source named in `config/reading.php` and not of a fixed one.
 */
class OnlyTheFoolHasAFilmForAReading extends FullFilmRevealVideo
{
    public function eligible(Builder $query): Builder
    {
        return parent::eligible($query)->where('number', 0);
    }
}

it('mints one link with a 48 character token and a deck of every drawable card, once each', function () {
    $cards = drawableCards(4);
    $order = aPendingOrderOf(Product::factory()->oneCard()->create());

    expect(settleIt($order))->toBeTrue();

    $line = $order->lines->sole();
    $link = ReadingLink::sole();

    expect($link->order_line_id)->toBe($line->id)
        ->and($link->token)->toMatch('/\A[A-Za-z0-9]{48}\z/')
        ->and($link->deck)->toHaveCount(4)
        ->and(collect($link->deck)->pluck('card_id')->sort()->values()->all())
        ->toBe($cards->pluck('id')->sort()->values()->all());

    foreach ($link->deck as $dealt) {
        expect(array_keys($dealt))->toEqualCanonicalizing(['card_id', 'reversed'])
            ->and($dealt['reversed'])->toBeBool();
    }

    // The reading starts existing at the pick, so settlement makes none, and
    // nothing is waiting for Jennifer.
    expect(Reading::count())->toBe(0);
    Mail::assertNotQueued(ReadingToWrite::class);
    Mail::assertNotQueued(ReadingOnItsWay::class);

    // The receipt still goes, exactly as for any order.
    Mail::assertQueued(OrderPaid::class, 1);
});

it('deals the deck in the order the shuffler gives, each card the way up it was dealt', function () {
    [$first, $second, $third] = drawableCards(3)->all();
    dealBackwardsTurningEveryOther();

    settleIt(aPendingOrderOf(Product::factory()->oneCard()->create()));

    // jsonb keeps no key order, so compared by value.
    expect(ReadingLink::sole()->deck)->toEqual([
        ['card_id' => $third->id, 'reversed' => true],
        ['card_id' => $second->id, 'reversed' => false],
        ['card_id' => $first->id, 'reversed' => true],
    ]);
});

it('never deals a card without a film, or a card that is not on the website', function () {
    [$drawable] = drawableCards(1)->all();

    // On the website, with no film.
    Card::factory()->create();
    // A film, and not on the website for four different reasons.
    Card::factory()->watchable()->unpublished()->create();
    Card::factory()->watchable()->withoutCopy()->create();
    Card::factory()->watchable()->withoutImage()->create();
    Card::factory()->watchable()->create()->delete();

    settleIt(aPendingOrderOf(Product::factory()->oneCard()->create()));

    expect(collect(ReadingLink::sole()->deck)->pluck('card_id')->all())->toBe([$drawable->id]);
});

it('asks the film source named in config/reading.php which cards have a film', function () {
    $fool = Card::factory()->watchable()->create(['number' => 0]);
    Card::factory()->watchable()->create(['number' => 1]);

    config()->set('reading.film', OnlyTheFoolHasAFilmForAReading::class);

    settleIt(aPendingOrderOf(Product::factory()->oneCard()->create()));

    expect(collect(ReadingLink::sole()->deck)->pluck('card_id')->all())->toBe([$fool->id]);
});

it('leaves one link with the same token and the same deck when the order is settled twice', function () {
    drawableCards(5);
    $order = aPendingOrderOf(Product::factory()->oneCard()->create());

    expect(settleIt($order))->toBeTrue();
    $first = ReadingLink::sole();

    // A webhook redelivery, or the webhook and the panel both arriving.
    expect(settleIt($order))->toBeFalse()
        ->and(settleIt(Order::find($order->id)))->toBeFalse();

    $after = ReadingLink::sole();

    expect($after->id)->toBe($first->id)
        ->and($after->token)->toBe($first->token)
        ->and($after->deck)->toEqual($first->deck);
});

it('never mints a second link for a line that already holds one', function () {
    drawableCards(3);
    $order = aPendingOrderOf(Product::factory()->oneCard()->create());

    // Unreachable through settlement, which mints only on the one transition.
    // Made by hand so the guard is proven by what it does rather than by what
    // cannot reach it, the reason `mintTheGiftCodes` gives for its own.
    $held = ReadingLink::factory()->create([
        'order_line_id' => $order->lines->sole()->id,
        'deck' => [],
    ]);

    settleIt($order);

    expect(ReadingLink::sole()->token)->toBe($held->token)
        ->and(ReadingLink::sole()->deck)->toBe([]);
});

it('mints nothing for an order that is not paid', function () {
    drawableCards(3);
    aPendingOrderOf(Product::factory()->oneCard()->create());

    $cancelled = Order::factory()->cancelled()
        ->forProduct(Product::where('key', ProductKey::OneCard)->sole())
        ->create();

    expect(settleIt($cancelled))->toBeFalse()
        ->and(ReadingLink::count())->toBe(0);
});

it('never gives a gifted line a link', function () {
    drawableCards(3);
    $order = aPendingOrderOf(Product::factory()->oneCard()->create());

    // `one-card` cannot be gifted and the checkout refuses one. Made by hand,
    // so the clause holds on its own if that ever changes.
    Gift::factory()->unminted()->create(['order_line_id' => $order->lines->sole()->id]);

    settleIt($order);

    expect(ReadingLink::count())->toBe(0)
        ->and(Reading::count())->toBe(0);
});

it('does not mark an order holding only a one card line fulfilled at settlement', function () {
    drawableCards(3);
    $order = aPendingOrderOf(Product::factory()->oneCard()->create());

    settleIt($order);

    $order->refresh();

    // It owes a reading nobody has picked yet.
    expect($order->status)->toBe(OrderStatus::Paid)
        ->and($order->fulfilled_at)->toBeNull()
        ->and($order->everythingItOwesHasGone())->toBeFalse();
});

it('counts a one card line as delivered once its reading is', function () {
    drawableCards(3);
    $order = aPendingOrderOf(Product::factory()->oneCard()->create());
    settleIt($order);

    // The pick (#145) and the writer (#144) are not built, so the reading they
    // will make is made here: the clause is about a line with no reading, and
    // must not hold an order open once the reading has gone.
    Reading::factory()->ready()->delivered()->create(['order_line_id' => $order->lines->sole()->id]);

    expect(Order::find($order->id)->everythingItOwesHasGone())->toBeTrue();
});

it('still tells Jennifer about the three card line of a mixed order, and links the one card line', function () {
    drawableCards(3);
    $threeCard = Product::factory()->create(['key' => ProductKey::ThreeCard]);
    $oneCard = Product::factory()->oneCard()->create();

    $order = Order::factory()
        ->for(Customer::factory()->create())
        ->forProduct($threeCard, 1, 'What about work?')
        ->forProduct($oneCard)
        ->create();

    settleIt($order);

    $threeCardLine = $order->lines->firstWhere('product_key', ProductKey::ThreeCard);
    $oneCardLine = $order->lines->firstWhere('product_key', ProductKey::OneCard);

    // Exactly as today for the three card line: one reading, one message, and
    // the message names only that reading.
    Mail::assertQueued(ReadingToWrite::class, 1);
    Mail::assertQueued(ReadingToWrite::class, fn (ReadingToWrite $mail): bool => $mail->reason === null
        && $mail->readings->pluck('order_line_id')->all() === [$threeCardLine->id]);

    expect(Reading::sole()->order_line_id)->toBe($threeCardLine->id)
        ->and(Reading::sole()->question)->toBe('What about work?')
        ->and(ReadingLink::sole()->order_line_id)->toBe($oneCardLine->id)
        ->and(ReadingLink::sole()->deck)->toHaveCount(3);

    Mail::assertNotQueued(ReadingOnItsWay::class);
});

it('hands the reading to Jennifer when no card has a film, and still settles', function () {
    // Cards on the website, none with a film.
    Card::factory()->count(2)->create();
    $order = aPendingOrderOf(Product::factory()->oneCard()->create());

    expect(settleIt($order))->toBeTrue();

    $line = $order->lines->sole();
    $link = ReadingLink::sole();
    $reading = Reading::sole();

    expect($link->order_line_id)->toBe($line->id)
        ->and($link->token)->toMatch('/\A[A-Za-z0-9]{48}\z/')
        ->and($link->deck)->toBe([]);

    expect($reading->order_line_id)->toBe($line->id)
        ->and($reading->status)->toBe(ReadingStatus::ByHand)
        ->and($reading->question)->toBeNull()
        ->and($reading->querent_email)->toBe('sam@example.com')
        ->and($reading->querent_name)->toBe('Sam Rivers')
        ->and($reading->asked_at)->not->toBeNull()
        ->and($reading->failed_at)->not->toBeNull()
        ->and($reading->cards)->toBeEmpty();

    Mail::assertQueued(ReadingToWrite::class, 1);
    Mail::assertQueued(ReadingToWrite::class, fn (ReadingToWrite $mail): bool => $mail->hasTo(config('mail.notify.orders'))
        && $mail->reason === HandOverReason::NoCardWithAFilm
        && $mail->readings->pluck('id')->all() === [$reading->id]);

    Mail::assertQueued(ReadingOnItsWay::class, 1);
    Mail::assertQueued(ReadingOnItsWay::class, fn (ReadingOnItsWay $mail): bool => $mail->hasTo('sam@example.com')
        && $mail->finishedByHand
        && $mail->reading->is($reading));

    // It owes a reading Jennifer has not written.
    expect($order->refresh()->fulfilled_at)->toBeNull();
});
