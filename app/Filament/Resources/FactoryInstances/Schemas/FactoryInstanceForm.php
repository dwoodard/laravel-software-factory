<?php

namespace App\Filament\Resources\FactoryInstances\Schemas;

use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class FactoryInstanceForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('project_id')
                    ->relationship('project', 'name')
                    ->required(),
                TextInput::make('name')
                    ->required(),
                TextInput::make('slug')
                    ->required(),
                Textarea::make('mission')
                    ->columnSpanFull(),
                Select::make('lifecycle')
                    ->options(['persistent' => 'Persistent', 'temporary' => 'Temporary'])
                    ->required()
                    ->default('persistent'),
                Select::make('status')
                    ->options(['active' => 'Active', 'paused' => 'Paused', 'completed' => 'Completed', 'archived' => 'Archived'])
                    ->required()
                    ->default('active'),
                KeyValue::make('settings'),
            ]);
    }
}
