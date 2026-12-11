<?php

namespace Tests\Feature;

use App\Filament\Resources\DomainResource\Pages\EditDomain;
use App\Filament\Resources\HostingResource\Pages\ViewHosting;
use App\Console\Commands\SyncDomainsFromResellerClubCommand;
use App\Models\Domain;
use App\Models\Hosting;
use App\Models\User;
use App\Services\UpcomingRenewalsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Console\OutputStyle;
use Livewire\Livewire;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\TestCase;

class ArchiveAssetTest extends TestCase
{
    use RefreshDatabase;

    private function hosting(string $domain, string $expiry = '2027-01-05'): Hosting
    {
        return Hosting::create([
            'domain' => $domain,
            'expiry_date' => Carbon::parse($expiry),
        ]);
    }

    private function domain(string $tld, string $expiry = '2027-01-05'): Domain
    {
        return Domain::create([
            'tld' => $tld,
            'expiry_date' => Carbon::parse($expiry),
        ]);
    }

    /**
     * The command writes its tables to the console, which a unit-style call has
     * no console for, so give it a quiet one.
     */
    private function syncCommand(): SyncDomainsFromResellerClubCommand
    {
        $command = app(SyncDomainsFromResellerClubCommand::class);
        $command->setOutput(new OutputStyle(new ArrayInput([]), new NullOutput()));

        return $command;
    }

    public function test_archiving_a_hosting_keeps_the_remark_and_drops_it_from_reminders(): void
    {
        $hosting = $this->hosting('archive-me.com');

        $this->assertContains(
            'archive-me.com',
            (new UpcomingRenewalsService)->getRenewals(tillDate: Carbon::parse('2027-02-01'))->pluck('domain')
        );

        $hosting->archive('Client moved to a new host');

        $hosting = $hosting->fresh();

        $this->assertTrue($hosting->isArchived());
        $this->assertSame('Client moved to a new host', $hosting->ignored_remark);

        $this->assertNotContains(
            'archive-me.com',
            (new UpcomingRenewalsService)->getRenewals(tillDate: Carbon::parse('2027-02-01'))->pluck('domain')
        );
    }

    public function test_archiving_a_domain_keeps_the_remark(): void
    {
        $domain = $this->domain('archived-domain.com');

        $domain->archive('Not renewing, client closed the business');

        $this->assertTrue($domain->fresh()->isArchived());
        $this->assertSame(
            'Not renewing, client closed the business',
            $domain->fresh()->ignored_remark
        );
    }

    public function test_unarchiving_returns_the_record_and_clears_the_remark(): void
    {
        $domain = $this->domain('returns.com');
        $domain->archive('Parked');

        $domain->unarchive();

        $domain = $domain->fresh();

        $this->assertFalse($domain->isArchived());
        $this->assertNull($domain->ignored_remark);
    }

    public function test_a_record_seen_by_the_sync_clears_its_archive_on_the_sync_save(): void
    {
        $domain = $this->domain('back-in-portal.com');
        $domain->archive('Thought it was gone');

        // The sync sets the attributes and saves once itself, so nothing is
        // written until that save happens.
        $this->assertTrue($domain->unarchiveOnSync());
        $this->assertTrue($domain->fresh()->isArchived());

        $domain->save();

        $this->assertFalse($domain->fresh()->isArchived());
        $this->assertNull($domain->fresh()->ignored_remark);
    }

    public function test_a_live_record_costs_the_sync_no_extra_save(): void
    {
        $hosting = $this->hosting('still-live.com');

        $this->assertFalse($hosting->unarchiveOnSync());
    }

    public function test_a_domain_seen_by_the_sync_job_is_unarchived(): void
    {
        $domain = $this->domain('syncs-back.com', '2026-06-01');
        $domain->archive('Client seemed to have left');

        $this->syncCommand()->getDomains('expiring', [
            'recsonpage' => 1,
            1 => [
                'entity.description' => 'syncs-back.com',
                'orders.endtime' => Carbon::parse('2027-06-01')->timestamp,
            ],
        ]);

        $domain = $domain->fresh();

        $this->assertFalse($domain->isArchived());
        $this->assertNull($domain->ignored_remark);
        $this->assertSame('2027-06-01', $domain->expiry_date->format('Y-m-d'));
    }

    public function test_a_hosting_seen_by_the_sync_job_is_unarchived(): void
    {
        $hosting = $this->hosting('hosted-again.com');
        $hosting->archive('Thought the site was closed');

        $this->syncCommand()->getLinuxHostingsIN([
            'recsonpage' => 1,
            1 => [
                'entity.description' => 'hosted-again.com',
                'orders.endtime' => Carbon::parse('2027-03-01')->timestamp,
            ],
        ]);

        $hosting = $hosting->fresh();

        $this->assertFalse($hosting->isArchived());
        $this->assertNull($hosting->ignored_remark);
    }

    public function test_the_hosting_view_page_archives_with_a_remark_and_offers_unarchive(): void
    {
        $this->actingAs(User::factory()->create(['id' => 1]));
        $hosting = $this->hosting('view-page.com');

        Livewire::test(ViewHosting::class, ['record' => $hosting->getKey()])
            ->assertActionVisible('archive')
            ->assertActionHidden('unarchive')
            ->callAction('archive', data: ['remark' => 'Duplicate record'])
            ->assertHasNoActionErrors();

        $hosting = $hosting->fresh();

        $this->assertTrue($hosting->isArchived());
        $this->assertSame('Duplicate record', $hosting->ignored_remark);

        Livewire::test(ViewHosting::class, ['record' => $hosting->getKey()])
            ->assertActionHidden('archive')
            ->assertActionVisible('unarchive')
            ->callAction('unarchive');

        $this->assertFalse($hosting->fresh()->isArchived());
    }

    public function test_the_archive_action_will_not_save_without_a_remark(): void
    {
        $this->actingAs(User::factory()->create(['id' => 1]));
        $hosting = $this->hosting('no-remark.com');

        Livewire::test(ViewHosting::class, ['record' => $hosting->getKey()])
            ->callAction('archive', data: ['remark' => ''])
            ->assertHasActionErrors(['remark' => 'required']);

        $this->assertFalse($hosting->fresh()->isArchived());
    }

    public function test_the_domain_screen_archives_and_unarchives_with_a_remark(): void
    {
        $this->actingAs(User::factory()->create(['id' => 1]));
        $domain = $this->domain('domain-screen.com');

        Livewire::test(EditDomain::class, ['record' => $domain->getKey()])
            ->assertActionVisible('archive')
            ->callAction('archive', data: ['remark' => 'Client asked to hold'])
            ->assertHasNoActionErrors();

        $this->assertSame('Client asked to hold', $domain->fresh()->ignored_remark);

        Livewire::test(EditDomain::class, ['record' => $domain->getKey()])
            ->assertActionVisible('unarchive')
            ->callAction('unarchive');

        $this->assertFalse($domain->fresh()->isArchived());
    }
}
