<?php

namespace App\Http\Controllers;

use App\LocalDate;
use App\Locales;
use App\Services\Calendar\CalendarFeed;
use App\Services\Calendar\CalendarSources;
use App\Services\Calendar\IcsCalendar;
use Filament\Facades\Filament;
use Illuminate\Http\Response;

/** Delivers the personal calendar as an ICS subscription, with exactly the permissions of the link owner. */
class CalendarFeedController extends Controller
{
    public function __invoke(string $token): Response
    {
        abort_unless(CalendarFeed::enabled(), 404);
        $user = CalendarFeed::userFor($token);
        abort_unless($user !== null && $user->canAccessPanel(Filament::getPanel('infravo')), 404);
        Locales::use(Locales::for($user));

        $today = LocalDate::today();
        $entries = CalendarSources::between($user, $today->subDays(CalendarFeed::PAST_DAYS), $today->addDays(CalendarFeed::FUTURE_DAYS));

        return response(IcsCalendar::render(__(':app – Calendar', ['app' => config('app.name')]), $entries, (string) parse_url(config('app.url'), PHP_URL_HOST) ?: 'infravo'), 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'inline; filename="infravo.ics"',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
