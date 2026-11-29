<?php

namespace App\Console\Commands;

use Database\Seeders\DemoSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

#[Signature('infravo:demo {--force : Run in production environments too}')]
#[Description('Creates demo data and the user Admin (password Admin) – only for test and demo systems')]
class SeedDemo extends Command
{
    public function handle(): int
    {
        if (app()->isProduction() && ! $this->option('force')) {
            $this->error('Demo mode creates the user "Admin" with the password "Admin" and must not run on production systems. Use --force to run it anyway.');

            return self::FAILURE;
        }

        $this->components->info('Preparing roles and permissions …');
        Artisan::call('db:seed', ['--force' => true, '--no-interaction' => true]);

        $this->components->info('Creating demo data …');
        $this->callSilent('db:seed', ['--class' => DemoSeeder::class, '--force' => true, '--no-interaction' => true]);

        $this->components->info('Demo mode set up.');
        $this->table(['Sign-in', 'Value'], [
            ['Address', url('/infravo/login')],
            ['E-mail address', DemoSeeder::ADMIN_EMAIL],
            ['User name', 'Admin'],
            ['Password', DemoSeeder::ADMIN_PASSWORD],
        ]);
        $this->components->warn('Sign in with the e-mail address. This access is insecure – never use demo mode on production systems.');

        return self::SUCCESS;
    }
}
