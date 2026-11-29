<?php

namespace Tests\Feature;

use Illuminate\Support\Str;
use Tests\TestCase;

class LocalEnvironmentTest extends TestCase
{
    public function test_local_credentials_are_random_and_preserved_on_rerun(): void
    {
        $directory = sys_get_temp_dir().'/infravo-env-'.Str::uuid();
        mkdir($directory);
        $path = $directory.'/.env';
        $existingPassword = bin2hex(random_bytes(32));
        file_put_contents($path, "DB_PASSWORD={$existingPassword}\nMYSQL_ROOT_PASSWORD=\nREDIS_PASSWORD=null\n");
        $this->app->useEnvironmentPath($directory);
        $this->app->detectEnvironment(fn (): string => 'local');

        try {
            $this->artisan('infravo:configure-local --no-interaction')->assertSuccessful();
            $contents = file_get_contents($path);
            $this->assertStringContainsString("DB_PASSWORD={$existingPassword}", $contents);
            $this->assertMatchesRegularExpression('/MYSQL_ROOT_PASSWORD=[0-9a-f]{64}/', $contents);
            $this->assertMatchesRegularExpression('/REDIS_PASSWORD=[0-9a-f]{64}/', $contents);

            $this->artisan('infravo:configure-local --no-interaction')->assertSuccessful();
            $this->assertSame($contents, file_get_contents($path));
        } finally {
            unlink($path);
            rmdir($directory);
        }
    }

    public function test_local_configuration_cannot_modify_a_production_environment(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->artisan('infravo:configure-local --no-interaction')->assertFailed();
    }
}
