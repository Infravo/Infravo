<?php

namespace Tests\Feature;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

class AsideSectionsTest extends TestCase
{
    public function test_sections_use_the_regular_stacked_style_without_the_aside_option(): void
    {
        $offenders = [];
        foreach ((new Finder)->files()->in(app_path())->name('*.php') as $file) {
            if (str_contains($file->getContents(), '->aside()')) {
                $offenders[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $offenders, 'Create sections in the regular section style without aside().');
    }
}
