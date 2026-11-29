<?php

namespace App\Models;

use App\Services\Audit\AuditTrail;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Entry of the tamper-proof audit log. Written exclusively through {@see AuditTrail};
 * database triggers and the audit user's privileges additionally prevent changes and deletions.
 */
class AuditLog extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'seq';

    protected $guarded = ['*'];

    public function getTable(): string
    {
        return config('audit.table');
    }

    public function getConnectionName(): ?string
    {
        return config('audit.connection');
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        $decoded = json_decode((string) $this->properties, true);

        return is_array($decoded) ? $decoded : [];
    }

    public function save(array $options = []): bool
    {
        throw new LogicException('The audit log is immutable.');
    }

    public function delete(): ?bool
    {
        throw new LogicException('The audit log is immutable.');
    }
}
