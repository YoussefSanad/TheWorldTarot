<?php

namespace App\Http\Resources\Api\V1;

use App\Enums\ReadingStatus;
use App\Models\Card;
use App\Models\Reading;
use App\Models\ReadingLink;
use App\Support\Playback;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The reading object: what a reading link holds, in the one shape lookup
 * (#143) and ask (#145) both answer. `API_CONTRACT.md`, "Readings", "The
 * reading object", and plan section 4 on #139.
 *
 * **Wraps the link, not the reading**, because before the pick there is no
 * reading and the page still needs an answer: `not_asked` and the deck's size.
 *
 * **Built field by field and never from the models' own arrays.** The link
 * holds the token and the deck and the pivot holds the wheel position, and none
 * of them may leave the backend: the deck's order is what makes the pick a
 * pick, and the token is the credential the caller already holds. Spelling the
 * answer out here is what keeps a column added later from reaching the page by
 * itself. Hiding `token` and `deck` from model serialisation as well is #147's.
 *
 * **The card part is `CardResource`'s own array**, plus `reversed` and
 * `video`, so the page renders the drawn card with the component every other
 * card uses. The film stays off `CardResource` itself, for the reason
 * `RevealCardResource` gives: the Library listing is cached.
 *
 * @mixin ReadingLink
 */
class ReadingResource extends JsonResource
{
    public static $wrap = null;

    /**
     * The drawn card's film arrives signed, from the controller, as
     * `CardController` hands `RevealCardResource` its playback: signing is the
     * caller's work and this only formats it (review of #143). Null when
     * nothing was drawn or the card has no playable film any more.
     */
    public function __construct(ReadingLink $link, private ?Playback $film)
    {
        parent::__construct($link);
    }

    /**
     * Every key on every answer, `null` where the contract says absent.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Reading|null $reading */
        $reading = $this->reading;

        // One card for One Card, at ordinal 0. None when the deck was empty and
        // the reading went to Jennifer with nothing drawn.
        $card = $reading?->cards->first();

        return [
            'state' => $this->stateOf($reading),

            // The wheel draws this many. The deck's order is never answered.
            'deck_size' => $this->deckSize(),

            'asked_at' => $reading?->asked_at->toIso8601String(),

            // Null when they drew without a question, as well as before the pick.
            'question' => $reading?->question,

            'card' => $card === null ? null : $this->drawn($card, $request),

            // Plain text in sections. The page renders it as text, never HTML,
            // and these words are never emailed (ADR 0007, decision 6).
            'reading' => $reading?->status === ReadingStatus::Ready
                ? ['sections' => $reading->text]
                : null,
        ];
    }

    /**
     * The page's four states, from the row's.
     *
     * **`Pending` and `Writing` are one state to the page**: queued or being
     * written, the buyer waits the same way. The difference is the sweep's.
     */
    private function stateOf(?Reading $reading): string
    {
        if ($reading === null) {
            return 'not_asked';
        }

        return match ($reading->status) {
            ReadingStatus::Pending, ReadingStatus::Writing => 'writing',
            ReadingStatus::Ready => 'ready',
            ReadingStatus::ByHand => 'by_hand',
        };
    }

    /**
     * The drawn card: `CardResource`'s fields, the way up it was dealt, and its
     * film.
     *
     * **The film is signed on every answer**, by the controller, so asking
     * again is how the page renews it (`API_CONTRACT.md`, "Rules about playback URLs"). Null when the
     * card has no playable film any more, which is not an error: the reading
     * still stands.
     *
     * **Only the pivot's `reversed` is read.** Its `deck_position` stays here.
     *
     * @return array<string, mixed>
     */
    private function drawn(Card $card, Request $request): array
    {
        return array_merge((new CardResource($card))->toArray($request), [
            'reversed' => (bool) $card->pivot->reversed,
            'video' => $this->film === null ? null : [
                'url' => $this->film->url,
                'expires_at' => $this->film->expiresAt->toIso8601String(),
            ],
        ]);
    }
}
