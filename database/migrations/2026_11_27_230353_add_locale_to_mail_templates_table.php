<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * E-mail templates are customized per language. Existing customizations were written in German, so they become the German
 * version, and their placeholders get the new English names.
 */
return new class extends Migration
{
    /** @var array<string, string> */
    private const array PLACEHOLDERS = [
        'ueberschrift' => 'heading', 'betreff' => 'subject', 'nummer' => 'number', 'titel' => 'title', 'anzahl' => 'count',
        'anwendung' => 'application', 'organisation' => 'organization',
    ];

    private const array FIELDS = ['subject', 'greeting', 'intro', 'outro', 'button_label'];

    public function up(): void
    {
        if (! Schema::hasColumn('mail_templates', 'locale')) {
            Schema::table('mail_templates', function (Blueprint $table): void {
                $table->string('locale', 5)->default('en')->after('key');
            });
            DB::table('mail_templates')->update(['locale' => 'de']);
        }

        Schema::table('mail_templates', function (Blueprint $table): void {
            $table->dropUnique(['key']);
            $table->unique(['key', 'locale']);
        });

        $this->renamePlaceholders(self::PLACEHOLDERS);
    }

    public function down(): void
    {
        DB::table('mail_templates')->where('locale', '!=', 'de')->delete();
        $this->renamePlaceholders(array_flip(self::PLACEHOLDERS));

        Schema::table('mail_templates', function (Blueprint $table): void {
            $table->dropUnique(['key', 'locale']);
            $table->unique('key');
            $table->dropColumn('locale');
        });
    }

    /** @param array<string, string> $names */
    private function renamePlaceholders(array $names): void
    {
        $pattern = '/\{\{\s*('.implode('|', array_keys($names)).')\s*\}\}/';
        foreach (DB::table('mail_templates')->get() as $row) {
            $changes = [];
            foreach (self::FIELDS as $field) {
                $value = $row->{$field};
                if (is_string($value)) {
                    $renamed = (string) preg_replace_callback($pattern, fn (array $match): string => '{{ '.$names[$match[1]].' }}', $value);
                    if ($renamed !== $value) {
                        $changes[$field] = $renamed;
                    }
                }
            }
            if ($changes !== []) {
                DB::table('mail_templates')->where('id', $row->id)->update($changes);
            }
        }
    }
};
