<?php

namespace App\Filament\Resources\StepRuns;

use App\Filament\Resources\StepRuns\Pages\CreateStepRun;
use App\Filament\Resources\StepRuns\Pages\EditStepRun;
use App\Filament\Resources\StepRuns\Pages\ListStepRuns;
use App\Filament\Resources\StepRuns\Pages\ViewStepRun;
use App\Filament\Resources\StepRuns\Schemas\StepRunForm;
use App\Filament\Resources\StepRuns\Schemas\StepRunInfolist;
use App\Filament\Resources\StepRuns\Tables\StepRunsTable;
use App\Models\StepRun;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class StepRunResource extends Resource
{
    protected static ?string $model = StepRun::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    public static function form(Schema $schema): Schema
    {
        return StepRunForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return StepRunInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return StepRunsTable::configure($table);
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
            'index' => ListStepRuns::route('/'),
            'create' => CreateStepRun::route('/create'),
            'view' => ViewStepRun::route('/{record}'),
            'edit' => EditStepRun::route('/{record}/edit'),
        ];
    }
}
