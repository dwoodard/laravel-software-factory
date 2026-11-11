<?php

namespace App\Filament\Resources\ToolDefinitions\Schemas;

use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Schema;

class ToolDefinitionForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->required(),
                TextInput::make('version')
                    ->required(),
                KeyValue::make('contract'),
                Toggle::make('approved')
                    ->required(),
            ]);
    }
}
