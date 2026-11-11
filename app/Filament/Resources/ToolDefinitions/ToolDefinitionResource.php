<?php

namespace App\Filament\Resources\ToolDefinitions;

use App\Filament\Resources\ToolDefinitions\Pages\CreateToolDefinition;
use App\Filament\Resources\ToolDefinitions\Pages\EditToolDefinition;
use App\Filament\Resources\ToolDefinitions\Pages\ListToolDefinitions;
use App\Filament\Resources\ToolDefinitions\Pages\ViewToolDefinition;
use App\Filament\Resources\ToolDefinitions\Schemas\ToolDefinitionForm;
use App\Filament\Resources\ToolDefinitions\Schemas\ToolDefinitionInfolist;
use App\Filament\Resources\ToolDefinitions\Tables\ToolDefinitionsTable;
use App\Models\ToolDefinition;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class ToolDefinitionResource extends Resource
{
    protected static ?string $model = ToolDefinition::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    public static function form(Schema $schema): Schema
    {
        return ToolDefinitionForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ToolDefinitionInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ToolDefinitionsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListToolDefinitions::route('/'),
            'create' => CreateToolDefinition::route('/create'),
            'view' => ViewToolDefinition::route('/{record}'),
            'edit' => EditToolDefinition::route('/{record}/edit'),
        ];
    }
}
