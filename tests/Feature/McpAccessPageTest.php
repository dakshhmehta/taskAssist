<?php

namespace Tests\Feature;

use App\Filament\Pages\McpAccess;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Passport\Client;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
use Livewire\Livewire;
use Tests\TestCase;

class McpAccessPageTest extends TestCase
{
    use RefreshDatabase;

    private function client(string $name): Client
    {
        return Client::create([
            'name' => $name,
            'secret' => null,
            'redirect' => 'https://claude.ai/api/mcp/auth_callback',
            'personal_access_client' => false,
            'password_client' => false,
            'revoked' => false,
        ]);
    }

    private function token(User $user, Client $client, bool $revoked = false): Token
    {
        $token = Token::create([
            'id' => Str::random(80),
            'user_id' => $user->id,
            'client_id' => $client->id,
            'scopes' => ['mcp:use'],
            'revoked' => $revoked,
            'expires_at' => now()->addHour(),
        ]);

        RefreshToken::create([
            'id' => Str::random(80),
            'access_token_id' => $token->id,
            'revoked' => false,
            'expires_at' => now()->addDays(30),
        ]);

        return $token;
    }

    public function test_the_page_stays_out_of_the_main_navigation_and_is_reachable_from_the_user_menu(): void
    {
        $this->assertFalse(McpAccess::shouldRegisterNavigation());
        $this->assertSame(url('/admin/mcp-access'), McpAccess::getUrl());
    }

    public function test_a_user_sees_only_their_own_apps_and_client_ids(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $mine = $this->token($user, $this->client('Claude on my laptop'));
        $theirs = $this->token($other, $this->client('Someone else'));

        $this->actingAs($user);

        Livewire::test(McpAccess::class)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$theirs])
            ->assertSee($mine->client_id);
    }

    public function test_revoking_a_token_kills_it_and_its_refresh_token(): void
    {
        $user = User::factory()->create();
        $token = $this->token($user, $this->client('Claude'));

        $this->actingAs($user);

        Livewire::test(McpAccess::class)
            ->callTableAction('revoke', $token);

        $this->assertTrue($token->fresh()->revoked);
        $this->assertTrue($token->refreshToken->fresh()->revoked);
    }

    public function test_revoke_all_leaves_other_users_alone(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $mine = $this->token($user, $this->client('Claude'));
        $theirs = $this->token($other, $this->client('Cursor'));

        $this->actingAs($user);

        Livewire::test(McpAccess::class)->call('revokeAllTokens');

        $this->assertTrue($mine->fresh()->revoked);
        $this->assertFalse($theirs->fresh()->revoked);
    }

    public function test_a_revoked_row_offers_no_revoke_action(): void
    {
        $user = User::factory()->create();
        $token = $this->token($user, $this->client('Claude'), revoked: true);

        $this->actingAs($user);

        Livewire::test(McpAccess::class)
            ->assertTableActionHidden('revoke', $token);
    }
}
