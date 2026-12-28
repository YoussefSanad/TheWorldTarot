<?php

use App\Actions\MarkOrderPaid;
use App\Actions\PlaceOrder;
use App\Enums\Fulfillment;
use App\Enums\ProductKey;
use App\Models\Order;
use App\Models\Product;
use App\Models\Reading;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

/*
| Every order line is one thing, #151.
|
| A line could be charged for up to ten and settlement delivered one: one
| reading through AskForReading, one gift through the unique
| `gifts.order_line_id`, one pass by its own rule. So `"quantity": 3` on a
| reading took three readings' money for one reading. Two of something is
| still possible, as two lines, each fulfilled on its own.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withHeader('Origin', 'http://localhost');
    Mail::fake();
});

function onSale(string $key): Product
{
    $factory = match (ProductKey::from($key)->fulfillment()) {
        Fulfillment::AccessGrant => Product::factory()->pass(),
        // The catalogue's own One Card since #142: an AI reading.
        Fulfillment::AiReading => Product::factory()->oneCard(),
        default => Product::factory(),
    };

    return $factory->create([
        'key' => $key,
        'is_published' => true,
        'price_usd' => 2500,
        'price_eur' => 2300,
        'price_gbp' => 1900,
    ]);
}

function aBasketOf(array $lines): array
{
    return [
        'name' => 'Jennifer Eisenberger',
        'email' => 'jennifer@example.com',
        'currency' => 'USD',
        'lines' => $lines,
    ];
}

// One per fulfilment kind the catalogue has today: ~~the four readings are
// `ManualPdf`~~ three readings are `ManualPdf`, `one-card` is `AiReading` since
// #142 (28 December 2026), and the pass is `AccessGrant`. #142 replaced the
// `one-card` row rather than adding one, because a `one-card` written by hand
// is no longer a product the catalogue sells.
dataset('every kind of product', [
    'an AI reading (one-card)' => ['one-card', Fulfillment::AiReading],
    'a reading written by hand (three-card)' => ['three-card', Fulfillment::ManualPdf],
    'a reading written by hand (month-ahead)' => ['month-ahead', Fulfillment::ManualPdf],
    'a reading written by hand (in-depth)' => ['in-depth', Fulfillment::ManualPdf],
    'access (viewing-room-pass)' => ['viewing-room-pass', Fulfillment::AccessGrant],
]);

it('refuses more than one of anything on a line, as a 422 on that line', function (string $key, Fulfillment $kind) {
    $product = onSale($key);

    expect($product->fulfillment)->toBe($kind);

    $this->postJson('/api/v1/orders', aBasketOf([['product' => $key, 'quantity' => 2]]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('lines.0.quantity')
        ->assertJsonMissingValidationErrors(['lines.0.product']);

    expect(Order::count())->toBe(0);
})->with('every kind of product');

it('tells somebody asking for two passes the pass\'s own reason, and only that', function () {
    onSale('viewing-room-pass');

    // Both rules hang on `quantity` and one refusal per field is spoken, so
    // the pass's rule is declared first: nobody can hold two, which is truer
    // than "add another line".
    $this->postJson('/api/v1/orders', aBasketOf([['product' => 'viewing-room-pass', 'quantity' => 2]]))
        ->assertStatus(422)
        ->assertJsonPath('errors', ['lines.0.quantity' => ['One of these is all anybody can hold.']]);
});

it('tells somebody asking for two of a reading to add a line', function () {
    onSale('three-card');

    $this->postJson('/api/v1/orders', aBasketOf([['product' => 'three-card', 'quantity' => 2]]))
        ->assertStatus(422)
        ->assertJsonPath('errors', ['lines.0.quantity' => ['Each line is one of these. Add another line for a second.']]);
});

it('refuses it on whichever line carries it', function () {
    onSale('one-card');
    onSale('three-card');

    $this->postJson('/api/v1/orders', aBasketOf([
        ['product' => 'one-card'],
        ['product' => 'three-card', 'quantity' => 3],
    ]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('lines.1.quantity')
        ->assertJsonMissingValidationErrors(['lines.0.quantity']);
});

it('refuses it at the seam too, for a caller that skips the form request', function () {
    onSale('three-card');

    expect(fn () => app(PlaceOrder::class)(
        null,
        'USD',
        [['product' => 'three-card', 'quantity' => 2]],
    ))->toThrow(InvalidArgumentException::class, 'three-card');

    expect(Order::count())->toBe(0);
});

it('takes one, whether it is sent or left to the default', function (string $key) {
    onSale($key);

    $this->postJson('/api/v1/orders', aBasketOf([['product' => $key, 'quantity' => 1]]))
        ->assertCreated()
        ->assertJsonPath('lines.0.quantity', 1);

    $this->postJson('/api/v1/orders', aBasketOf([['product' => $key]]))
        ->assertCreated()
        ->assertJsonPath('lines.0.quantity', 1);
})->with(['one-card', 'three-card', 'month-ahead', 'in-depth']);

it('sells two of a reading as two lines, and settles them as two readings', function () {
    onSale('three-card');

    $response = $this->postJson('/api/v1/orders', aBasketOf([
        ['product' => 'three-card', 'question' => 'What about work?'],
        ['product' => 'three-card', 'question' => 'What about home?'],
    ]))
        ->assertCreated()
        ->assertJsonPath('total_amount', 5000);

    $order = Order::findOrFail($response->json('id'));

    expect(app(MarkOrderPaid::class)($order))->toBeTrue();

    $readings = Reading::query()->orderBy('order_line_id')->get();

    expect($readings)->toHaveCount(2)
        ->and($readings->pluck('order_line_id')->unique())->toHaveCount(2)
        ->and($readings->pluck('question')->all())->toBe(['What about work?', 'What about home?']);
});
