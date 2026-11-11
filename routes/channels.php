<?php

use App\Models\FactoryInstance;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Gate;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

Broadcast::channel('factory.{uuid}', function (User $user, string $uuid) {
    $factory = FactoryInstance::query()->where('uuid', $uuid)->first();

    return $factory && Gate::forUser($user)->allows('view', $factory);
});
