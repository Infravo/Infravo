<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('infravo:configure-local')]
#[Description('Generate missing local Docker credentials without displaying them')]
class ConfigureLocalEnvironment extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (! app()->environment('local')) {
            $this->error('This command is only intended for the local environment.');

            return self::FAILURE;
        }

        $path = app()->environmentFilePath();

        if (! is_file($path)) {
            copy(base_path('.env.example'), $path);
        }

        $contents = file_get_contents($path);

        foreach (['DB_PASSWORD', 'MYSQL_ROOT_PASSWORD', 'REDIS_PASSWORD', 'INVOICE_OCR_TOKEN', 'AUDIT_DB_PASSWORD', 'AUDIT_HMAC_KEY'] as $key) {
            $pattern = '/^'.preg_quote($key, '/').'=(.*)$/m';

            if (preg_match($pattern, $contents, $matches)) {
                $value = trim($matches[1]);

                if ($value !== '' && $value !== 'null' && $value !== '""' && $value !== "''") {
                    continue;
                }
            }

            $line = $key.'='.bin2hex(random_bytes(32));
            $contents = preg_match($pattern, $contents)
                ? preg_replace($pattern, $line, $contents)
                : rtrim($contents).PHP_EOL.$line.PHP_EOL;
        }

        file_put_contents($path, $contents, LOCK_EX);
        chmod($path, 0600);

        if (blank(config('app.key'))) {
            $this->call('key:generate', ['--no-interaction' => true]);
        }

        $this->info('Local credentials are set up. Existing values were kept.');

        return self::SUCCESS;
    }
}
