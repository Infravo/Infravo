<?php

use App\Jobs\SyncDirectory;
use App\Jobs\SyncIntuneDevices;
use App\Jobs\SyncIntuneSoftware;
use App\Jobs\SyncProcurementFromSap;
use App\Modules;
use App\Services\Advisories\AdvisoryFeed;
use App\Services\Audit\SiemForwarder;
use App\Services\Entra\ProfilePhotos;
use App\Services\Sap\ServiceLayerClient;
use App\Services\Vulnerabilities\VulnerabilityImporter;
use Illuminate\Support\Facades\Schedule;

Schedule::command('queue:prune-failed --hours=720')->daily()->withoutOverlapping();

Schedule::job(new SyncProcurementFromSap)
    ->everyThirtyMinutes()->weekdays()->between('06:00', '20:00')->timezone('Europe/Berlin')
    ->when(fn (): bool => ServiceLayerClient::enabled() && Modules::enabled('procurement'))->withoutOverlapping();

Schedule::command('procurement:remind')->weekdays()->at('08:15')->timezone('Europe/Berlin')->when(fn (): bool => Modules::enabled('procurement'))->withoutOverlapping();

Schedule::command('documents:remind')->hourly()->between('08:00', '18:00')->timezone('Europe/Berlin')->when(fn (): bool => Modules::enabled('documents'))->withoutOverlapping();

Schedule::command('deadlines:remind')->weekdays()->at('07:30')->timezone('Europe/Berlin')->withoutOverlapping();

Schedule::command('contracts:sync-charges')->hourly()->timezone('Europe/Berlin')->when(fn (): bool => Modules::enabled('contracts'))->withoutOverlapping();

Schedule::command('invoices:sync-mailbox')->everyFiveMinutes()->when(fn (): bool => Modules::enabled('invoices'))->withoutOverlapping();

Schedule::job(new SyncIntuneDevices)->everyMinute()
    ->when(fn (): bool => SyncIntuneDevices::isDueForScheduledSync())->withoutOverlapping();

Schedule::job(new SyncIntuneSoftware)->everyFiveMinutes()
    ->when(fn (): bool => SyncIntuneSoftware::isEnabled())->withoutOverlapping();

Schedule::job(new SyncDirectory)->everyFiveMinutes()->when(fn (): bool => SyncDirectory::isDueForScheduledSync())->withoutOverlapping();

Schedule::command('audit:forward')->everyMinute()->when(fn (): bool => SiemForwarder::enabled())->withoutOverlapping();

Schedule::command('audit:verify')->dailyAt('03:30')->timezone('Europe/Berlin')->withoutOverlapping();

Schedule::command('entra:sync-photos')->dailyAt('02:45')->timezone('Europe/Berlin')->when(fn (): bool => ProfilePhotos::enabled())->withoutOverlapping();

Schedule::command('advisories:sync')->everyFifteenMinutes()->when(fn (): bool => AdvisoryFeed::isEnabled())->withoutOverlapping();

Schedule::command('vulnerabilities:sync')->dailyAt('06:15')->timezone('Europe/Berlin')->when(fn (): bool => VulnerabilityImporter::isEnabled())->withoutOverlapping();
