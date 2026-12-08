<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Tests\TestCase;

class McpOAuthTest extends TestCase
{
    use RefreshDatabase;

    private function userWithMcp(bool $enabled): User
    {
        return User::factory()->create(['mcp_enabled' => $enabled]);
    }

    public function test_discovery_points_clients_at_the_authorization_server(): void
    {
        $response = $this->getJson('/.well-known/oauth-protected-resource');

        $response->assertOk()
            ->assertJsonPath('scopes_supported', ['mcp:use'])
            ->assertJsonPath('authorization_servers.0', url('/'));
    }

    public function test_authorization_server_metadata_advertises_code_grant_and_pkce(): void
    {
        $response = $this->getJson('/.well-known/oauth-authorization-server');

        $response->assertOk()
            ->assertJsonPath('scopes_supported', ['mcp:use'])
            ->assertJsonPath('code_challenge_methods_supported', ['S256'])
            ->assertJsonPath('grant_types_supported', ['authorization_code', 'refresh_token'])
            ->assertJsonStructure(['authorization_endpoint', 'token_endpoint', 'registration_endpoint']);
    }

    public function test_client_registration_accepts_an_https_redirect(): void
    {
        $response = $this->postJson('/oauth/register', [
            'client_name' => 'Claude Desktop',
            'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        ]);

        $response->assertCreated()
            ->assertJsonPath('scope', 'mcp:use')
            ->assertJsonPath('token_endpoint_auth_method', 'none')
            ->assertJsonPath('redirect_uris.0', 'https://claude.ai/api/mcp/auth_callback');

        $this->assertDatabaseHas('oauth_clients', [
            'id' => $response->json('client_id'),
            'redirect' => 'https://claude.ai/api/mcp/auth_callback',
        ]);
    }

    public function test_client_registration_accepts_a_loopback_redirect(): void
    {
        $this->postJson('/oauth/register', [
            'redirect_uris' => ['http://127.0.0.1:33418/callback'],
        ])->assertCreated();
    }

    public function test_client_registration_rejects_a_plain_http_redirect_to_the_internet(): void
    {
        $this->postJson('/oauth/register', [
            'redirect_uris' => ['http://example.com/callback'],
        ])->assertStatus(422);
    }

    public function test_mcp_without_a_token_returns_the_metadata_challenge(): void
    {
        $response = $this->postJson('/mcp/tasks', []);

        $response->assertUnauthorized();

        $this->assertStringContainsString(
            'oauth-protected-resource',
            (string) $response->headers->get('WWW-Authenticate')
        );
    }

    public function test_enabled_user_with_the_scope_passes_authentication(): void
    {
        Passport::actingAs($this->userWithMcp(true), ['mcp:use']);

        // The GET route answers 405 by design; reaching it means the auth chain passed.
        $this->getJson('/mcp/tasks')->assertStatus(405);
    }

    public function test_disabled_user_with_a_live_token_is_blocked(): void
    {
        Passport::actingAs($this->userWithMcp(false), ['mcp:use']);

        $this->postJson('/mcp/tasks', [])
            ->assertForbidden()
            ->assertJsonPath('error', 'mcp_disabled');
    }

    public function test_a_token_without_the_mcp_scope_is_rejected(): void
    {
        Passport::actingAs($this->userWithMcp(true), ['tasks:read']);

        $this->postJson('/mcp/tasks', [])->assertForbidden();
    }

    public function test_the_consent_screen_is_refused_when_the_box_is_off(): void
    {
        $user = $this->userWithMcp(false);

        $this->actingAs($user)
            ->get('/oauth/authorize')
            ->assertForbidden();
    }

    public function test_turning_mcp_off_revokes_existing_tokens(): void
    {
        $user = $this->userWithMcp(true);

        $client = (new \Laravel\Passport\ClientRepository)->create(
            userId: null,
            name: 'MCP client',
            redirect: 'https://claude.ai/api/mcp/auth_callback',
            confidential: false
        );

        DB::table('oauth_access_tokens')->insert([
            'id' => 'token-under-test',
            'user_id' => $user->id,
            'client_id' => $client->id,
            'name' => 'MCP client',
            'scopes' => json_encode(['mcp:use']),
            'revoked' => false,
            'created_at' => now(),
            'updated_at' => now(),
            'expires_at' => now()->addHour(),
        ]);

        $user->update(['mcp_enabled' => false]);

        $this->assertDatabaseHas('oauth_access_tokens', [
            'id' => 'token-under-test',
            'revoked' => true,
        ]);
    }
}
