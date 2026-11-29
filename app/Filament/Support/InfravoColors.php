<?php

namespace App\Filament\Support;

class InfravoColors
{
    /**
     * @return array{primary: array<int, string>, gray: array<int, string>, success: string, warning: string, danger: string, info: string}
     */
    public static function all(): array
    {
        return [
            'primary' => self::primary(),
            'gray' => self::gray(),
            'success' => '#12935A',
            'warning' => '#D9A300',
            'danger' => '#C8264B',
            'info' => '#2F6BFF',
        ];
    }

    /**
     * Signal orange.
     *
     * @return array<int, string>
     */
    public static function primary(): array
    {
        return [
            50 => 'oklch(0.972 0.016 52.562)',
            100 => 'oklch(0.930 0.040 49.898)',
            200 => 'oklch(0.866 0.078 47.390)',
            300 => 'oklch(0.805 0.119 45.335)',
            400 => 'oklch(0.753 0.156 42.690)',
            500 => 'oklch(0.704 0.195 40.916)',
            600 => 'oklch(0.633 0.192 38.703)',
            700 => 'oklch(0.535 0.165 38.045)',
            800 => 'oklch(0.442 0.134 38.442)',
            900 => 'oklch(0.368 0.110 38.477)',
            950 => 'oklch(0.246 0.067 41.154)',
        ];
    }

    /**
     * Ink neutral tones, also the basis for dark mode.
     *
     * @return array<int, string>
     */
    public static function gray(): array
    {
        return [
            50 => 'oklch(0.979 0.003 264.542)',
            100 => 'oklch(0.955 0.006 264.532)',
            200 => 'oklch(0.909 0.010 261.788)',
            300 => 'oklch(0.831 0.017 262.744)',
            400 => 'oklch(0.762 0.026 263.296)',
            500 => 'oklch(0.615 0.033 262.453)',
            600 => 'oklch(0.445 0.035 264.120)',
            700 => 'oklch(0.356 0.034 264.004)',
            800 => 'oklch(0.276 0.032 261.682)',
            900 => 'oklch(0.215 0.038 263.306)',
            950 => 'oklch(0.183 0.031 263.383)',
        ];
    }
}
