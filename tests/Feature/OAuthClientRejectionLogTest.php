<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Laravel\Passport\ClientRepository;
use Tests\TestCase;

class OAuthClientRejectionLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_rejected_client_is_logged_with_its_id_and_reason(): void
    {
        $client = app(ClientRepository::class)->create(
            null,
            'My personal client',
            'https://claude.ai/api/mcp/auth_callback',
            null,
            true,
            false,
            true
        );

        Log::spy();

        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => (string) $client->id,
            'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
            'code' => 'nope',
            'code_verifier' => 'nope',
        ])->assertStatus(401);

        Log::shouldHaveReceived('warning')
            ->withArgs(function (string $message, array $context) use ($client): bool {
                return $message === 'OAuth client rejected at the token endpoint'
                    && $context['client_id'] === (string) $client->id
                    && $context['client_found'] === true
                    && $context['first_party'] === true;
            });
    }

    public function test_an_unknown_client_id_is_logged_as_not_found(): void
    {
        Log::spy();

        $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => '99999',
            'code' => 'nope',
        ])->assertStatus(401);

        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context): bool => $context['client_id'] === '99999'
                && $context['client_found'] === false);
    }

    public function test_a_valid_public_client_is_not_logged_as_rejected(): void
    {
        $client = app(ClientRepository::class)->create(
            null,
            'DCR client',
            'https://claude.ai/api/mcp/auth_callback',
            null,
            false,
            false,
            false
        );

        Log::spy();

        // The client passes; the code is what fails, so the error is not invalid_client.
        $response = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => (string) $client->id,
            'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
            'code' => 'nope',
            'code_verifier' => 'nope',
        ]);

        $this->assertNotSame('invalid_client', $response->json('error'));
        Log::shouldNotHaveReceived('warning');
    }
}
