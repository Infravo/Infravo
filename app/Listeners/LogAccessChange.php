<?php

namespace App\Listeners;

use Illuminate\Database\Eloquent\Model;
use Spatie\Permission\Events\PermissionAttachedEvent;
use Spatie\Permission\Events\PermissionDetachedEvent;
use Spatie\Permission\Events\RoleAttachedEvent;
use Spatie\Permission\Events\RoleDetachedEvent;

class LogAccessChange
{
    public function handle(RoleAttachedEvent|RoleDetachedEvent|PermissionAttachedEvent|PermissionDetachedEvent $event): void
    {
        $targets = $event instanceof RoleAttachedEvent || $event instanceof RoleDetachedEvent
            ? $event->rolesOrIds
            : $event->permissionsOrIds;

        $ids = $targets instanceof Model
            ? [$targets->getKey()]
            : collect($targets)->map(fn (mixed $target): mixed => $target instanceof Model ? $target->getKey() : $target)->values()->all();

        $eventName = match (true) {
            $event instanceof RoleAttachedEvent => 'role_attached',
            $event instanceof RoleDetachedEvent => 'role_detached',
            $event instanceof PermissionAttachedEvent => 'permission_attached',
            $event instanceof PermissionDetachedEvent => 'permission_detached',
        };

        activity('access')
            ->performedOn($event->model)
            ->event($eventName)
            ->withProperties(['ids' => $ids])
            ->log($eventName);
    }
}
