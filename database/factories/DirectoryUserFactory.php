<?php

namespace Database\Factories;

use App\Models\DirectoryUser;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<DirectoryUser> */
class DirectoryUserFactory extends Factory
{
    public function definition(): array
    {
        $name = fake()->name();
        $account = fake()->unique()->userName();

        return ['guid' => fake()->uuid(), 'sam_account_name' => $account, 'user_principal_name' => $account.'@firma.test', 'email' => $account.'@firma.test', 'display_name' => $name,
            'distinguished_name' => 'CN='.$name.',OU=Benutzer,DC=firma,DC=test', 'account_enabled' => true, 'is_present' => true, 'first_seen_at' => now(), 'last_seen_at' => now()];
    }
}
