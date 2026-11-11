<?php

namespace App\Filament\Resources\FactoryInstances\Pages;

use App\Filament\Resources\FactoryInstances\FactoryInstanceResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewFactoryInstance extends ViewRecord
{
    protected static string $resource = FactoryInstanceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}
