<?php

namespace Database\Factories;

use App\Enums\ReadingStatus;
use App\Models\OrderLine;
use App\Models\Reading;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Reading>
 */
class ReadingFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // Lazy, so an override wins, for the reason `OrderLineFactory` gives
            // about two lines sharing one product.
            'order_line_id' => fn (): int => OrderLine::factory()->create()->id,

            'gift_id' => null,
            'question' => fake()->sentence().'?',
            'querent_email' => fake()->safeEmail(),
            'querent_name' => fake()->name(),
            'asked_at' => now(),
            'delivered_at' => null,
        ];
    }

    /**
     * Written and sent.
     */
    /**
     * An AI reading just asked for, waiting for a worker to claim it.
     */
    public function pending(): static
    {
        return $this->state(fn (): array => [
            'status' => ReadingStatus::Pending,
            'locale' => 'en',
        ]);
    }

    /**
     * An AI reading a worker has claimed and is writing.
     */
    public function writing(): static
    {
        return $this->state(fn (): array => [
            'status' => ReadingStatus::Writing,
            'locale' => 'en',
            'claimed_at' => now(),
        ]);
    }

    /**
     * An AI reading with its text stored. `delivered_at` is left to the
     * caller: whether ready stamps it is #144's to build.
     */
    public function ready(): static
    {
        return $this->state(fn (): array => [
            'status' => ReadingStatus::Ready,
            'locale' => 'en',
            'text' => [
                'card' => 'The card speaks of a quiet return of hope.',
                'answer' => ['The first paragraph of the answer.', 'The second paragraph of the answer.'],
                'carry' => 'Hope returns with the first small step.',
            ],
            'writer' => 'sample',
            'voice_version' => 'sample-1',
            'claimed_at' => now(),
            'written_at' => now(),
        ]);
    }

    /**
     * A reading Jennifer writes, which is what every reading was before #141
     * and what the column defaults to.
     */
    public function byHand(): static
    {
        return $this->state(fn (): array => ['status' => ReadingStatus::ByHand]);
    }

    public function delivered(): static
    {
        return $this->state(fn (): array => ['delivered_at' => now()]);
    }
}
