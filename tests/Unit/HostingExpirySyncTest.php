<?php

namespace Tests\Unit;

use App\Models\Domain;
use App\Models\Hosting;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HostingExpirySyncTest extends TestCase
{
    use RefreshDatabase;

    private function hostingWithDomain(Carbon $domainExpiry, Carbon $hostingExpiry): Hosting
    {
        Domain::create([
            'tld' => 'example.com',
            'expiry_date' => $domainExpiry,
        ]);

        return Hosting::create([
            'domain' => 'example.com',
            'expiry_date' => $hostingExpiry,
        ]);
    }

    public function test_sync_copies_the_domain_expiry_onto_the_hosting(): void
    {
        $hosting = $this->hostingWithDomain(
            Carbon::parse('2027-09-02'),
            Carbon::parse('2027-01-05')
        );

        $this->assertTrue($hosting->sync());

        $this->assertSame('2027-09-02', $hosting->fresh()->expiry_date->format('Y-m-d'));
    }

    public function test_sync_does_nothing_when_the_hosting_has_no_domain(): void
    {
        $hosting = Hosting::create([
            'domain' => 'hosting-only.com',
            'expiry_date' => Carbon::parse('2027-01-05'),
        ]);

        $this->assertFalse($hosting->sync());

        $this->assertSame('2027-01-05', $hosting->fresh()->expiry_date->format('Y-m-d'));
    }

    public function test_align_prefers_the_domain_expiry_over_the_provider_fallback(): void
    {
        $hosting = $this->hostingWithDomain(
            Carbon::parse('2027-09-02'),
            Carbon::parse('2027-01-05')
        );

        $hosting->alignExpiryWithDomain(Carbon::parse('2027-10-14'));

        $this->assertSame('2027-09-02', $hosting->expiry_date->format('Y-m-d'));
    }

    public function test_align_uses_the_provider_fallback_when_there_is_no_domain(): void
    {
        $hosting = Hosting::create([
            'domain' => 'hosting-only.com',
            'expiry_date' => Carbon::parse('2027-01-05'),
        ]);

        $hosting->alignExpiryWithDomain(Carbon::parse('2027-10-14'));

        $this->assertSame('2027-10-14', $hosting->expiry_date->format('Y-m-d'));
    }

    public function test_align_keeps_the_current_expiry_when_there_is_no_domain_and_no_fallback(): void
    {
        $hosting = Hosting::create([
            'domain' => 'hosting-only.com',
            'expiry_date' => Carbon::parse('2027-01-05'),
        ]);

        $hosting->alignExpiryWithDomain();

        $this->assertSame('2027-01-05', $hosting->fresh()->expiry_date->format('Y-m-d'));
    }
}
