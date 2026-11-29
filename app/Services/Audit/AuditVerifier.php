<?php

namespace App\Services\Audit;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Checks the audit log hash chain for gaps, changed and reordered entries. */
final class AuditVerifier
{
    private const int CHUNK = 1000;

    /** @return array{ok:bool, checked:int, last_seq:int, last_hash:?string, failure:?array{seq:int, reason:string}, at:string} */
    public function verify(): array
    {
        $connection = DB::connection(config('audit.connection'));
        $table = config('audit.table');
        $expectedSeq = 1;
        $previous = AuditHash::GENESIS;
        $checked = 0;
        $failure = null;
        $cursor = 0;

        while ($failure === null) {
            $rows = $connection->table($table)->where('seq', '>', $cursor)->orderBy('seq')->limit(self::CHUNK)->get();
            if ($rows->isEmpty()) {
                break;
            }
            foreach ($rows as $row) {
                $row = (array) $row;
                $reason = match (true) {
                    (int) $row['seq'] !== $expectedSeq => __('Sequence number missing or duplicated (expected :seq)', ['seq' => $expectedSeq]),
                    $row['prev_hash'] !== $previous => __('Reference to the previous entry does not match'),
                    ! hash_equals($row['hash'], AuditHash::compute($row)) => __('Content was changed'),
                    default => null,
                };
                if ($reason !== null) {
                    $failure = ['seq' => (int) $row['seq'], 'reason' => $reason];
                    break;
                }
                $previous = $row['hash'];
                $expectedSeq++;
                $checked++;
                $cursor = (int) $row['seq'];
            }
        }

        $result = ['ok' => $failure === null, 'checked' => $checked, 'last_seq' => $expectedSeq - 1, 'last_hash' => $checked === 0 ? null : $previous, 'failure' => $failure, 'at' => now()->toIso8601String()];
        Cache::forever('audit:verify', $result);

        return $result;
    }

    /** @return array{ok:bool, checked:int, last_seq:int, last_hash:?string, failure:?array{seq:int, reason:string}, at:string}|null */
    public static function lastResult(): ?array
    {
        return Cache::get('audit:verify');
    }
}
