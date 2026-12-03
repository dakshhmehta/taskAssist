<?php

namespace App\Mcp\Tools;

use App\Jobs\GenerateInvoice as GenerateInvoiceJob;
use App\Models\Client;
use App\Models\Domain;
use App\Models\Email;
use App\Models\Hosting;
use App\Models\Invoice;
use Carbon\Carbon;
use Generator;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class GenerateAssetInvoice extends Tool
{
    protected string $title = 'Generate Invoice';

    /**
     * A description of the tool.
     */
    public function description(): string
    {
        return 'Generate a DH invoice for a specific domain, hosting, or email asset — or for a cart of multiple assets and extra line items billed together.';
    }

    /**
     * The input schema of the tool.
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'domain' => $schema->string()->description('The domain name to generate the invoice for. Required unless cart is provided.'),
            'type' => $schema->string()->description('The type of asset (domain, hosting, email). Defaults to domain if not specified.'),
            'cart' => $schema->string()->description('Optional. JSON array invoiced together. Asset entry: {"type":"domain|hosting|email","domain":"example.com","discount_value":0,"expiry_date":"2027-11-20"}. Extra entry: {"type":"extra","line_title":"...","price":500,"discount_value":0,"line_description":"...","line_duration":"..."}.'),
            'footnote' => $schema->string()->description('Optional. Custom footnote text stored on the invoice.'),
            'invoice_date' => $schema->string()->description('Optional. The date for the invoice (Y-m-d). Defaults to today.'),
            'client_id' => $schema->integer()->description('Optional. The ID of the client to assign to the asset if not already assigned.'),
            'term' => $schema->integer()->description('Optional. Years to advance the line expiry on domain, hosting and email items (0 or more, default 0). Domain and email lines are re-priced from the shifted expiry and hosting prices are multiplied by the term.'),
        ];
    }

    /**
     * Execute the tool call.
     */
    public function handle(Request $request): Response|Generator
    {
        $cartJson = $request->get('cart') ?? null;
        $footnote = $request->get('footnote') ?? null;
        $invoiceDate = $request->get('invoice_date') ?? null;
        $clientIdInput = $request->get('client_id') ?? null;
        $term = (int) ($request->get('term') ?? 0);

        if ($term < 0) {
            return Response::json([
                'status' => 'error',
                'message' => 'term must be zero or a positive number of years.',
            ]);
        }

        if ($cartJson) {
            return $this->handleCart($cartJson, $footnote, $invoiceDate, $clientIdInput, $term);
        }

        $domainName = $request->get('domain') ?? null;

        if (! $domainName) {
            return Response::json([
                'status' => 'error',
                'message' => 'Either domain or cart must be provided.',
            ]);
        }

        $type = strtolower($request->get('type') ?? 'domain');

        if (! in_array($type, ['domain', 'hosting', 'email'], true)) {
            return Response::json([
                'status' => 'error',
                'message' => "Invalid type '{$type}'. Supported types are: domain, hosting, email.",
            ]);
        }

        $model = $this->resolveAsset($type, $domainName);

        if (! $model) {
            return Response::json([
                'status' => 'error',
                'message' => "Asset of type '{$type}' with domain '{$domainName}' not found.",
            ]);
        }

        if ($model instanceof Hosting && ($model->is_suspended || $model->is_terminated)) {
            $state = $model->is_terminated ? 'terminated' : 'suspended';

            return Response::json([
                'status' => 'error',
                'message' => "Asset '{$domainName}' (hosting) is {$state} and cannot be invoiced.",
            ]);
        }

        $warning = $this->assignClient($model, $domainName, $clientIdInput);

        if (is_string($warning) && str_starts_with($warning, 'error:')) {
            return Response::json([
                'status' => 'error',
                'message' => substr($warning, 6),
            ]);
        }

        if (! $model->client_id) {
            return Response::json([
                'status' => 'error',
                'message' => "Asset '{$domainName}' ({$type}) does not have a client assigned. Cannot generate invoice.",
            ]);
        }

        try {
            // Start with the resolved asset; domain type additionally bundles related assets.
            $items = [$model];

            // If we adding domain, and has hosting, include hosting as well
            if ($type === 'domain') {
                $hosting = Hosting::where('domain', $domainName)->first();
                if ($hosting) {
                    $items[] = $hosting;
                }

                // Check for email as well
                $email = Email::where('domain', $domainName)->first();
                if ($email) {
                    $items[] = $email;
                }
            }

            // Dispatch the job synchronously to get immediate results
            GenerateInvoiceJob::dispatchSync($items, $invoiceDate, [], $footnote, [], $term);

            // Fetch the newly created invoice for this asset
            $lastInvoice = $model->getLastInvoice();

            $response = [
                'status' => 'success',
                'message' => "Invoice generated successfully for '{$domainName}' ({$type}).".($warning ? " Warning: {$warning}" : ''),
                'invoice' => $lastInvoice ? [
                    'id' => $lastInvoice->id,
                    'invoice_no' => $lastInvoice->invoice_no,
                    'type' => $lastInvoice->type,
                    'lut_no' => $lastInvoice->lut_no,
                    'date' => $lastInvoice->date->format('Y-m-d'),
                    'client' => $lastInvoice->client?->name,
                    'total' => $lastInvoice->total,
                ] : null,
                'lines' => $this->invoiceLines($lastInvoice),
            ];

            if ($warning) {
                $response['warning'] = $warning;
            }

            return Response::json($response);
        } catch (\Exception $e) {
            return Response::json([
                'status' => 'error',
                'message' => 'Failed to generate invoice: '.$e->getMessage(),
            ]);
        }
    }

    /**
     * Handle a multi-entry cart billed together on one DH invoice.
     */
    protected function handleCart(string $cartJson, ?string $footnote, ?string $invoiceDate, mixed $clientIdInput, int $term = 0): Response|Generator
    {
        $entries = json_decode($cartJson, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return Response::json([
                'status' => 'error',
                'message' => 'Invalid cart JSON: '.json_last_error_msg(),
            ]);
        }

        if (! is_array($entries) || empty($entries)) {
            return Response::json([
                'status' => 'error',
                'message' => 'Cart must be a non-empty JSON array.',
            ]);
        }

        $items = [];
        $itemDiscounts = [];
        $itemExpiries = [];
        $extras = [];
        $clientId = null;
        $labels = [];

        foreach ($entries as $index => $entry) {
            if (! is_array($entry)) {
                return Response::json([
                    'status' => 'error',
                    'message' => "Cart entry #{$index} must be an object.",
                ]);
            }

            $type = strtolower($entry['type'] ?? '');

            if ($type === 'extra') {
                if (empty($entry['line_title'])) {
                    return Response::json([
                        'status' => 'error',
                        'message' => "Cart entry #{$index}: line_title is required for extra entries.",
                    ]);
                }

                $extras[] = [
                    'line_title' => $entry['line_title'],
                    'line_description' => $entry['line_description'] ?? '',
                    'line_duration' => $entry['line_duration'] ?? '',
                    'price' => $entry['price'] ?? 0,
                    'discount_value' => $entry['discount_value'] ?? 0,
                ];
                $labels[] = $entry['line_title'];

                continue;
            }

            if (! in_array($type, ['domain', 'hosting', 'email'], true)) {
                return Response::json([
                    'status' => 'error',
                    'message' => "Cart entry #{$index}: Invalid type '{$type}'. Use domain, hosting, email, or extra.",
                ]);
            }

            $entryDomain = $entry['domain'] ?? null;

            if (! $entryDomain) {
                return Response::json([
                    'status' => 'error',
                    'message' => "Cart entry #{$index}: domain is required for asset entries.",
                ]);
            }

            $model = $this->resolveAsset($type, $entryDomain);

            if (! $model) {
                return Response::json([
                    'status' => 'error',
                    'message' => "Cart entry #{$index}: Asset of type '{$type}' with domain '{$entryDomain}' not found.",
                ]);
            }

            if ($model instanceof Hosting && ($model->is_suspended || $model->is_terminated)) {
                $state = $model->is_terminated ? 'terminated' : 'suspended';

                return Response::json([
                    'status' => 'error',
                    'message' => "Cart entry #{$index}: hosting '{$entryDomain}' is {$state} and cannot be invoiced.",
                ]);
            }

            $clientError = $this->assignClient($model, $entryDomain, $clientIdInput);

            if (is_string($clientError) && str_starts_with($clientError, 'error:')) {
                return Response::json([
                    'status' => 'error',
                    'message' => "Cart entry #{$index}: ".substr($clientError, 6),
                ]);
            }

            if (! $model->client_id) {
                return Response::json([
                    'status' => 'error',
                    'message' => "Cart entry #{$index}: Asset '{$entryDomain}' ({$type}) does not have a client assigned. Provide client_id.",
                ]);
            }

            if ($clientId === null) {
                $clientId = $model->client_id;
            } elseif ($model->client_id !== $clientId) {
                return Response::json([
                    'status' => 'error',
                    'message' => "Cart entry #{$index}: Asset '{$entryDomain}' belongs to client ID {$model->client_id}, but the cart is for client ID {$clientId}. All cart assets must belong to the same client.",
                ]);
            }

            $itemDiscounts[count($items)] = $entry['discount_value'] ?? 0;

            if (! empty($entry['expiry_date'])) {
                try {
                    $itemExpiries[count($items)] = Carbon::parse($entry['expiry_date'])->startOfDay();
                } catch (\Exception $e) {
                    return Response::json([
                        'status' => 'error',
                        'message' => "Cart entry #{$index}: invalid expiry_date '{$entry['expiry_date']}'. Use Y-m-d.",
                    ]);
                }
            }

            $items[] = $model;
            $labels[] = "{$entryDomain} ({$type})";
        }

        if (empty($items) && empty($extras)) {
            return Response::json([
                'status' => 'error',
                'message' => 'Cart must contain at least one asset or extra entry.',
            ]);
        }

        if (empty($items) && $clientIdInput === null) {
            return Response::json([
                'status' => 'error',
                'message' => 'A cart with only extras requires client_id.',
            ]);
        }

        try {
            if (! empty($items)) {
                GenerateInvoiceJob::dispatchSync($items, $invoiceDate, $extras, $footnote, $itemDiscounts, $term, $itemExpiries);
                $lastInvoice = $items[0]->getLastInvoice();
            } else {
                $client = Client::find($clientIdInput);

                if (! $client) {
                    return Response::json([
                        'status' => 'error',
                        'message' => "Client with ID {$clientIdInput} does not exist.",
                    ]);
                }

                $lastInvoice = \App\Models\Invoice::create([
                    'invoice_no' => \App\Models\Invoice::nextInvoiceNumber('DH-', $invoiceDate),
                    'date' => $invoiceDate ?? now(),
                    'client_id' => $client->id,
                ]);

                foreach ($extras as $extra) {
                    \App\Models\InvoiceExtra::create(array_merge(['invoice_id' => $lastInvoice->id], $extra));
                }

                if ($footnote) {
                    $lastInvoice->footnote = $footnote;
                    $lastInvoice->save();
                }
            }

            return Response::json([
                'status' => 'success',
                'message' => 'Cart invoice generated successfully for: '.implode(', ', $labels).'.',
                'invoice' => $lastInvoice ? [
                    'id' => $lastInvoice->id,
                    'invoice_no' => $lastInvoice->invoice_no,
                    'type' => $lastInvoice->type,
                    'lut_no' => $lastInvoice->lut_no,
                    'date' => $lastInvoice->date->format('Y-m-d'),
                    'client' => $lastInvoice->client?->name,
                    'total' => $lastInvoice->total,
                ] : null,
                'lines' => $this->invoiceLines($lastInvoice),
            ]);
        } catch (\Exception $e) {
            return Response::json([
                'status' => 'error',
                'message' => 'Failed to generate cart invoice: '.$e->getMessage(),
            ]);
        }
    }

    protected function invoiceLines(?Invoice $invoice): array
    {
        if (! $invoice) {
            return [];
        }

        return $invoice->items->map(function ($line) {
            $itemable = $line->itemable;

            return [
                'itemable_type' => strtolower(class_basename($line->itemable_type)),
                'itemable_id' => $line->itemable_id,
                'domain' => $itemable instanceof Domain ? $itemable->tld : $itemable?->domain,
                'expiry_date' => $line->expiry_date?->format('Y-m-d'),
                'price' => $line->price,
            ];
        })->all();
    }

    protected function resolveAsset(string $type, string $domainName): mixed
    {
        return match ($type) {
            'domain' => Domain::where('tld', $domainName)->first(),
            'hosting' => Hosting::where('domain', $domainName)->first(),
            'email' => Email::where('domain', $domainName)->first(),
            default => null,
        };
    }

    /**
     * Assign the client to an unassigned asset. Returns a warning string,
     * an "error:..." string, or null.
     */
    protected function assignClient(mixed $model, string $domainName, mixed $clientIdInput): ?string
    {
        if ($clientIdInput === null) {
            return null;
        }

        if (! $model->client_id) {
            if (! Client::where('id', $clientIdInput)->exists()) {
                return "error:Client with ID {$clientIdInput} does not exist.";
            }
            $model->client_id = $clientIdInput;
            $model->save();

            return null;
        }

        return "Asset '{$domainName}' already has a client assigned (ID: {$model->client_id}). The provided client_id '{$clientIdInput}' was not saved.";
    }
}
