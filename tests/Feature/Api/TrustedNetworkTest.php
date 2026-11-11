<?php

use App\Models\Project;
use App\Models\User;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    config(['factory.trusted_network' => ['enabled' => true, 'user' => 'me@example.com'], 'factory.admin_emails' => ['me@example.com']]);
    User::factory()->create(['email' => 'me@example.com']);
    Project::factory()->create(['name' => 'Mine']);
});

/** A GET to the API from this address, with these extra headers. */
function apiFrom(string $address, array $headers = []): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => $address])->getJson('/api/v1/projects', $headers);
}

test('with no token, a request from this machine or the Tailscale range acts as the configured user', function () {
    foreach (['127.0.0.1', '::1', '100.68.209.20', '100.127.255.254', 'fd7a:115c:a1e0::1'] as $address) {
        apiFrom($address)->assertOk();
    }
});

test('it is off unless the server turns it on', function () {
    config(['factory.trusted_network.enabled' => false]);

    apiFrom('127.0.0.1')->assertUnauthorized();
});

test('an address outside loopback and Tailscale is never trusted', function () {
    foreach (['203.0.113.9', '192.168.68.3', '10.0.0.5', '100.63.255.255', '100.128.0.1', '2001:db8::1'] as $address) {
        apiFrom($address)->assertUnauthorized();
    }
});

test('a local web server in front is fine, because its forwarding headers only name trusted addresses', function () {
    apiFrom('127.0.0.1', ['X-Forwarded-For' => '127.0.0.1', 'X-Forwarded-Host' => 'factory.test', 'X-Forwarded-Proto' => 'https', 'Via' => '2.0 Caddy'])->assertOk();
    apiFrom('127.0.0.1', ['X-Forwarded-For' => '100.68.209.20, 127.0.0.1'])->assertOk();
    apiFrom('127.0.0.1', ['Forwarded' => 'for=127.0.0.1;proto=https'])->assertOk();
});

test('a request that came through a public tunnel or proxy is never trusted, however it looks from this machine', function () {
    $cases = [
        ['X-Forwarded-For' => '198.51.100.7'],
        ['X-Forwarded-For' => '127.0.0.1, 198.51.100.7'],
        ['X-Forwarded-For' => '198.51.100.7, 127.0.0.1'],
        ['X-Forwarded-For' => '2001:db8::7'],
        ['X-Real-IP' => '198.51.100.7'],
        ['True-Client-IP' => '198.51.100.7'],
        ['Forwarded' => 'for=198.51.100.7;proto=https'],
        ['Forwarded' => 'for="[2001:db8::7]"'],
        ['CF-Connecting-IP' => '127.0.0.1'],
        ['CF-Ray' => 'abc123'],
        ['X-Forwarded-For' => 'not an address'],
    ];
    foreach ($cases as $headers) {
        apiFrom('127.0.0.1', $headers)->assertUnauthorized();
    }
});

test('a request that carries a token is checked as usual, so a wrong token is refused even from a trusted address', function () {
    apiFrom('127.0.0.1', ['Authorization' => 'Bearer not-a-real-token'])->assertUnauthorized();
});

test('it does nothing when the configured user does not exist', function () {
    config(['factory.trusted_network.user' => 'nobody@example.com']);

    apiFrom('127.0.0.1')->assertUnauthorized();
});

test('it only applies to the API, never to the web pages', function () {
    config(['factory.trusted_network.enabled' => true]);

    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])->get('/factories')->assertRedirect();
});
