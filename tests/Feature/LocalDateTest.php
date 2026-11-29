<?php

namespace Tests\Feature;

use App\LocalDate;
use App\Models\SoftwareLicense;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LocalDateTest extends TestCase
{
    use RefreshDatabase;

    public function test_today_follows_the_local_calendar_while_timestamps_stay_in_utc(): void
    {
        $this->travelTo('2026-12-31 23:30:00');

        $this->assertSame('UTC', config('app.timezone'));
        $this->assertSame('2027-01-01', LocalDate::today()->toDateString());
        $this->assertSame('UTC', LocalDate::today()->timezoneName);
        $this->assertSame(2027, LocalDate::year());
        $this->assertSame('Europe/Berlin', FilamentTimezone::get());
    }

    public function test_a_license_counts_as_expired_from_local_midnight(): void
    {
        $license = SoftwareLicense::factory()->make(['valid_until' => '2026-11-15']);

        $this->travelTo('2026-11-15 22:59:00');
        $this->assertFalse($license->isExpired());

        $this->travelTo('2026-11-15 23:01:00');
        $this->assertTrue($license->isExpired());
    }
}
