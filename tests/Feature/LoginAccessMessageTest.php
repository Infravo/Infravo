<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\Login;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class LoginAccessMessageTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(string $panel, string $email, string $password): mixed
    {
        Filament::setCurrentPanel(Filament::getPanel($panel));

        return Livewire::test(Login::class)->fillForm(['email' => $email, 'password' => $password])->call('authenticate');
    }

    public function test_a_correct_password_without_a_role_says_that_access_is_missing(): void
    {
        $user = User::factory()->create(['password' => 'correct-horse-battery']);

        $this->signIn('infravo', $user->email, 'correct-horse-battery')
            ->assertHasErrors(['data.email' => 'This account has no access yet. An administrator has to assign it a role.']);
        $this->assertGuest();
    }

    public function test_an_account_of_the_other_panel_is_sent_to_its_login_page(): void
    {
        $user = User::factory()->create(['password' => 'correct-horse-battery']);
        $user->assignRole(Role::findOrCreate('support_user', 'web'));

        $this->assertSame('This account cannot use this area. Please sign in at '.url('/support/login').' instead.',
            $this->signIn('infravo', $user->email, 'correct-horse-battery')->errors()->first('data.email'));
        $this->assertGuest();

        $this->signIn('support', $user->email, 'correct-horse-battery')->assertHasNoErrors();
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_wrong_password_keeps_the_generic_message(): void
    {
        $user = User::factory()->create(['password' => 'correct-horse-battery']);

        $this->signIn('infravo', $user->email, 'wrong-password')->assertHasErrors(['data.email' => __('filament-panels::auth/pages/login.messages.failed')]);
        $this->signIn('infravo', 'nobody@example.test', 'correct-horse-battery')->assertHasErrors(['data.email' => __('filament-panels::auth/pages/login.messages.failed')]);
    }
}
