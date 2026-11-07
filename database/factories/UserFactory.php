<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nin'        => fake()->unique()->numerify('##################'), // 18 رقمًا (RG01)
            'first_name' => fake()->firstName(),
            'last_name'  => fake()->lastName(),
            'email'      => null,
            'phone'      => null,
            'password'   => static::$password ??= Hash::make('password'),
            'role'       => 'citizen',
            'is_active'  => true,
        ];
    }

    /** عون الشباك: يدخل بالبريد الإلكتروني لا برقم التعريف. */
    public function agent(): static
    {
        return $this->state(fn () => [
            'nin'   => null,
            'email' => fake()->unique()->safeEmail(),
            'role'  => 'agent',
        ]);
    }
}
