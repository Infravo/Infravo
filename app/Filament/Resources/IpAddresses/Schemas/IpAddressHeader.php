<?php

declare(strict_types=1);

namespace App\Filament\Resources\IpAddresses\Schemas;

use App\Filament\Resources\IpAddresses\IpAddressResource;
use Filament\Schemas\Schema;
use MortalKiller\FilamentPageHeader\Components\Header;

final class IpAddressHeader
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Header::make()->icon(IpAddressResource::getNavigationIcon()),
        ]);
    }
}
