<?php

namespace App\Enums;

/**
 * Where a reading stands in being written. #141, epic #139, ADR 0007.
 *
 * **`ByHand` is the default and the commonest case**, not a failure state.
 * Every Three Card, Month Ahead and In Depth reading is by hand, and so is a
 * One Card reading the writer could not finish or whose deck was empty.
 * `CONTEXT.md` defines it.
 *
 * The other three are an AI reading's road: `Pending` at the ask, `Writing`
 * once a worker has claimed it, `Ready` once its text is stored. The page sees
 * `Pending` and `Writing` as one state, `writing` (`API_CONTRACT.md`,
 * "Readings").
 *
 * `label()` and `colour()` are for the panel, in the shape `OrderStatus` uses.
 */
enum ReadingStatus: string
{
    case Pending = 'pending';

    case Writing = 'writing';

    case Ready = 'ready';

    case ByHand = 'by_hand';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Waiting to be written',
            self::Writing => 'Being written',
            self::Ready => 'On the page',
            self::ByHand => 'By hand',
        };
    }

    /**
     * **`ByHand` is not a warning colour**, because three of the four readings
     * are by hand on purpose and a screen of amber rows would say nothing.
     */
    public function colour(): string
    {
        return match ($this) {
            self::Pending => 'gray',
            self::Writing => 'info',
            self::Ready => 'success',
            self::ByHand => 'primary',
        };
    }
}
