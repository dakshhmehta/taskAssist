<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\Hosting;
use App\Console\Commands\SyncDomainsFromResellerClubCommand;
use App\Services\UpcomingRenewalsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HostingExpiryReminderTest extends TestCase
{
    use RefreshDatabase;

    private function hostingWithDomain(string $domain, string $domainExpiry, string $hostingExpiry): Hosting
    {
        Domain::create([
            'tld' => $domain,
            'expiry_date' => Carbon::parse($domainExpiry),
        ]);

        return Hosting::create([
            'domain' => $domain,
            'expiry_date' => Carbon::parse($hostingExpiry),
        ]);
    }

    public function test_saving_a_new_domain_expiry_moves_the_hosting_with_it(): void
    {
        $hosting = $this->hostingWithDomain('portal-renewal.com', '2026-12-20', '2025-01-05');

        $hosting->domainLink->update(['expiry_date' => Carbon::parse('2027-12-20')]);

        $this->assertSame('2027-12-20', $hosting->fresh()->expiry_date->format('Y-m-d'));
    }

    public function test_a_domain_and_its_hosting_due_on_the_same_day_are_one_reminder_line(): void
    {
        $this->hostingWithDomain('same-day.com', '2027-01-05', '2027-01-05');

        $renewals = (new UpcomingRenewalsService)->getRenewals(tillDate: Carbon::parse('2027-02-01'));

        $this->assertCount(1, $renewals);
        $this->assertSame('Domain + Hosting', $renewals->first()['type']);
    }

    public function test_a_hosting_with_its_own_expiry_keeps_its_own_reminder(): void
    {
        $this->hostingWithDomain('own-date.com', '2027-09-02', '2027-01-05');

        $renewals = (new UpcomingRenewalsService)->getRenewals(tillDate: Carbon::parse('2027-02-01'));

        // The hosting is due inside the window, the domain is not.
        $this->assertCount(1, $renewals);
        $this->assertSame('Hosting', $renewals->first()['type']);
        $this->assertSame('own-date.com', $renewals->first()['domain']);
    }

    public function test_the_two_hourly_sync_repairs_a_hosting_that_drifted(): void
    {
        $hosting = $this->hostingWithDomain('backfill.com', '2027-12-20', '2025-01-05');

        $fixed = app(SyncDomainsFromResellerClubCommand::class)->alignHostingExpiry();

        $this->assertSame(1, $fixed);
        $this->assertSame('2027-12-20', $hosting->fresh()->expiry_date->format('Y-m-d'));
    }
}
