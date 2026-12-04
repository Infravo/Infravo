<?php

namespace App\Http\Controllers;

use App\ApplicationSettings;
use App\Locales;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

/** Web app manifest of a panel, so browsers offer to install the IT app or the support portal as an app of its own. */
class WebAppManifestController extends Controller
{
    public function __invoke(string $panel): JsonResponse
    {
        return response()->json(self::manifest($panel), 200, [
            'Content-Type' => 'application/manifest+json',
            'Cache-Control' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @return array<string, mixed> */
    public static function manifest(string $panel): array
    {
        $settings = app(ApplicationSettings::class);
        $values = $settings->values();
        $support = $panel === 'support';
        $name = $values['webapp_name'] ?: $settings->name();
        $name = $support ? $name.' Support' : $name;
        $shortName = $values['webapp_short_name'] ?: Str::limit($values['webapp_name'] ?: $settings->name(), 12, '');
        $icons = [
            ['src' => $settings->webAppIconUrl(192), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => $settings->webAppIconUrl(512), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
        ];
        if (! $settings->hasOwnWebAppIcon()) {
            $icons[] = ['src' => $settings->webAppIconUrl(192, maskable: true), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'maskable'];
            $icons[] = ['src' => $settings->webAppIconUrl(512, maskable: true), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'];
        }

        return array_filter([
            'id' => '/'.$panel.'/',
            'name' => $name,
            'short_name' => $support ? Str::limit($shortName, 12, '') : $shortName,
            'description' => $values['webapp_description'],
            'lang' => Locales::default(),
            'start_url' => '/'.$panel.'/',
            'scope' => '/',
            'display' => 'standalone',
            'theme_color' => $settings->webAppThemeColor(),
            'background_color' => $values['webapp_background_color'] ?: '#ffffff',
            'icons' => $icons,
        ], fn (mixed $value): bool => $value !== null);
    }
}
