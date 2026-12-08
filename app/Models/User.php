<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Locales;
use App\SupportAccess;
use App\UserAdministration;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasAvatar;
use Filament\Panel;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password', 'locale'])]
#[Hidden(['password', 'remember_token', 'calendar_feed_token'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, HasAvatar, HasLocalePreference
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery, LogsActivity, Notifiable;

    private bool $writingAdministration = false;

    /** @var array<string, mixed> */
    protected $attributes = ['is_service_account' => false];

    /** Built-in roles that open a panel even without permissions of their own, e.g. the dashboard-only "panel_user". */
    public const array PANEL_ROLES = [
        'infravo' => ['super_admin', 'panel_user', 'support_agent', 'it', 'procurement_it', 'procurement_management', 'document_reviewer', 'document_approver', 'document_accounting'],
        'support' => ['super_admin', 'support_user', 'support_approver', 'procurement_requester'],
    ];

    /** Permissions that only concern the employee support portal; every other permission belongs to the IT app. */
    public const array SUPPORT_PORTAL_PERMISSIONS = ['ViewOwn:SupportTicket', 'CreateOwn:SupportTicket', 'CommentOwn:SupportTicket', 'Approve:SupportTicket', 'CreateOwn:ProcurementRequest'];

    /**
     * A panel opens for its built-in roles and for every role that grants a permission of that panel, so roles created in the
     * role editor work as configured: any IT app permission opens the IT app, a support portal permission the support portal.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        $roles = self::PANEL_ROLES[$panel->getId()] ?? null;
        if ($roles === null) {
            return false;
        }
        if ($this->hasAnyRole($roles)) {
            return true;
        }
        $permissions = $this->getAllPermissions()->pluck('name');

        return $panel->getId() === 'support'
            ? $permissions->intersect(self::SUPPORT_PORTAL_PERMISSIONS)->isNotEmpty()
            : $permissions->diff(self::SUPPORT_PORTAL_PERMISSIONS)->isNotEmpty();
    }

    protected static function booted(): void
    {
        static::saving(function (self $user): void {
            if ($user->isDirty('support_approver_id') && $user->support_approver_id !== null) {
                $approver = self::find($user->support_approver_id);
                if ($approver === null || $approver->id === $user->id || ! SupportAccess::isApprover($approver)) {
                    throw ValidationException::withMessages(['support_approver_id' => __('Please select another manager with approval rights.')]);
                }
            }
        });
        static::updated(function (self $user): void {
            if ($user->wasChanged('support_approver_id')) {
                SupportTicket::query()->where('requester_id', $user->id)->where('category', 'hardware')
                    ->whereNotIn('status', ['resolved', 'closed'])->orderBy('id')->lockForUpdate()->get()
                    ->each(fn (SupportTicket $ticket): bool => $ticket->save());
            }
        });
    }

    public function saveForAdministration(self $actor, array $options = []): bool
    {
        $actor = $actor->fresh();
        abort_unless($actor instanceof self && UserAdministration::canManage($actor), 403);
        if ($this->id === $actor->id && $this->isDirty('job_title_id')) {
            throw ValidationException::withMessages(['job_title_id' => __('You cannot change your own job title.')]);
        }
        $this->writingAdministration = true;
        try {
            return $this->save($options);
        } finally {
            $this->writingAdministration = false;
        }
    }

    public function save(array $options = []): bool
    {
        if ($this->isDirty('job_title_id') && ! $this->writingAdministration) {
            throw ValidationException::withMessages(['job_title_id' => __('Job titles may only be assigned by another authorised administrator.')]);
        }
        if ($this->isDirty(['support_approver_id', 'job_title_id'])) {
            return $this->getConnection()->transaction(function () use ($options): bool {
                if ($this->exists && $this->isDirty('job_title_id')) {
                    $this->approval_authority_revision = (int) self::whereKey($this->id)->lockForUpdate()->value('approval_authority_revision') + 1;
                }

                return parent::save($options);
            }, 3);
        }

        return parent::save($options);
    }

    /** Language for notifications to this user: their own choice, otherwise the default from the settings. */
    public function preferredLocale(): string
    {
        return Locales::for($this);
    }

    /** People only: service accounts (API, scanners, integrations) are left out of every person picker. */
    #[Scope]
    protected function people(Builder $query): void
    {
        $query->where('is_service_account', false);
    }

    public function avatar(): HasOne
    {
        return $this->hasOne(UserAvatar::class);
    }

    /** Profile picture from Entra, otherwise the locally generated initials. */
    public function getFilamentAvatarUrl(): ?string
    {
        $avatar = $this->relationLoaded('avatar') ? $this->avatar : $this->avatar()->first();

        return $avatar?->path === null ? null : route('avatars.show', ['user' => $this->getKey(), 'v' => $avatar->synced_at->timestamp]);
    }

    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class, 'assigned_user_id');
    }

    public function supportApprover(): BelongsTo
    {
        return $this->belongsTo(self::class, 'support_approver_id');
    }

    public function jobTitle(): BelongsTo
    {
        return $this->belongsTo(JobTitle::class);
    }

    public function ssoIdentities(): HasMany
    {
        return $this->hasMany(SsoIdentity::class);
    }

    public function assignSupportApprover(?int $approverId, self $actor): void
    {
        abort_unless(SupportAccess::canManageApprovers($actor), 403);
        abort_unless($actor->id !== $this->id, 403);
        if ($approverId !== null && $approverId === $actor->id) {
            throw ValidationException::withMessages(['support_approver_id' => __('You cannot assign yourself as the approving manager.')]);
        }
        DB::transaction(function () use ($approverId): void {
            $requester = self::lockForUpdate()->findOrFail($this->id);
            $requester->support_approver_id = $approverId;
            $requester->save();
        }, 3);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('users')
            ->logOnly(['name', 'email', 'is_service_account', 'support_approver_id', 'job_title_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'support_approver_id' => 'integer',
            'job_title_id' => 'integer',
            'is_service_account' => 'boolean',
            'approval_authority_revision' => 'integer',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
