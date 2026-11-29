<?php

namespace App\Console\Commands;

use App\Auth\ResolveSsoUser;
use App\Models\SsoIdentity;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;

#[Signature('infravo:link-sso {--user= : Existing user ID} {--provider=microsoft : Socialite provider} {--subject= : Immutable provider user ID, for Entra the object ID}')]
#[Description('Explicitly link an SSO identity without changing user permissions')]
class LinkSsoIdentity extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $provider = (string) $this->option('provider');
        $issuer = ResolveSsoUser::issuer($provider);
        $validator = Validator::make([
            'user' => $this->option('user'),
            'subject' => $this->option('subject'),
            'provider' => $provider,
            'issuer' => $issuer,
        ], [
            'user' => ['required', 'integer', 'exists:users,id'],
            'subject' => ['required', 'string', 'max:255'],
            'provider' => ['required', 'string', 'max:255'],
            'issuer' => ['required', 'url', 'max:255'],
        ]);

        if ($validator->fails()) {
            $this->error('A valid user ID, provider configuration and immutable external user ID are required.');

            return self::FAILURE;
        }

        $user = User::findOrFail($this->option('user'));
        $existing = SsoIdentity::query()
            ->where('provider', $provider)
            ->where('issuer', $issuer)
            ->where(function (Builder $query) use ($user): void {
                $query->where('provider_id', $this->option('subject'))->orWhere('user_id', $user->id);
            })
            ->first();

        if ($existing) {
            $this->error('An existing link is not overwritten automatically.');

            return self::FAILURE;
        }

        SsoIdentity::create([
            'user_id' => $user->id,
            'provider' => $provider,
            'issuer' => $issuer,
            'provider_id' => $this->option('subject'),
        ]);

        $this->info('SSO identity linked. Roles and permissions were kept.');

        return self::SUCCESS;
    }
}
