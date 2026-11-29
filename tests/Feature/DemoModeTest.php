<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Contract;
use App\Models\SoftwareProduct;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DemoModeTest extends TestCase
{
    use RefreshDatabase;

    public function test_demo_command_seeds_an_admin_with_the_demo_password_and_can_run_repeatedly(): void
    {
        $this->artisan('infravo:demo')->assertSuccessful();

        $admin = User::query()->where('email', DemoSeeder::ADMIN_EMAIL)->sole();
        $this->assertSame('Admin', $admin->name);
        $this->assertTrue(Hash::check('Admin', $admin->password));
        $this->assertTrue($admin->hasRole('super_admin'));
        $this->assertTrue($admin->canAccessPanel(Filament::getPanel('infravo')));

        $counts = [User::count(), Asset::count(), Contract::count(), SoftwareProduct::count()];
        $this->assertGreaterThan(1, $counts[1]);
        $this->assertSame(30, SoftwareProduct::query()->where('name', 'Windows Server 2025 User CAL')->sole()->licenses()->sole()->seats);

        $this->artisan('infravo:demo')->assertSuccessful();
        $this->assertSame($counts, [User::count(), Asset::count(), Contract::count(), SoftwareProduct::count()]);
    }

    public function test_demo_command_refuses_to_run_in_production_without_force(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->artisan('infravo:demo')->assertFailed();

        $this->assertFalse(User::query()->where('email', DemoSeeder::ADMIN_EMAIL)->exists());
    }
}
