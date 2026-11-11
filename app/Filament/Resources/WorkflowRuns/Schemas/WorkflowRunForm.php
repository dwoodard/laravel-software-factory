<?php

namespace App\Filament\Resources\WorkflowRuns\Schemas;

use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class WorkflowRunForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('work_item_id')
                    ->relationship('workItem', 'title')
                    ->required(),
                TextInput::make('status')
                    ->required()
                    ->default('pending'),
                KeyValue::make('definition'),
                DateTimePicker::make('started_at'),
                DateTimePicker::make('finished_at'),
            ]);
    }
}
