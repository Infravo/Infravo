<?php

namespace App\Filament;

use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;

/**
 * Shared detail page layout: optional stat cards on top, a wide main column and a narrow key-value sidebar.
 */
class DetailLayout
{
    /**
     * @param  array<int, Component>  $main
     * @param  array<int, Component>  $aside
     * @param  array<int, Section>  $stats
     */
    public static function make(Schema $schema, array $main, array $aside, array $stats = []): Schema
    {
        return $schema->columns(['default' => 1, 'xl' => 3])->components([
            ...($stats === [] ? [] : [Grid::make(['default' => 1, 'sm' => 2, 'xl' => count($stats)])->columnSpanFull()->schema($stats)]),
            Group::make($main)->columnSpan(['default' => 1, 'xl' => 2]),
            Group::make($aside)->columnSpan(['default' => 1, 'xl' => 1]),
        ]);
    }

    /**
     * Key-value cards side by side across the full width, with the main content below them.
     *
     * @param  array<int, Section>  $cards
     * @param  array<int, Component>  $main
     */
    public static function cardsOnTop(Schema $schema, array $cards, array $main): Schema
    {
        return $schema->columns(1)->components([
            Grid::make(['default' => 1, 'xl' => count($cards)])->schema($cards)->extraAttributes(['class' => 'infravo-detail-cards']),
            Group::make($main),
        ]);
    }

    public static function stat(TextEntry $entry): Section
    {
        return Section::make()->schema([$entry->size(TextSize::Large)->weight(FontWeight::Bold)])->extraAttributes(['class' => 'infravo-stat-card']);
    }

    /**
     * @param  array<int, Component>  $entries
     */
    public static function keyValues(string $heading, string $icon, array $entries): Section
    {
        return Section::make($heading)->icon($icon)->inlineLabel()->schema($entries)->extraAttributes(['class' => 'infravo-key-values']);
    }
}
