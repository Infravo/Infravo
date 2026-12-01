<?php

namespace App\Services\System;

use Carbon\CarbonImmutable;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Interface to the updater container. The application only reads its status files and drops jobs as small JSON files;
 * only a fixed list of actions is executed, and Docker access lies with the updater alone.
 */
final class SystemUpdates
{
    public const array ACTIONS = ['check' => 'Check for updates', 'update' => 'Update', 'backup' => 'Create backup', 'rollback' => 'Roll back'];

    private const string VERSION_PATTERN = '/^[0-9]+\.[0-9]+\.[0-9]+(-[A-Za-z0-9.]+)?$/';

    private const int MAX_BYTES = 65536;

    private const int MAX_CHANGELOG_BYTES = 1048576;

    public function __construct(private readonly string $path) {}

    public static function make(): self
    {
        return new self((string) config('infravo.run_path'));
    }

    public function installedVersion(): string
    {
        return (string) config('infravo.version');
    }

    /** Is the updater running? It writes a heartbeat every few seconds. */
    public function updaterAvailable(): bool
    {
        $age = $this->heartbeatAge();

        return $age !== null && $age < 120;
    }

    public function heartbeatAge(): ?int
    {
        $beat = $this->read('status/heartbeat');

        return $beat !== null && ctype_digit(trim($beat)) ? max(0, now()->timestamp - (int) trim($beat)) : null;
    }

    /** @return array{current:string, latest:string, available:bool, checked_at:?CarbonImmutable, changelog_url:?string, php_version:?string, breaking:bool, channel:string}|null */
    public function updateStatus(): ?array
    {
        $data = $this->json('status/update-status.json');
        if ($data === null || ! isset($data['latest'])) {
            return null;
        }

        return [
            'current' => (string) ($data['current'] ?? $this->installedVersion()), 'latest' => (string) $data['latest'], 'available' => ($data['available'] ?? false) === true,
            'checked_at' => isset($data['checked_at']) ? CarbonImmutable::parse((string) $data['checked_at']) : null,
            'changelog_url' => $this->safeUrl($data['changelog_url'] ?? null), 'php_version' => isset($data['php_version']) && $data['php_version'] !== '' ? (string) $data['php_version'] : null,
            'breaking' => ($data['breaking'] ?? false) === true,
            'channel' => in_array($data['channel'] ?? null, ['stable', 'beta'], true) ? (string) $data['channel'] : 'stable',
        ];
    }

    /**
     * The change list of every version after the installed one up to the latest, newest first. The updater copies the
     * signed CHANGELOG.md of the latest release next to the update status; releases before 1.0.5 have none.
     *
     * @return list<array{version:string, date:?string, html:HtmlString}>
     */
    public function changes(): array
    {
        $status = $this->updateStatus();
        $changelog = $this->read('status/changelog.md', self::MAX_CHANGELOG_BYTES);
        if ($status === null || $changelog === null) {
            return [];
        }
        $installed = $this->installedVersion();
        $hasInstalledVersion = preg_match(self::VERSION_PATTERN, $installed) === 1;

        $changelog = str_replace("\r\n", "\n", $changelog);
        preg_match_all('/^## \[([^\]\n]+)\](?:[ \t]+-[ \t]+(\d{4}-\d{2}-\d{2}))?[^\n]*$/m', $changelog, $headings, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        $changes = [];
        foreach ($headings as $index => $heading) {
            $version = trim($heading[1][0]);
            if (preg_match(self::VERSION_PATTERN, $version) !== 1 || version_compare($version, $status['latest'], '>')
                || ($hasInstalledVersion ? version_compare($version, $installed, '<=') : $version !== $status['latest'])) {
                continue;
            }
            $start = $heading[0][1] + strlen($heading[0][0]);
            $end = isset($headings[$index + 1]) ? $headings[$index + 1][0][1] : strlen($changelog);
            $body = trim(preg_replace('/^\[[^\]\n]+\]:[ \t]+\S+.*$/m', '', substr($changelog, $start, $end - $start)) ?? '');
            if ($body !== '') {
                $changes[] = [
                    'version' => $version,
                    'date' => isset($heading[2]) && $heading[2][1] >= 0 ? $heading[2][0] : null,
                    'html' => new HtmlString(Str::markdown($body, ['html_input' => 'escape', 'allow_unsafe_links' => false])),
                ];
            }
        }
        usort($changes, fn (array $newer, array $older): int => version_compare($older['version'], $newer['version']));

        return $changes;
    }

    /** @return array{id:string, action:string, version:string, requested_by:string, state:string, step:string, started_at:?CarbonImmutable, finished_at:?CarbonImmutable, exit_code:?int}|null */
    public function job(): ?array
    {
        $data = $this->json('status/job.json');
        if ($data === null || ! isset($data['id'], $data['action'], $data['state'])) {
            return null;
        }

        return [
            'id' => (string) $data['id'], 'action' => (string) $data['action'], 'version' => (string) ($data['version'] ?? ''), 'requested_by' => (string) ($data['requested_by'] ?? ''),
            'state' => (string) $data['state'], 'step' => (string) ($data['step'] ?? ''),
            'started_at' => ! empty($data['started_at']) ? CarbonImmutable::parse((string) $data['started_at']) : null,
            'finished_at' => ! empty($data['finished_at']) ? CarbonImmutable::parse((string) $data['finished_at']) : null,
            'exit_code' => isset($data['exit_code']) ? (int) $data['exit_code'] : null,
        ];
    }

    public function jobLog(int $lines = 150): string
    {
        $log = $this->read('status/job.log');

        return $log === null ? '' : implode("\n", array_slice(explode("\n", rtrim($log)), -$lines));
    }

    /** @return array{result:string, finished_at:?CarbonImmutable, file:string, size:string, encrypted:bool}|null */
    public function backupStatus(): ?array
    {
        $data = $this->json('status/backup-status.json');
        if ($data === null || ! isset($data['result'])) {
            return null;
        }

        return [
            'result' => (string) $data['result'], 'finished_at' => ! empty($data['finished_at']) ? CarbonImmutable::parse((string) $data['finished_at']) : null,
            'file' => (string) ($data['file'] ?? ''), 'size' => (string) ($data['size'] ?? ''), 'encrypted' => ($data['encrypted'] ?? false) === true,
        ];
    }

    /** @return array{from:string, to:string, status:string, started_at:string, backup:string}|null */
    public function lastUpdate(): ?array
    {
        $data = $this->json('status/state.json');

        return $data === null ? null : ['from' => (string) ($data['from'] ?? ''), 'to' => (string) ($data['to'] ?? ''), 'status' => (string) ($data['status'] ?? ''), 'started_at' => (string) ($data['started_at'] ?? ''), 'backup' => (string) ($data['backup'] ?? '')];
    }

    /** A rollback is only possible right after a completed update, as long as its backup exists. */
    public function canRollback(): bool
    {
        $last = $this->lastUpdate();

        return $last !== null && $last['status'] === 'ok' && $last['to'] === $this->installedVersion() && $last['backup'] !== '' && $last['from'] !== '';
    }

    public function isBusy(): bool
    {
        return ($this->job()['state'] ?? null) === 'running' || $this->pendingRequests() > 0;
    }

    public function pendingRequests(): int
    {
        return count(glob($this->path.'/requests/req-*.json') ?: []);
    }

    /** Is the last check less than three days old? Otherwise the updater probably cannot reach the release source. */
    public function checkIsFresh(): bool
    {
        $checked = $this->updateStatus()['checked_at'] ?? null;

        return $checked !== null && $checked->greaterThan(now()->subDays(3));
    }

    /**
     * @throws ValidationException on invalid input or when a job is already running
     */
    public function request(string $action, ?string $version, ?string $requestedBy): void
    {
        if (! array_key_exists($action, self::ACTIONS)) {
            throw ValidationException::withMessages(['action' => __('Unknown action.')]);
        }
        if ($version !== null && $version !== 'latest' && preg_match(self::VERSION_PATTERN, $version) !== 1) {
            throw ValidationException::withMessages(['version' => __('Invalid version number.')]);
        }
        if (! $this->updaterAvailable()) {
            throw ValidationException::withMessages(['updater' => __('The updater is not running. On the server: infravo updater status')]);
        }
        if ($this->isBusy()) {
            throw ValidationException::withMessages(['updater' => __('A job is already running. Please wait until it has finished.')]);
        }
        $directory = $this->path.'/requests';
        $name = 'req-'.Str::uuid()->toString();
        $payload = json_encode([
            'action' => $action, 'version' => $version ?? '', 'requested_by' => Str::limit(preg_replace('/[^A-Za-z0-9@._ -]/', '', (string) $requestedBy) ?? '', 100, ''),
            'requested_at' => now()->toIso8601String(),
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
        if (file_put_contents($directory.'/'.$name.'.tmp', $payload, LOCK_EX) === false || ! rename($directory.'/'.$name.'.tmp', $directory.'/'.$name.'.json')) {
            throw ValidationException::withMessages(['updater' => __('The job could not be saved (write permissions for :directory).', ['directory' => $directory])]);
        }
    }

    private function read(string $relative, int $maxBytes = self::MAX_BYTES): ?string
    {
        $file = $this->path.'/'.$relative;
        if ($this->path === '' || ! is_file($file) || is_link($file) || filesize($file) > $maxBytes) {
            return null;
        }
        $content = @file_get_contents($file);

        return $content === false ? null : $content;
    }

    /** @return array<string, mixed>|null */
    private function json(string $relative): ?array
    {
        $content = $this->read($relative);
        $data = $content === null ? null : json_decode($content, true);

        return is_array($data) ? $data : null;
    }

    private function safeUrl(mixed $url): ?string
    {
        return is_string($url) && preg_match('#^https://[^\s"<>]+$#', $url) === 1 ? $url : null;
    }
}
