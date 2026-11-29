<?php

namespace App\Services\Audit;

use App\ApplicationSettings;
use App\Models\AuditForwarding;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Sends the audit log in order via syslog (UDP, TCP or TLS) to a SIEM such as Wazuh. Progress is only saved after a successful
 * send, so nothing is lost during an outage (at least once; the SIEM recognises duplicates by `seq` and `hash`).
 */
class SiemForwarder
{
    public const array PROTOCOLS = ['udp' => 'UDP (unencrypted)', 'tcp' => 'TCP (unencrypted)', 'tls' => 'TLS (encrypted)'];

    public const array FORMATS = ['rfc3164' => 'Classic syslog (RFC 3164, Wazuh default)', 'rfc5424' => 'Modern syslog (RFC 5424)'];

    private const int BATCH = 500;

    private const int MAX_PER_RUN = 5000;

    /** @var resource|null */
    private $socket = null;

    public static function enabled(): bool
    {
        $values = app(ApplicationSettings::class)->values();

        return (bool) $values['siem_enabled'] && filled($values['siem_host']);
    }

    /** @return array{sent:int, last_seq:int} */
    public function forwardPending(): array
    {
        $lock = Cache::lock('audit:forward', 300);
        if (! $lock->get()) {
            return ['sent' => 0, 'last_seq' => AuditForwarding::state()->last_seq];
        }
        $state = AuditForwarding::state();
        $sent = 0;
        try {
            $state->forceFill(['last_attempt_at' => now()])->save();
            while ($sent < self::MAX_PER_RUN) {
                $rows = DB::connection(config('audit.connection'))->table(config('audit.table'))->where('seq', '>', $state->last_seq)->orderBy('seq')->limit(self::BATCH)->get();
                if ($rows->isEmpty()) {
                    break;
                }
                foreach ($rows as $row) {
                    $this->send($this->line((array) $row));
                }
                $state->forceFill(['last_seq' => (int) $rows->last()->seq, 'last_success_at' => now(), 'last_error' => null, 'consecutive_failures' => 0])->save();
                $sent += $rows->count();
            }
            $state->forceFill(['last_error' => null, 'consecutive_failures' => 0, 'last_success_at' => now()])->save();
        } catch (Throwable $exception) {
            $state->forceFill(['last_error' => mb_substr($exception->getMessage(), 0, 500), 'consecutive_failures' => $state->consecutive_failures + 1])->save();
            throw $exception;
        } finally {
            $this->close();
            $lock->release();
        }

        return ['sent' => $sent, 'last_seq' => $state->last_seq];
    }

    /** Checks reachability and format with a line that does not change the audit log. */
    public function sendTest(): void
    {
        try {
            $this->send(SyslogMessage::format([
                'seq' => 0, 'occurred_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'event' => 'siem.test', 'category' => 'system', 'severity' => 'info',
                'actor_id' => null, 'actor_name' => null, 'actor_email' => null, 'ip_address' => null, 'user_agent' => null, 'subject_type' => null, 'subject_id' => null,
                'subject_label' => null, 'description' => 'Connection test from the Infravo settings', 'properties' => null, 'prev_hash' => AuditHash::GENESIS, 'hash' => AuditHash::GENESIS,
            ], $this->settings()['siem_format'], gethostname() ?: 'infravo'));
        } finally {
            $this->close();
        }
    }

    /** @param array<string, mixed> $row */
    private function line(array $row): string
    {
        return SyslogMessage::format($row, $this->settings()['siem_format'], gethostname() ?: 'infravo');
    }

    /** @return array<string, mixed> */
    private function settings(): array
    {
        return app(ApplicationSettings::class)->values();
    }

    private function send(string $line): void
    {
        $settings = $this->settings();
        if ($this->socket === null) {
            $this->socket = $this->open((string) $settings['siem_protocol'], (string) $settings['siem_host'], (int) $settings['siem_port'], (bool) $settings['siem_verify_peer']);
        }
        $payload = $settings['siem_protocol'] === 'udp' ? mb_strcut($line, 0, 8000) : $line."\n";
        $written = @fwrite($this->socket, $payload);
        if ($written === false || $written < strlen($payload)) {
            throw new RuntimeException(__('The connection was interrupted while sending to the SIEM.'));
        }
    }

    /** @return resource */
    private function open(string $protocol, string $host, int $port, bool $verifyPeer)
    {
        $context = stream_context_create($protocol === 'tls' ? ['ssl' => ['verify_peer' => $verifyPeer, 'verify_peer_name' => $verifyPeer, 'peer_name' => $host]] : []);
        $socket = @stream_socket_client($protocol.'://'.$host.':'.$port, $code, $message, 5, STREAM_CLIENT_CONNECT, $context);
        if ($socket === false) {
            throw new RuntimeException(__('Connection to the SIEM (:host::port) failed: :error', ['host' => $host, 'port' => $port, 'error' => $message ?: __('Error :code', ['code' => $code])]));
        }
        stream_set_timeout($socket, 5);

        return $socket;
    }

    private function close(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
        $this->socket = null;
    }
}
