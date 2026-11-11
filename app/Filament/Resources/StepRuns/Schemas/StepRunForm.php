<?php

namespace App\Filament\Resources\StepRuns\Schemas;

use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class StepRunForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('workflow_run_id')
                    ->relationship('workflowRun', 'id')
                    ->required(),
                TextInput::make('step_key')
                    ->required(),
                TextInput::make('type')
                    ->required(),
                TextInput::make('status')
                    ->required()
                    ->default('pending'),
                TextInput::make('attempts')
                    ->required()
                    ->numeric()
                    ->default(0),
                KeyValue::make('input'),
                KeyValue::make('output'),
                Textarea::make('error')
                    ->columnSpanFull(),
            ]);
    }
}
