<?php

namespace App\Support;

use App\Models\Sale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class SalesTable
{
    public static function read(Request $request): array
    {
        $selection = $request->validate(['period' => ['nullable', Rule::in(['monthly', 'quarterly', 'annual'])]]);
        $period = $selection['period'] ?? null;
        if ($period !== null) {
            Gate::authorize('view-sales-kpis');
        }

        [$contracts, $years, $year] = ContractTableQuery::selection($request, true);
        $calendar = now('Asia/Manila')->startOfMonth()->year($year);
        $month = SalesPeriod::months($calendar->month, $calendar->month);
        $quarter = SalesPeriod::quarterMonths($calendar->quarter);
        $labels = [
            'monthly' => $calendar->format('F Y'),
            'quarterly' => 'Q'.$calendar->quarter.' '.$year,
            'annual' => (string) $year,
        ];
        $kpis = null;
        if (Gate::allows('view-sales-kpis')) {
            $sales = Sale::query()->whereIn('contract_id', (clone $contracts)->select('contracts.id'))->where('year', $year);
            ContractTableQuery::restrictSales($request, $sales);
            foreach (['monthly' => $month, 'quarterly' => $quarter] as $key => $months) {
                $bindings = implode(', ', array_fill(0, count($months), '?'));
                $sales->selectRaw("COALESCE(SUM(CASE WHEN month IN ($bindings) THEN gross_amount ELSE 0 END), 0) AS {$key}_sales", $months);
            }
            $totals = $sales->selectRaw('COALESCE(SUM(gross_amount), 0) AS annual_sales')->first();
            $kpis = [
                'monthly_sales' => (string) $totals->monthly_sales,
                'quarterly_sales' => (string) $totals->quarterly_sales,
                'annual_sales' => (string) $totals->annual_sales,
                'labels' => $labels,
            ];
        }

        $salesScope = function ($query) use ($request, $period, $year, $month, $quarter): void {
            ContractTableQuery::restrictSales($request, $query);
            if ($period !== null) {
                $query->where('year', $year);
            }
            if ($period === 'monthly' || $period === 'quarterly') {
                $query->whereIn('month', $period === 'monthly' ? $month : $quarter);
            }
        };
        if ($period !== null) {
            $contracts->whereHas('Sale', $salesScope);
        }

        return [
            $contracts->with(['Agency', 'Advertiser', 'Employee', 'Sale' => $salesScope])->orderByDesc('created_at')->get(),
            $years,
            $kpis,
            $period !== null ? ['period' => $period, 'label' => $labels[$period]] : null,
        ];
    }
}
