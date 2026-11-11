<?php

namespace App\Filament\Resources\Agents\Schemas;

use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class AgentForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('factory_id')
                    ->required()
                    ->numeric(),
                TextInput::make('name')
                    ->required(),
                TextInput::make('runtime')
                    ->required()
                    ->default('laravel-ai'),
                TextInput::make('model'),
                Textarea::make('instructions')
                    ->columnSpanFull(),
                KeyValue::make('settings'),
            ]);
    }
}
