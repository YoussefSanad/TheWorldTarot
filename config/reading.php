<?php

use App\Services\Reveal\FullFilmRevealVideo;

return [

    /*
    |--------------------------------------------------------------------------
    | What a One Card reading plays
    |--------------------------------------------------------------------------
    |
    | Structure declared in code and arriving by deploy, per CLAUDE.md section 4.
    | The film a buyer watches on their reading page, bound for the reading
    | endpoints in AppServiceProvider (#143). Epic #139, ADR 0007 (#140).
    |
    | Today it is the card's full Living Tarot film, the reveal's own adapter,
    | signed for half an hour and not bound to the viewer's address. Replacing
    | it means writing a class against App\Contracts\FilmSource and naming it
    | here. No migration, no change to the endpoints, and nothing for the
    | frontend to do.
    |
    | **Its own key, as the reveal and the Viewing Room have theirs**, so what
    | a reading plays can change without reaching into either of them.
    |
    */

    'film' => FullFilmRevealVideo::class,

];
