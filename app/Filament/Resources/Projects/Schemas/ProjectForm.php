<?php

namespace App\Filament\Resources\Projects\Schemas;

use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class ProjectForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('uuid')
                    ->label('UUID'),
                TextInput::make('name')
                    ->required(),
                TextInput::make('repository_url')
                    ->url(),
                TextInput::make('slug')
                    ->required(),
            ]);
    }
}
