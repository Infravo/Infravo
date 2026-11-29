<?php

namespace App\Services\Pdf;

use App\ApplicationSettings;
use Illuminate\Support\Facades\Storage;

/** Returns the light-mode logo as an embedded image for PDFs; without a custom logo, the bundled default logo. */
class BrandLogo
{
    public function __construct(private ApplicationSettings $settings) {}

    /** @return array{uri: string, ratio: float}|null */
    public function dataUri(): ?array
    {
        $values = $this->settings->values();
        $file = $values['logo_light'] ?: $values['logo_dark'];
        if (is_string($file) && $file !== '' && Storage::disk('branding')->exists($file)) {
            return $this->raster((string) Storage::disk('branding')->get($file));
        }
        $default = public_path('infravo-wordmark-light.svg');
        if (! is_file($default)) {
            return null;
        }
        $svg = (string) file_get_contents($default);
        if (! preg_match('/viewBox="0 0 ([\d.]+) ([\d.]+)"/', $svg, $box) || (float) $box[2] <= 0) {
            return null;
        }

        return ['uri' => 'data:image/svg+xml;base64,'.base64_encode($svg), 'ratio' => (float) $box[1] / (float) $box[2]];
    }

    /**
     * Logo as PNG or JPEG for e-mails: Outlook and many other programs do not display SVG.
     *
     * @return array{bytes: string, mime: string, ratio: float, name: string}|null
     */
    public function emailImage(): ?array
    {
        $values = $this->settings->values();
        $file = $values['logo_light'] ?: $values['logo_dark'];
        $bytes = null;
        if (is_string($file) && $file !== '' && Storage::disk('branding')->exists($file)) {
            $bytes = (string) Storage::disk('branding')->get($file);
        } elseif (is_file($default = public_path('infravo-wordmark-light.png'))) {
            $bytes = (string) file_get_contents($default);
        }
        $image = $bytes === null ? null : $this->normalize($bytes);

        return $image === null ? null : [...$image, 'name' => 'logo.'.($image['mime'] === 'image/png' ? 'png' : 'jpg')];
    }

    /** @return array{uri: string, ratio: float}|null */
    private function raster(string $bytes): ?array
    {
        $image = $this->normalize($bytes);

        return $image === null ? null : ['uri' => 'data:'.$image['mime'].';base64,'.base64_encode($image['bytes']), 'ratio' => $image['ratio']];
    }

    /** @return array{bytes: string, mime: string, ratio: float}|null */
    private function normalize(string $bytes): ?array
    {
        $info = @getimagesizefromstring($bytes);
        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            return null;
        }
        $mime = $info['mime'];
        if ($mime === 'image/webp') {
            $image = @imagecreatefromstring($bytes);
            if ($image === false) {
                return null;
            }
            ob_start();
            imagepng($image);
            $bytes = (string) ob_get_clean();
            $mime = 'image/png';
        }
        if (! in_array($mime, ['image/png', 'image/jpeg'], true)) {
            return null;
        }

        return ['bytes' => $bytes, 'mime' => $mime, 'ratio' => $info[0] / $info[1]];
    }
}
