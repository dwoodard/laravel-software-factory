<?php

namespace App\Filament\Resources\StepRuns\Pages;

use App\Filament\Resources\StepRuns\StepRunResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditStepRun extends EditRecord
{
    protected static string $resource = StepRunResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }
}
