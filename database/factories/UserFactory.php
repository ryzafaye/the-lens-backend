<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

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
            'full_name' => fake()->name(),
            'student_number' => sprintf('2026-%05d-BN-0', fake()->unique()->numberBetween(10000, 99999)),
            'pup_webmail' => fake()->unique()->userName() . '@iskolarngbayan.pup.edu.ph',
            'personal_email' => null,
            'notification_email_preference' => User::NOTIF_PREF_PUP_WEBMAIL,
            'password' => static::$password ??= Hash::make('password'),
            'account_status' => 'active',
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => []);
    }
}
