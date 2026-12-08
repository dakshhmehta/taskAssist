<?php

use App\Http\Controllers\Mcp\McpMetadataController;
use App\Http\Controllers\Mcp\OAuthRegisterController;
use App\Http\Middleware\EnsureMcpEnabled;
use App\Mcp\Servers\ResellerServer;
use App\Mcp\Servers\TaskServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Passport\Http\Middleware\CheckScopes;

// Mcp::web('demo', \App\Mcp\Servers\PublicServer::class); // Available at /mcp/demo
// Mcp::local('demo', \App\Mcp\Servers\LocalServer::class); // Start with ./artisan mcp:start demo

/*
|--------------------------------------------------------------------------
| OAuth discovery and client registration
|--------------------------------------------------------------------------
|
| MCP clients read these before sending a user through the browser. The
| protected-resource route name is required: the MCP package links to it
| from the 401 WWW-Authenticate header.
|
*/

Route::get('/.well-known/oauth-protected-resource/{path?}', [McpMetadataController::class, 'protectedResource'])
    ->where('path', '.*')
    ->name('mcp.oauth.protected-resource');

Route::get('/.well-known/oauth-authorization-server/{path?}', [McpMetadataController::class, 'authorizationServer'])
    ->where('path', '.*')
    ->name('mcp.oauth.authorization-server');

Route::post('/oauth/register', OAuthRegisterController::class)
    ->middleware('throttle:20,1')
    ->name('mcp.oauth.register');

/*
|--------------------------------------------------------------------------
| MCP servers
|--------------------------------------------------------------------------
|
| OAuth access tokens carrying the mcp:use scope replace the old personal
| bearer tokens. EnsureMcpEnabled blocks a live token the moment the
| account's Enable MCP access box is switched off.
|
*/

Route::middleware([
    \Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader::class,
    'auth:api',
    CheckScopes::using(['mcp:use']),
    EnsureMcpEnabled::class,
])->group(function () {
    Mcp::web('/mcp/reseller', ResellerServer::class);
    Mcp::web('/mcp/tasks', TaskServer::class);
});
// Mcp::local('reseller', ResellerServer::class);
