<?php

namespace Tests\Feature;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Interface texts are written in English with __() and translated in lang/de.json. These checks keep the two in step.
 */
class TranslationsTest extends TestCase
{
    /** Keys Laravel's own error pages translate. */
    private const array FRAMEWORK_KEYS = ['All rights reserved.', 'Forbidden', 'Not Found', 'Page Expired', 'Payment Required', 'Server Error', 'Service Unavailable', 'This action is unauthorized.', 'Too Many Requests', 'Unauthorized'];

    /** @return array<string, string> */
    private function german(): array
    {
        return json_decode((string) file_get_contents(lang_path('de.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array<string, string> file path => content */
    private function sources(): array
    {
        $files = [];
        foreach ((new Finder)->files()->in([app_path(), resource_path('views')])->name(['*.php']) as $file) {
            $files[$file->getRelativePathname()] = $file->getContents();
        }

        return $files;
    }

    public function test_every_translated_text_has_a_german_translation(): void
    {
        $german = $this->german();
        $missing = [];
        foreach ($this->sources() as $path => $source) {
            preg_match_all('/(?:__|trans|trans_choice|@lang)\(\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\$]|\\\\.)*")/', $source, $matches);
            foreach ($matches[1] as $literal) {
                $key = stripcslashes(substr($literal, 1, -1));
                if (str_contains($key, '::') || preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)+$/', $key) === 1) {
                    continue;
                }
                if (! array_key_exists($key, $german)) {
                    $missing[$key] = $path;
                }
            }
        }

        $this->assertSame([], $missing, 'Missing in lang/de.json (text => first file)');
    }

    public function test_german_translations_have_no_leftover_keys_or_placeholder_mismatches(): void
    {
        $sources = implode("\n", $this->sources());
        $unused = [];
        $placeholders = [];
        foreach ($this->german() as $english => $german) {
            if (! in_array($english, self::FRAMEWORK_KEYS, true) && ! str_contains($sources, var_export($english, true)) && ! str_contains($sources, json_encode($english, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))) {
                $unused[] = $english;
            }
            preg_match_all('/:[a-z_]+/', $english, $expected);
            preg_match_all('/:[a-z_]+/', $german, $actual);
            if (array_diff($expected[0], $actual[0]) !== []) {
                $placeholders[$english] = $german;
            }
        }

        $this->assertSame([], $unused, 'Keys in lang/de.json that no code uses');
        $this->assertSame([], $placeholders, 'German translations that drop a :placeholder');
    }
}
