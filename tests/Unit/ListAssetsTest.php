<?php

namespace Tests\Unit;

use App\Mcp\Tools\ListAssets;
use App\Models\Client;
use App\Models\Domain;
use App\Models\Email;
use App\Models\Hosting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Request;
use Tests\TestCase;

class ListAssetsTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_finds_asset_ids_by_partial_domain_match(): void
    {
        $client = Client::create(['billing_name' => 'Hodka Rann Stay', 'nickname' => 'HRS']);

        $com = Domain::create([
            'tld' => 'hodkarannstay.com',
            'client_id' => $client->id,
            'expiry_date' => '2026-11-20',
        ]);
        $in = Domain::create([
            'tld' => 'hodka.in',
            'client_id' => $client->id,
            'expiry_date' => '2026-10-01',
        ]);
        Domain::create([
            'tld' => 'unrelated.com',
            'client_id' => $client->id,
            'expiry_date' => '2027-01-01',
        ]);

        $payload = $this->payload((new ListAssets)->handle(new Request(['domain' => 'hodka'])));

        $this->assertSame('success', $payload['status']);
        $this->assertEqualsCanonicalizing(
            [$com->id, $in->id],
            collect($payload['assets'])->pluck('id')->all()
        );

        $comRow = collect($payload['assets'])->firstWhere('id', $com->id);

        $this->assertSame('domain', $comRow['type']);
        $this->assertSame('hodkarannstay.com', $comRow['domain']);
        $this->assertSame($client->id, $comRow['client_id']);
        $this->assertSame('2026-11-20', $comRow['expiry_date']);
    }

    public function test_it_filters_by_client_and_type(): void
    {
        $client = Client::create(['billing_name' => 'Client A', 'nickname' => 'A']);
        $other = Client::create(['billing_name' => 'Client B', 'nickname' => 'B']);

        $hosting = Hosting::create([
            'domain' => 'client-a.com',
            'client_id' => $client->id,
            'expiry_date' => '2026-12-01',
        ]);
        Email::create([
            'domain' => 'client-a.com',
            'provider' => 'google',
            'client_id' => $client->id,
            'expiry_date' => '2027-01-01',
        ]);
        Domain::create([
            'tld' => 'client-b.com',
            'client_id' => $other->id,
            'expiry_date' => '2027-02-01',
        ]);

        $payload = $this->payload((new ListAssets)->handle(new Request([
            'client_id' => $client->id,
            'type' => 'hosting',
        ])));

        $this->assertCount(1, $payload['assets']);
        $this->assertSame($hosting->id, $payload['assets'][0]['id']);
        $this->assertSame('hosting', $payload['assets'][0]['type']);
        $this->assertSame('2026-12-01', $payload['assets'][0]['expiry_date']);
    }

    public function test_it_returns_an_empty_list_for_an_unknown_client(): void
    {
        Client::create(['billing_name' => 'Client A', 'nickname' => 'A']);
        Domain::create(['tld' => 'client-a.com', 'client_id' => 1, 'expiry_date' => '2027-01-01']);

        $payload = $this->payload((new ListAssets)->handle(new Request(['client_id' => 999])));

        $this->assertSame('success', $payload['status']);
        $this->assertSame([], $payload['assets']);
    }

    public function test_it_rejects_an_unknown_type(): void
    {
        $payload = $this->payload((new ListAssets)->handle(new Request(['type' => 'ssl'])));

        $this->assertSame('error', $payload['status']);
        $this->assertStringContainsString('ssl', $payload['message']);
    }

    private function payload($result): array
    {
        return json_decode((string) $result->content(), true);
    }
}
