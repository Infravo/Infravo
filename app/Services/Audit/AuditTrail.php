<?php

namespace App\Services\Audit;

use App\Jobs\ForwardAuditLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Appends events to the audit log. Every entry is chained to its predecessor; concurrent writers retry on a
 * duplicate sequence number. Write errors do not interrupt the application but are logged as critical.
 */
final class AuditTrail
{
    public const array SEVERITIES = ['info' => 6, 'notice' => 5, 'warning' => 4, 'critical' => 2];

    public const array CATEGORIES = [
        'authentication' => 'Sign-in', 'authorization' => 'Permissions', 'data' => 'Data', 'settings' => 'Settings',
        'export' => 'Export', 'system' => 'System', 'audit' => 'Audit log',
    ];

    private const int ATTEMPTS = 8;

    /**
     * @param  array{category?:string, severity?:string, actor?:?User, actor_name?:?string, actor_email?:?string, subject?:?Model, subject_type?:?string, subject_id?:string|int|null, subject_label?:?string, properties?:array<mixed>, ip_address?:?string}  $context
     */
    public static function record(string $event, string $description, array $context = []): ?int
    {
        try {
            $seq = self::write($event, $description, $context);
        } catch (Throwable $exception) {
            Log::critical('Audit entry could not be written.', ['event' => $event, 'error' => $exception->getMessage()]);

            return null;
        }
        try {
            ForwardAuditLog::dispatchIfEnabled();
        } catch (Throwable $exception) {
            Log::warning('Audit log forwarding could not be scheduled.', ['error' => $exception->getMessage()]);
        }

        return $seq;
    }

    /** @param array<string, mixed> $context */
    private static function write(string $event, string $description, array $context): int
    {
        $actor = array_key_exists('actor', $context) ? $context['actor'] : auth()->user();
        $subject = $context['subject'] ?? null;
        $request = app()->runningInConsole() ? null : request();
        $properties = $context['properties'] ?? [];
        $row = [
            'occurred_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
            'event' => mb_substr($event, 0, 100),
            'category' => $context['category'] ?? 'system',
            'severity' => $context['severity'] ?? 'info',
            'actor_id' => $actor?->getKey(),
            'actor_name' => self::cut($context['actor_name'] ?? $actor?->name, 255),
            'actor_email' => self::cut($context['actor_email'] ?? $actor?->email, 255),
            'ip_address' => $context['ip_address'] ?? $request?->ip(),
            'user_agent' => self::cut($request?->userAgent(), 255),
            'subject_type' => self::cut($context['subject_type'] ?? ($subject === null ? null : class_basename($subject)), 100),
            'subject_id' => self::cut((string) ($context['subject_id'] ?? $subject?->getKey() ?? '') ?: null, 64),
            'subject_label' => self::cut($context['subject_label'] ?? self::label($subject), 255),
            'description' => mb_substr($description, 0, 500),
            'properties' => $properties === [] ? null : AuditHash::canonicalJson(AuditRedactor::redact($properties)),
        ];
        $connection = DB::connection(config('audit.connection'));
        $table = config('audit.table');

        for ($attempt = 1; $attempt <= self::ATTEMPTS; $attempt++) {
            $last = $connection->table($table)->orderByDesc('seq')->first(['seq', 'hash']);
            $row['seq'] = ($last->seq ?? 0) + 1;
            $row['prev_hash'] = $last->hash ?? AuditHash::GENESIS;
            $row['hash'] = AuditHash::compute($row);
            try {
                $connection->table($table)->insert($row);

                return $row['seq'];
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt === self::ATTEMPTS) {
                    throw $exception;
                }
                usleep(random_int(1000, 20000));
            }
        }

        throw new \RuntimeException('Audit entry could not be appended.');
    }

    private static function cut(mixed $value, int $length): ?string
    {
        return $value === null || $value === '' ? null : mb_substr((string) $value, 0, $length);
    }

    private static function label(?Model $subject): ?string
    {
        if ($subject === null) {
            return null;
        }
        foreach (['display_name', 'name', 'title', 'number', 'asset_tag', 'email'] as $attribute) {
            $value = $subject->getAttribute($attribute);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }
}
