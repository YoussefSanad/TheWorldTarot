<?php

namespace App\Enums;

/**
 * Why a One Card reading went to Jennifer to write by hand. #142, epic #139,
 * ADR 0007 (#140).
 *
 * **Jennifer is told this and the buyer never is.** `ReadingToWrite` prints
 * `inWords()` so she knows what she is picking up; `ReadingOnItsWay` says only
 * that she is finishing the reading personally, because `CONTEXT.md` ("By
 * hand") says a reading going by hand is never shown as an error.
 *
 * `NoCardWithAFilm` is settlement's (#142): the deck was empty, so there was
 * nothing to pick. The other three are the writer job's (#144).
 */
enum HandOverReason: string
{
    case NoCardWithAFilm = 'no_card_with_a_film';

    case WriterRefused = 'writer_refused';

    case WriterFailed = 'writer_failed';

    case Stuck = 'stuck';

    /**
     * The end of the sentence "The One Card Reading could not be written
     * automatically: ...", in Jennifer's words rather than ours.
     */
    public function inWords(): string
    {
        return match ($this) {
            self::NoCardWithAFilm => 'no card on the website had a film when it was bought, so there was nothing to draw. No card has been drawn.',
            self::WriterRefused => 'the writer declined to write it.',
            self::WriterFailed => 'the writer failed while writing it.',
            self::Stuck => 'it was still being written long after it should have finished.',
        };
    }
}
