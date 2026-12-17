<?php

namespace App\Console\Commands;

use App\Locales;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

#[Signature('infravo:build-website {--output= : Destination directory (defaults to storage/app/website)}')]
#[Description('Build the standalone Infravo website in English and German')]
class BuildWebsite extends Command
{
    public function handle(): int
    {
        $directory = $this->option('output') ?: storage_path('app/website');
        $font = File::glob(base_path('vendor/filament/filament/dist/fonts/inter/inter-latin-wght-normal-*.woff2'))[0] ?? null;

        if (! $font || ! File::isFile(base_path('.github/screenshot.png'))) {
            $this->error('Build from a source checkout with Composer dependencies installed.');

            return self::FAILURE;
        }

        $assets = [
            'inter.woff2' => $font,
            'website.css' => resource_path('css/website.css'),
            'website.js' => resource_path('js/website.js'),
            'server.svg' => resource_path('svg/website-server.svg'),
            'stack.svg' => resource_path('svg/website-stack.svg'),
            'dashboard.png' => base_path('.github/screenshot.png'),
            'logo.svg' => public_path('infravo-logo.svg'),
            'wordmark-light.svg' => public_path('infravo-wordmark-light.svg'),
            'wordmark-dark.svg' => public_path('infravo-wordmark-dark.svg'),
        ];

        $site = Storage::build([
            'driver' => 'local',
            'root' => $directory,
            'visibility' => 'public',
            'throw' => true,
        ]);
        foreach ($assets as $name => $source) {
            $site->put('assets/'.$name, File::get($source));
        }

        foreach (['en', 'de'] as $locale) {
            $german = $locale === 'de';
            foreach (['index.html' => 'home', 'install.html' => 'installation'] as $filename => $page) {
                $html = Locales::using($locale, fn (): string => view("website.{$page}", [
                    'locale' => $locale,
                    'page' => $page,
                    'filename' => $filename,
                    'root' => $german ? '../' : '',
                    'alternate' => $german ? 'en' : 'de',
                    'repository' => 'https://github.com/Infravo/Infravo',
                ])->render());

                $site->put(($german ? 'de/' : '').$filename, $html);
            }
        }

        $this->info("Website built in {$directory}");

        return self::SUCCESS;
    }
}
