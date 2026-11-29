<?php

namespace Tests\Feature;

use App\Filament\Resources\JobTitles\Pages\CreateJobTitle;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\JobTitle;
use App\Models\Role;
use App\Models\User;
use App\UserAdministration;
use Database\Seeders\SupportPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Packstub\Flow\Exceptions\WorkflowException;
use Packstub\Flow\Nodes\Actions\UpdateRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class UserAdministrationTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate($role, 'web'));

        return $user;
    }

    private function signIn(User $user): void
    {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    #[DataProvider('roles')]
    public function test_only_administrators_can_manage_users_and_job_titles(string $role, bool $allowed): void
    {
        $user = $this->user($role);

        $this->assertSame($allowed, Gate::forUser($user)->allows('viewAny', User::class));
        $this->assertSame($allowed, Gate::forUser($user)->allows('create', User::class));
        $this->assertSame($allowed, Gate::forUser($user)->allows('viewAny', JobTitle::class));
        $this->assertSame($allowed, Gate::forUser($user)->allows('create', JobTitle::class));
    }

    public static function roles(): array
    {
        return ['administrator' => ['super_admin', true], 'panel' => ['panel_user', false],
            'agent' => ['support_agent', false], 'employee' => ['support_user', false],
            'approver' => ['support_approver', false], 'IT' => ['procurement_it', false],
            'management' => ['procurement_management', false], 'requester' => ['procurement_requester', false]];
    }

    public function test_user_pages_require_authentication_and_refuse_unprivileged_panel_users(): void
    {
        $this->get('/infravo/users')->assertRedirect('/infravo/login');
        $this->signIn($this->user('panel_user'));
        $this->get('/infravo/users')->assertForbidden();
        $this->get('/infravo/job-titles/create')->assertForbidden();
    }

    public function test_administrator_creates_job_title_and_user_with_roles_without_exposing_password_in_audit(): void
    {
        Notification::fake();
        $this->seed(SupportPermissionsSeeder::class);
        $admin = $this->user('super_admin');
        $this->signIn($admin);
        Livewire::test(CreateJobTitle::class)->fillForm(['name' => 'Abteilungsleiter', 'approval_limit_eur' => '2500,00'])
            ->call('create')->assertHasNoFormErrors();
        $title = JobTitle::sole();
        $this->assertSame(250000, $title->approval_limit_cents);
        $role = Role::findByName('support_approver', 'web');

        Livewire::test(CreateUser::class)->fillForm(['name' => 'Neue Leitung', 'email' => 'leitung@example.invalid',
            'password' => 'Sicheres-Testpasswort-123', 'role_ids' => [$role->id], 'job_title_id' => $title->id])
            ->set('data.approval_limit_cents', 999999999)->call('create')->assertHasNoFormErrors();

        $user = User::where('email', 'leitung@example.invalid')->sole();
        $this->assertSame($title->id, $user->job_title_id);
        $this->assertTrue($user->hasRole('support_approver'));
        $this->assertTrue(Hash::check('Sicheres-Testpasswort-123', $user->password));
        $audit = Activity::withoutGlobalScopes()->where('subject_type', User::class)->where('subject_id', $user->id)->get()->toJson();
        $this->assertStringNotContainsString('Sicheres-Testpasswort-123', $audit);
        $this->assertStringNotContainsString($user->password, $audit);
        $this->assertArrayNotHasKey('password', $user->toArray());
        Notification::assertNothingSent();
    }

    public function test_editing_user_keeps_blank_password_and_cannot_change_own_authority(): void
    {
        $admin = $this->user('super_admin');
        $other = $this->user('panel_user');
        $title = JobTitle::factory()->withApprovalLimit()->create();
        $passwordHash = $other->password;
        $this->signIn($admin);

        Livewire::test(EditUser::class, ['record' => $other->id])->assertSet('data.password', null)
            ->fillForm(['name' => 'Anderer Name', 'job_title_id' => $title->id])->call('save')->assertHasNoFormErrors();
        $this->assertSame($passwordHash, $other->fresh()->password);
        $this->assertSame($title->id, $other->fresh()->job_title_id);

        try {
            UserAdministration::save($admin, $admin, ['name' => $admin->name, 'email' => $admin->email, 'job_title_id' => $title->id]);
            $this->fail('Self-assigned approval authority');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('role_ids', $exception->errors());
        }
        $this->assertNull($admin->fresh()->job_title_id);
    }

    public function test_administrator_cannot_raise_the_limit_of_own_job_title(): void
    {
        $title = JobTitle::factory()->withApprovalLimit()->create();
        $admin = $this->user('super_admin');
        $admin->forceFill(['job_title_id' => $title->id])->saveForAdministration(User::role('super_admin')->firstOrFail());
        $this->signIn($admin);

        try {
            $title->approval_limit_eur = '5000';
            $title->saveForAdministration($admin, ['approval_limit_eur' => '5000']);
            $this->fail('Own limit raised');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('approval_limit_eur', $exception->errors());
        }

        $this->assertSame(250000, $title->fresh()->approval_limit_cents);
    }

    public function test_forged_administration_call_is_forbidden_without_changing_target(): void
    {
        $actor = $this->user('panel_user');
        $target = $this->user('support_user');
        $oldName = $target->name;

        try {
            UserAdministration::save($actor, $target, ['name' => 'Manipuliert', 'email' => $target->email,
                'role_ids' => [Role::findOrCreate('super_admin', 'web')->id]]);
            $this->fail('Unprivileged user changed permissions');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertSame($oldName, $target->fresh()->name);
        $this->assertFalse($target->fresh()->hasRole('super_admin'));
    }

    #[DataProvider('invalidLimits')]
    public function test_job_title_form_rejects_invalid_money_without_creating_authority(string $amount): void
    {
        $this->signIn($this->user('super_admin'));

        Livewire::test(CreateJobTitle::class)->fillForm(['name' => 'Abteilungsleiter', 'approval_limit_eur' => $amount])
            ->call('create')->assertHasFormErrors(['approval_limit_eur']);

        $this->assertDatabaseCount('job_titles', 0);
    }

    public static function invalidLimits(): array
    {
        return ['negative' => ['-1'], 'fraction of cent' => ['2500.001'], 'thousands separator' => ['2.500,00'], 'exponent' => ['2.5e3']];
    }

    public function test_silent_generic_workflows_cannot_change_job_title_or_user_authority_without_actor(): void
    {
        $title = JobTitle::factory()->withApprovalLimit()->create();
        $user = $this->user('panel_user');

        foreach ([
            [$title, ['approval_limit_cents' => 999999999]],
            [$user, ['job_title_id' => $title->id]],
        ] as [$record, $attributes]) {
            try {
                (new UpdateRecord)->handle(['attributes' => $attributes, 'force' => true, 'silently' => true], ['model' => $record]);
                $this->fail('Generic workflow granted approval authority');
            } catch (ValidationException|WorkflowException) {
            }
        }

        $this->assertSame(250000, $title->fresh()->approval_limit_cents);
        $this->assertNull($user->fresh()->job_title_id);
    }

    public function test_existing_leader_assignment_is_preserved_when_assigned_admin_edits_other_user(): void
    {
        $this->seed(SupportPermissionsSeeder::class);
        $admin = $this->user('super_admin');
        $admin->assignRole('support_approver');
        $target = $this->user('panel_user');
        $target->forceFill(['support_approver_id' => $admin->id])->save();
        $this->signIn($admin);

        Livewire::test(EditUser::class, ['record' => $target->id])->fillForm(['name' => 'Aktualisierter Name'])
            ->call('save')->assertHasNoFormErrors();

        $this->assertSame($admin->id, $target->fresh()->support_approver_id);
        $this->assertSame('Aktualisierter Name', $target->fresh()->name);
    }
}
