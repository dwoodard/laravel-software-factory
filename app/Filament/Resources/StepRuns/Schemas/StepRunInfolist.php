<?php

namespace App\Filament\Resources\StepRuns\Schemas;

use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

class StepRunInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('workflowRun.id')
                    ->label('Workflow run'),
                TextEntry::make('step_key'),
                TextEntry::make('type'),
                TextEntry::make('status'),
                TextEntry::make('attempts')
                    ->numeric(),
                TextEntry::make('error')
                    ->placeholder('-')
                    ->columnSpanFull(),
                TextEntry::make('created_at')
                    ->dateTime()
                    ->placeholder('-'),
                TextEntry::make('updated_at')
                    ->dateTime()
                    ->placeholder('-'),
            ]);
    }
}
