<?php

namespace App\Filament\Resources\ToolDefinitions\Pages;

use App\Filament\Resources\ToolDefinitions\ToolDefinitionResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditToolDefinition extends EditRecord
{
    protected static string $resource = ToolDefinitionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }
}
