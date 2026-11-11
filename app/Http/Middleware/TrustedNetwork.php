<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * For a server only one person uses, on their own machine or Tailscale network: an API request with no token that
 * comes straight from this machine or from the Tailscale range acts as the configured user. It is off unless the
 * server's .env turns it on (FACTORY_TRUSTED_NETWORK=true), and it never applies when:
 *  - the request carries a token, which is then checked as usual;
 *  - any address it says it came from (the connection itself, or a forwarding header) is outside loopback and Tailscale.
 *    A local web server such as Flock's adds forwarding headers saying "127.0.0.1", which is fine. A public tunnel adds
 *    the visitor's real address, which is not;
 *  - it carries a Cloudflare tunnel marker.
 * Do not put this server behind your own public proxy that forwards without adding the visitor's address: every visitor
 * would then look like this machine.
 */
final class TrustedNetwork
{
    /** Loopback, Tailscale's IPv4 range and its IPv6 range. */
    private const RANGES = ['127.0.0.0/8', '::1', '100.64.0.0/10', 'fd7a:115c:a1e0::/48'];

    /** Headers that name where a request came from. Each address in them has to be trusted too. */
    private const ADDRESS_HEADERS = ['X-Forwarded-For', 'X-Real-IP', 'True-Client-IP', 'Forwarded'];

    /** Headers only a public tunnel adds. */
    private const TUNNEL_HEADERS = ['CF-Connecting-IP', 'CF-Ray', 'CDN-Loop'];

    public function handle(Request $request, Closure $next): Response
    {
        if (config('factory.trusted_network.enabled') && ! $request->bearerToken() && ! Auth::guard('web')->check() && $this->direct($request)) {
            $user = User::query()->where('email', config('factory.trusted_network.user'))->first();
            $user && Auth::guard('web')->setUser($user);
        }

        return $next($request);
    }

    private function direct(Request $request): bool
    {
        foreach (self::TUNNEL_HEADERS as $header) {
            if ($request->headers->has($header)) {
                return false;
            }
        }

        $addresses = [(string) $request->server->get('REMOTE_ADDR')];
        foreach (self::ADDRESS_HEADERS as $header) {
            if ($request->headers->has($header)) {
                // Forwarded: for=1.2.3.4;proto=https and the plain lists alike: pull out anything that looks like an address.
                preg_match_all('/[0-9a-f:.]{3,45}/i', (string) $request->headers->get($header), $found);
                $addresses = array_merge($addresses, str_starts_with(strtolower($header), 'forwarded') ? $this->forwardedFor((string) $request->headers->get($header)) : $found[0]);
            }
        }

        foreach ($addresses as $address) {
            if (! filter_var(trim($address, '[] "'), FILTER_VALIDATE_IP) || ! IpUtils::checkIp(trim($address, '[] "'), self::RANGES)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> the for= values of a Forwarded header */
    private function forwardedFor(string $value): array
    {
        preg_match_all('/for="?\[?([^\];",\s]+)/i', $value, $m);

        return $m[1];
    }
}
