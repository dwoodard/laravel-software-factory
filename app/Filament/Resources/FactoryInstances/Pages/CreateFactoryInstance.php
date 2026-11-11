<?php

namespace App\Filament\Resources\FactoryInstances\Pages;

use App\Filament\Resources\FactoryInstances\FactoryInstanceResource;
use Filament\Resources\Pages\CreateRecord;

class CreateFactoryInstance extends CreateRecord
{
    protected static string $resource = FactoryInstanceResource::class;
}
