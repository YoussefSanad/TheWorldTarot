<?php

use App\Services\Reveal\FullFilmRevealVideo;

return [

    /*
    |--------------------------------------------------------------------------
    | Which films a One Card deck is dealt from
    |--------------------------------------------------------------------------
    |
    | #142, epic #139, ADR 0007 (#140). A One Card deck holds the cards on the
    | website in the default language that have a film, because the pick plays
    | the card's film. "Have a film" is asked of this source's `eligible()`,
    | the same narrowing `CardController::draw` asks of `config/reveal.php`'s,
    | so the deck and the homepage draw cannot come to disagree about which
    | cards can play.
    |
    | The full Living Tarot film, as the plan on #139 names it. Structure in
    | code, per CLAUDE.md section 4: replacing it is a class against
    | App\Contracts\FilmSource and one line here. Bound contextually to
    | `MarkOrderPaid` in AppServiceProvider, since `FilmSource` has no default
    | binding on purpose.
    |
    | The lookup (#143) and the ask (#145) sign the picked card's film, and
    | are meant to be bound to this same key when they are built.
    |
    */

    'film' => FullFilmRevealVideo::class,

];
