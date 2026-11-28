<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A Sanctum token carries abilities: "read" for GET and HEAD requests, "write" for everything else. A token with "*"
 * (every token issued before abilities existed) passes both. A session request has no token abilities to limit.
 */
class RequireTokenAbility
{
    public function handle(Request $request, Closure $next): Response
    {
        $ability = $request->isMethodSafe() ? 'read' : 'write';
        $token = $request->user()?->currentAccessToken();

        if ($token && ! $token->can($ability)) {
            return response()->json(['message' => "This token does not have the \"{$ability}\" ability."], 403);
        }

        return $next($request);
    }
}
