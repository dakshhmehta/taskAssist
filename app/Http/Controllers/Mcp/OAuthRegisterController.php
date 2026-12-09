<?php

namespace App\Http\Controllers\Mcp;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;

/**
 * Dynamic client registration for MCP clients (RFC 7591).
 *
 * Passport 13 ships this; Passport 12 does not, and Laravel 10 cannot take
 * Passport 13, so the endpoint lives here.
 */
class OAuthRegisterController
{
    /**
     * Register a public authorization-code client for an MCP client.
     */
    public function __invoke(Request $request, ClientRepository $clients): JsonResponse
    {
        $validated = $request->validate([
            'client_name' => ['nullable', 'string', 'max:255'],
            'redirect_uris' => ['required', 'array', 'min:1'],
            'redirect_uris.*' => ['required', 'string', 'max:2048', function (string $attribute, $value, $fail): void {
                if (! $this->isAllowedRedirect($value)) {
                    $fail($attribute.' must be an https URL, or http on localhost.');
                }
            }],
        ]);

        // Passport 12 stores a single redirect URI per client; MCP clients send one.
        $redirect = $validated['redirect_uris'][0];
        $name = $request->input('client_name') ?: 'MCP client';

        // Reconnecting a client must not leave another public row behind: reuse
        // the same public client for the same name and redirect.
        $client = Passport::client()->newQuery()
            ->where('name', $name)
            ->where('redirect', $redirect)
            ->whereNull('secret')
            ->where('revoked', false)
            ->first();

        if (! $client) {
            $client = $clients->create(
                userId: null,
                name: $name,
                redirect: $redirect,
                confidential: false
            );
        }

        return response()->json([
            'client_id' => (string) $client->id,
            'client_name' => $client->name,
            'redirect_uris' => [$redirect],
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'scope' => 'mcp:use',
            'token_endpoint_auth_method' => 'none',
        ], 201);
    }

    /**
     * An MCP client may redirect to https anywhere, or to a loopback address.
     */
    protected function isAllowedRedirect(string $uri): bool
    {
        $parts = parse_url($uri);

        if (! $parts || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }

        if (Str::lower($parts['scheme']) === 'https') {
            return true;
        }

        return in_array(Str::lower($parts['host']), ['localhost', '127.0.0.1', '[::1]'], true);
    }
}
