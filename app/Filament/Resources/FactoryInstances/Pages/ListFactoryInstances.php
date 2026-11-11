<?php

namespace App\Filament\Resources\FactoryInstances\Pages;

use App\Filament\Resources\FactoryInstances\FactoryInstanceResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListFactoryInstances extends ListRecords
{
    protected static string $resource = FactoryInstanceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
