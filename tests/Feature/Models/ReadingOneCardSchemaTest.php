<?php

use App\Enums\ReadingStatus;
use App\Models\Card;
use App\Models\OrderLine;
use App\Models\Product;
use App\Models\Reading;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * What `readings` gains for the One Card Experience, and `reading_cards`. #141,
 * epic #139, ADR 0007.
 *
 * **The unique `order_line_id` is the reason this file exists.** Decision 5 of
 * #139 makes the pick create the reading, and a repeat ask must return the same
 * one. The row lock in #145 settles the ordinary race; this index is what is
 * left standing when the lock is wrong, so it is proved here against the
 * database and not against the code that is supposed to avoid it.
 */

/**
 * The migration this ticket adds, as an object whose `up()` and `down()` a test
 * can call. Postgres runs DDL inside a transaction, so `RefreshDatabase` rolls
 * all of it back with everything else.
 */
function theOneCardMigration(): object
{
    return require database_path('migrations/2026_12_26_000000_the_one_card_experience.php');
}

/**
 * A reading row as it was written before this migration: no status, no text.
 * Inserted by hand, because the model already knows columns this one has not
 * got yet.
 */
function aReadingFromBefore(OrderLine $line): int
{
    return DB::table('readings')->insertGetId([
        'order_line_id' => $line->id,
        'question' => 'What was asked before the migration?',
        'querent_email' => 'before@example.com',
        'asked_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('reads every reading that existed before the migration back as by hand', function () {
    theOneCardMigration()->down();

    $id = aReadingFromBefore(OrderLine::factory()->create());

    theOneCardMigration()->up();

    // Every reading written so far was written by Jennifer, so `by_hand` is
    // true of it, and it is what keeps her list showing them (ADR 0007).
    expect(Reading::find($id)->status)->toBe(ReadingStatus::ByHand);
});

it('refuses to make order lines unique while one already has two readings, and names it', function () {
    theOneCardMigration()->down();

    $twice = OrderLine::factory()->create();
    aReadingFromBefore($twice);
    aReadingFromBefore($twice);

    // Nothing creates two today, so this should never fire. If it does, the
    // migration stops before touching anything and says which line, rather
    // than failing on a constraint name somebody then has to look up.
    expect(fn () => theOneCardMigration()->up())
        ->toThrow(RuntimeException::class, 'more than one reading: '.$twice->id.'.');
});

it('gives a reading written without a status the status by hand', function () {
    $line = OrderLine::factory()->create();

    // The column default, and not the model's. `AskForReading` writes the
    // three hand-written readings and never names a status.
    $id = DB::table('readings')->insertGetId([
        'order_line_id' => $line->id,
        'querent_email' => 'someone@example.com',
        'asked_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(Reading::find($id)->status)->toBe(ReadingStatus::ByHand);
});

it('refuses a second reading for one order line', function () {
    $reading = Reading::factory()->create();

    expect(fn () => Reading::factory()->create(['order_line_id' => $reading->order_line_id]))
        ->toThrow(QueryException::class);
});

it('holds a reading with no cards as a valid row', function () {
    // The empty deck: #142 hands it to Jennifer with nothing drawn, and the
    // row still has to exist so the purchase is on her list.
    $reading = Reading::factory()->byHand()->create();

    expect($reading->fresh()->cards)->toHaveCount(0);
});

it('reads its cards back in ordinal order, with orientation and deck position', function () {
    $reading = Reading::factory()->create();
    [$star, $moon, $sun] = Card::factory()->count(3)->create()->all();

    // Attached out of order on purpose. An unordered pivot is a spread laid
    // out wrongly, and nothing would say so.
    $reading->cards()->attach($sun->id, ['ordinal' => 2, 'reversed' => false, 'deck_position' => null]);
    $reading->cards()->attach($star->id, ['ordinal' => 0, 'reversed' => true, 'deck_position' => 7]);
    $reading->cards()->attach($moon->id, ['ordinal' => 1, 'reversed' => false, 'deck_position' => 3]);

    $cards = $reading->fresh()->cards;

    expect($cards->pluck('id')->all())->toBe([$star->id, $moon->id, $sun->id])
        ->and($cards[0]->pivot->reversed)->toBeTrue()
        ->and($cards[0]->pivot->deck_position)->toBe(7)
        ->and($cards[1]->pivot->reversed)->toBeFalse()
        ->and($cards[2]->pivot->deck_position)->toBeNull();
});

it('refuses two cards at one ordinal in one reading', function () {
    $reading = Reading::factory()->create();
    [$star, $moon] = Card::factory()->count(2)->create()->all();

    $reading->cards()->attach($star->id, ['ordinal' => 0]);

    expect(fn () => $reading->cards()->attach($moon->id, ['ordinal' => 0]))
        ->toThrow(QueryException::class);
});

it('reads a card attached with no orientation as upright', function () {
    $reading = Reading::factory()->create();
    $card = Card::factory()->create();

    $reading->cards()->attach($card->id, ['ordinal' => 0]);

    expect($reading->fresh()->cards->first()->pivot->reversed)->toBeFalse();
});

it('refuses deleting a card a reading was drawn with', function () {
    $reading = Reading::factory()->create();
    $card = Card::factory()->create();
    $reading->cards()->attach($card->id, ['ordinal' => 0, 'reversed' => true]);

    // Restricted. A reading whose card vanished is a reading nobody can show
    // again, and the link works forever. **A card is soft deleted in the
    // panel**, which leaves the row and so never meets this; what this refuses
    // is the row itself going.
    expect(fn () => $card->forceDelete())->toThrow(QueryException::class);
});

it('takes its drawn cards with it when the reading itself is deleted', function () {
    $reading = Reading::factory()->create();
    $card = Card::factory()->create();
    $reading->cards()->attach($card->id, ['ordinal' => 0]);

    $reading->delete();

    expect(DB::table('reading_cards')->where('reading_id', $reading->id)->exists())->toBeFalse()
        ->and(Card::whereKey($card->id)->exists())->toBeTrue();
});

it('reads the text, the status and the three new times back as what they are', function () {
    $reading = Reading::factory()->ready()->create([
        'locale' => 'en',
        'text' => ['card' => 'The Star.', 'answer' => ['One.', 'Two.'], 'carry' => 'Hope.'],
        'writer' => 'sample',
        'voice_version' => 'sample-1',
    ])->fresh();

    expect($reading->status)->toBe(ReadingStatus::Ready)
        // `toEqual`, not `toBe`: `jsonb` stores an object's keys in its own
        // order, and the order of a JSON object's keys means nothing. The
        // paragraphs inside `answer` are an array and keep theirs.
        ->and($reading->text)->toEqual(['card' => 'The Star.', 'answer' => ['One.', 'Two.'], 'carry' => 'Hope.'])
        ->and($reading->text['answer'])->toBe(['One.', 'Two.'])
        ->and($reading->locale)->toBe('en')
        ->and($reading->writer)->toBe('sample')
        ->and($reading->voice_version)->toBe('sample-1')
        ->and($reading->claimed_at)->toBeInstanceOf(DateTimeInterface::class)
        ->and($reading->written_at)->toBeInstanceOf(DateTimeInterface::class)
        ->and($reading->failed_at)->toBeNull();
});

it('has a factory state for each status', function () {
    // One product for all six lines: the product factory rotates through the
    // four reading keys, and a fifth product would collide on `products.key`.
    $product = Product::factory()->create();
    $on = fn (): array => ['order_line_id' => OrderLine::factory()->create(['product_id' => $product->id])->id];

    expect(Reading::factory()->pending()->create($on())->fresh()->status)->toBe(ReadingStatus::Pending)
        ->and(Reading::factory()->writing()->create($on())->fresh()->status)->toBe(ReadingStatus::Writing)
        ->and(Reading::factory()->ready()->create($on())->fresh()->status)->toBe(ReadingStatus::Ready)
        ->and(Reading::factory()->byHand()->create($on())->fresh()->status)->toBe(ReadingStatus::ByHand);

    // A writing reading has been claimed, and a by hand one written by an AI
    // writer that failed would carry `failed_at`; the plain state is the
    // hand-written reading, which has neither.
    expect(Reading::factory()->writing()->create($on())->claimed_at)->not->toBeNull()
        ->and(Reading::factory()->byHand()->create($on())->failed_at)->toBeNull();
});

it('labels and colours every status for the panel', function () {
    // Every case answers both, so a status added later without a label fails
    // here rather than as a blank badge.
    foreach (ReadingStatus::cases() as $status) {
        expect($status->label())->toBeString()->not->toBeEmpty()
            ->and($status->colour())->toBeIn(['gray', 'info', 'warning', 'success', 'danger', 'primary']);
    }

    expect(array_map(fn (ReadingStatus $s): string => $s->value, ReadingStatus::cases()))
        ->toBe(['pending', 'writing', 'ready', 'by_hand']);
});

it('still shows a reading the card it was drawn with after that card is deleted in the panel', function () {
    $reading = Reading::factory()->create();
    $card = Card::factory()->create();
    $reading->cards()->attach($card->id, ['ordinal' => 0, 'reversed' => true]);

    // The panel soft deletes a card. The reading link works forever, so a
    // reading must keep answering the card it was drawn with, or the page
    // would open on a reading with no card and no explanation.
    $card->delete();

    expect($reading->fresh()->cards->pluck('id')->all())->toBe([$card->id]);
});
