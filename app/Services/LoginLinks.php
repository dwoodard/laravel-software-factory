<?php

namespace App\Services;

use App\Models\FactoryInstance;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One-time browser sign-in links for the CLI. A link is a bearer credential, so it is short-lived,
 * single-use, tied to one user and one factory, and only the hash of its code is stored.
 */
class LoginLinks
{
    public const TTL_SECONDS = 60;

    public function create(User $user, FactoryInstance $factory): string
    {
        $code = Str::random(48);

        DB::table('factory_login_links')->insert([
            'code_hash' => hash('sha256', $code),
            'user_id' => $user->id,
            'factory_id' => $factory->id,
            'expires_at' => now()->addSeconds(self::TTL_SECONDS),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return route('factory.open', $code);
    }

    /**
     * Consume a code exactly once. Returns the user and factory it was issued for, or null.
     *
     * @return array{0: User, 1: FactoryInstance}|null
     */
    public function consume(string $code): ?array
    {
        $hash = hash('sha256', $code);

        $claimed = DB::table('factory_login_links')
            ->where('code_hash', $hash)->whereNull('used_at')->where('expires_at', '>', now())
            ->update(['used_at' => now()]);

        if ($claimed !== 1) {
            return null;
        }

        $link = DB::table('factory_login_links')->where('code_hash', $hash)->first();

        return [User::query()->findOrFail((int) $link->user_id), FactoryInstance::query()->findOrFail((int) $link->factory_id)];
    }
}
