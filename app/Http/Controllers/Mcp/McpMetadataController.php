<?php

namespace App\Http\Controllers\Mcp;

use Illuminate\Http\JsonResponse;

/**
 * Discovery documents MCP clients read before starting the OAuth flow.
 */
class McpMetadataController
{
    /**
     * Point a client at the authorization server for this resource.
     */
    public function protectedResource(): JsonResponse
    {
        return response()->json([
            'resource' => url('/'),
            'authorization_servers' => [url('/')],
            'scopes_supported' => ['mcp:use'],
            'bearer_methods_supported' => ['header'],
        ]);
    }

    /**
     * Describe the authorization server: endpoints, grants and PKCE.
     */
    public function authorizationServer(): JsonResponse
    {
        return response()->json([
            'issuer' => url('/'),
            'authorization_endpoint' => route('passport.authorizations.authorize'),
            'token_endpoint' => route('passport.token'),
            'registration_endpoint' => url('/oauth/register'),
            'response_types_supported' => ['code'],
            'code_challenge_methods_supported' => ['S256'],
            'scopes_supported' => ['mcp:use'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none'],
        ]);
    }
}
