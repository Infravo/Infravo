<?php

namespace App;

use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

final class UserAdministration
{
    public static function canManage(User $actor): bool
    {
        return $actor->hasRole('super_admin') && $actor->canAccessPanel(Filament::getPanel('infravo'));
    }

    /** @param array<string, mixed> $data */
    public static function save(User $actor, ?User $user, array $data): User
    {
        return DB::transaction(function () use ($actor, $user, $data): User {
            app(PermissionRegistrar::class)->clearPermissionsCollection();
            $actor = $actor->fresh();
            abort_unless($actor instanceof User && self::canManage($actor), 403);
            $current = $user === null ? new User : User::lockForUpdate()->findOrFail($user->id);
            $values = Validator::make(Arr::only($data, ['name', 'email', 'password', 'is_service_account', 'role_ids', 'job_title_id', 'support_approver_id']), [
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email:rfc', 'max:255', Rule::unique('users')->ignore($current->id)],
                'password' => [$current->exists ? 'nullable' : 'required', 'string', Password::default(), 'max:255'],
                'is_service_account' => ['sometimes', 'boolean'],
                'role_ids' => ['sometimes', 'array'],
                'role_ids.*' => ['integer', 'distinct', Rule::exists('roles', 'id')->where('guard_name', 'web')],
                'job_title_id' => ['nullable', 'integer', 'exists:job_titles,id'],
                'support_approver_id' => ['nullable', 'integer', 'exists:users,id'],
            ])->validate();
            $beforeRoles = $current->exists ? $current->roles()->orderBy('roles.id')->pluck('roles.id')->map(fn ($id): int => (int) $id)->all() : [];
            $roleIds = array_map('intval', $values['role_ids'] ?? $beforeRoles);
            sort($roleIds);
            $jobTitleId = array_key_exists('job_title_id', $values) ? ($values['job_title_id'] === null ? null : (int) $values['job_title_id']) : $current->job_title_id;
            $approverId = array_key_exists('support_approver_id', $values) ? ($values['support_approver_id'] === null ? null : (int) $values['support_approver_id']) : $current->support_approver_id;
            if ($current->id === $actor->id && ($roleIds !== $beforeRoles || $jobTitleId !== $current->job_title_id || $approverId !== $current->support_approver_id)) {
                throw ValidationException::withMessages(['role_ids' => __('You may not change your own roles, job title or approval assignments. Please ask another administrator.')]);
            }
            if ($approverId !== $current->support_approver_id && $approverId === $actor->id) {
                throw ValidationException::withMessages(['support_approver_id' => __('You cannot assign yourself as the approving manager.')]);
            }
            $current->fill(Arr::only($values, ['name', 'email']));
            if (array_key_exists('is_service_account', $values)) {
                $current->is_service_account = (bool) $values['is_service_account'];
            }
            if (filled($values['password'] ?? null)) {
                $current->password = $values['password'];
            }
            $current->forceFill(['job_title_id' => $jobTitleId, 'support_approver_id' => $approverId]);
            if ($current->exists && $roleIds !== $beforeRoles) {
                $current->approval_authority_revision = (int) $current->getRawOriginal('approval_authority_revision') + 1;
            }
            $current->saveForAdministration($actor);
            if ($roleIds !== $beforeRoles) {
                $beforeNames = Role::whereKey($beforeRoles)->orderBy('name')->pluck('name')->all();
                $roles = Role::whereKey($roleIds)->where('guard_name', 'web')->get();
                $current->syncRoles($roles);
                activity('access')->performedOn($current)->causedBy($actor)->event('roles_updated')
                    ->withProperties(['roles_before' => $beforeNames, 'roles_after' => $roles->sortBy('name')->pluck('name')->values()->all()])
                    ->log('User roles changed');
            }

            return $current->refresh();
        }, 3);
    }

    /** Removes the app secret and recovery codes so the account signs in with its password only and can set them up again. */
    public static function resetMultiFactorAuthentication(User $actor, User $user): void
    {
        abort_unless(self::canManage($actor) && $actor->isNot($user), 403);
        $user->forceFill(['app_authentication_secret' => null, 'app_authentication_recovery_codes' => null])->save();
        activity('access')->performedOn($user)->causedBy($actor)->event('mfa_reset')->log('Two-factor sign-in reset');
    }
}
