<?php

namespace Tests\Unit;

use App\Models\Client;
use App\Models\Domain;
use App\Models\Email;
use App\Models\Hosting;
use App\Services\UpcomingRenewalsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UpcomingRenewalsServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_returns_expired_and_upcoming_domain_hosting_and_email_renewals_excluding_ignored_items()
    {
        Carbon::setTestNow(Carbon::parse('2026-06-25'));

        $client = Client::create([
            'billing_name' => 'Test Client',
            'nickname' => 'Test',
        ]);

        Domain::create([
            'tld' => 'expired-domain.com',
            'expiry_date' => Carbon::parse('2026-06-16'),
            'client_id' => $client->id,
        ]);

        Hosting::create([
            'domain' => 'upcoming-hosting.com',
            'expiry_date' => Carbon::parse('2026-07-01'),
            'client_id' => $client->id,
        ]);

        Email::create([
            'domain' => 'workspace.example.com',
            'provider' => 'Google Workspace',
            'expiry_date' => Carbon::parse('2026-07-05'),
            'accounts_count' => 3,
            'client_id' => $client->id,
        ]);

        Domain::create([
            'tld' => 'ignored-domain.com',
            'expiry_date' => Carbon::parse('2026-06-20'),
            'client_id' => $client->id,
            'ignored_at' => now(),
        ]);

        $renewals = app(UpcomingRenewalsService::class)->getRenewals(
            tillDate: Carbon::parse('2026-07-25')
        );

        $this->assertCount(3, $renewals);
        $this->assertSame('expired-domain.com', $renewals->first()['domain']);
        $this->assertTrue($renewals->first()['is_expired']);
        $this->assertSame('Hosting', $renewals->pluck('type')->get(1));
        $this->assertSame('GSuite', $renewals->pluck('type')->last());
        $this->assertSame(3, $renewals->last()['accounts']);
        $this->assertFalse($renewals->contains(fn (array $renewal) => $renewal['domain'] === 'ignored-domain.com'));

        Carbon::setTestNow();
    }

    public function test_a_suspended_hosting_is_not_chased(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-25'));

        Hosting::create([
            'domain' => 'suspended.com',
            'expiry_date' => Carbon::parse('2026-07-01'),
            'suspended_at' => Carbon::parse('2026-06-01'),
        ]);

        Hosting::create([
            'domain' => 'running.com',
            'expiry_date' => Carbon::parse('2026-07-01'),
        ]);

        $domains = app(UpcomingRenewalsService::class)
            ->getRenewals(tillDate: Carbon::parse('2026-07-25'))
            ->pluck('domain');

        $this->assertNotContains('suspended.com', $domains);
        $this->assertContains('running.com', $domains);

        Carbon::setTestNow();
    }

    public function test_a_terminated_hosting_is_not_chased(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-25'));

        Hosting::create([
            'domain' => 'terminated.com',
            'expiry_date' => Carbon::parse('2026-07-01'),
            'terminated_at' => Carbon::parse('2026-06-01'),
        ]);

        $domains = app(UpcomingRenewalsService::class)
            ->getRenewals(tillDate: Carbon::parse('2026-07-25'))
            ->pluck('domain');

        $this->assertNotContains('terminated.com', $domains);

        Carbon::setTestNow();
    }

    public function test_a_hosting_whose_domain_is_archived_is_not_chased(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-25'));

        // The client is gone, so the domain was archived. Its hosting was never
        // archived by hand, yet it must not chase a renewal.
        Domain::create([
            'tld' => 'left-the-client.com',
            'expiry_date' => Carbon::parse('2026-07-01'),
            'ignored_at' => now(),
        ]);

        Hosting::create([
            'domain' => 'left-the-client.com',
            'expiry_date' => Carbon::parse('2026-07-01'),
        ]);

        $renewals = app(UpcomingRenewalsService::class)
            ->getRenewals(tillDate: Carbon::parse('2026-07-25'));

        $this->assertTrue($renewals->isEmpty());

        Carbon::setTestNow();
    }
}
