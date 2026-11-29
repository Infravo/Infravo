<?php

namespace App\Services\Audit;

use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Events\PermissionAttachedEvent;
use Spatie\Permission\Events\PermissionDetachedEvent;
use Spatie\Permission\Events\RoleAttachedEvent;
use Spatie\Permission\Events\RoleDetachedEvent;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/** Records the application's sign-in, permission and change events in the audit log. */
class AuditEventSubscriber
{
    public function subscribe(Dispatcher $events): void
    {
        $events->listen(Login::class, fn (Login $event) => AuditTrail::record('auth.login', 'Sign-in', [
            'category' => 'authentication', 'actor' => $event->user instanceof User ? $event->user : null, 'properties' => ['guard' => $event->guard],
        ]));
        $events->listen(Logout::class, fn (Logout $event) => AuditTrail::record('auth.logout', 'Sign-out', [
            'category' => 'authentication', 'actor' => $event->user instanceof User ? $event->user : null,
        ]));
        $events->listen(Failed::class, fn (Failed $event) => AuditTrail::record('auth.failed', 'Failed sign-in', [
            'category' => 'authentication', 'severity' => 'warning', 'actor' => null, 'actor_email' => is_string($event->credentials['email'] ?? null) ? $event->credentials['email'] : null,
            'properties' => ['guard' => $event->guard, 'known_account' => $event->user !== null],
        ]));
        $events->listen(Lockout::class, fn (Lockout $event) => AuditTrail::record('auth.lockout', 'Sign-in locked after too many attempts', [
            'category' => 'authentication', 'severity' => 'warning', 'actor' => null, 'actor_email' => is_string($event->request->input('email')) ? $event->request->input('email') : null,
        ]));
        $events->listen(PasswordReset::class, fn (PasswordReset $event) => AuditTrail::record('auth.password_reset', 'Password reset', [
            'category' => 'authentication', 'severity' => 'notice', 'actor' => $event->user instanceof User ? $event->user : null,
        ]));

        $events->listen(RoleAttachedEvent::class, fn (RoleAttachedEvent $event) => $this->assignment('permission.role_attached', 'Role assigned', $event->model, 'roles', Role::class, $event->rolesOrIds));
        $events->listen(RoleDetachedEvent::class, fn (RoleDetachedEvent $event) => $this->assignment('permission.role_detached', 'Role revoked', $event->model, 'roles', Role::class, $event->rolesOrIds));
        $events->listen(PermissionAttachedEvent::class, fn (PermissionAttachedEvent $event) => $this->assignment('permission.permission_attached', 'Permission granted', $event->model, 'permissions', Permission::class, $event->permissionsOrIds));
        $events->listen(PermissionDetachedEvent::class, fn (PermissionDetachedEvent $event) => $this->assignment('permission.permission_detached', 'Permission revoked', $event->model, 'permissions', Permission::class, $event->permissionsOrIds));
    }

    /** Mirrors every entry of the mutable change log into the audit log once the transaction is committed. */
    public static function mirrorActivity(Activity $activity): void
    {
        $properties = [...($activity->properties?->toArray() ?? []), ...($activity->attribute_changes?->toArray() ?? [])];
        $isSettings = $activity->log_name === 'settings';
        $causer = $activity->causer;
        $attributes = is_array($properties['attributes'] ?? null) ? $properties['attributes'] : [];
        $label = Arr::first(['display_name', 'name', 'title', 'number', 'asset_tag', 'email'], fn (string $key): bool => is_string($attributes[$key] ?? null) && $attributes[$key] !== '');
        $context = [
            'category' => $isSettings ? 'settings' : 'data', 'severity' => 'info', 'actor' => $causer instanceof User ? $causer : null,
            'subject_type' => $activity->subject_type === null ? null : class_basename($activity->subject_type), 'subject_id' => $activity->subject_id ?? (is_string($properties['subject_key'] ?? null) ? $properties['subject_key'] : null),
            'subject_label' => $label === null ? null : $attributes[$label],
            'properties' => array_filter(['log' => $activity->log_name, ...Arr::only($properties, ['attributes', 'old', 'changed_fields'])], fn (mixed $value): bool => $value !== null),
        ];
        $name = ($isSettings ? 'settings.' : 'data.').($activity->event ?: 'logged');
        $description = (string) ($activity->description ?: $name);

        DB::afterCommit(fn () => AuditTrail::record($name, $description, $context));
    }

    private function assignment(string $event, string $description, Model $model, string $kind, string $class, mixed $items): void
    {
        $names = match (true) {
            $items instanceof Model => [$items->getAttribute('name')],
            $items instanceof Collection || is_array($items) => collect($items)->map(fn (mixed $item): mixed => $item instanceof Model ? $item->getAttribute('name') : $item)->all(),
            default => [$items],
        };
        $ids = array_filter($names, fn (mixed $value): bool => is_int($value) || (is_string($value) && ctype_digit($value)));
        if ($ids !== []) {
            $names = [...array_diff($names, $ids), ...$class::query()->whereIn('id', $ids)->pluck('name')->all()];
        }
        AuditTrail::record($event, $description, [
            'category' => 'authorization', 'severity' => 'notice', 'subject' => $model, 'properties' => [$kind => array_values(array_map('strval', $names))],
        ]);
    }
}
