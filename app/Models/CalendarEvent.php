<?php

namespace App\Models;

use App\LocalDate;
use App\Locales;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Own calendar event, e.g. a maintenance window or an audit. Without a time the event lasts all day;
 * times are local time of the organisation ({@see LocalDate::timezone()}).
 */
class CalendarEvent extends OperationsRecord
{
    public const array CATEGORIES = ['maintenance' => 'Maintenance', 'audit' => 'Audit', 'training' => 'Training', 'appointment' => 'Event', 'other' => 'Other'];

    protected $fillable = ['title', 'category', 'description', 'location', 'starts_on', 'ends_on', 'starts_time', 'ends_time', 'asset_id'];

    protected $attributes = ['category' => 'appointment'];

    protected function casts(): array
    {
        return ['starts_on' => 'date:Y-m-d', 'ends_on' => 'date:Y-m-d'];
    }

    protected static function booted(): void
    {
        parent::booted();
        static::creating(function (self $event): void {
            $event->created_by_id ??= auth()->id();
        });
    }

    protected function validationRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'category' => ['required', Rule::in(array_keys(self::CATEGORIES))],
            'description' => ['nullable', 'string', 'max:10000'],
            'location' => ['nullable', 'string', 'max:255'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'starts_time' => ['nullable', 'date_format:H:i,H:i:s'],
            'ends_time' => ['nullable', 'date_format:H:i,H:i:s', 'required_with:starts_time'],
            'asset_id' => ['nullable', 'integer', Rule::exists('assets', 'id')],
        ];
    }

    protected function validateRelationships(): void
    {
        if ($this->ends_time !== null && $this->starts_time === null) {
            throw ValidationException::withMessages(['ends_time' => __('Please also enter a start time.')]);
        }
        if ($this->starts_time !== null && $this->ends_time !== null && $this->lastDay()->isSameDay($this->starts_on)
            && self::time($this->ends_time) <= self::time($this->starts_time)) {
            throw ValidationException::withMessages(['ends_time' => __('The end must be after the start.')]);
        }
        $this->authorizeReference($this->asset()->first(), 'asset_id');
    }

    /** Events that touch the period, including multi-day events that start before it. */
    public function scopeOverlapping(Builder $query, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return $query->where('starts_on', '<=', $to->toDateString())
            ->where(fn (Builder $range): Builder => $range->where('starts_on', '>=', $from->toDateString())
                ->orWhere('ends_on', '>=', $from->toDateString()));
    }

    public function isAllDay(): bool
    {
        return $this->starts_time === null;
    }

    public function lastDay(): CarbonImmutable
    {
        return CarbonImmutable::parse(($this->ends_on ?? $this->starts_on)->toDateString());
    }

    /** Readable period, e.g. "19 Nov 2026, 09:00–11:00" or "19 Nov 2026 – 21 Nov 2026". */
    public function period(): string
    {
        $start = Locales::date($this->starts_on);
        $end = $this->lastDay()->isSameDay($this->starts_on) ? null : Locales::date($this->lastDay());
        if ($this->isAllDay()) {
            return $end === null ? __(':date · all day', ['date' => $start]) : $start.' – '.$end;
        }
        $times = self::time($this->starts_time).'–'.self::time($this->ends_time);

        return $end === null ? $start.', '.$times : $start.', '.self::time($this->starts_time).' – '.$end.', '.self::time($this->ends_time);
    }

    /** Time without seconds, e.g. "09:30". */
    public static function time(?string $time): ?string
    {
        return $time === null ? null : substr($time, 0, 5);
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }
}
