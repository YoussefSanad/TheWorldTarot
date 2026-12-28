<?php

use App\Actions\HandReadingToJennifer;
use App\Enums\HandOverReason;
use App\Enums\ReadingStatus;
use App\Mail\ReadingOnItsWay;
use App\Mail\ReadingToWrite;
use App\Models\Card;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Product;
use App\Models\Reading;
use App\Models\ReadingLink;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/*
| A One Card reading going to Jennifer, #142. #144 reuses it for a writer that
| refused, failed or stuck.
|
| It moves a reading to by hand once, and only the call that moved it tells
| anybody. The buyer is never told anything failed, and no reading's words are
| ever emailed (ADR 0007, decision 6).
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    Mail::fake();
});

/**
 * A paid One Card line holding its link, as settlement leaves it.
 */
function aPaidOneCardLine(array $deck = []): OrderLine
{
    $order = Order::factory()->paid()
        ->for(Customer::factory()->create(['name' => 'Sam Rivers', 'email' => 'sam@example.com']))
        ->forProduct(Product::factory()->oneCard()->create())
        ->create();

    $line = $order->lines->sole();

    ReadingLink::factory()->create(['order_line_id' => $line->id, 'deck' => $deck]);

    return $line;
}

function handOver(OrderLine $line, HandOverReason $reason = HandOverReason::NoCardWithAFilm): Reading
{
    return app(HandReadingToJennifer::class)($line, $reason);
}

/**
 * The one message of a kind that was queued, so its body can be read.
 */
function theOneQueued(string $mailable): object
{
    $queued = Mail::queued($mailable);

    expect($queued)->toHaveCount(1);

    return $queued->first();
}

it('creates a by hand reading with no card for a line that has none, and tells both', function () {
    $this->travelTo('2026-12-28 10:00:00');
    $line = aPaidOneCardLine();

    $reading = handOver($line);

    expect($reading->exists)->toBeTrue()
        ->and(Reading::sole()->is($reading))->toBeTrue()
        ->and($reading->order_line_id)->toBe($line->id)
        ->and($reading->status)->toBe(ReadingStatus::ByHand)
        ->and($reading->question)->toBeNull()
        ->and($reading->querent_email)->toBe('sam@example.com')
        ->and($reading->querent_name)->toBe('Sam Rivers')
        ->and($reading->asked_at->toDateTimeString())->toBe('2026-12-28 10:00:00')
        ->and($reading->failed_at->toDateTimeString())->toBe('2026-12-28 10:00:00')
        ->and($reading->cards)->toBeEmpty();

    Mail::assertQueued(ReadingToWrite::class, fn (ReadingToWrite $mail): bool => $mail->hasTo(config('mail.notify.orders'))
        && $mail->reason === HandOverReason::NoCardWithAFilm
        && $mail->order->is($line->order)
        && $mail->readings->pluck('id')->all() === [$reading->id]);

    Mail::assertQueued(ReadingOnItsWay::class, fn (ReadingOnItsWay $mail): bool => $mail->hasTo('sam@example.com')
        && $mail->finishedByHand
        && $mail->reading->is($reading));
});

it('moves a reading being written to by hand, keeping what was asked', function (string $state) {
    $this->travelTo('2026-12-28 10:00:00');
    $line = aPaidOneCardLine();
    $reading = Reading::factory()->{$state}()->create([
        'order_line_id' => $line->id,
        'question' => 'What should I focus on?',
        'querent_email' => 'sam@example.com',
        'asked_at' => '2026-12-28 09:00:00',
    ]);

    $this->travelTo('2026-12-28 10:05:00');
    $returned = handOver($line, HandOverReason::WriterFailed);

    $reading->refresh();

    expect($returned->is($reading))->toBeTrue()
        ->and($reading->status)->toBe(ReadingStatus::ByHand)
        ->and($reading->failed_at->toDateTimeString())->toBe('2026-12-28 10:05:00')
        ->and($reading->question)->toBe('What should I focus on?')
        ->and($reading->asked_at->toDateTimeString())->toBe('2026-12-28 09:00:00')
        ->and(Reading::count())->toBe(1);

    Mail::assertQueued(ReadingToWrite::class, 1);
    Mail::assertQueued(ReadingToWrite::class, fn (ReadingToWrite $mail): bool => $mail->reason === HandOverReason::WriterFailed);
    Mail::assertQueued(ReadingOnItsWay::class, 1);
})->with(['pending', 'writing']);

it('leaves a reading that is already by hand or ready alone, and tells nobody', function (string $state) {
    $line = aPaidOneCardLine();
    $reading = Reading::factory()->{$state}()->create(['order_line_id' => $line->id]);
    $before = $reading->fresh()->status;

    $returned = handOver($line, HandOverReason::Stuck);

    expect($returned->is($reading))->toBeTrue()
        ->and($reading->fresh()->status)->toBe($before)
        ->and($reading->fresh()->failed_at)->toBeNull();

    Mail::assertNothingQueued();
})->with(['byHand', 'ready']);

it('sends each mail once when it is called twice', function (?string $state) {
    $line = aPaidOneCardLine();

    if ($state !== null) {
        Reading::factory()->{$state}()->create(['order_line_id' => $line->id]);
    }

    $first = handOver($line, HandOverReason::Stuck);
    $second = handOver($line->fresh(), HandOverReason::Stuck);

    expect($second->is($first))->toBeTrue()
        ->and(Reading::count())->toBe(1);

    Mail::assertQueued(ReadingToWrite::class, 1);
    Mail::assertQueued(ReadingOnItsWay::class, 1);
})->with([
    'no reading yet' => [null],
    'a pending reading' => ['pending'],
    'a reading being written' => ['writing'],
]);

it('locks the line\'s link and reading rows before deciding', function () {
    $line = aPaidOneCardLine();
    Reading::factory()->writing()->create(['order_line_id' => $line->id]);

    $locks = [];
    DB::listen(function ($query) use (&$locks): void {
        if (str_contains($query->sql, 'for update')) {
            $locks[] = $query->sql;
        }
    });

    handOver($line);

    // The link first, the order the ask (#145) takes them in, so the two
    // cannot deadlock each other.
    expect($locks)->toHaveCount(2)
        ->and($locks[0])->toContain('"reading_links"')
        ->and($locks[1])->toContain('"readings"');
});

it('waits for the commit before telling anybody', function () {
    $line = aPaidOneCardLine();

    DB::transaction(function () use ($line): void {
        handOver($line);

        Mail::assertNothingQueued();
    });

    Mail::assertQueued(ReadingToWrite::class, 1);
    Mail::assertQueued(ReadingOnItsWay::class, 1);
});

it('tells nobody when the transaction it ran in rolls back', function () {
    $line = aPaidOneCardLine();

    try {
        DB::transaction(function () use ($line): void {
            handOver($line);

            throw new RuntimeException('Something after it failed.');
        });
    } catch (RuntimeException) {
        // Expected.
    }

    expect(Reading::count())->toBe(0);
    Mail::assertNothingQueued();
});

it('tells Jennifer why, and which card was drawn which way up, and never the reading\'s words', function () {
    $line = aPaidOneCardLine();
    $star = Card::factory()->watchable()->create(['number' => 17, 'name' => ['en' => 'The Star']]);

    $reading = Reading::factory()->writing()->create([
        'order_line_id' => $line->id,
        'question' => 'What should I focus on?',
        // Half written when the writer gave up. None of it may reach a mail.
        'text' => [
            'card' => 'A secret sentence about the card.',
            'answer' => ['A secret first paragraph.', 'A secret second paragraph.'],
            'carry' => 'A secret line to carry.',
        ],
    ]);
    $reading->cards()->attach($star->id, ['ordinal' => 0, 'reversed' => true, 'deck_position' => 7]);

    handOver($line, HandOverReason::WriterRefused);

    $toJennifer = theOneQueued(ReadingToWrite::class);

    $toJennifer->assertSeeInText('The One Card Reading could not be written automatically: '.HandOverReason::WriterRefused->inWords());
    $toJennifer->assertSeeInText('Card drawn: The Star, reversed');
    $toJennifer->assertSeeInText('What should I focus on?');

    $toTheQuerent = theOneQueued(ReadingOnItsWay::class);

    foreach (['secret', 'A secret sentence about the card.', 'A secret first paragraph.', 'A secret line to carry.'] as $words) {
        $toJennifer->assertDontSeeInText($words);
        $toTheQuerent->assertDontSeeInText($words);
        $toTheQuerent->assertDontSeeInHtml($words);
    }
});

it('says the card was upright when it was', function () {
    $line = aPaidOneCardLine();
    $star = Card::factory()->watchable()->create(['name' => ['en' => 'The Star']]);
    $reading = Reading::factory()->pending()->create(['order_line_id' => $line->id]);
    $reading->cards()->attach($star->id, ['ordinal' => 0, 'reversed' => false, 'deck_position' => 0]);

    handOver($line, HandOverReason::Stuck);

    theOneQueued(ReadingToWrite::class)->assertSeeInText('Card drawn: The Star, upright');
});

it('says in plain words why, for every reason', function (HandOverReason $reason) {
    expect($reason->inWords())->not->toBeEmpty()
        ->and($reason->inWords())->not->toContain('_');

    $line = aPaidOneCardLine();
    handOver($line, $reason);

    $toJennifer = theOneQueued(ReadingToWrite::class);
    $toJennifer->assertSeeInText('The One Card Reading could not be written automatically: '.$reason->inWords());

    // No card was drawn, so no card line.
    $toJennifer->assertDontSeeInText('Card drawn');
})->with(HandOverReason::cases());

it('tells the querent Jennifer is finishing it, in both parts', function () {
    handOver(aPaidOneCardLine());

    $mail = theOneQueued(ReadingOnItsWay::class);

    $mail->assertSeeInText('Jennifer is finishing your reading personally.');
    $mail->assertSeeInHtml('Jennifer is finishing your reading personally.');
});

it('says nothing about Jennifer finishing it on any other reading on its way', function () {
    $reading = Reading::factory()->create(['question' => 'A question.']);

    $mail = new ReadingOnItsWay($reading);

    $mail->assertDontSeeInText('Jennifer is finishing your reading personally.');
    $mail->assertDontSeeInHtml('Jennifer is finishing your reading personally.');
});

it('says nothing about automatic writing when a reading is simply asked', function () {
    $reading = Reading::factory()->create();

    $mail = new ReadingToWrite($reading->orderLine->order, new Collection([$reading]));

    $mail->assertDontSeeInText('could not be written automatically');
});

it('writes to the querent in the reading\'s language when it has one', function () {
    $line = aPaidOneCardLine();
    Reading::factory()->writing()->create(['order_line_id' => $line->id, 'locale' => 'es']);

    handOver($line, HandOverReason::WriterFailed);

    expect(theOneQueued(ReadingOnItsWay::class)->locale)->toBe('es');
});
