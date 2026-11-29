<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Progress of the SIEM forwarding: up to which entry the audit log has already been sent. */
class AuditForwarding extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $table = 'audit_forwarding';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['last_seq' => 'integer', 'last_success_at' => 'datetime', 'last_attempt_at' => 'datetime', 'consecutive_failures' => 'integer'];
    }

    public static function state(): self
    {
        $state = self::query()->find(1);
        if ($state === null) {
            $state = new self;
            $state->forceFill(['id' => 1, 'last_seq' => 0, 'consecutive_failures' => 0])->save();
        }

        return $state;
    }
}
