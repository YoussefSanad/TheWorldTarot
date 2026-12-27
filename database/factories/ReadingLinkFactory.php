<?php

namespace Database\Factories;

use App\Models\Card;
use App\Models\OrderLine;
use App\Models\ReadingLink;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReadingLink>
 */
class ReadingLinkFactory extends Factory
{
    /**
     * An empty deck by default, so a test about the link alone creates no
     * cards. `deckOf()` deals one.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // Lazy, so an override wins, for the reason `OrderLineFactory` gives.
            'order_line_id' => fn (): int => OrderLine::factory()->create()->id,
            'token' => ReadingLink::mintToken(),
            'deck' => [],
        ];
    }

    /**
     * A deck of `$n` new cards, each once, each upright or reversed at random,
     * in the shape #142 writes.
     */
    public function deckOf(int $n): static
    {
        return $this->state(fn (): array => [
            'deck' => Card::factory()->count($n)->create()
                ->map(fn (Card $card): array => [
                    'card_id' => $card->id,
                    'reversed' => fake()->boolean(),
                ])
                ->all(),
        ]);
    }
}
