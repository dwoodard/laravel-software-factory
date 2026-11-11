<?php

namespace App\Filament\Resources\ToolDefinitions\Pages;

use App\Filament\Resources\ToolDefinitions\ToolDefinitionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListToolDefinitions extends ListRecords
{
    protected static string $resource = ToolDefinitionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
