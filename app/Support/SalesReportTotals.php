<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

class SalesReportTotals
{
    public static function select(Builder $sales): Builder
    {
        $invoice = "COALESCE(TRIM(sales.invoice_no), '')";
        $transaction = $sales->getQuery()->getGrammar()->wrap('sales.transaction');
        $transactionType = "LOWER(TRIM($transaction))";

        return $sales->selectRaw("
            COALESCE(SUM(sales.gross_amount), 0) AS traffic,
            COALESCE(SUM(CASE WHEN $invoice <> '' THEN sales.gross_amount ELSE 0 END), 0) AS accounting,
            COALESCE(SUM(CASE WHEN $invoice = '' THEN sales.gross_amount ELSE 0 END), 0) AS adjustment,
            COALESCE(SUM(CASE WHEN $transactionType = 'ex-deal' THEN sales.gross_amount ELSE 0 END), 0) AS ex_deals,
            COALESCE(SUM(CASE WHEN $invoice <> '' AND $transactionType = 'cash'
                THEN sales.gross_amount ELSE 0 END), 0) AS cash
        ");
    }

    public static function amounts(object $row): array
    {
        return [
            'traffic' => round((float) $row->traffic, 2),
            'accounting' => round((float) $row->accounting, 2),
            'adjustment' => round((float) $row->adjustment, 2),
            'ex_deals' => round((float) $row->ex_deals, 2),
            'cash' => round((float) $row->cash, 2),
        ];
    }
}
