<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Asking what a reading link holds, without changing anything. #143, epic
 * #139, ADR 0007 (#140).
 *
 * **The token is in the body, and that is the point of the endpoint.** It is a
 * bearer credential that works forever, and a path segment or a query string
 * lands in every access log and every proxy between the browser and this
 * application, which is why this is not a `GET /readings/{token}`.
 * `LookUpGiftRequest` takes the gift code the same way and for the same reason.
 */
class LookUpReadingRequest extends FormRequest
{
    /**
     * **The body alone, never the query string.** Laravel's `input()` merges
     * the two, so without this a POST to `...lookup?token=...` with no body
     * would open the link and the token would sit in every access log on the
     * way, which is what this endpoint exists to prevent (review of #143).
     *
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        return $this->getInputSource()->all();
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            /*
            | Required, and nothing beyond that.
            |
            | **No length, no format, no character class**, which is the rule
            | `LookUpGiftRequest` states for the gift code and the same argument
            | applies here. A rule describing what a real token looks like
            | (`ReadingLink::mintToken()`, 48 characters from 62) would answer
            | 422 for a shape no link has and 404 for a shape some link might,
            | and the difference between those two answers is a way of asking
            | whether a guess got closer. Anything that is a string is looked
            | up, and misses with the one 404 the contract gives.
            */
            'token' => ['required', 'string'],
        ];
    }
}
