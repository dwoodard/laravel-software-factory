<?php

namespace App\Filament\Resources\FactoryInstances\Pages;

use App\Filament\Resources\FactoryInstances\FactoryInstanceResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditFactoryInstance extends EditRecord
{
    protected static string $resource = FactoryInstanceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }
}
