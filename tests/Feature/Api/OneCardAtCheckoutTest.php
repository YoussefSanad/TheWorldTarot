<?php

use App\Enums\Fulfillment;
use App\Enums\ProductKey;
use App\Models\Order;
use App\Models\Product;
use Database\Seeders\ProductSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

/*
| The One Card Reading in the catalogue and at the checkout, #142.
|
| Its question is asked after payment, on the reading page (ADR 0007, #140), so
| the catalogue stops offering one at checkout and the existing question rule
| refuses one. Its quantity cap is #151's, which caps every line; the test for
| it here is the proof that the cap reaches an AI reading too.
|
| Seeded rather than made by the factory, so what is asserted is the catalogue
| as `ProductSeeder` writes it on a deploy.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withHeader('Origin', 'http://localhost');
    (new ProductSeeder)->run();
});

function aOneCardBasket(array $line): array
{
    return [
        'name' => 'Sam Rivers',
        'email' => 'sam@example.com',
        'currency' => 'USD',
        'lines' => [array_merge(['product' => 'one-card'], $line)],
    ];
}

it('makes the One Card Reading an AI reading that takes no question, and leaves the other readings as they were', function () {
    expect(ProductKey::OneCard->fulfillment())->toBe(Fulfillment::AiReading)
        ->and(ProductKey::OneCard->allowsQuestion())->toBeFalse()
        ->and(Product::where('key', ProductKey::OneCard)->sole()->fulfillment)->toBe(Fulfillment::AiReading)
        ->and(Product::where('key', ProductKey::OneCard)->sole()->allows_question)->toBeFalse();

    foreach ([ProductKey::ThreeCard, ProductKey::MonthAhead, ProductKey::InDepth] as $key) {
        expect($key->fulfillment())->toBe(Fulfillment::ManualPdf)
            ->and($key->allowsQuestion())->toBeTrue();
    }
});

it('answers allows_question false for one-card on /products', function () {
    $this->getJson('/api/v1/en/products/one-card')
        ->assertOk()
        ->assertJsonPath('allows_question', false)
        ->assertJsonMissingPath('fulfillment');

    $listed = collect($this->getJson('/api/v1/en/products')->assertOk()->json())->keyBy('key');

    expect($listed['one-card']['allows_question'])->toBeFalse()
        ->and($listed['three-card']['allows_question'])->toBeTrue();
});

it('refuses a question on a one-card line', function () {
    $this->postJson('/api/v1/orders', aOneCardBasket(['question' => 'What should I focus on?']))
        ->assertStatus(422)
        ->assertJsonValidationErrors('lines.0.question');

    expect(Order::count())->toBe(0);
});

it('takes a one-card line with no question, or a blank one', function (array $line) {
    $this->postJson('/api/v1/orders', aOneCardBasket($line))
        ->assertCreated()
        ->assertJsonPath('lines.0.product', 'one-card')
        ->assertJsonPath('lines.0.question', null);
})->with([
    'no question' => [[]],
    'a blank question' => [['question' => '']],
]);

it('refuses a quantity of 2 on a one-card line, by #151\'s rule', function () {
    $this->postJson('/api/v1/orders', aOneCardBasket(['quantity' => 2]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('lines.0.quantity');

    expect(Order::count())->toBe(0);
});

it('no longer promises a fresh database\'s One Card buyer a reading by email', function () {
    expect(ProductKey::OneCard->defaultLongDescription())->not->toContain('email')
        ->and(Product::where('key', ProductKey::OneCard)->sole()->getTranslation('long_description', 'en'))
        ->not->toContain('email');
});
