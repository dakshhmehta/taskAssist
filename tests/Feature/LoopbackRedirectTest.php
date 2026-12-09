<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Codex and other native clients register a loopback callback and then come
 * back on a different port each time. The authorize step must accept that.
 */
class LoopbackRedirectTest extends TestCase
{
    use RefreshDatabase;

    private string $verifier = '';

    private function params(string $clientId, string $redirect): array
    {
        $this->verifier = str()->random(64);

        return [
            'client_id' => $clientId,
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => 'mcp:use',
            'state' => 'abc',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];
    }

    private function registeredClient(string $redirect): string
    {
        return $this->postJson('/oauth/register', [
            'client_name' => 'Codex CLI',
            'redirect_uris' => [$redirect],
        ])->json('client_id');
    }

    public function test_a_different_loopback_port_is_accepted_and_the_code_returns_to_it(): void
    {
        $clientId = $this->registeredClient('http://127.0.0.1/callback/codex');
        $params = $this->params($clientId, 'http://127.0.0.1:53124/callback/codex');

        $this->actingAs(User::factory()->create(['mcp_enabled' => true]))
            ->get('/oauth/authorize?'.http_build_query($params))
            ->assertOk();

        $location = $this->post('/oauth/authorize', $params)->headers->get('Location');

        $this->assertStringStartsWith('http://127.0.0.1:53124/callback/codex?code=', $location);
    }

    public function test_a_different_path_on_loopback_is_still_refused(): void
    {
        $clientId = $this->registeredClient('http://127.0.0.1/callback/codex');
        $params = $this->params($clientId, 'http://127.0.0.1:53124/somewhere-else');

        $response = $this->actingAs(User::factory()->create(['mcp_enabled' => true]))
            ->get('/oauth/authorize?'.http_build_query($params));

        $this->assertNotSame(200, $response->getStatusCode());
    }

    public function test_a_loopback_client_cannot_redirect_to_the_internet(): void
    {
        $clientId = $this->registeredClient('http://127.0.0.1/callback/codex');
        $params = $this->params($clientId, 'https://evil.example.com/callback');

        $response = $this->actingAs(User::factory()->create(['mcp_enabled' => true]))
            ->get('/oauth/authorize?'.http_build_query($params));

        $this->assertNotSame(200, $response->getStatusCode());
    }

    public function test_a_loopback_client_gets_a_token_when_the_port_differs(): void
    {
        $clientId = $this->registeredClient('http://127.0.0.1/callback/codex');
        $redirect = 'http://127.0.0.1:53124/callback/codex';
        $params = $this->params($clientId, $redirect);

        $this->actingAs(User::factory()->create(['mcp_enabled' => true]))
            ->get('/oauth/authorize?'.http_build_query($params))
            ->assertOk();

        $location = $this->post('/oauth/authorize', $params)->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $query);

        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => $redirect,
            'code' => $query['code'],
            'code_verifier' => $this->verifier,
        ])->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
    }
}
