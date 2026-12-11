<?php

namespace App\Models;

use App\Traits\ArchivableTrait;
use App\Traits\CustomLogOptions;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Parallax\FilamentComments\Models\Traits\HasFilamentComments;
use Spatie\Activitylog\Traits\LogsActivity;

class Hosting extends Model
{
    use HasFactory;

    use LogsActivity, CustomLogOptions, ArchivableTrait;

    use HasFilamentComments;

    protected $guarded = [];

    protected $casts = [
        'expiry_date' => 'datetime',
        'suspended_at' => 'datetime',
        'terminated_at' => 'datetime',
        'ssl_expiry_date' => 'datetime',
    ];

    protected static function boot()
    {
        parent::boot();

        static::saving(function ($hosting) {
            if ($hosting->domain) {
                $domain = trim($hosting->domain);
                if (!preg_match('/^https?:\/\//i', $domain)) {
                    $domain = 'http://' . $domain;
                }

                $host = parse_url($domain, PHP_URL_HOST);
                if ($host) {
                    $hosting->domain = strtolower($host);
                } else {
                    $hosting->domain = strtolower(trim($hosting->domain));
                }
            }
        });
    }

    public function domainLink()
    {
        return $this->hasOne(Domain::class, 'tld', 'domain');
    }

    public function invoiceItems()
    {
        return $this->morphMany(InvoiceItem::class, 'itemable');
    }

    public function package()
    {
        return $this->belongsTo(HostingPackage::class);
    }

    public function invoices()
    {
        return $this->hasManyThrough(
            Invoice::class,
            InvoiceItem::class,
            'itemable_id', // Foreign key on InvoiceItem table
            'id', // Foreign key on Invoice table
            'id', // Local key on Domain table
            'invoice_id' // Local key on InvoiceItem table
        )->where('itemable_type', self::class);
    }

    public function getIsInvoicedAttribute()
    {
        try {
            if ($this->expiry_date->lte(Carbon::parse('2024-08-01'))) {
                return true;
            }
    
            $invoice = $this->invoices()->notVoid()->where('date', 'LIKE', $this->expiry_date->format('Y') . '%')->exists();
    
            return $invoice;
        }
        catch(\Error $e){
            \Log::error('Hosting for '.$this->domain.' ('.$this->id.') does not have a valid expiry');
            return null;
        }
    }

    public function getIsSuspendedAttribute($val)
    {
        return $this->suspended_at !== null;
    }

    public function getIsTerminatedAttribute()
    {
        return $this->terminated_at !== null;
    }

    public function scopeActive($q)
    {
        return $q->whereNull('suspended_at')->whereNull('terminated_at');
    }

    public function renew($years = 1)
    {
        if ($this->expiry_date == null) {
            $this->expiry_date = now()->addYears($years);
            $this->save();

            return true;
        }

        $this->expiry_date = $this->expiry_date->addYears($years);

        return $this->save();
    }

    public function isRenewable()
    {
        return ($this->expiry_date->subDays(15)->lte(now()->endOfDay()));
    }

    /**
     * Keep the hosting expiry equal to its domain's expiry. When the hosting
     * has no domain record, fall back to the provider date the caller supplies
     * (or leave the current expiry alone).
     */
    public function alignExpiryWithDomain(Carbon|string|null $fallback = null): void
    {
        $domainExpiry = $this->domainLink?->expiry_date;

        if ($domainExpiry) {
            $this->expiry_date = $domainExpiry;

            return;
        }

        if ($fallback !== null) {
            $this->expiry_date = $fallback;
        }
    }

    public function sync()
    {
        if (! $this->domainLink) {
            return false;
        }

        $this->alignExpiryWithDomain();

        return $this->save();
    }

    public function getLastInvoicedDateAttribute()
    {
        return optional($this->invoices()->notVoid()->orderBy('date', 'DESC')->first())->date;
    }

    public function getLastInvoice()
    {
        return $this->invoices()->notVoid()->orderBy('date', 'DESC')->first();
    }

    public function client()
    {
        return $this->belongsTo(Client::class);
    }

    public function dueForRenewal(): bool
    {
        return $this->client && !$this->is_invoiced && (
            ($this->expiry_date && $this->expiry_date->lte(now()->addDays(30))) ||
            ($this->last_invoiced_date && (
                now()->year - $this->last_invoiced_date->year >= 2 ||
                ($this->expiry_date && $this->expiry_date->year - $this->last_invoiced_date->year >= 2)
            ))
        );
    }
}
