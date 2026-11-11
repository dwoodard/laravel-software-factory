<?php

namespace App\Filament\Resources\StepRuns\Pages;

use App\Filament\Resources\StepRuns\StepRunResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewStepRun extends ViewRecord
{
    protected static string $resource = StepRunResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}
