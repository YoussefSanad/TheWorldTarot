<?php

use App\Models\Card;
use App\Models\OrderLine;
use App\Models\Reading;
use App\Models\ReadingLink;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * The reading link a paid One Card line holds, and the constraints that are the
 * database's rather than the application's. #141, epic #139, ADR 0007.
 *
 * **A link is a bearer credential that works forever**, so the constraints here
 * are the ones a race could otherwise break: two links on one line would be one
 * purchase with two doors and two decks, and a repeated token would be one door
 * opening two purchases. Nothing in this ticket writes a link; #142 does, inside
 * `MarkOrderPaid`'s lock, and relies on these refusals as its backstop.
 *
 * Every refusal ends on the throw, for the reason `GiftStorageTest` gives:
 * Postgres aborts the test's transaction the moment a constraint fires, so
 * nothing can be read afterwards.
 */
it('mints a token of 48 characters from A to Z, a to z and 0 to 9', function () {
    $tokens = collect(range(1, 50))->map(fn (): string => ReadingLink::mintToken());

    // 48 from a 62-character alphabet is about 285 bits, which is why the
    // throttles on the reading endpoints are abuse limits and not the defence.
    $tokens->each(fn (string $token) => expect($token)->toMatch('/\A[A-Za-z0-9]{48}\z/'));

    // Not derived from anything, so fifty mints are fifty different tokens.
    expect($tokens->unique())->toHaveCount(50);
});

it('refuses a second reading link for one order line', function () {
    $link = ReadingLink::factory()->create();

    // One line is one purchase, and a purchase with two links would have two
    // decks: the same pick would give two different cards depending on which
    // email the buyer opened.
    expect(fn () => ReadingLink::factory()->create(['order_line_id' => $link->order_line_id]))
        ->toThrow(QueryException::class);
});

it('refuses a token another link already holds', function () {
    $first = ReadingLink::factory()->create();

    // The line is made before the expectation, so the only thing that can
    // throw inside it is the token.
    $line = OrderLine::factory()->create();

    expect(fn () => ReadingLink::factory()->create([
        'order_line_id' => $line->id,
        'token' => $first->token,
    ]))->toThrow(QueryException::class);
});

it('refuses deleting the line a reading link was minted for', function () {
    $link = ReadingLink::factory()->create();

    // Restricted, the same as `readings.order_line_id` and `gifts.order_line_id`:
    // deleting the record of a purchase must fail loudly rather than quietly
    // strand the buyer's way back to what they bought.
    expect(fn () => OrderLine::whereKey($link->order_line_id)->delete())
        ->toThrow(QueryException::class);
});

it('refuses a link with no deck', function () {
    $line = OrderLine::factory()->create();

    // Not null, and an empty deck is `[]`, not null. A link written without
    // one would be a door to a reading that has no cards to pick from and no
    // record of why.
    expect(fn () => DB::table('reading_links')->insert([
        'order_line_id' => $line->id,
        'token' => ReadingLink::mintToken(),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('reads the deck back in the order it was stored, and answers its size and each position', function () {
    [$fool, $star, $moon] = Card::factory()->count(3)->create()->all();

    $link = ReadingLink::factory()->create([
        'deck' => [
            ['card_id' => $star->id, 'reversed' => true],
            ['card_id' => $fool->id, 'reversed' => false],
            ['card_id' => $moon->id, 'reversed' => true],
        ],
    ]);

    $link = $link->fresh();

    // The index in the array is the wheel position. A deck that came back
    // reordered would give a different card for the same pick, which is the
    // one thing decision 2 of #139 rules out. `toEqual` because jsonb keeps no
    // object key order; the list's own order is still compared position by
    // position, which is the part that matters.
    expect($link->deck)->toEqual([
        ['card_id' => $star->id, 'reversed' => true],
        ['card_id' => $fool->id, 'reversed' => false],
        ['card_id' => $moon->id, 'reversed' => true],
    ])
        ->and($link->deckSize())->toBe(3)
        ->and($link->cardAt(0))->toEqual(['card_id' => $star->id, 'reversed' => true])
        ->and($link->cardAt(1))->toEqual(['card_id' => $fool->id, 'reversed' => false])
        ->and($link->cardAt(2))->toEqual(['card_id' => $moon->id, 'reversed' => true]);
});

it('refuses a position outside the deck rather than answering a card', function () {
    $link = ReadingLink::factory()->deckOf(3)->create();

    // The ask refuses an out-of-range position with a 422 before it gets here
    // (#145). Reaching this with one is a bug, and answering null or wrapping
    // round would turn it into a card the buyer never picked.
    expect(fn () => $link->cardAt(3))->toThrow(OutOfRangeException::class)
        ->and(fn () => $link->cardAt(-1))->toThrow(OutOfRangeException::class);
});

it('holds an empty deck as a valid link of size zero', function () {
    // The empty pool. #142 still mints the link and hands the reading to
    // Jennifer, so the buyer's link opens on "by hand" rather than nothing.
    $link = ReadingLink::factory()->create(['deck' => []]);

    expect($link->fresh()->deck)->toBe([])
        ->and($link->fresh()->deckSize())->toBe(0);
});

it('knows its order line, and the line knows its link', function () {
    $link = ReadingLink::factory()->create();
    $line = OrderLine::find($link->order_line_id);

    expect($link->orderLine->is($line))->toBeTrue()
        ->and($line->readingLink->is($link))->toBeTrue();
});

it('finds the reading asked on its line, and nothing before the ask', function () {
    $link = ReadingLink::factory()->create();

    // Paid and not yet asked is a state the schema has to hold (ADR 0004,
    // amended by ADR 0007): the link exists from settlement, the reading from
    // the pick.
    expect($link->reading)->toBeNull();

    $reading = Reading::factory()->create(['order_line_id' => $link->order_line_id]);

    expect($link->fresh()->reading->is($reading))->toBeTrue();
});

it('makes a deck of the size asked for, from cards that exist', function () {
    $link = ReadingLink::factory()->deckOf(5)->create()->fresh();

    expect($link->deckSize())->toBe(5);

    foreach ($link->deck as $entry) {
        expect($entry)->toHaveKeys(['card_id', 'reversed'])
            ->and($entry)->toHaveCount(2)
            ->and(Card::whereKey($entry['card_id'])->exists())->toBeTrue()
            ->and($entry['reversed'])->toBeBool();
    }

    // Five different cards, because a deck holds each card once.
    expect(collect($link->deck)->pluck('card_id')->unique())->toHaveCount(5);
});
