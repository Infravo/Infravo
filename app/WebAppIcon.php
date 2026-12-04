<?php

namespace App;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/** Scales an uploaded square app icon to the PNG sizes browsers and iOS need for an installed web app. */
final class WebAppIcon
{
    /**
     * @param  list<int>  $sizes
     * @return array<int, string> PNG data by edge length in pixels.
     */
    public static function resize(UploadedFile $file, array $sizes): array
    {
        $source = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        if ($source === false) {
            throw ValidationException::withMessages(['webapp_icon' => __('The app icon could not be read. Please upload a PNG, JPEG or WebP file.')]);
        }

        $icons = [];
        foreach ($sizes as $size) {
            $icon = imagecreatetruecolor($size, $size);
            imagealphablending($icon, false);
            imagesavealpha($icon, true);
            imagefill($icon, 0, 0, imagecolorallocatealpha($icon, 0, 0, 0, 127));
            imagecopyresampled($icon, $source, 0, 0, 0, 0, $size, $size, imagesx($source), imagesy($source));
            ob_start();
            imagepng($icon, null, 9);
            $icons[$size] = (string) ob_get_clean();
        }

        return $icons;
    }
}
