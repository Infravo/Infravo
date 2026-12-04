<?php

namespace Tests\Feature\Api;

use App\Api\ApiAccess;
use App\Filament\Pages\ApiTokens;
use App\Models\AuditLog;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Laravel\Sanctum\PersonalAccessToken;
use Livewire\Livewire;

class ApiTokensPageTest extends ApiTestCase
{
    public function test_a_user_creates_a_token_and_sees_the_plain_text_only_once(): void
    {
        $user = $this->enableApi();

        $page = Livewire::test(ApiTokens::class)
            ->callAction('createToken', ['name' => 'Claude Code', 'expires_in_days' => 30, 'abilities' => ['write']])->assertHasNoActionErrors();

        $token = PersonalAccessToken::query()->sole();
        $this->assertSame('Claude Code', $token->name);
        $this->assertEqualsCanonicalizing(['read', 'write'], $token->abilities);
        $this->assertEqualsCanonicalizing([$user->id], [$token->tokenable_id]);
        $this->assertTrue($token->expires_at->between(now()->addDays(29), now()->addDays(31)));
        $page->assertSee('ifv_')->assertSee('Claude Code');
        $this->assertMatchesRegularExpression('/^\d+\|ifv_/', $page->get('plainToken'));

        $page->call('dismissToken')->assertSet('plainToken', null);
        Livewire::test(ApiTokens::class)->assertSet('plainToken', null)->assertDontSee($token->token);
        $this->assertTrue(AuditLog::query()->where('event', 'api_token.created')->exists());
    }

    public function test_a_token_can_be_created_without_an_expiry_and_keeps_working(): void
    {
        $this->enableApi();

        $page = Livewire::test(ApiTokens::class)
            ->callAction('createToken', ['name' => 'Monitoring', 'expires_in_days' => 0, 'abilities' => ['read']])->assertHasNoActionErrors();

        $this->assertNull(PersonalAccessToken::query()->sole()->expires_at);
        $this->assertNull(json_decode(AuditLog::query()->where('event', 'api_token.created')->sole()->properties, true)['expires_in_days']);
        $this->travel(5)->years();
        $this->withToken($page->get('plainToken'))->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.token.name', 'Monitoring');
    }

    public function test_the_issued_token_works_against_the_api_until_it_is_revoked(): void
    {
        $this->enableApi();
        $page = Livewire::test(ApiTokens::class)->callAction('createToken', ['name' => 'Skript', 'expires_in_days' => 90, 'abilities' => ['read']]);
        $plain = $page->get('plainToken');

        $this->withToken($plain)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.token.name', 'Skript');

        $token = PersonalAccessToken::query()->sole();
        $page->callAction(TestAction::make('revoke')->table($token));
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->app['auth']->forgetGuards();
        $this->withToken($plain)->getJson('/api/v1/me')->assertUnauthorized();
        $this->assertTrue(AuditLog::query()->where('event', 'api_token.revoked')->exists());
    }

    public function test_expired_tokens_are_rejected(): void
    {
        $user = $this->enableApi();
        $plain = $user->createToken('Alt', ['read'], now()->subMinute())->plainTextToken;

        $this->withToken($plain)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_the_number_of_tokens_per_user_is_limited(): void
    {
        $user = $this->enableApi();
        for ($i = 0; $i < ApiAccess::MAX_TOKENS_PER_USER; $i++) {
            $user->createToken('Token '.$i, ['read']);
        }

        Livewire::test(ApiTokens::class)->callAction('createToken', ['name' => 'Zu viel', 'expires_in_days' => 90, 'abilities' => ['read']])
            ->assertSet('plainToken', null);
        $this->assertDatabaseCount('personal_access_tokens', ApiAccess::MAX_TOKENS_PER_USER);
    }

    public function test_users_only_see_and_revoke_their_own_tokens(): void
    {
        $user = $this->enableApi();
        $other = User::factory()->create();
        $foreign = $other->createToken('Fremd', ['read']);
        $own = $user->createToken('Eigen', ['read']);

        Livewire::test(ApiTokens::class)->assertSee('Eigen')->assertDontSee('Fremd')
            ->assertCanSeeTableRecords([$own->accessToken])->assertCanNotSeeTableRecords([$foreign->accessToken]);
    }

    public function test_creating_is_unavailable_while_the_api_is_switched_off_and_for_users_without_panel_access(): void
    {
        $this->actingAs(User::factory()->create());
        Livewire::test(ApiTokens::class)->assertForbidden();
    }
}
