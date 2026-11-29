<?php

namespace App\Filament;

use Closure;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class FormLayout
{
    /**
     * @param  array<int, Component>  $main
     * @param  array<int, Component>  $aside
     */
    public static function make(Schema $schema, array $main, array $aside = []): Schema
    {
        return self::compact($schema)->columns($aside === [] ? 1 : ['default' => 1, 'xl' => 3])->components($aside === [] ? $main : [
            Group::make($main)->columnSpan(['default' => 1, 'xl' => 2]),
            Group::make($aside)->columnSpan(['default' => 1, 'xl' => 1]),
        ]);
    }

    public static function section(string $heading): Section
    {
        return Section::make($heading)->compact()->columns(['default' => 1, 'md' => 2])->columnSpanFull();
    }

    public static function compact(Schema $schema): Schema
    {
        return $schema->dense()->extraAttributes(['class' => 'infravo-edit-form'], merge: true);
    }

    /** @param Closure(Schema): Schema $configure */
    public static function using(Schema $schema, Closure $configure): Schema
    {
        return Section::configureUsing(fn (Section $section): Section => $section->compact(),
            during: fn (): Schema => self::compact($configure($schema)));
    }
}
