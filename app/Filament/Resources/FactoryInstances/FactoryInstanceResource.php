<?php

namespace App\Filament\Resources\FactoryInstances;

use App\Filament\Resources\FactoryInstances\Pages\CreateFactoryInstance;
use App\Filament\Resources\FactoryInstances\Pages\EditFactoryInstance;
use App\Filament\Resources\FactoryInstances\Pages\ListFactoryInstances;
use App\Filament\Resources\FactoryInstances\Pages\ViewFactoryInstance;
use App\Filament\Resources\FactoryInstances\Schemas\FactoryInstanceForm;
use App\Filament\Resources\FactoryInstances\Schemas\FactoryInstanceInfolist;
use App\Filament\Resources\FactoryInstances\Tables\FactoryInstancesTable;
use App\Models\FactoryInstance;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

class FactoryInstanceResource extends Resource
{
    protected static ?string $model = FactoryInstance::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    public static function form(Schema $schema): Schema
    {
        return FactoryInstanceForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return FactoryInstanceInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return FactoryInstancesTable::configure($table);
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
            'index' => ListFactoryInstances::route('/'),
            'create' => CreateFactoryInstance::route('/create'),
            'view' => ViewFactoryInstance::route('/{record}'),
            'edit' => EditFactoryInstance::route('/{record}/edit'),
        ];
    }
}
