<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BuildWebsiteTest extends TestCase
{
    public function test_it_exports_both_languages_with_local_assets_and_links_between_matching_pages(): void
    {
        $site = Storage::fake('website');

        $this->artisan('infravo:build-website', ['--output' => $site->path('')])->assertSuccessful();

        $site->assertExists(['assets/inter.woff2', 'assets/dashboard.png', 'assets/server.svg', 'assets/stack.svg']);
        $this->assertStringContainsString('Your server.', $site->get('index.html'));
        $this->assertStringContainsString('Euer Server.', $site->get('de/index.html'));
        $this->assertStringContainsString('href="de/install.html"', $site->get('install.html'));
        $this->assertStringContainsString('href="../install.html"', $site->get('de/install.html'));

        foreach (['index.html', 'install.html', 'de/index.html', 'de/install.html'] as $path) {
            $page = $site->get($path);
            $this->assertStringContainsString('lang="'.(str_starts_with($path, 'de/') ? 'de' : 'en').'"', $page);
            preg_match_all('/(?:href|src)="(?!https:|#)([^"#]+)/', $page, $links);
            foreach (array_unique($links[1]) as $link) {
                $this->assertFileExists(dirname($site->path($path)).'/'.$link, "{$path} links to missing {$link}");
            }
        }
    }

    public function test_it_does_not_export_an_incomplete_site_without_the_dashboard_image(): void
    {
        $site = Storage::fake('website');
        File::partialMock()->shouldReceive('isFile')->with(base_path('.github/screenshot.png'))->andReturnFalse();

        $this->artisan('infravo:build-website', ['--output' => $site->path('')])->assertFailed();

        $site->assertDirectoryEmpty('/');
    }
}
