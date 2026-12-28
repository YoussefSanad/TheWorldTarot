<?php

use App\Enums\LocaleStatus;
use App\Models\Card;
use App\Models\Customer;
use App\Models\Locale;
use App\Models\Reading;
use App\Models\ReadingLink;
use App\Services\Bunny\BunnyStream;
use App\Support\Locales;
use Database\Factories\ReadingFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Fixtures\FakeFilmSource;

uses(RefreshDatabase::class);

/*
| What a reading link holds, without changing anything. #143, epic #139,
| ADR 0007 (#140). The shape is `API_CONTRACT.md`, "Readings", "The reading
| object", and the plan comment on #139, section 4.
|
| **The film is the real adapter, signing locally.** `config/reading.php` names
| the reveal's `FullFilmRevealVideo`, and signing is a hash in this process, so
| these tests set Bunny's keys and forbid every outbound request, as
| `CardsEndpointTest` does. A fake would hold its URL still between two calls,
| and a fresh signature on every call is one of the things owed here. The fake
| appears once, to prove the endpoint's film comes from its own config key.
|
| Out of scope and owned elsewhere: the ask (#145), the token in logs and the
| independence of the reading throttles from each other (#147).
*/

beforeEach(function () {
    Http::preventStrayRequests();

    config()->set('services.bunny.token_key', 'a-token-key');
    config()->set('services.bunny.cdn_hostname', 'vz-example.b-cdn.net');
    config()->set('services.bunny.reveal_ttl', 1800);
});

const LOST_READING = "We can't find this reading.";

function lookingUpReading(mixed $token, string $locale = 'en'): TestResponse
{
    return test()->postJson("/api/v1/{$locale}/readings/lookup", ['token' => $token]);
}

/**
 * A minted link whose deck deals these cards, in this order, each the way up
 * given. `[$card, $reversed]` pairs, in the shape #142 writes.
 *
 * @param  array<int, array{0: Card, 1: bool}>  $dealt
 */
function aLinkDealing(array $dealt): ReadingLink
{
    return ReadingLink::factory()->create([
        'deck' => array_map(
            fn (array $pair): array => ['card_id' => $pair[0]->id, 'reversed' => $pair[1]],
            $dealt,
        ),
    ]);
}

/**
 * The pick, done by hand until #145 builds it: a reading on the link's line,
 * drawn with the card at `$position`.
 */
function pickedOn(ReadingLink $link, int $position, ReadingFactory $reading): Reading
{
    $made = $reading->create(['order_line_id' => $link->order_line_id]);

    ['card_id' => $cardId, 'reversed' => $reversed] = $link->cardAt($position);

    $made->cards()->attach($cardId, [
        'ordinal' => 0,
        'reversed' => $reversed,
        'deck_position' => $position,
    ]);

    return $made;
}

/**
 * What `card` must be for one drawn card, worked out from the row and not from
 * the resource, with the film the real signer gives at this moment.
 *
 * @return array<string, mixed>
 */
function drawnCardAnswer(Card $card, bool $reversed, bool $hasFilm = true): array
{
    $expires = now()->addSeconds(1800);

    return [
        'id' => $card->id,
        'number' => $card->number,
        'name' => $card->getTranslation('name', 'en'),
        'short_description' => $card->getTranslation('short_description', 'en'),
        'long_description' => $card->getTranslation('long_description', 'en'),
        'image' => $card->imageUrl(),
        'in_viewing_room' => $card->isViewableIn('en'),
        'reversed' => $reversed,
        'video' => $hasFilm
            ? [
                'url' => app(BunnyStream::class)->playbackUrl($card->bunny_video_id, $expires),
                'expires_at' => $expires->toIso8601String(),
            ]
            : null,
    ];
}

/*
| Done when: all four states answer the shape in plan section 4.
*/

it('answers every state in the agreed shape, every key present', function (?Closure $reading, string $state, bool $asked, ?string $question, bool $hasText) {
    $this->freezeTime();

    $star = Card::factory()->watchable()->create(['name' => ['en' => 'The Star']]);
    $moon = Card::factory()->watchable()->create(['name' => ['en' => 'The Moon']]);

    // The star is dealt reversed at position 1, so the answer's `reversed`
    // comes from the pick and not from a default.
    $link = aLinkDealing([[$moon, false], [$star, true]]);

    $made = $reading === null ? null : pickedOn($link, 1, $reading($question));

    $expected = [
        'state' => $state,
        'deck_size' => 2,
        'asked_at' => $asked ? $made->asked_at->toIso8601String() : null,
        'question' => $asked ? $question : null,
        'card' => $asked ? drawnCardAnswer($star, true) : null,
        'reading' => $hasText
            ? ['sections' => [
                'card' => 'The card speaks of a quiet return of hope.',
                'answer' => ['The first paragraph of the answer.', 'The second paragraph of the answer.'],
                'carry' => 'Hope returns with the first small step.',
            ]]
            : null,
    ];

    lookingUpReading($link->token)->assertOk()->assertExactJson($expected);

    // It only reads. Looking up a link nobody has picked on writes nothing.
    expect(Reading::count())->toBe($reading === null ? 0 : 1);
})->with([
    'not asked' => [null, 'not_asked', false, null, false],
    'pending reads as writing' => [fn (?string $q) => Reading::factory()->pending()->state(['question' => $q]), 'writing', true, 'What should I focus on this month?', false],
    'writing' => [fn (?string $q) => Reading::factory()->writing()->state(['question' => $q]), 'writing', true, 'What should I focus on this month?', false],
    'drawn without a question' => [fn (?string $q) => Reading::factory()->writing()->state(['question' => $q]), 'writing', true, null, false],
    'ready' => [fn (?string $q) => Reading::factory()->ready()->state(['question' => $q]), 'ready', true, 'What should I focus on this month?', true],
    'by hand' => [fn (?string $q) => Reading::factory()->byHand()->state(['question' => $q]), 'by_hand', true, 'What should I focus on this month?', false],
]);

it('answers by_hand with no card when the deck was empty', function () {
    $this->freezeTime();

    // The one case where `card` is null on an asked reading: nothing had a film
    // at settlement, so the reading went to Jennifer with nothing drawn.
    $link = ReadingLink::factory()->create(['deck' => []]);
    $reading = Reading::factory()->byHand()->create(['order_line_id' => $link->order_line_id]);

    lookingUpReading($link->token)->assertOk()->assertExactJson([
        'state' => 'by_hand',
        'deck_size' => 0,
        'asked_at' => $reading->asked_at->toIso8601String(),
        'question' => $reading->question,
        'card' => null,
        'reading' => null,
    ]);
});

/*
| Done when: a drawn card carries a film whose URL changes between two calls.
*/

it('signs a fresh film on every call that carries a card', function (Closure $reading) {
    $this->freezeTime();

    $card = Card::factory()->watchable()->create();
    $link = aLinkDealing([[$card, false]]);
    pickedOn($link, 0, $reading());

    $first = lookingUpReading($link->token)->assertOk();

    // The signature covers its own expiry, which is thirty minutes from the
    // call. A minute later is a different expiry and so a different URL, which
    // is what "ask again rather than renewing it some other way" relies on.
    $this->travel(1)->minutes();

    $second = lookingUpReading($link->token)->assertOk();

    expect($first->json('card.video.url'))->toContain('token=')
        ->and($second->json('card.video.url'))->not->toBe($first->json('card.video.url'))
        ->and($first->json('card.video.expires_at'))->toBe(now()->subMinute()->addSeconds(1800)->toIso8601String())
        ->and($second->json('card.video.expires_at'))->toBe(now()->addSeconds(1800)->toIso8601String());
})->with([
    'writing' => [fn () => Reading::factory()->writing()],
    'ready' => [fn () => Reading::factory()->ready()],
    'by hand' => [fn () => Reading::factory()->byHand()],
]);

it('plays the film config/reading.php names, and no other caller\'s', function () {
    // The fake proves which adapter this endpoint was handed, and nothing about
    // Bunny. The reveal's key is left alone, so passing here means the reading
    // endpoints are bound to their own key.
    config()->set('reading.film', FakeFilmSource::class);

    $card = Card::factory()->watchable()->create();
    $link = aLinkDealing([[$card, false]]);
    pickedOn($link, 0, Reading::factory()->writing());

    lookingUpReading($link->token)->assertOk()->assertJsonPath('card.video.url', FakeFilmSource::URL);
});

/*
| Done when: a card whose film was removed answers `video: null`.
*/

it('answers a card whose film was taken away with no video, and still succeeds', function () {
    $this->freezeTime();

    $card = Card::factory()->watchable()->create();
    $link = aLinkDealing([[$card, true]]);
    pickedOn($link, 0, Reading::factory()->ready());

    // Removed after the pick, by the query builder so no model event tidies
    // anything else up. The link works forever and the card stays its card.
    Card::whereKey($card->id)->update(['bunny_video_id' => null]);

    lookingUpReading($link->token)
        ->assertOk()
        ->assertJsonPath('state', 'ready')
        ->assertJsonPath('card', drawnCardAnswer($card->refresh(), true, hasFilm: false));
});

it('still answers a card that has since been removed from the catalogue', function () {
    $card = Card::factory()->watchable()->create(['name' => ['en' => 'The Tower']]);
    $link = aLinkDealing([[$card, false]]);
    pickedOn($link, 0, Reading::factory()->ready());

    // The panel soft deletes, and `Reading::cards()` reads past that.
    $card->delete();

    lookingUpReading($link->token)->assertOk()->assertJsonPath('card.name', 'The Tower');
});

/*
| Done when: `/es/` answers the card's copy in Spanish, falling back as
| `CardResource` does.
*/

it('answers the card in the language of the path, falling back to English', function () {
    $translated = Card::factory()->watchable()->create([
        'name' => ['en' => 'The Star', 'es' => 'La Estrella'],
        'short_description' => ['en' => 'Hope.', 'es' => 'Esperanza.'],
        'long_description' => ['en' => 'The long one.', 'es' => 'La larga.'],
    ]);

    // Drawn while it was on the website in English only, and withdrawn since,
    // so it does not hold Spanish back from going live. A link works forever,
    // so it still answers, in the copy it has.
    $untranslated = Card::factory()->watchable()->create([
        'name' => ['en' => 'The Moon'],
        'short_description' => ['en' => 'Uncertainty.'],
        'long_description' => ['en' => 'The longer moon.'],
    ]);

    $spanish = aLinkDealing([[$translated, false]]);
    pickedOn($spanish, 0, Reading::factory()->writing());

    $english = aLinkDealing([[$untranslated, false]]);
    pickedOn($english, 0, Reading::factory()->writing());

    $untranslated->delete();

    Locale::where('code', 'es')->update(['status' => LocaleStatus::Live]);
    Locales::forget();

    lookingUpReading($spanish->token, 'es')
        ->assertOk()
        ->assertJsonPath('card.name', 'La Estrella')
        ->assertJsonPath('card.short_description', 'Esperanza.')
        ->assertJsonPath('card.long_description', 'La larga.');

    lookingUpReading($english->token, 'es')
        ->assertOk()
        ->assertJsonPath('card.name', 'The Moon')
        ->assertJsonPath('card.short_description', 'Uncertainty.')
        ->assertJsonPath('card.long_description', 'The longer moon.');
});

/*
| Done when: 404, 422 and 429 all carry `no-store`; 429 carries `Retry-After`.
*/

it('answers one 404 for anything that is not a reading link', function (string $token) {
    ReadingLink::factory()->create();

    // As staging and production render it. With debug on, the body also
    // carries the exception and a trace, which is not the contract's body.
    config()->set('app.debug', false);

    // One body for every miss, so no shape of guess answers differently from
    // another. Nothing in `LookUpReadingRequest` describes a real token.
    lookingUpReading($token)
        ->assertNotFound()
        ->assertExactJson(['message' => LOST_READING])
        ->assertHeader('Cache-Control', 'no-store, private');
})->with([
    'a well formed token nobody holds' => [str_repeat('A', 48)],
    'far too short' => ['abc'],
    'far too long' => [str_repeat('z', 500)],
    'not a token at all' => ['not a token at all'],
    'with a nul byte in it' => ["abc\0def"],
]);

it('refuses a request without a string token, and marks the refusal no-store', function (array $body) {
    $this->postJson('/api/v1/en/readings/lookup', $body)
        ->assertStatus(422)
        ->assertJsonValidationErrors('token')
        ->assertHeader('Cache-Control', 'no-store, private');
})->with([
    'no token' => [[]],
    'an empty token' => [['token' => '']],
    'a number' => [['token' => 12345]],
    'a list' => [['token' => ['a', 'b']]],
]);

it('marks a 200 no-store as well', function () {
    $link = ReadingLink::factory()->create();

    lookingUpReading($link->token)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
});

it('refuses a caller above sixty a minute, with Retry-After and no-store', function () {
    // Sixty, because the page polls every two seconds while a reading is
    // written, which is thirty a minute from one open tab.
    foreach (range(1, 60) as $_) {
        lookingUpReading('nobody-holds-this')->assertNotFound();
    }

    lookingUpReading('nobody-holds-this')
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonStructure(['message']);
});

/*
| Done when: the response never contains the deck or any card but the drawn one.
*/

it('never answers the deck, the token, a position or any card but the drawn one', function () {
    $dealt = collect(range(1, 6))->map(fn (int $n): Card => Card::factory()->watchable()->create([
        'name' => ['en' => "Undrawn card number {$n}"],
        'short_description' => ['en' => "Undrawn short {$n}"],
        'long_description' => ['en' => "Undrawn long {$n}"],
    ]));

    $drawn = $dealt[3];
    $drawn->update(['name' => ['en' => 'The drawn one']]);

    $link = aLinkDealing($dealt->map(fn (Card $card): array => [$card, true])->all());
    pickedOn($link, 3, Reading::factory()->ready());

    $response = lookingUpReading($link->token)->assertOk();
    $body = $response->json();
    $raw = $response->getContent();

    // The keys, exactly, at both levels. Nowhere to hide a deck or a position.
    expect(array_keys($body))->toBe(['state', 'deck_size', 'asked_at', 'question', 'card', 'reading'])
        ->and(array_keys($body['card']))->toBe([
            'id', 'number', 'name', 'short_description', 'long_description',
            'image', 'in_viewing_room', 'reversed', 'video',
        ])
        ->and(array_keys($body['card']['video']))->toBe(['url', 'expires_at'])
        ->and(array_keys($body['reading']))->toBe(['sections'])
        ->and($body['card']['id'])->toBe($drawn->id)
        ->and($body['deck_size'])->toBe(6);

    // Every `id`, anywhere in the answer, is the drawn card's.
    $ids = [];
    array_walk_recursive($body, function (mixed $value, string|int $key) use (&$ids): void {
        if (in_array($key, ['id', 'card_id'], true)) {
            $ids[] = $value;
        }
    });

    expect($ids)->toBe([$drawn->id]);

    // And no value names another card, its picture, or the credential itself.
    $dealt->reject(fn (Card $card): bool => $card->is($drawn))->each(function (Card $other) use ($raw): void {
        expect($raw)
            ->not->toContain($other->getTranslation('name', 'en'))
            ->not->toContain($other->getTranslation('short_description', 'en'))
            ->not->toContain($other->getTranslation('long_description', 'en'))
            ->not->toContain($other->image_path)
            ->not->toContain($other->bunny_video_id);
    });

    expect($raw)->not->toContain($link->token)
        ->not->toContain('"deck"')
        ->not->toContain('position')
        ->not->toContain('card_id');
});

/*
| Done when: the token is never accepted in a path or a query string.
*/

it('never reads a token from the query string of a POST', function () {
    $link = ReadingLink::factory()->create();
    config()->set('app.debug', false);

    // Review of #143: `input()` merges the query string into the body, so a
    // POST to `...lookup?token=<real>` with no body opened the link. The
    // contract says the token reaches the API only in a JSON body.
    $this->postJson("/api/v1/en/readings/lookup?token={$link->token}", [])
        ->assertStatus(422)
        ->assertJsonValidationErrors('token')
        ->assertHeader('Cache-Control', 'no-store, private');

    $this->postJson("/api/v1/en/readings/lookup?token={$link->token}", ['token' => 'not this one'])
        ->assertNotFound()
        ->assertExactJson(['message' => LOST_READING]);
});

it('does not open a link for its token with a nul byte and more after it', function () {
    $link = ReadingLink::factory()->create();
    config()->set('app.debug', false);

    // libpq reads a text parameter up to its first zero byte, so without a
    // check `<token>\0anything` would be looked up as `<token>`. Only somebody
    // holding the token could do it, but the lookup should be exact.
    lookingUpReading($link->token."\0anything")
        ->assertNotFound()
        ->assertExactJson(['message' => LOST_READING]);
});

it('takes the token in a body only, never in a path or a query string', function () {
    $link = ReadingLink::factory()->create();

    $this->getJson("/api/v1/en/readings/lookup?token={$link->token}")->assertMethodNotAllowed();
    $this->postJson("/api/v1/en/readings/lookup/{$link->token}")->assertNotFound();

    $route = Route::getRoutes()->getByName('readings.lookup');

    expect($route->uri())->toBe('api/v1/{locale}/readings/lookup')
        ->and($route->parameterNames())->toBe(['locale'])
        ->and($route->methods())->toBe(['POST']);
});

/*
| No `RefusesAnybodyElse`: the token is the whole authority (plan section 1).
*/

it('answers whoever holds the link, signed in as somebody else or not', function () {
    $link = ReadingLink::factory()->create();

    $this->actingAs(Customer::factory()->create());

    lookingUpReading($link->token)->assertOk()->assertJsonPath('state', 'not_asked');
});
