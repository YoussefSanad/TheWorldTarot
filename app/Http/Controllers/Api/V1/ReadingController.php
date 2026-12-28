<?php

namespace App\Http\Controllers\Api\V1;

use App\Contracts\FilmSource;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\LookUpReadingRequest;
use App\Http\Resources\Api\V1\ReadingResource;
use App\Models\ReadingLink;
use App\Support\Playback;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A One Card buyer's reading page, answered from the token in its address.
 * #143, epic #139, ADR 0007 (#140). The ask joins this in #145.
 *
 * **The token is the whole authority.** Whoever holds a reading link reaches
 * the reading, with no account, so nothing here asks who is signed in and there
 * is no `RefusesAnybodyElse`: a customer signed in as somebody else and holding
 * this link is answered like anybody holding it (plan section 1, M7 decision 2).
 *
 * **POST for a read, and not ceremony.** The token is a bearer credential, and
 * a credential in a path segment or a query string is written to every access
 * log and every proxy between the browser and here. `GiftController::lookup`
 * takes a gift code the same way.
 *
 * **Behind the language segment**, like the gift endpoints, because this one
 * answers content: the drawn card's copy, in the path's language.
 *
 * `Cache-Control: no-store` is the route's, from `RefuseToBeStored`, so it
 * covers the 404, 422 and 429 this controller never builds.
 */
class ReadingController extends Controller
{
    /**
     * What a reading plays, named in config/reading.php.
     *
     * On the constructor rather than the method, because the container binds
     * per caller only what a constructor asks for. See AppServiceProvider.
     */
    public function __construct(private FilmSource $films) {}

    /**
     * What the link holds: the state, the deck's size, and once asked, the
     * question, the card with a freshly signed film, and the text once written.
     *
     * **It only reads.** Every 200 that carries a card signs a fresh film, which
     * is a local hash and not a call to the video CDN.
     */
    public function lookup(LookUpReadingRequest $request): JsonResponse
    {
        // `validated()`, which holds the body alone (`LookUpReadingRequest::
        // validationData()`): `input()` would read a query string too.
        $link = $this->linkHeldBy($request->validated('token'));

        // **200, set rather than left to the resource.** A resource wrapping a
        // model created during the request answers 201 by itself, and the ask
        // (#145) answers this same object after creating a reading. The
        // contract says 200 for both: nothing on the frontend addresses a
        // reading.
        return (new ReadingResource($link, $this->filmFor($link)))
            ->response()
            ->setStatusCode(SymfonyResponse::HTTP_OK);
    }

    /**
     * The link this token opens.
     *
     * **One 404 with one body, for every miss.** A token nobody holds, one cut
     * short, and a string that could never be a token all answer
     * `We can't find this reading.`, so no shape of guess answers differently
     * from another (`API_CONTRACT.md`, section 7). The body is set because an
     * `HttpException` with no message renders as `{"message": ""}` once debug
     * is off.
     *
     * The reading and its card are loaded with the link. `Reading::cards()`
     * reads past a soft delete, because the link works forever and a card
     * withdrawn from the catalogue is still the card this reading was drawn
     * with.
     */
    private function linkHeldBy(string $token): ReadingLink
    {
        // **A zero byte ends the lookup before the query does.** libpq reads a
        // text parameter up to its first zero byte, so `<token>\0anything`
        // would be looked up as `<token>` and open the link. No token holds
        // one, so it is the same miss as any other (review of #143).
        if (str_contains($token, "\0")) {
            throw new NotFoundHttpException("We can't find this reading.");
        }

        $link = ReadingLink::where('token', $token)->with('reading.cards')->first();

        if ($link === null) {
            throw new NotFoundHttpException("We can't find this reading.");
        }

        return $link;
    }

    /**
     * The drawn card's film, signed now, or null when nothing was drawn or the
     * card has no playable film any more. Signing is a local hash, not a call
     * to the video CDN.
     */
    private function filmFor(ReadingLink $link): ?Playback
    {
        $card = $link->reading?->cards->first();

        return $card === null ? null : $this->films->playbackFor($card);
    }
}
