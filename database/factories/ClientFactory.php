<?php

namespace Database\Factories;

use App\Models\Client;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;

/**
 * @extends Factory<Client>
 */
class ClientFactory extends Factory
{
    /**
     * @var class-string<Client>
     */
    protected $model = Client::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'clientname' => fake()->name(),
            'clientid' => fake()->uuid(),
            'clienturl' => fake()->url(),
            'password' => Hash::make('9b1d89ea-02bf-11e7-93ae-92361f002671'),
        ];
    }
}
