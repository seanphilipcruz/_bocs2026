<?php

namespace App\Support;

use App\Models\Contract;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ContractTableQuery
{
    public static function scoped(Request $request, bool $sales = false): Builder
    {
        abort_unless(in_array((string) $request->user()?->Job?->level, ['0', '1', '2', '3', '4', '5'], true), 403);

        return Contract::query()
            ->when((string) $request->user()->Job?->level === '2', fn ($query) => $query->where('employee_id', $request->user()->getAuthIdentifier()))
            ->when($sales, fn ($query) => $query->whereHas('Sale', fn ($salesQuery) => self::restrictSales($request, $salesQuery)));
    }

    public static function restrictSales(Request $request, $query): void
    {
        if ((string) $request->user()?->Job?->level === '2') {
            $query->where('sales.employee_id', $request->user()->getAuthIdentifier());
        }
    }

    public static function validateEntities(Request $request): array
    {
        return $request->validate([
            'employee_id' => ['nullable', 'integer', 'min:1'],
            'agency_id' => ['nullable', 'integer', 'min:0'],
            'advertiser_id' => ['nullable', 'integer', 'min:0'],
        ]);
    }

    public static function entities(Builder $query, array $filters): Builder
    {
        foreach (['employee_id', 'agency_id', 'advertiser_id'] as $key) {
            if (isset($filters[$key])) {
                $query->where($key, $filters[$key]);
            }
        }

        return $query;
    }

    public static function listing(Request $request): array
    {
        [$query, $years] = self::selection($request);

        return [$query->with(['Agency', 'Advertiser', 'Employee'])->orderByDesc('created_at')->get(), $years];
    }

    public static function selection(Request $request, bool $sales = false): array
    {
        $filters = self::validateEntities($request);
        $selection = $request->validate([
            'year' => ['nullable', 'integer', 'between:1900,9999'],
            'contract_type' => ['nullable', Rule::in(['active', 'inactive', 'parent', 'inactive_parent', 'child', 'inactive_child', 'child_bo', 'inactive_child_bo'])],
        ]);
        $base = self::scoped($request, $sales);
        $years = (clone $base)->orderByDesc('created_at')->pluck('created_at')
            ->map(fn ($date) => (string) date('Y', strtotime($date)))->unique()->values();
        $year = $selection['year'] ?? $years->first() ?? now('Asia/Manila')->year;
        $type = $selection['contract_type'] ?? 'active';
        $boType = match ($type) {
            'parent', 'inactive_parent' => 'parent',
            'child', 'inactive_child', 'child_bo', 'inactive_child_bo' => 'child',
            default => 'normal',
        };
        $query = self::entities($base, $filters)
            ->whereYear('created_at', $year)
            ->where('is_active', str_starts_with($type, 'inactive') ? 0 : 1);
        // The executive's default Sales view historically includes all order types.
        if (! ($sales && $type === 'active' && (string) $request->user()->Job?->level === '2')) {
            $query->where('bo_type', $boType);
        }

        return [$query, $years->mapWithKeys(fn ($year) => [$year => []])->all(), (int) $year];
    }
}
