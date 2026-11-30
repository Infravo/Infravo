<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LegacyPanelPathTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function legacyPaths(): array
    {
        return [
            'panel root' => ['/infravo', '/app'],
            'sign-in page' => ['/infravo/login', '/app/login'],
            'nested record page' => ['/infravo/assets/5/edit', '/app/assets/5/edit'],
        ];
    }

    #[DataProvider('legacyPaths')]
    public function test_old_panel_paths_redirect_permanently_to_app(string $legacyPath, string $newPath): void
    {
        $response = $this->get($legacyPath);

        $response->assertStatus(301);
        $this->assertSame($newPath, parse_url((string) $response->headers->get('Location'), PHP_URL_PATH));
    }

    public function test_the_sign_in_page_is_reachable_through_the_old_path(): void
    {
        $this->followingRedirects()->get('/infravo/login')->assertOk();
    }
}
