<?php

declare(strict_types=1);

namespace App\Filament\Resources\Subnets\Schemas;

use App\Filament\Resources\Subnets\SubnetResource;
use Filament\Schemas\Schema;
use MortalKiller\FilamentPageHeader\Components\Header;

final class SubnetHeader
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Header::make()->icon(SubnetResource::getNavigationIcon()),
        ]);
    }
}
