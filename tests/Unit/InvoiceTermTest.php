<?php

namespace Tests\Unit;

use App\Mcp\Tools\GenerateAssetInvoice;
use App\Mcp\Tools\GenerateServiceInvoice;
use App\Mcp\Tools\UpdateInvoice;
use App\Models\Client;
use App\Models\Domain;
use App\Models\Email;
use App\Models\Hosting;
use App\Models\HostingPackage;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Request;
use Tests\TestCase;

class InvoiceTermTest extends TestCase
{
    use RefreshDatabase;

    private function client(): Client
    {
        return Client::create(['billing_name' => 'Term Client', 'nickname' => 'TERM']);
    }

    public function test_job_itself_creates_an_advance_invoice_for_domain_and_hosting(): void
    {
        $client = $this->client();
        $package = HostingPackage::create(['storage' => 1000, 'price' => 1500]);

        $domain = Domain::create([
            'tld' => 'jobterm.com',
            'client_id' => $client->id,
            'expiry_date' => '2027-06-15',
        ]);
        $hosting = Hosting::create([
            'domain' => 'jobterm.com',
            'client_id' => $client->id,
            'package_id' => $package->id,
            'expiry_date' => '2027-06-15',
        ]);

        \App\Jobs\GenerateInvoice::dispatchSync([$domain, $hosting], '2026-06-15', [], null, [], 1);

        $invoice = Invoice::firstOrFail();

        $this->assertSame('2028-06-15', $invoice->items->firstWhere('itemable_type', Domain::class)->expiry_date->format('Y-m-d'));
        $this->assertSame('2028-06-15', $invoice->items->firstWhere('itemable_type', Hosting::class)->expiry_date->format('Y-m-d'));
        $this->assertEquals(config('pricing.domains.com') * 2, $invoice->items->firstWhere('itemable_type', Domain::class)->price);
        $this->assertEquals(1500, $invoice->items->firstWhere('itemable_type', Hosting::class)->price);
    }

    public function test_asset_invoice_shifts_domain_expiry_and_reprices_from_latest_config(): void
    {
        $client = $this->client();
        Domain::create([
            'tld' => 'termdomain.com',
            'client_id' => $client->id,
            'expiry_date' => '2027-06-15',
        ]);

        $result = (new GenerateAssetInvoice)->handle(new Request([
            'domain' => 'termdomain.com',
            'type' => 'domain',
            'invoice_date' => '2026-06-15',
            'term' => 1,
        ]));

        $payload = json_decode((string) $result->content(), true);
        $this->assertSame('success', $payload['status'], $payload['message'] ?? '');

        $item = Invoice::findOrFail($payload['invoice']['id'])->items()->firstOrFail();

        $this->assertSame('2028-06-15', $item->expiry_date->format('Y-m-d'));
        $this->assertEquals(config('pricing.domains.com') * 2, $item->price);
    }

    public function test_asset_invoice_multiplies_hosting_price_by_term(): void
    {
        $client = $this->client();
        $package = HostingPackage::create(['storage' => 1000, 'price' => 1500]);

        Hosting::create([
            'domain' => 'termhosting.com',
            'client_id' => $client->id,
            'package_id' => $package->id,
            'expiry_date' => '2027-06-15',
        ]);

        $result = (new GenerateAssetInvoice)->handle(new Request([
            'domain' => 'termhosting.com',
            'type' => 'hosting',
            'invoice_date' => '2026-06-15',
            'term' => 2,
        ]));

        $payload = json_decode((string) $result->content(), true);
        $this->assertSame('success', $payload['status'], $payload['message'] ?? '');

        $item = Invoice::findOrFail($payload['invoice']['id'])->items()->firstOrFail();

        $this->assertSame('2029-06-15', $item->expiry_date->format('Y-m-d'));
        $this->assertEquals(3000, $item->price);
    }

    public function test_asset_cart_shifts_domain_hosting_and_email_but_leaves_extras_alone(): void
    {
        $client = $this->client();
        $package = HostingPackage::create(['storage' => 1000, 'price' => 1500]);

        $domain = Domain::create([
            'tld' => 'cartterm.com',
            'client_id' => $client->id,
            'expiry_date' => '2027-06-15',
        ]);
        $hosting = Hosting::create([
            'domain' => 'cartterm.com',
            'client_id' => $client->id,
            'package_id' => $package->id,
            'expiry_date' => '2027-06-15',
        ]);
        $email = Email::create([
            'domain' => 'cartterm.com',
            'provider' => 'google',
            'client_id' => $client->id,
            'expiry_date' => '2027-06-15',
        ]);

        $result = (new GenerateAssetInvoice)->handle(new Request([
            'cart' => json_encode([
                ['type' => 'domain', 'domain' => 'cartterm.com'],
                ['type' => 'hosting', 'domain' => 'cartterm.com'],
                ['type' => 'email', 'domain' => 'cartterm.com'],
                ['type' => 'extra', 'line_title' => 'Setup fee', 'price' => 500],
            ]),
            'invoice_date' => '2026-06-15',
            'term' => 1,
        ]));

        $payload = json_decode((string) $result->content(), true);
        $this->assertSame('success', $payload['status'], $payload['message'] ?? '');

        $invoice = Invoice::findOrFail($payload['invoice']['id']);

        $this->assertSame('2028-06-15', $invoice->items->first(fn ($item) => $item->itemable_type === Domain::class && $item->itemable_id === $domain->id)->expiry_date->format('Y-m-d'));
        $this->assertSame('2028-06-15', $invoice->items->first(fn ($item) => $item->itemable_type === Hosting::class && $item->itemable_id === $hosting->id)->expiry_date->format('Y-m-d'));
        $this->assertSame('2028-06-15', $invoice->items->first(fn ($item) => $item->itemable_type === Email::class && $item->itemable_id === $email->id)->expiry_date->format('Y-m-d'));
        $this->assertEquals(500, $invoice->extras->first()->price);
    }

    public function test_service_invoice_shifts_email_expiry_and_reprices(): void
    {
        $client = $this->client();
        $email = Email::create([
            'domain' => 'serviceemail.com',
            'provider' => 'google',
            'client_id' => $client->id,
            'accounts_count' => 3,
            'expiry_date' => '2027-06-15',
        ]);

        $result = (new GenerateServiceInvoice)->handle(new Request([
            'client_id' => $client->id,
            'items' => json_encode([
                ['itemable_type' => 'email', 'itemable_id' => $email->id],
            ]),
            'date' => '2026-06-15',
            'term' => 1,
        ]));

        $payload = json_decode((string) $result->content(), true);
        $this->assertSame('success', $payload['status'], $payload['message'] ?? '');

        $item = Invoice::findOrFail($payload['invoice']['id'])->items()->firstOrFail();

        $this->assertSame('2028-06-15', $item->expiry_date->format('Y-m-d'));
        $this->assertEquals(config('pricing.workspace.price_per_account_per_year') * 3 * 2, $item->price);
    }

    public function test_service_invoice_shifts_expiry_and_reprices(): void
    {
        $client = $this->client();
        $domain = Domain::create([
            'tld' => 'serviceterm.com',
            'client_id' => $client->id,
            'expiry_date' => '2027-06-15',
        ]);

        $result = (new GenerateServiceInvoice)->handle(new Request([
            'client_id' => $client->id,
            'items' => json_encode([
                ['itemable_type' => 'domain', 'itemable_id' => $domain->id],
            ]),
            'date' => '2026-06-15',
            'term' => 1,
        ]));

        $payload = json_decode((string) $result->content(), true);
        $this->assertSame('success', $payload['status'], $payload['message'] ?? '');

        $item = Invoice::findOrFail($payload['invoice']['id'])->items()->firstOrFail();

        $this->assertSame('2028-06-15', $item->expiry_date->format('Y-m-d'));
        $this->assertEquals(config('pricing.domains.com') * 2, $item->price);
    }

    public function test_service_invoice_explicit_expiry_date_wins_over_term(): void
    {
        $client = $this->client();
        $domain = Domain::create([
            'tld' => 'explicitterm.com',
            'client_id' => $client->id,
            'expiry_date' => '2027-06-15',
        ]);

        $result = (new GenerateServiceInvoice)->handle(new Request([
            'client_id' => $client->id,
            'items' => json_encode([
                ['itemable_type' => 'domain', 'itemable_id' => $domain->id, 'expiry_date' => '2027-01-01'],
            ]),
            'date' => '2026-06-15',
            'term' => 1,
        ]));

        $payload = json_decode((string) $result->content(), true);
        $this->assertSame('success', $payload['status'], $payload['message'] ?? '');

        $item = Invoice::findOrFail($payload['invoice']['id'])->items()->firstOrFail();

        $this->assertSame('2027-01-01', $item->expiry_date->format('Y-m-d'));
    }

    public function test_update_invoice_shifts_domain_hosting_and_email_expiry_without_repricing(): void
    {
        $client = $this->client();
        $package = HostingPackage::create(['storage' => 1000, 'price' => 1500]);

        $domain = Domain::create([
            'tld' => 'updateterm.com',
            'client_id' => $client->id,
            'expiry_date' => '2027-06-15',
        ]);
        $hosting = Hosting::create([
            'domain' => 'updateterm.com',
            'client_id' => $client->id,
            'package_id' => $package->id,
            'expiry_date' => '2027-06-15',
        ]);
        $email = Email::create([
            'domain' => 'updateterm.com',
            'provider' => 'google',
            'client_id' => $client->id,
            'expiry_date' => '2027-06-15',
        ]);

        $invoice = Invoice::create([
            'invoice_no' => 'DH-TERM-1',
            'date' => '2026-06-15',
            'client_id' => $client->id,
        ]);

        $domainItem = InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'itemable_type' => Domain::class,
            'itemable_id' => $domain->id,
            'price' => 1000,
            'expiry_date' => '2027-06-15',
        ]);
        $hostingItem = InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'itemable_type' => Hosting::class,
            'itemable_id' => $hosting->id,
            'price' => 1500,
            'expiry_date' => '2027-06-15',
        ]);
        $emailItem = InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'itemable_type' => Email::class,
            'itemable_id' => $email->id,
            'price' => 3270,
            'expiry_date' => '2027-06-15',
        ]);

        $result = (new UpdateInvoice)->handle(new Request([
            'invoice_id' => $invoice->id,
            'term' => 1,
        ]));

        $payload = json_decode((string) $result->content(), true);
        $this->assertSame('success', $payload['status'], $payload['message'] ?? '');

        $domainItem->refresh();
        $hostingItem->refresh();
        $emailItem->refresh();

        $this->assertSame('2028-06-15', $domainItem->expiry_date->format('Y-m-d'));
        $this->assertSame('2028-06-15', $hostingItem->expiry_date->format('Y-m-d'));
        $this->assertSame('2028-06-15', $emailItem->expiry_date->format('Y-m-d'));
        $this->assertEquals(1000, $domainItem->price);
        $this->assertEquals(1500, $hostingItem->price);
    }

    public function test_update_invoice_leaves_explicit_expiry_date_alone_when_term_given(): void
    {
        $client = $this->client();
        $domain = Domain::create([
            'tld' => 'updateexplicit.com',
            'client_id' => $client->id,
            'expiry_date' => '2027-06-15',
        ]);

        $invoice = Invoice::create([
            'invoice_no' => 'DH-TERM-2',
            'date' => '2026-06-15',
            'client_id' => $client->id,
        ]);

        $item = InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'itemable_type' => Domain::class,
            'itemable_id' => $domain->id,
            'price' => 1000,
            'expiry_date' => '2027-06-15',
        ]);

        (new UpdateInvoice)->handle(new Request([
            'invoice_id' => $invoice->id,
            'term' => 1,
            'items' => [
                ['id' => $item->id, 'expiry_date' => '2027-01-01'],
            ],
        ]));

        $this->assertSame('2027-01-01', $item->refresh()->expiry_date->format('Y-m-d'));
    }

    public function test_update_invoice_rolls_back_every_write_when_one_item_fails(): void
    {
        $client = $this->client();
        $domain = Domain::create([
            'tld' => 'rollbackterm.com',
            'client_id' => $client->id,
            'expiry_date' => '2027-06-15',
        ]);

        $invoice = Invoice::create([
            'invoice_no' => 'DH-TERM-3',
            'date' => '2026-06-15',
            'client_id' => $client->id,
        ]);

        $first = InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'itemable_type' => Domain::class,
            'itemable_id' => $domain->id,
            'price' => 1000,
            'expiry_date' => '2027-06-15',
        ]);
        $second = InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'itemable_type' => Domain::class,
            'itemable_id' => $domain->id,
            'price' => 1000,
            'expiry_date' => '2027-06-15',
        ]);

        try {
            (new UpdateInvoice)->handle(new Request([
                'invoice_id' => $invoice->id,
                'status' => Invoice::STATUS_CLOSED,
                'items' => [
                    ['id' => $first->id, 'price' => 1500],
                    ['id' => $second->id, 'expiry_date' => 'not-a-date'],
                ],
            ]));

            $this->fail('An invalid expiry_date should have thrown.');
        } catch (\Throwable $e) {
            // Expected: the second item fails, so the transaction rolls back.
        }

        $this->assertSame(Invoice::STATUS_OPEN, $invoice->refresh()->status);
        $this->assertEquals(1000, $first->refresh()->price);
    }

    public function test_negative_term_is_rejected_without_creating_an_invoice(): void
    {
        $client = $this->client();
        Domain::create([
            'tld' => 'negativeterm.com',
            'client_id' => $client->id,
            'expiry_date' => '2027-06-15',
        ]);

        $result = (new GenerateAssetInvoice)->handle(new Request([
            'domain' => 'negativeterm.com',
            'type' => 'domain',
            'term' => -1,
        ]));

        $payload = json_decode((string) $result->content(), true);

        $this->assertSame('error', $payload['status']);
        $this->assertSame(0, Invoice::count());
    }

    public function test_service_invoice_defaults_same_financial_year_expiry_to_the_next_year_for_every_asset_type(): void
    {
        $client = $this->client();
        $package = HostingPackage::create(['storage' => 1000, 'price' => 1500]);

        // A FY 2026-27 renewal: every asset expires five days after the invoice date.
        $domain = Domain::create([
            'tld' => 'renewal.com',
            'client_id' => $client->id,
            'expiry_date' => '2026-11-20',
        ]);
        $hosting = Hosting::create([
            'domain' => 'renewal.com',
            'client_id' => $client->id,
            'package_id' => $package->id,
            'expiry_date' => '2026-11-20',
        ]);
        $email = Email::create([
            'domain' => 'renewal.com',
            'provider' => 'google',
            'client_id' => $client->id,
            'accounts_count' => 1,
            'expiry_date' => '2026-11-20',
        ]);

        $result = (new GenerateServiceInvoice)->handle(new Request([
            'client_id' => $client->id,
            'items' => json_encode([
                ['itemable_type' => 'domain', 'itemable_id' => $domain->id],
                ['itemable_type' => 'hosting', 'itemable_id' => $hosting->id],
                ['itemable_type' => 'email', 'itemable_id' => $email->id],
            ]),
            'date' => '2026-11-16',
        ]));

        $payload = json_decode((string) $result->content(), true);
        $this->assertSame('success', $payload['status'], $payload['message'] ?? '');

        $items = Invoice::findOrFail($payload['invoice']['id'])->items;

        // Only the year moves: 20-11-2026 becomes 20-11-2027 for domain, hosting and email.
        foreach ($items as $item) {
            $this->assertSame('2027-11-20', $item->expiry_date->format('Y-m-d'));
        }

        // The renewal still costs one year, not two.
        $domainItem = $items->firstWhere('itemable_type', Domain::class);
        $this->assertEquals(config('pricing.domains.com'), $domainItem->price);
    }

    public function test_asset_invoice_defaults_same_financial_year_expiry_to_the_next_year(): void
    {
        $client = $this->client();
        Domain::create([
            'tld' => 'assetrenewal.com',
            'client_id' => $client->id,
            'expiry_date' => '2026-11-20',
        ]);

        $result = (new GenerateAssetInvoice)->handle(new Request([
            'domain' => 'assetrenewal.com',
            'type' => 'domain',
            'invoice_date' => '2026-11-16',
        ]));

        $payload = json_decode((string) $result->content(), true);
        $this->assertSame('success', $payload['status'], $payload['message'] ?? '');

        $item = Invoice::findOrFail($payload['invoice']['id'])->items()->firstOrFail();

        $this->assertSame('2027-11-20', $item->expiry_date->format('Y-m-d'));
    }

    public function test_default_expiry_leaves_a_next_financial_year_expiry_alone(): void
    {
        $client = $this->client();
        $domain = Domain::create([
            'tld' => 'nextyear.com',
            'client_id' => $client->id,
            'expiry_date' => '2027-06-15',
        ]);

        $result = (new GenerateServiceInvoice)->handle(new Request([
            'client_id' => $client->id,
            'items' => json_encode([
                ['itemable_type' => 'domain', 'itemable_id' => $domain->id],
            ]),
            'date' => '2026-06-15',
        ]));

        $payload = json_decode((string) $result->content(), true);
        $this->assertSame('success', $payload['status'], $payload['message'] ?? '');

        $item = Invoice::findOrFail($payload['invoice']['id'])->items()->firstOrFail();

        $this->assertSame('2027-06-15', $item->expiry_date->format('Y-m-d'));
    }

    public function test_default_expiry_advances_an_already_expired_asset(): void
    {
        $client = $this->client();
        $domain = Domain::create([
            'tld' => 'expiredrenewal.com',
            'client_id' => $client->id,
            'expiry_date' => '2026-05-01',
        ]);

        $result = (new GenerateServiceInvoice)->handle(new Request([
            'client_id' => $client->id,
            'items' => json_encode([
                ['itemable_type' => 'domain', 'itemable_id' => $domain->id],
            ]),
            'date' => '2026-11-16',
        ]));

        $payload = json_decode((string) $result->content(), true);
        $this->assertSame('success', $payload['status'], $payload['message'] ?? '');

        $item = Invoice::findOrFail($payload['invoice']['id'])->items()->firstOrFail();

        $this->assertSame('2027-05-01', $item->expiry_date->format('Y-m-d'));
    }

    public function test_explicit_expiry_date_still_wins_over_the_default(): void
    {
        $client = $this->client();
        $domain = Domain::create([
            'tld' => 'explicitdefault.com',
            'client_id' => $client->id,
            'expiry_date' => '2026-11-20',
        ]);

        $result = (new GenerateServiceInvoice)->handle(new Request([
            'client_id' => $client->id,
            'items' => json_encode([
                ['itemable_type' => 'domain', 'itemable_id' => $domain->id, 'expiry_date' => '2026-12-31'],
            ]),
            'date' => '2026-11-16',
        ]));

        $payload = json_decode((string) $result->content(), true);
        $this->assertSame('success', $payload['status'], $payload['message'] ?? '');

        $item = Invoice::findOrFail($payload['invoice']['id'])->items()->firstOrFail();

        $this->assertSame('2026-12-31', $item->expiry_date->format('Y-m-d'));
    }

    public function test_service_invoice_rejects_an_asset_more_than_a_year_behind_without_creating_an_invoice(): void
    {
        $client = $this->client();
        $domain = Domain::create([
            'tld' => 'stale.com',
            'client_id' => $client->id,
            'expiry_date' => '2024-05-01',
        ]);

        $result = (new GenerateServiceInvoice)->handle(new Request([
            'client_id' => $client->id,
            'items' => json_encode([
                ['itemable_type' => 'domain', 'itemable_id' => $domain->id],
            ]),
            'date' => '2026-11-16',
        ]));

        $payload = json_decode((string) $result->content(), true);

        $this->assertSame('error', $payload['status']);
        $this->assertStringContainsString('Domain stale.com', $payload['message']);
        $this->assertStringContainsString('2024-05-01', $payload['message']);
        $this->assertStringContainsString('2026-11-16', $payload['message']);
        $this->assertStringContainsString('Set a current expiry date and invoice again', $payload['message']);
        $this->assertSame(0, Invoice::count());
    }

    public function test_asset_invoice_rejects_an_asset_more_than_a_year_behind_without_creating_an_invoice(): void
    {
        $client = $this->client();
        Domain::create([
            'tld' => 'staleasset.com',
            'client_id' => $client->id,
            'expiry_date' => '2024-05-01',
        ]);

        $result = (new GenerateAssetInvoice)->handle(new Request([
            'domain' => 'staleasset.com',
            'type' => 'domain',
            'invoice_date' => '2026-11-16',
        ]));

        $payload = json_decode((string) $result->content(), true);

        $this->assertSame('error', $payload['status']);
        $this->assertStringContainsString('Domain staleasset.com', $payload['message']);
        $this->assertStringContainsString('2024-05-01', $payload['message']);
        $this->assertStringContainsString('2026-11-16', $payload['message']);
        $this->assertSame(0, Invoice::count());
        $this->assertSame(0, InvoiceItem::count());
    }
}
