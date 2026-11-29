<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

#[Signature('infravo:create-admin')]
#[Description('Create an administrator interactively with a hidden password prompt')]
class CreateAdmin extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('An interactive terminal is required; passwords are not passed as arguments.');

            return self::FAILURE;
        }

        $name = $this->ask('Name');
        $email = $this->ask('E-mail address');
        $password = $this->secret('Password (at least 12 characters)');
        $confirmation = $this->secret('Repeat password');

        $validator = Validator::make([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $confirmation,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', Password::default(), 'confirmed'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        DB::transaction(function () use ($name, $email, $password): void {
            $user = User::create(['name' => $name, 'email' => $email, 'password' => $password]);
            $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        });

        $this->info('Administrator created. Sign in: '.url('/infravo/login'));

        return self::SUCCESS;
    }
}
