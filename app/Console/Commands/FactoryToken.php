<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('factory:token {email : The user the token belongs to} {--name=factory-cli : Token name} {--ability=* : An ability: read or write (repeat the option; default both)}')]
#[Description('Issue a Sanctum API token for the factory CLI')]
class FactoryToken extends Command
{
    public function handle(): int
    {
        $user = User::query()->where('email', $this->argument('email'))->first();

        if (! $user) {
            $this->error('No user with that email.');

            return self::FAILURE;
        }

        $abilities = array_values(array_unique((array) $this->option('ability')));
        $abilities = $abilities ?: ['read', 'write'];

        if (array_diff($abilities, ['read', 'write'])) {
            $this->error('An ability is read or write. A token with every ability (*) is not issued.');

            return self::FAILURE;
        }

        $this->line($user->createToken((string) $this->option('name'), $abilities)->plainTextToken);

        return self::SUCCESS;
    }
}
