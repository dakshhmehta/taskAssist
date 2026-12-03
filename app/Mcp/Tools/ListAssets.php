<?php

namespace App\Mcp\Tools;

use App\Models\Domain;
use App\Models\Email;
use App\Models\Hosting;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class ListAssets extends Tool
{
    protected string $title = 'List Assets';

    public function description(): string
    {
        return 'Find domain, hosting, and email assets with their ids, client, and expiry date. Use it to learn an asset id before invoicing.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client_id' => $schema->integer()->description('Optional. Only return assets belonging to this client.'),
            'domain' => $schema->string()->description('Optional. Case-insensitive partial match on the domain name.'),
            'type' => $schema->string()->description('Optional. Restrict the result to one asset type: domain, hosting, or email.'),
        ];
    }

    public function handle(Request $request): Response
    {
        $clientId = $request->get('client_id') ?? null;
        $domain = $request->get('domain') ?? null;
        $type = strtolower($request->get('type') ?? '');

        if ($type !== '' && ! in_array($type, ['domain', 'hosting', 'email'], true)) {
            return Response::json([
                'status' => 'error',
                'message' => "Invalid type '{$type}'. Supported types are: domain, hosting, email.",
            ]);
        }

        $rows = collect();

        if ($type === '' || $type === 'domain') {
            $rows = $rows->merge(
                Domain::query()
                    ->when($clientId !== null, fn ($q) => $q->where('client_id', $clientId))
                    ->when($domain, fn ($q) => $q->where('tld', 'like', "%{$domain}%"))
                    ->with('client')
                    ->get()
                    ->map(fn (Domain $asset) => [
                        'id' => $asset->id,
                        'type' => 'domain',
                        'domain' => $asset->tld,
                        'client_id' => $asset->client_id,
                        'client' => $asset->client?->billing_name,
                        'expiry_date' => $asset->expiry_date?->format('Y-m-d'),
                    ])
            );
        }

        if ($type === '' || $type === 'hosting') {
            $rows = $rows->merge(
                Hosting::query()
                    ->when($clientId !== null, fn ($q) => $q->where('client_id', $clientId))
                    ->when($domain, fn ($q) => $q->where('domain', 'like', "%{$domain}%"))
                    ->with(['client', 'package'])
                    ->get()
                    ->map(fn (Hosting $asset) => [
                        'id' => $asset->id,
                        'type' => 'hosting',
                        'domain' => $asset->domain,
                        'client_id' => $asset->client_id,
                        'client' => $asset->client?->billing_name,
                        'expiry_date' => $asset->expiry_date?->format('Y-m-d'),
                        'package' => $asset->package?->storage_formatted,
                        'is_suspended' => $asset->is_suspended,
                        'is_terminated' => $asset->is_terminated,
                    ])
            );
        }

        if ($type === '' || $type === 'email') {
            $rows = $rows->merge(
                Email::query()
                    ->when($clientId !== null, fn ($q) => $q->where('client_id', $clientId))
                    ->when($domain, fn ($q) => $q->where('domain', 'like', "%{$domain}%"))
                    ->with('client')
                    ->get()
                    ->map(fn (Email $asset) => [
                        'id' => $asset->id,
                        'type' => 'email',
                        'domain' => $asset->domain,
                        'client_id' => $asset->client_id,
                        'client' => $asset->client?->billing_name,
                        'expiry_date' => $asset->expiry_date?->format('Y-m-d'),
                    ])
            );
        }

        return Response::json([
            'status' => 'success',
            'assets' => $rows->sortBy('domain')->values()->all(),
        ]);
    }
}
