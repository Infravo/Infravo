<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class IntuneScript extends Model
{
    use HasFactory;

    protected $fillable = ['name', 'description', 'script_content', 'run_as_account', 'run_as_32_bit', 'enabled'];

    protected $hidden = ['script_content', 'publications'];

    protected $attributes = ['run_as_account' => 'system', 'run_as_32_bit' => false, 'enabled' => true];

    protected function casts(): array
    {
        return ['script_content' => 'encrypted', 'publications' => 'array', 'run_as_32_bit' => 'boolean', 'enabled' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saving(function (self $script): void {
            abort_unless(auth()->user()?->fresh()?->hasRole('super_admin'), 403);
            $script->name = trim($script->name ?? '');
            $snapshot = $script->snapshot();
            self::validateSnapshot($snapshot);
            Validator::make(['description' => $script->description, 'enabled' => $script->enabled], [
                'description' => ['nullable', 'string', 'max:2000'], 'enabled' => ['required', 'boolean'],
            ])->validate();
        });
        static::saved(function (self $script): void {
            activity('intune-scripts')->performedOn($script)->causedBy(auth()->user())->event($script->wasRecentlyCreated ? 'created' : 'updated')
                ->withProperties(['version' => $script->fingerprint(), 'changed_fields' => array_values(array_diff(array_keys($script->getChanges()), ['script_content', 'publications']))])
                ->log('PowerShell script saved');
        });
        static::deleting(function (self $script): void {
            abort_unless(auth()->user()?->fresh()?->hasRole('super_admin'), 403);
        });
    }

    /** @return array{name:string,script_content:string,run_as_account:string,run_as_32_bit:bool} */
    public function snapshot(): array
    {
        return ['name' => $this->name ?? '', 'script_content' => $this->script_content ?? '',
            'run_as_account' => $this->run_as_account, 'run_as_32_bit' => $this->run_as_32_bit];
    }

    public function fingerprint(): string
    {
        return self::snapshotHash($this->snapshot());
    }

    /** @param array<string, mixed> $snapshot */
    public static function snapshotHash(array $snapshot): string
    {
        return hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $snapshot */
    public static function validateSnapshot(array $snapshot): void
    {
        Validator::make($snapshot, [
            'name' => ['required', 'string', 'max:120'],
            'script_content' => ['required', 'string', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_string($value) || strlen($value) > 65536 || str_contains($value, "\0") || ! mb_check_encoding($value, 'UTF-8') || str_starts_with($value, "\xEF\xBB\xBF")) {
                    $fail(__('The script must be UTF-8 without BOM and may be at most 64 KB.'));
                }
            }],
            'run_as_account' => ['required', Rule::in(['system', 'user'])], 'run_as_32_bit' => ['required', 'boolean'],
        ])->validate();
    }
}
