<?php

namespace App\Models;

use Database\Factories\ReadingLinkFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;
use OutOfRangeException;

/**
 * A paid One Card line's way back to its reading, and the deck it is picked
 * from. #141, epic #139, ADR 0007 (#140).
 *
 * **The token is a bearer credential that works forever.** Whoever holds it
 * reaches the reading, with no account (M7 decision 2). It is minted at
 * settlement and nowhere else (#142), so it exists only after payment. In the
 * page address it sits in the fragment, `/your-reading/#<token>`, and it
 * reaches the API only in a request body. `CONTEXT.md`, "Reading link".
 *
 * **The deck is fixed per purchase.** Shuffled once at settlement, each card
 * dealt upright or reversed, and stored in wheel order. The pick returns the
 * card at that position, so the same position always gives the same card.
 * **Its order never leaves the backend**: the API answers `deck_size` only.
 */
#[Fillable(['order_line_id', 'token', 'deck'])]
class ReadingLink extends Model
{
    /** @use HasFactory<ReadingLinkFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'deck' => 'array',
        ];
    }

    /**
     * An unguessable token for one link.
     *
     * The same source as `Order::mintPayToken()`, and for the same reason: it
     * is the whole of the authority a guest has, so it is never derived from
     * anything about the purchase. 48 characters from a 62-character alphabet is
     * about 285 bits, which is why the throttles on the reading endpoints are
     * abuse limits rather than the defence.
     */
    public static function mintToken(): string
    {
        return Str::random(48);
    }

    /**
     * The line this link was minted for.
     *
     * @return BelongsTo<OrderLine, $this>
     */
    public function orderLine(): BelongsTo
    {
        return $this->belongsTo(OrderLine::class);
    }

    /**
     * The reading asked on this link's line, or null before the pick.
     *
     * **Through `order_line_id`, not a column of its own**, because a reading
     * belongs to the line it was bought on whatever road created it, and the
     * unique `readings.order_line_id` is what makes this at most one.
     *
     * @return HasOne<Reading, $this>
     */
    public function reading(): HasOne
    {
        return $this->hasOne(Reading::class, 'order_line_id', 'order_line_id');
    }

    /**
     * How many cards the wheel draws. 0 to 22: fewer when fewer cards had a
     * film at settlement, and 0 when none did.
     */
    public function deckSize(): int
    {
        return count($this->deck);
    }

    /**
     * The card dealt at one wheel position.
     *
     * **A position outside the deck throws rather than answering null or
     * wrapping round.** The ask refuses one with a 422 before it gets here
     * (#145), so reaching this with one is a bug, and any answer would be a card
     * the buyer never picked.
     *
     * @return array{card_id: int, reversed: bool}
     */
    public function cardAt(int $position): array
    {
        if (! array_key_exists($position, $this->deck)) {
            throw new OutOfRangeException(
                "Position {$position} is outside a deck of {$this->deckSize()}."
            );
        }

        return $this->deck[$position];
    }
}
