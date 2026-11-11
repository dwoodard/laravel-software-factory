<?php

namespace App\Filament\Resources\ToolDefinitions\Pages;

use App\Filament\Resources\ToolDefinitions\ToolDefinitionResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewToolDefinition extends ViewRecord
{
    protected static string $resource = ToolDefinitionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}
