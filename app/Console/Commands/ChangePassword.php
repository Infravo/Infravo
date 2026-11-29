<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

#[Signature('infravo:set-password')]
#[Description('Change an existing local account password interactively without changing its roles')]
class ChangePassword extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (! $this->input->isInteractive() || ! app()->environment('local')) {
            $this->error('An interactive terminal in the local environment is required.');

            return self::FAILURE;
        }

        $email = $this->ask('E-mail address of the existing account');
        $password = $this->secret('New password (at least 12 characters)');
        $confirmation = $this->secret('Repeat new password');
        $validator = Validator::make([
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $confirmation,
        ], [
            'email' => ['required', 'email', 'exists:users,email'],
            'password' => ['required', 'string', Password::default(), 'confirmed'],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $user = User::where('email', $email)->firstOrFail();
        $user->update(['password' => $password, 'remember_token' => Str::random(60)]);
        activity('access')->performedOn($user)->event('password_changed')->log('password_changed');
        $this->info('Password changed. Use the new password the next time you sign in.');

        return self::SUCCESS;
    }
}
