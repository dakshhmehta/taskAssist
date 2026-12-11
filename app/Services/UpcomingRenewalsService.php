<?php

namespace App\Services;

use App\Models\Domain;
use App\Models\Email;
use App\Models\Hosting;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class UpcomingRenewalsService
{
    public function getRenewals(?string $domainFilter = null, Carbon|string|null $tillDate = null): Collection
    {
        $today = now()->startOfDay();
        $tillDate = $this->resolveTillDate($tillDate);

        $domains = $this->getDomains($domainFilter, $tillDate, $today);
        $domainIndex = $domains->keyBy(fn (array $renewal) => $this->renewalKey($renewal));

        // A hosting whose expiry matches its domain is the same renewal: keep one
        // line and label it, instead of reminding twice for the same date.
        $mergedIntoDomain = [];

        $hostings = $this->getHostings($domainFilter, $tillDate, $today)
            ->reject(function (array $hosting) use ($domainIndex, &$mergedIntoDomain) {
                $key = $this->renewalKey($hosting);

                if (! $domainIndex->has($key)) {
                    return false;
                }

                $mergedIntoDomain[$key] = true;

                return true;
            });

        $domains = $domains->map(function (array $renewal) use ($mergedIntoDomain) {
            if (isset($mergedIntoDomain[$this->renewalKey($renewal)])) {
                $renewal['type'] = 'Domain + Hosting';
            }

            return $renewal;
        });

        return collect()
            ->merge($domains)
            ->merge($hostings)
            ->merge($this->getEmails($domainFilter, $tillDate, $today))
            ->sortBy([
                ['is_expired', 'desc'],
                ['expiry_date', 'asc'],
                ['domain', 'asc'],
            ])
            ->values();
    }

    /**
     * Identifies one renewal: the domain and the day it expires.
     */
    protected function renewalKey(array $renewal): string
    {
        return $renewal['domain'].'|'.substr($renewal['expiry_date'], 0, 10);
    }

    protected function resolveTillDate(Carbon|string|null $tillDate): Carbon
    {
        if ($tillDate instanceof Carbon) {
            return $tillDate->copy()->endOfDay();
        }

        if (is_string($tillDate) && $tillDate !== '') {
            return Carbon::parse($tillDate)->endOfDay();
        }

        return now()->addDays(7)->endOfDay();
    }

    protected function getDomains(?string $domainFilter, Carbon $tillDate, Carbon $today): Collection
    {
        $query = Domain::query()
            ->whereNotNull('expiry_date')
            ->with('client.account')
            ->excludeIgnored();

        if ($domainFilter) {
            $query->where('tld', 'like', "%{$domainFilter}%");
        } else {
            $query->where('expiry_date', '<=', $tillDate);
        }

        return $query
            ->get()
            ->map(fn (Domain $domain) => $this->formatRenewal(
                type: 'Domain',
                domain: $domain->tld,
                expiryDate: $domain->expiry_date,
                today: $today,
                client: $domain->client,
            ));
    }

    protected function getHostings(?string $domainFilter, Carbon $tillDate, Carbon $today): Collection
    {
        $query = Hosting::query()
            ->whereNotNull('expiry_date')
            ->with('client.account')
            ->excludeIgnored()
            // A suspended or terminated hosting is not renewing, and neither is
            // a hosting whose domain the team archived, so neither is chased.
            ->active()
            ->whereDoesntHave('domainLink', fn (Builder $query) => $query->whereNotNull('ignored_at'));

        if ($domainFilter) {
            $query->where('domain', 'like', "%{$domainFilter}%");
        } else {
            $query->where('expiry_date', '<=', $tillDate);
        }

        return $query
            ->get()
            ->map(fn (Hosting $hosting) => $this->formatRenewal(
                type: 'Hosting',
                domain: $hosting->domain,
                expiryDate: $hosting->expiry_date,
                today: $today,
                client: $hosting->client,
            ));
    }

    protected function getEmails(?string $domainFilter, Carbon $tillDate, Carbon $today): Collection
    {
        $query = Email::query()
            ->whereNotNull('expiry_date')
            ->with('client.account')
            ->excludeIgnored();

        if ($domainFilter) {
            $query->where('domain', 'like', "%{$domainFilter}%");
        } else {
            $query->where('expiry_date', '<=', $tillDate);
        }

        return $query
            ->get()
            ->map(fn (Email $email) => $this->formatRenewal(
                type: 'GSuite',
                domain: $email->domain,
                expiryDate: $email->expiry_date,
                today: $today,
                client: $email->client,
                accounts: $email->accounts_count,
            ));
    }

    protected function formatRenewal(
        string $type,
        string $domain,
        Carbon $expiryDate,
        Carbon $today,
        mixed $client = null,
        ?int $accounts = null,
    ): array {
        $isExpired = $expiryDate->lt($today);

        return [
            'type' => $type,
            'domain' => $domain,
            'expiry_date' => $expiryDate->format('Y-m-d H:i:s'),
            'is_expired' => $isExpired,
            'days_overdue' => $isExpired ? $expiryDate->diffInDays($today) : null,
            'days_until_expiry' => $isExpired ? null : $today->diffInDays($expiryDate, false),
            'client' => $client,
            'accounts' => $accounts,
        ];
    }
}
