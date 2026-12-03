<?php

namespace App\Support;

use Carbon\Carbon;

class InvoiceTerm
{
    /**
     * Shift an expiry date forward by the given number of years.
     */
    public static function shift(?Carbon $date, int $years): ?Carbon
    {
        return $date?->copy()->addYears($years);
    }

    /**
     * The line expiry to bill: an explicit term shifts the asset expiry,
     * otherwise a renewal that falls inside the billing year gets the next year.
     */
    public static function resolve(?Carbon $expiryDate, Carbon $invoiceDate, int $term, string $label = 'Asset'): ?Carbon
    {
        if ($term > 0) {
            return self::shift($expiryDate, $term);
        }

        return self::defaultFor($expiryDate, $invoiceDate, $label);
    }

    /**
     * An asset that expires in the invoice's financial year (Apr-Mar), or has
     * already expired, is a renewal for the following year. A later expiry is
     * billed as it stands, so an early renewal is not priced for two years.
     */
    private static function defaultFor(?Carbon $expiryDate, Carbon $invoiceDate, string $label): ?Carbon
    {
        if (! $expiryDate) {
            return null;
        }

        $expiresInsideTheBillingYear = FinancialYear::startYear($expiryDate) === FinancialYear::startYear($invoiceDate);

        if (! $expiresInsideTheBillingYear && $expiryDate->gte($invoiceDate)) {
            return $expiryDate->copy();
        }

        $renewed = $expiryDate->copy()->addYear();

        // A date more than a year behind cannot be fixed by one renewal, so the
        // invoice stops here rather than billing the wrong year.
        if ($renewed->lt($invoiceDate)) {
            throw new \InvalidArgumentException(sprintf(
                "%s: the asset expiry date is %s and the invoice date is %s, more than a year behind. Set a current expiry date and invoice again.",
                $label,
                $expiryDate->format('Y-m-d'),
                $invoiceDate->format('Y-m-d')
            ));
        }

        return $renewed;
    }
}
