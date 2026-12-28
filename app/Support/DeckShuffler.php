<?php

namespace App\Support;

use Random\Randomizer;

/**
 * Deals a One Card deck: the pool shuffled once, each card upright or
 * reversed. #142, epic #139, ADR 0007 (#140), `CONTEXT.md` "Deck".
 *
 * **Both halves on the secure engine.** `Randomizer` with no engine uses
 * `Random\Engine\Secure`, and `random_int` is the same CSPRNG. The deck is the
 * thing a buyer is paying to have drawn fairly, and a guessable order would let
 * somebody who knows the algorithm choose their card.
 *
 * **A class of its own so a test can deal a known deck.** Resolved from the
 * container by `MarkOrderPaid`, so `app()->instance(DeckShuffler::class, ...)`
 * swaps in a fixed order and positions can be asserted. Nothing is bound in
 * `AppServiceProvider`: a concrete class resolves without one.
 */
class DeckShuffler
{
    /**
     * The pool in a fresh random order.
     *
     * @param  list<int>  $cardIds
     * @return list<int>
     */
    public function shuffle(array $cardIds): array
    {
        return (new Randomizer)->shuffleArray($cardIds);
    }

    /**
     * The deck as `reading_links.deck` stores it, in wheel order.
     *
     * @param  array<int, int>  $cardIds
     * @return list<array{card_id: int, reversed: bool}>
     */
    public function deal(array $cardIds): array
    {
        return array_map(
            fn (int $id): array => ['card_id' => $id, 'reversed' => $this->reversed()],
            $this->shuffle(array_values($cardIds)),
        );
    }

    /**
     * Each card as likely reversed as upright (decision 3 on #139).
     */
    protected function reversed(): bool
    {
        return (bool) random_int(0, 1);
    }
}
