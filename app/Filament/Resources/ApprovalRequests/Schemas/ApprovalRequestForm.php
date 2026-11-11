<?php

namespace App\Filament\Resources\ApprovalRequests\Schemas;

use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class ApprovalRequestForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('step_run_id')
                    ->relationship('stepRun', 'id')
                    ->required(),
                TextInput::make('requested_by_user_id')
                    ->numeric(),
                TextInput::make('decided_by_user_id')
                    ->numeric(),
                TextInput::make('status')
                    ->required()
                    ->default('pending'),
                KeyValue::make('requested_action')
                    ->required(),
                DateTimePicker::make('decided_at'),
            ]);
    }
}
