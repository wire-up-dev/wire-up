<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\ElementStat;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ElementStat>
 */
final class ElementStatFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'day' => now()->utc()->toDateString(),
            'path' => '/',
            'name' => fake()->unique()->slug(2),
            'impressions' => 1,
            'hovers' => 0,
            'clicks' => 0,
        ];
    }
}
