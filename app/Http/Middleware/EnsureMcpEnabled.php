<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuse MCP calls for a user whose Enable MCP access box is off.
 *
 * Runs after the token is authenticated, so unchecking the box blocks a live
 * token on its very next call.
 */
class EnsureMcpEnabled
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $user->mcp_enabled) {
            return response()->json([
                'error' => 'mcp_disabled',
                'message' => 'MCP access is off for this account. Ask an admin to enable it.',
            ], 403);
        }

        return $next($request);
    }
}
