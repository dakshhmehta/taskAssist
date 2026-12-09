<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Client authentication failed" carries no clue on its own. When the token
 * endpoint refuses a client, log which id was refused and why, so the next
 * attempt is explainable from storage/logs instead of guesswork.
 */
class LogRejectedOAuthClient
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->is('oauth/token') && $response->getStatusCode() === 401) {
            $this->logIfClientRejected($request, $response);
        }

        return $response;
    }

    protected function logIfClientRejected(Request $request, Response $response): void
    {
        $payload = json_decode((string) $response->getContent(), true);

        if (($payload['error'] ?? null) !== 'invalid_client') {
            return;
        }

        // A public client sends its id in the body; a confidential one may use
        // HTTP Basic, where the user name is the client id.
        $clientId = $request->input('client_id') ?? $request->getUser();
        $client = $clientId ? Passport::client()->find($clientId) : null;

        Log::warning('OAuth client rejected at the token endpoint', [
            'client_id' => $clientId,
            'sent_in_body' => $request->filled('client_id'),
            'sent_basic_auth' => $request->getUser() !== null,
            'grant_type' => $request->input('grant_type'),
            'client_found' => (bool) $client,
            'confidential' => $client ? $client->confidential() : null,
            'first_party' => $client ? $client->firstParty() : null,
            'revoked' => $client ? (bool) $client->revoked : null,
            'redirect' => $client?->redirect,
        ]);
    }
}
