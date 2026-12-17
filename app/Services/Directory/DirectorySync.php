<?php

namespace App\Services\Directory;

use App\ApplicationSettings;
use App\LocalDate;
use App\Models\DirectoryUser;
use App\Models\Task;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Modules;
use App\Services\Audit\AuditTrail;
use App\TaskProcesses;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Syncs the user accounts from Active Directory with the local snapshot. The first run only sets the baseline.
 * After that, new and disabled accounts trigger an onboarding or offboarding task, if enabled. The directory is never changed.
 */
class DirectorySync
{
    /** New accounts that have existed for a while do not count as onboarding (e.g. after a changed filter). */
    public const int NEW_ACCOUNT_DAYS = 14;

    /** Protection against wrong filters or a partial outage: if more than this share disappears at once, the sync aborts. */
    public const float MAX_REMOVED_SHARE = 0.5;

    public function __construct(private DirectorySource $source) {}

    public static function enabled(): bool
    {
        $values = app(ApplicationSettings::class)->values();

        return (bool) $values['directory_enabled'] && (bool) $values['directory_sync_enabled'];
    }

    /** @return array{users:int, created:int, disabled:int, removed:int, tasks:int, baseline:bool} */
    public function run(): array
    {
        return Cache::lock('directory:sync', 900)->block(1, function (): array {
            $users = [];
            foreach ($this->source->users() as $user) {
                $users[$user['guid']] = $user;
            }
            $previous = DirectoryUser::where('is_present', true)->count();
            $this->guard(count($users), $previous, $users);
            $result = DB::transaction(fn (): array => $this->apply($users, $previous === 0 && ! DirectoryUser::query()->exists()));
            Cache::forever('directory:sync', [...$result, 'at' => now()->toIso8601String()]);
            AuditTrail::record('directory.sync', 'Active Directory sync completed', ['category' => 'system', 'actor' => null, 'properties' => $result]);

            return $result;
        });
    }

    /** @param array<string, array<string, mixed>> $users */
    private function guard(int $count, int $previous, array $users): void
    {
        if ($previous > 0 && $count === 0) {
            throw new RuntimeException(__('The directory returned no user accounts. The sync was aborted so that no accounts are treated as removed.'));
        }
        if ($previous >= 10) {
            $missing = DirectoryUser::where('is_present', true)->whereNotIn('guid', array_keys($users))->count();
            if ($missing / $previous > self::MAX_REMOVED_SHARE) {
                throw new RuntimeException(__('More than half of the known accounts are missing from the directory. The sync was aborted; please check the filter and base DN.'));
            }
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $users
     * @return array{users:int, created:int, disabled:int, removed:int, tasks:int, baseline:bool}
     */
    private function apply(array $users, bool $baseline): array
    {
        $result = ['users' => count($users), 'created' => 0, 'disabled' => 0, 'removed' => 0, 'tasks' => 0, 'baseline' => $baseline];
        $existing = DirectoryUser::query()->get()->keyBy('guid');
        $emails = User::query()->get(['id', 'email'])->groupBy(fn (User $user): string => mb_strtolower($user->email));
        $autoTasks = (bool) app(ApplicationSettings::class)->values()['directory_auto_tasks_enabled'] && Modules::enabled('tasks');
        $onboarding = $autoTasks ? TaskTemplate::where('kind', 'onboarding')->orderBy('id')->first() : null;
        $offboarding = $autoTasks ? TaskTemplate::where('kind', 'offboarding')->orderBy('id')->first() : null;

        foreach ($users as $guid => $data) {
            $record = $existing->get($guid) ?? new DirectoryUser;
            $isNew = ! $record->exists;
            $wasActive = ! $isNew && $record->isActive();
            $localUsers = $emails->get(mb_strtolower((string) ($data['email'] ?? $data['upn'] ?? '')));
            $record->forceFill([
                'guid' => $guid, 'sam_account_name' => $data['sam'], 'user_principal_name' => $data['upn'], 'email' => $data['email'], 'display_name' => $data['display_name'],
                'department' => $data['department'], 'job_title' => $data['job_title'], 'distinguished_name' => $data['dn'], 'account_enabled' => $data['enabled'],
                'account_expires_at' => $data['expires_at'], 'created_in_directory_at' => $data['created_at'], 'last_logon_at' => $data['last_logon_at'],
                'is_present' => true, 'last_seen_at' => now(), 'user_id' => $localUsers !== null && $localUsers->count() === 1 ? $localUsers->first()->id : null,
                ...($isNew ? ['first_seen_at' => now(), 'baseline' => $baseline] : []),
            ]);
            if (! $record->isActive() && $record->disabled_at === null) {
                $record->disabled_at = now();
            } elseif ($record->isActive()) {
                $record->disabled_at = null;
            }
            $record->save();
            if ($isNew) {
                $result['created']++;
            }
            if ($baseline) {
                continue;
            }
            if ($isNew && $record->isActive() && $onboarding !== null && $this->isRecent($record)) {
                $this->link($record, 'onboarding_task_id', TaskProcesses::startForDirectoryUser($onboarding, $record, LocalDate::today(), authorize: false), $result);
            }
            if ($wasActive && ! $record->isActive()) {
                $result['disabled']++;
            }
            if (! $record->isActive() && ($wasActive || $isNew && $this->isRecent($record)) && $offboarding !== null && $record->offboarding_task_id === null && $record->account_enabled === false) {
                $this->link($record, 'offboarding_task_id', TaskProcesses::startForDirectoryUser($offboarding, $record, LocalDate::today(), authorize: false), $result);
            }
        }
        $result['removed'] = DirectoryUser::where('is_present', true)->whereNotIn('guid', array_keys($users))->update(['is_present' => false, 'disabled_at' => DB::raw('coalesce(disabled_at, current_timestamp)')]);

        return $result;
    }

    private function isRecent(DirectoryUser $record): bool
    {
        return $record->created_in_directory_at === null || $record->created_in_directory_at->gte(now()->subDays(self::NEW_ACCOUNT_DAYS));
    }

    /** @param array<string, mixed> $result */
    private function link(DirectoryUser $record, string $column, Task $task, array &$result): void
    {
        $record->forceFill([$column => $task->id])->save();
        $result['tasks']++;
    }
}
