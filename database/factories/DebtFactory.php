<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Debt>
 */
class DebtFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'person' => fake()->firstName(),
            'amount' => fake()->randomFloat(2, 100, 20000),
            'currency' => 'MXN',
            'date' => fake()->date(),
            'description' => null,
            'category_id' => null,
        ];
    }

    public function of(string $person, float $amount, string $date): static
    {
        return $this->state(fn () => ['person' => $person, 'amount' => $amount, 'date' => $date]);
    }
}
