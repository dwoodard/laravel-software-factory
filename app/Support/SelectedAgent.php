<?php

namespace App\Support;

use App\Models\Agent;
use App\Models\FactoryInstance;
use Illuminate\Http\Request;

/**
 * Which of a factory's agents a person is looking at. The page names it with `?m=<handle>` when they switch, and the
 * session remembers it, so every other link and the settings popup keep acting on the same agent. With neither, it is the lead.
 */
final class SelectedAgent
{
    public static function for(Request $request, FactoryInstance $factory): ?Agent
    {
        $handle = $request->query('m') ?? ($request->hasSession() ? $request->session()->get(self::key($factory)) : null);
        $agent = is_string($handle) && $handle !== '' ? $factory->agents()->where('handle', $handle)->first() : null;

        return $agent ?? $factory->lead();
    }

    public static function remember(Request $request, FactoryInstance $factory, Agent $agent): void
    {
        $request->hasSession() && $request->session()->put(self::key($factory), $agent->handle);
    }

    private static function key(FactoryInstance $factory): string
    {
        return "factory.{$factory->uuid}.member";
    }
}
