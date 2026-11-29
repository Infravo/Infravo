<?php

namespace App\Filament\Resources\AuditLogs\Pages;

use App\Filament\Resources\AuditLogs\AuditLogResource;
use App\Filament\TableExport;
use App\Locales;
use App\Models\AuditLog;
use App\Services\Audit\AuditTrail;
use App\Services\Audit\AuditVerifier;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListAuditLogs extends ListRecords
{
    protected static string $resource = AuditLogResource::class;

    public function mount(): void
    {
        parent::mount();
        AuditTrail::record('audit.viewed', 'Audit log viewed', ['category' => 'audit']);
    }

    public function getSubheading(): string|Htmlable|null
    {
        $result = AuditVerifier::lastResult();

        return $result === null
            ? __('The hash chain has not been checked yet.')
            : ($result['ok']
                ? __('Hash chain last checked on :date: :count entries unchanged.', ['date' => AuditLogResource::time($result['at'])->format(Locales::dateTimeFormat()), 'count' => Locales::number($result['checked'])])
                : __('Hash chain broken from entry :seq (:reason), checked on :date.', ['seq' => $result['failure']['seq'], 'reason' => $result['failure']['reason'], 'date' => AuditLogResource::time($result['at'])->format(Locales::dateTimeFormat())]));
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('verifyChain')->label(__('Verify integrity'))->icon('heroicon-o-lock-closed')->color('gray')
                ->authorize(fn (): bool => Gate::allows('verify', AuditLog::class))
                ->action(function (): void {
                    $result = app(AuditVerifier::class)->verify();
                    AuditTrail::record($result['ok'] ? 'audit.verified' : 'audit.integrity_failed', $result['ok'] ? 'Audit log integrity verified' : 'Audit log integrity violation detected', [
                        'category' => 'audit', 'severity' => $result['ok'] ? 'info' : 'critical', 'properties' => ['checked' => $result['checked'], 'failure' => $result['failure']],
                    ]);
                    $result['ok']
                        ? Notification::make()->title(__('Hash chain intact'))->body(__(':count entries checked, no changes found.', ['count' => Locales::number($result['checked'])]))->success()->send()
                        : Notification::make()->title(__('Hash chain broken'))->body(__('From entry :seq: :reason', ['seq' => $result['failure']['seq'], 'reason' => $result['failure']['reason']]))->danger()->persistent()->send();
                }),
            Action::make('exportCsv')->label(__('Export'))->icon('heroicon-o-arrow-down-tray')->color('gray')
                ->authorize(fn (): bool => Gate::allows('export', AuditLog::class))
                ->action(fn (): StreamedResponse => $this->export()),
        ];
    }

    private function export(): StreamedResponse
    {
        $query = $this->getFilteredSortedTableQuery();
        abort_if($query === null, 404);

        return TableExport::stream('audit-log', [__('Seq. no.'), __('Time (UTC)'), __('Log event'), __('Area'), __('Severity'), __('Description'), __('User'), __('E-mail'), __('IP address'), __('Object'), __('Object ID'), __('Label'), __('Details'), __('Hash')], function () use ($query): iterable {
            foreach ($query->lazy(500) as $log) {
                yield [$log->seq, $log->occurred_at, $log->event, $log->category, $log->severity, $log->description, $log->actor_name, $log->actor_email, $log->ip_address, $log->subject_type, $log->subject_id, $log->subject_label, $log->properties, $log->hash];
            }
        });
    }
}
