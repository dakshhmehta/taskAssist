<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stop the Passport consent screen for users whose MCP access is off.
 *
 * A user who signs in but never had MCP enabled must not be able to approve a
 * client, so the gate sits in front of both showing and approving consent.
 */
class BlockMcpAuthorizeWhenDisabled
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $isConsentRoute = $request->routeIs(
            'passport.authorizations.authorize',
            'passport.authorizations.approve'
        );

        $user = $request->user();

        if ($isConsentRoute && $user && ! $user->mcp_enabled) {
            abort(403, 'MCP access is off for this account. Ask an admin to enable it.');
        }

        return $next($request);
    }
}
