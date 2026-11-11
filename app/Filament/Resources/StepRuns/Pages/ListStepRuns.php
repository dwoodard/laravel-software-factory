<?php

namespace App\Filament\Resources\StepRuns\Pages;

use App\Filament\Resources\StepRuns\StepRunResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListStepRuns extends ListRecords
{
    protected static string $resource = StepRunResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
