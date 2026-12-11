<?php

namespace App\Console\Commands;

use App\Models\Domain;
use App\Models\Email;
use App\Models\Hosting;
use App\Models\HostingPackage;
use App\Models\Site;
use App\ResellerClub;
use App\WHM;
use Carbon\Carbon;
use Illuminate\Console\Command;

class SyncDomainsFromResellerClubCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:sync-rc';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Synchronize resellerclub data';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        // Local repair first: it needs no network and cleans rows that drifted
        // before the domain save hook existed.
        $this->alignHostingExpiry();

        // Domains
        $this->getDomains();
        $this->getDomains('new');

        // Get Gsuite
        $this->getGsuites();

        // // Hostings
        $this->getLinuxHostingsIN();
        $this->getLinuxHostingsUS();

        $this->getWHMHostings('romin');
        $this->getWHMHostings('dristal');
    }

    /**
     * Copy each hosting expiry from its linked domain. A domain save already
     * does this; the sweep catches rows written before that hook existed or
     * written by a bulk query that fires no model events. Returns how many
     * hostings it corrected.
     */
    public function alignHostingExpiry(): int
    {
        $changed = 0;

        Hosting::query()
            ->whereNotNull('expiry_date')
            ->with('domainLink')
            ->chunkById(200, function ($hostings) use (&$changed) {
                foreach ($hostings as $hosting) {
                    $domainExpiry = $hosting->domainLink?->expiry_date;

                    if (! $domainExpiry || $hosting->expiry_date->equalTo($domainExpiry)) {
                        continue;
                    }

                    $hosting->expiry_date = $domainExpiry;
                    $hosting->save();

                    $changed++;
                }
            });

        return $changed;
    }

    public function getGSuites()
    {
        $accounts = ResellerClub::getGSuites();

        $tableHeader = ['Domain', 'Expiry Date', '# of Accounts'];
        $tableData = [];

        for ($i = 1; $i <= $accounts['recsonpage']; $i++) {
            // Update in database
            $email = Email::firstOrCreate([
                'domain' => $accounts[$i]['entity.description'],
                'provider' => 'gappsin',
            ]);
            $email->accounts_count = $accounts[$i]['accounts_count'];
            $email->expiry_date = date('Y-m-d H:i:s', $accounts[$i]['orders.endtime']);
            $email->save();

            $tableData[] = [$email->domain, $email->expiry_date->format('d-m-Y'), $email->accounts_count];
        }

        $this->table($tableHeader, $tableData);
    }

    public function getDomains($mode = 'expiring', ?array $domains = null)
    {
        // The rows come from ResellerClub in a real run, and are handed in by a
        // test that must not touch the network.
        $domains ??= ResellerClub::getDomains($mode);

        if (is_string($domains)) {
            $this->error($domains);
        }

        $domainTableHeader = ['Domain', 'Expiry Date'];

        $_tlds = [];

        $domainTableData = [];
        for ($i = 1; $i <= $domains['recsonpage']; $i++) {
            // Update in database
            $domain = Domain::firstOrCreate([
                'tld' => $domains[$i]['entity.description'],
            ]);
            $domain->expiry_date = date('Y-m-d H:i:s', $domains[$i]['orders.endtime']);

            // The portal still lists it, so an archive made by hand ends here.
            $domain->unarchiveOnSync();

            $domain->save();

            if ($domain->hosting) {
                $domain->hosting->sync();
            }

            $_tlds[] = $domain->tld;

            $domainTableData[] = [$domain->tld, $domain->expiry_date->format('d-m-Y')];
        }

        $this->info('Domains - ' . $mode);
        $this->table($domainTableHeader, $domainTableData);

        $domains = Domain::whereNotIn('tld', $_tlds)
            ->excludeIgnored()
            ->get();

        $domainTableData = [];

        foreach ($domains as &$domain) {
            try {
                $domain->sync();

                $domain->unarchive();

                $domainTableData[] = [$domain->tld, $domain->expiry_date->format('d-m-Y')];
            } catch (\Exception $e) {
                $domain->ignore();
                $this->error('Unable to sync domain ' . $domain->tld);
            }
        }

        $this->info('Domains - Renewed');
        $this->table($domainTableHeader, $domainTableData);
    }

    public function getWHMHostings($server)
    {
        $whm = new WHM();
        $whm->server($server);

        $hostings = $whm->listAccounts();

        if (is_string($hostings)) {
            $this->error($hostings);
        }

        $hostingTableHeader = ['Domain', 'Expiry Date'];

        $hostingTableData = [];
        for ($i = 0; $i < count($hostings); $i++) {
            $hosting = Hosting::firstOrCreate([
                'domain' => $hostings[$i]['domain'],
            ]);

            // Domain expiry wins; the provider's own dates are only a fallback
            // for hostings that have no domain record.
            $hosting->alignExpiryWithDomain(
                $hosting->expiry_date ?: Carbon::parse($hostings[$i]['startdate'])->setYear(date('Y'))
            );
            if ($hostings[$i]['suspended'] == 1) {
                $hosting->suspended_at = now();
            } else {
                $hosting->suspended_at = null;
            }
            if (($hostings[$i]['terminated'] ?? 0) == 1) {
                $hosting->terminated_at = now();
            } else {
                $hosting->terminated_at = null;
            }

            $hosting->package_id = $this->getHostingPackage($hostings[$i]);
            $hosting->server = $server;

            $hosting->client_id = $hosting->getLastInvoice()?->client_id;

            // Seen on the server, so an archive made by hand ends here.
            $hosting->unarchiveOnSync();

            $hosting->save();

            Site::firstOrCreate(['domain' => 'https://' . $hosting->domain]);

            $hostingTableData[] = [$hosting->domain, $hosting->expiry_date];
        }

        $this->info('Linux Hostings - ' . $server);
        $this->table($hostingTableHeader, $hostingTableData);
    }

    public function getHostingPackage($hosting)
    {
        $storage = str_replace('M', '', $hosting['disklimit']);

        $storage = (($storage == 'unlimited') ? -1 : $storage);

        $package = HostingPackage::where('storage', $storage)->first();

        if (! $package) {
            $package = HostingPackage::create([
                'storage' => $storage,
                'price' => 0,
            ]);
        }

        $package->emails = (($hosting['maxpop'] == 'unlimited') ? -1 : $hosting['maxpop']);
        $package->save();

        return $package->id;
    }

    public function getLinuxHostingsIN(?array $hostings = null)
    {
        $hostings ??= ResellerClub::getHostings('in');

        if (is_string($hostings)) {
            $this->error($hostings);
        }

        $hostingTableHeader = ['Domain', 'Expiry Date'];

        $hostingTableData = [];
        for ($i = 1; $i <= $hostings['recsonpage']; $i++) {
            $hosting = Hosting::firstOrCreate([
                'domain' => $hostings[$i]['entity.description'],
            ]);
            // Keep the hosting expiry equal to the domain expiry; the RC hosting
            // order date only applies when the domain has no record here.
            $hosting->alignExpiryWithDomain(date('Y-m-d H:i:s', $hostings[$i]['orders.endtime']));
            $hosting->server = 'rc-in-linux';

            $hosting->client_id = $hosting->getLastInvoice()?->client_id;

            // Seen in the portal, so an archive made by hand ends here.
            $hosting->unarchiveOnSync();

            $hosting->save();

            $hostingTableData[] = [$hostings[$i]['entity.description'], optional($hosting->expiry_date)->format('d-m-Y')];
        }

        $this->info('Linux Hostings - India');
        $this->table($hostingTableHeader, $hostingTableData);
    }

    public function getLinuxHostingsUS(?array $hostings = null)
    {
        $hostings ??= ResellerClub::getHostings('us');

        if (is_string($hostings)) {
            $this->error($hostings);
        }

        $hostingTableHeader = ['Domain', 'Expiry Date'];

        $hostingTableData = [];
        for ($i = 1; $i <= $hostings['recsonpage']; $i++) {
            $hosting = Hosting::firstOrCreate([
                'domain' => $hostings[$i]['entity.description'],
            ]);
            // Keep the hosting expiry equal to the domain expiry; the RC hosting
            // order date only applies when the domain has no record here.
            $hosting->alignExpiryWithDomain(date('Y-m-d H:i:s', $hostings[$i]['orders.endtime']));
            $hosting->server = 'rc-us-linux';

            $hosting->client_id = $hosting->getLastInvoice()?->client_id;

            // Seen in the portal, so an archive made by hand ends here.
            $hosting->unarchiveOnSync();

            $hosting->save();

            $hostingTableData[] = [$hostings[$i]['entity.description'], optional($hosting->expiry_date)->format('d-m-Y')];
        }

        $this->info('Linux Hostings - US');
        $this->table($hostingTableHeader, $hostingTableData);
    }
}
