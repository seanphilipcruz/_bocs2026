<?php

namespace App\Http\Controllers;

use App\Http\Traits\LogTrait;
use App\Http\Traits\ProcessorTrait;
use App\Http\Traits\SystemDefaultsTrait;
use App\Models\Advertiser;
use App\Models\Agency;
use App\Models\Employee;
use App\Models\Sale;
use App\Support\SalesPeriod;
use App\Support\SalesReportTotals;
use Auth;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class SalesReportController extends Controller
{
    use LogTrait;
    use ProcessorTrait;
    use SystemDefaultsTrait;

    public function index(Request $request)
    {
        $request->validate([
            'type' => 'nullable|in:annual,monthly,station,executive,agencies,advertisers,quarterly',
            'employee_id' => 'nullable|integer|exists:employees,id',
            'agency_id' => 'nullable|integer|exists:agencies,id',
            'advertiser_id' => 'nullable|integer|exists:advertisers,id',
            'station' => 'nullable|string|max:255',
            'month' => ['nullable', 'regex:/^(0?[1-9]|1[0-2])$/'],
            'year' => 'nullable|integer|digits:4',
            'from_year' => 'nullable|integer|digits:4',
            'quarter' => 'nullable|in:1,2,3,4',
            'sort' => 'nullable|in:true,false,1,0',
            'is_direct' => 'nullable|in:true,false,1,0',
        ]);
        $this->normalizeMonthInput($request);

        $user_level = Auth::user()->Job->level;
        $executive = Auth::user();
        $executive_id = Auth::id();
        $can_filter_executives = in_array((string) $user_level, ['0', '1'], true);

        $sr_type = ! $request['type'] ? 'executive' : $request['type'];
        $employee_id = $can_filter_executives && $request['employee_id']
            ? $request['employee_id']
            : $executive_id;
        $station = $request['station'];
        $agency_id = $request['agency_id'];
        $advertiser_id = $request['advertiser_id'];
        $quarter = $request['quarter'];
        $isDirect = $this->requestBoolean($request, 'is_direct');

        $query = $this->requestBoolean($request, 'sort');
        $hasOverview = in_array($sr_type, ['annual', 'agencies', 'advertisers'], true)
            || ($query && in_array($sr_type, ['monthly', 'executive', 'quarterly'], true));
        if ($hasOverview && ! $isDirect) {
            return $this->getSalesOverview($request, $sr_type, (string) $user_level, $executive_id);
        }

        $period_query = Sale::query();

        if ($user_level === '2') {
            $period_query->where('employee_id', $executive_id);
        } elseif ($sr_type === 'executive') {
            $period_query->where('employee_id', $employee_id);
        }

        if ($sr_type === 'agencies' && $agency_id) {
            $period_query->where('agency_id', $agency_id);
        }

        if ($sr_type === 'advertisers' && $advertiser_id) {
            $period_query->where('advertiser_id', $advertiser_id);
        }

        if ($sr_type === 'station' && $station) {
            $period_query->where('station', $station);
        }

        if ($isDirect) {
            $period_query->where('agency_id', 1);
        }

        $yearly_sales = (clone $period_query)
            ->select('year')
            ->orderBy('year', 'desc')
            ->groupBy('year')
            ->pluck('year');

        $latest_sale = (clone $period_query)
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->first(['month', 'year']);

        $executives_query = Employee::query()
            ->where('is_active', 1)
            ->whereHas('Job', function ($query) {
                $query->where('level', '!=', '3');
            })
            ->orderBy('first_name')
            ->orderBy('last_name');

        if (! $can_filter_executives) {
            $executives_query->where('id', $executive_id);
        }

        $executives = $executives_query->get();

        $agencies = Agency::with('Logs')
            ->has('Sale')
            ->where('is_active', 1)
            ->orderBy('name')
            ->get();

        $advertisers = Advertiser::with('Logs')
            ->has('Sale')
            ->where('is_active', 1)
            ->orderBy('name')
            ->get();

        foreach ($executives as $employee) {
            $employee->account_executive = $employee->first_name.' '.$employee->last_name;
        }

        $selected_executive = $employee_id === $executive_id
            ? $executive
            : Employee::findOrFail($employee_id);
        $executive_report_title = trim($selected_executive->first_name.' '.$selected_executive->last_name);

        if (! $latest_sale) {
            return response()->json([
                'sales_report' => [],
                'gross_sales' => 0,
                'sale_years' => $yearly_sales,
                'sr_for' => $sr_type === 'executive' ? $executive_report_title : 'Monthly',
                'month' => null,
                'year' => null,
                'employee_id' => $employee_id,
                'executives' => $executives,
                'agencies' => $agencies,
                'advertisers' => $advertisers,
            ]);
        }

        $latest_month = $latest_sale->month;
        $latest_year = $latest_sale->year;

        $year = $request['year'] ?: $latest_year;
        $latest_month_for_year = (clone $period_query)
            ->where('year', $year)
            ->orderByDesc('month')
            ->value('month');
        $month = $request['month'] ?: ($latest_month_for_year ?: $latest_month);

        $request->merge([
            'month' => $month,
            'year' => $year,
        ]);

        $sales_report = Sale::with('Contract.Agency', 'Contract.Advertiser', 'Contract.Employee')
            ->latest()
            ->where('month', '=', $latest_month)
            ->where('year', '=', $latest_year)
            ->get();

        $sr = 'Monthly';

        // if the query is not set, load this year's sales report.
        if ($query) {
            // Executive Specific SR
            if ($user_level === '2') {
                $request['year'] = ! $request['year'] ? $latest_year : $request['year'];

                $sales_report = $this->getExecutiveSalesReport($request, 'executive');

                $employee = Employee::with('Logs')->findOrFail($executive->id);

                $sr = $employee->first_name.' '.$employee->last_name;
                $year = $request['year'];

                // Annual SR
                if ($sr_type === 'annual') {
                    $request['year'] = ! $request['year'] ? $latest_year : $request['year'];

                    $sales_report = $this->getExecutiveSalesReport($request, 'yearly');

                    $sr = $request['year'];
                }

                if ($sr_type === 'monthly') {
                    $month = ! $request['month'] ? $latest_month : $request['month'];
                    $request['month'] = ! $request['month'] ? $latest_month : $request['month'];
                    $request['year'] = ! $request['year'] ? $latest_year : $request['year'];

                    $sales_report = $this->getExecutiveSalesReport($request, 'monthly');

                    $sr = $this->convertNumberToDate($month);
                    $year = $request['year'];
                }

                if ($sr_type === 'station') {
                    $request['year'] = ! $request['year'] ? $latest_year : $request['year'];

                    $sales_report = $this->getExecutiveSalesReport($request, 'station');

                    $sr = $station;
                    $year = $request['year'];
                }

                if ($sr_type === 'agencies') {
                    $request['year'] = ! $request['year'] ? $latest_year : $request['year'];

                    $sales_report = $this->getExecutiveSalesReport($request, 'agency');

                    $agency = Agency::with('Logs')->findOrFail($agency_id);

                    $sr = $agency->name;
                    $year = $request['year'];
                }

                if ($sr_type === 'advertisers') {
                    $request['year'] = ! $request['year'] ? $latest_year : $request['year'];

                    $sales_report = $this->getExecutiveSalesReport($request, 'advertiser');

                    $advertiser = Advertiser::with('Logs')->findOrFail($advertiser_id);

                    $sr = $advertiser->name;
                    $year = $request['year'];
                }

                if ($sr_type === 'quarterly') {
                    $request['quarter'] = ! $request['quarter'] ? '1' : $request['quarter'];
                    $quarter = ! $request['quarter'] ? '1' : $request['quarter'];
                    $request['year'] = ! $request['year'] ? $latest_year : $request['year'];

                    $sales_report = $this->getExecutiveSalesReport($request, 'quarterly');
                    $sr = $quarter === '1' ? 'First Quarter' :
                        ($quarter === '2' ? 'Second Quarter' :
                            ($quarter === '3' ? 'Third Quarter' :
                                ($quarter === '4' ? 'Fourth Quarter' : 'Invalid Quarter')));

                    $year = $request['year'];
                }

                if ($isDirect) {
                    $request['year'] = ! $request['year'] ? $latest_year : $request['year'];

                    $sales_report = $this->getExecutiveSalesReport($request, 'direct');

                    $sr = 'Direct Accounts';
                    $year = $request['year'];
                }
            } else {
                // Annual SR
                if ($sr_type === 'annual') {
                    $request['year'] = ! $request['year'] ? $latest_year : $request['year'];

                    $sales_report = $this->getSalesReport($request, 'yearly');

                    // if the request has station
                    if (isset($station)) {
                        $sr = ($station == 'manila' ? 'Manila' : ($station == 'cebu' ? 'Cebu' : ($station == 'davao' ? 'Davao' : 'Error'))).' '.$request['year'];
                    } else {
                        $sr = $request['year'];
                    }
                }

                if ($sr_type === 'monthly') {
                    $month = ! $request['month'] ? $latest_month : $request['month'];
                    $request['month'] = ! $request['month'] ? $latest_month : $request['month'];
                    $request['year'] = ! $request['year'] ? $latest_year : $request['year'];

                    $sales_report = $this->getSalesReport($request, 'monthly');

                    $sr = $this->convertNumberToDate($month);
                    $year = $request['year'];
                }

                if ($sr_type === 'station') {
                    $request['year'] = ! $request['year'] ? $latest_year : $request['year'];

                    $sales_report = $this->getSalesReport($request, 'station');

                    $sr = $station;
                    $year = $request['year'];
                }

                if ($sr_type === 'executive') {
                    // set the year
                    $request['year'] = ! $request['year'] ? $latest_year : $request['year'];

                    $sales_report = $this->getSalesReport($request, 'executive');

                    $employee = Employee::with('Logs')->findOrFail($employee_id);

                    $sr = $employee->first_name.' '.$employee->last_name;
                    $year = $request['year'];
                }

                if ($sr_type === 'agencies') {
                    $request['year'] = ! $request['year'] ? $latest_year : $request['year'];

                    $sales_report = $this->getSalesReport($request, 'agency');

                    $agency = Agency::with('Logs')->findOrFail($agency_id);

                    $sr = $agency->name;
                    $year = $request['year'];
                }

                if ($sr_type === 'advertisers') {
                    $request['year'] = ! $request['year'] ? $latest_year : $request['year'];

                    $sales_report = $this->getSalesReport($request, 'advertiser');

                    $advertiser = Advertiser::with('Logs')->findOrFail($advertiser_id);

                    $sr = $advertiser->name;
                    $year = $request['year'];
                }

                if ($sr_type === 'quarterly') {
                    $request['quarter'] = ! $request['quarter'] ? '1' : $request['quarter'];
                    $quarter = ! $request['quarter'] ? '1' : $request['quarter'];
                    $request['year'] = ! $request['year'] ? $latest_year : $request['year'];

                    $sales_report = $this->getSalesReport($request, 'quarterly');
                    $sr = $quarter === '1' ? 'First Quarter' :
                        ($quarter === '2' ? 'Second Quarter' :
                            ($quarter === '3' ? 'Third Quarter' :
                                ($quarter === '4' ? 'Fourth Quarter' : 'Invalid Quarter')));

                    $year = $request['year'];
                }

                if ($isDirect) {
                    $request['year'] = ! $request['year'] ? $latest_year : $request['year'];

                    $sales_report = $this->getSalesReport($request, 'direct');

                    $sr = 'Direct Accounts';
                    $year = $request['year'];
                }
            }
        }

        foreach ($sales_report as $sale) {
            $sale->month_name = $this->convertNumberToDate($sale->month);
            $sale->sale_type = $this->translateSaleType($sale->type);
            $employee = optional(optional($sale->Contract)->Employee);
            $sale->account_executive = trim($employee->first_name.' '.$employee->last_name);
            $sale->adjustment = round((float) $sale->gross_amount - (float) $sale->invoice_amount, 2);
        }

        $gross_sales = round($sales_report->sum('gross_amount'), 2);

        return response()->json([
            'sales_report' => $sales_report,
            'gross_sales' => $gross_sales,
            'sale_years' => $yearly_sales,
            'sr_for' => $sr,
            'month' => $month,
            'year' => $year,
            'employee_id' => $employee_id,
            'executives' => $executives,
            'agencies' => $agencies,
            'advertisers' => $advertisers,
        ]);
    }

    private function getSalesOverview(Request $request, string $type, string $userLevel, int $executiveId)
    {
        $entity = match ($type) {
            'agencies' => ['table' => 'agencies', 'key' => 'agency_id', 'label' => 'Agency'],
            'advertisers' => ['table' => 'advertisers', 'key' => 'advertiser_id', 'label' => 'Advertiser'],
            default => null,
        };
        $entityId = $entity ? $request->input($entity['key']) : null;
        $station = $type === 'annual' ? $request->input('station') : null;
        $title = $entity ? $entity['label'] : ($station ? ucfirst($station) : '');

        $sales = Sale::query()
            ->when($userLevel === '2' && $type !== 'executive', fn ($query) => $query->where('sales.employee_id', $executiveId))
            ->when($station, fn ($query) => $query->whereIn('sales.station', [ucfirst(strtolower($station)), strtolower($station), $station]));

        $employeeId = $executiveId;
        $executives = [];
        if ($type === 'executive') {
            $canFilter = in_array($userLevel, ['0', '1'], true);
            $employeeId = $canFilter ? (int) ($request->input('employee_id') ?? $executiveId) : $executiveId;
            $selected = Employee::findOrFail($employeeId);
            $title = trim($selected->first_name.' '.$selected->last_name);
            $sales->where('sales.employee_id', $employeeId);
            $executives = Employee::query()
                ->where('is_active', 1)
                ->whereHas('Job', fn ($query) => $query->where('level', '!=', '3'))
                ->when(! $canFilter, fn ($query) => $query->whereKey($executiveId))
                ->orderBy('first_name')->orderBy('last_name')
                ->get(['id', 'first_name', 'last_name'])
                ->map(fn ($employee) => [
                    'id' => $employee->id,
                    'account_executive' => trim($employee->first_name.' '.$employee->last_name),
                ]);
        }

        if ($entityId !== null) {
            $sales->where('sales.'.$entity['key'], $entityId);
            $title = DB::table($entity['table'])->where('id', $entityId)->value('name');
        }

        $years = (clone $sales)->distinct()->orderByDesc('sales.year')->pluck('sales.year');
        $selectedYear = $request->input('year');
        $year = $selectedYear ?? $years->first();
        $annualSummary = $type === 'annual' && $selectedYear === null;
        $fromYear = null;
        if ($annualSummary && $year !== null) {
            $fromYear = min((int) $year, (int) ($request->input('from_year') ?? ((int) $year - 3)));
            $sales->whereBetween('sales.year', [$fromYear, $year]);
        } else {
            $sales->where('sales.year', $year);
        }

        $month = $type === 'monthly' ? $request->input('month') : null;
        $quarter = $type === 'quarterly' ? $request->input('quarter') : null;
        if ($month !== null) {
            $title = $this->convertNumberToDate($month);
            $sales->whereIn('sales.month', SalesPeriod::months((int) $month, (int) $month));
        }
        if ($quarter !== null) {
            $quarter = (int) $quarter;
            $title = ['First Quarter', 'Second Quarter', 'Third Quarter', 'Fourth Quarter'][$quarter - 1];
            $sales->whereIn('sales.month', SalesPeriod::quarterMonths($quarter));
        }

        $entityOverview = $entity && $entityId === null;
        $quarterlySummary = $type === 'quarterly' && $quarter === null;
        $summary = $entityOverview || $annualSummary || $quarterlySummary || ($type === 'monthly' && $month === null);

        if ($entityOverview) {
            $breakdown = $this->entitySales(clone $sales, $entity['table'], $entity['key'], $entity['label']);
        } elseif ($month !== null) {
            $groups = (clone $sales)->selectRaw('LOWER(TRIM(sales.station)) AS station_key')
                ->groupBy('station_key')->orderByDesc('traffic')->orderBy('station_key');
            $breakdown = SalesReportTotals::select($groups)->get()->map(fn ($row) => [
                'id' => $row->station_key,
                'name' => $row->station_key ? ucfirst($row->station_key) : 'Unknown station',
                ...SalesReportTotals::amounts($row),
            ]);
        } else {
            $monthNumber = 'CAST(sales.month AS UNSIGNED)';
            $period = match (true) {
                $annualSummary => 'sales.year',
                $quarterlySummary => "CASE WHEN $monthNumber <= 3 THEN 1 WHEN $monthNumber <= 6 THEN 2 WHEN $monthNumber <= 9 THEN 3 ELSE 4 END",
                default => $monthNumber,
            };
            $groups = (clone $sales)->selectRaw("$period AS period_number")->groupBy('period_number')->orderBy('period_number');
            $breakdown = SalesReportTotals::select($groups)->get()->map(fn ($row) => [
                'id' => (int) $row->period_number,
                'name' => match (true) {
                    $annualSummary => (string) $row->period_number,
                    $quarterlySummary => 'Q'.$row->period_number,
                    default => $this->convertNumberToDate($row->period_number),
                },
                ...SalesReportTotals::amounts($row),
            ]);
        }

        $kpis = SalesReportTotals::amounts(SalesReportTotals::select(clone $sales)->first());
        $counterparties = [];
        if ($type === 'executive') {
            $counterparties = [
                'agencies' => $this->entitySales(clone $sales, 'agencies', 'agency_id', 'Agency', true),
                'advertisers' => $this->entitySales(clone $sales, 'advertisers', 'advertiser_id', 'Advertiser', true),
            ];
        }

        $rows = $summary ? [] : $sales->with('Contract.Agency', 'Contract.Advertiser', 'Contract.Employee', 'Logs')
            ->latest()->orderByDesc('sales.month')->get();
        foreach ($rows as $sale) {
            $sale->month_name = $this->convertNumberToDate($sale->month);
            $sale->sale_type = $this->translateSaleType($sale->type);
            $employee = $sale->Contract?->Employee;
            $sale->account_executive = trim($employee?->first_name.' '.$employee?->last_name);
            $sale->adjustment = trim((string) $sale->invoice_no, ' ') === '' ? round((float) $sale->gross_amount, 2) : 0;
        }

        $entityOptions = $entityOverview
            ? $breakdown->whereNotNull('id')->map(fn ($row) => Arr::only($row, ['id', 'name']))->sortBy('name')->values()
            : [];

        return response()->json([
            'sales_report' => $rows,
            'gross_sales' => $kpis['traffic'],
            'sale_years' => $years,
            'sr_for' => $title,
            'month' => $type === 'monthly' ? $month : ($summary ? null : ($breakdown->last()['id'] ?? null)),
            'quarter' => $quarter,
            'year' => $year,
            'from_year' => $fromYear,
            'summary' => $summary,
            'employee_id' => $employeeId,
            'executives' => $executives,
            'agencies' => $type === 'agencies' ? $entityOptions : [],
            'advertisers' => $type === 'advertisers' ? $entityOptions : [],
            'kpis' => $kpis,
            'breakdown' => $breakdown,
            'counterparties' => $counterparties,
        ]);
    }

    private function entitySales(Builder $sales, string $table, string $foreignKey, string $label, bool $rankByContracts = false)
    {
        $sales->leftJoin($table.' as entities', 'entities.id', '=', 'sales.'.$foreignKey)
            ->selectRaw('entities.id, entities.name, COUNT(DISTINCT sales.contract_id) AS contracts')
            ->groupBy('entities.id', 'entities.name');

        if ($rankByContracts) {
            $sales->whereNotNull('entities.id')->orderByDesc('contracts');
        }

        return SalesReportTotals::select($sales)->orderByDesc('traffic')->orderBy('entities.name')->orderBy('entities.id')
            ->get()->map(fn ($row) => [
                'id' => $row->id,
                'name' => $row->name ?? 'Unknown '.$label,
                'contracts' => (int) $row->contracts,
                ...SalesReportTotals::amounts($row),
            ]);
    }

    public function getMonthly(Request $request)
    {
        $request->validate([
            'filter' => 'nullable|in:true,false,1,0',
            'refresh' => 'nullable|in:true,false,1,0',
            'station' => 'nullable|string|max:255',
            'month' => ['nullable', 'regex:/^(0?[1-9]|1[0-2])$/'],
            'year' => 'nullable|integer|digits:4',
        ]);
        $this->normalizeMonthInput($request);

        $filter = $this->requestBoolean($request, 'filter');
        $refresh = $this->requestBoolean($request, 'refresh');
        $station = $request['station'] ? $request['station'] : 'Manila';

        $latest_sale = Sale::query()
            ->where('station', '=', $station)
            ->orderBy('year', 'desc')
            ->orderBy('month', 'desc')
            ->first(['month', 'year']);

        $contracts_sales = Sale::query()
            ->select('id', 'year', 'created_at')
            ->orderBy('year', 'desc')
            ->get();

        foreach ($contracts_sales as $contracts_sale) {
            $contracts_sale->months = date('m', strtotime($contracts_sale->created_at));
        }

        $months = $contracts_sales->groupBy('months');
        $years = $contracts_sales->groupBy('year');

        if (! $latest_sale) {
            if ($refresh) {
                return response()->json([
                    'sales_reports' => [],
                    'gross_sales' => 'Gross Sales: <div class="text-primary h3">₱0.00</div>',
                ]);
            }

            return response()->json([
                'sales_report' => [],
                'gross_sales' => 0,
                'months' => $months,
                'years' => $years,
                'month' => null,
                'year' => null,
                'filter' => $filter,
                'latest_sale_month' => null,
            ]);
        }

        $latest_sale_month = $latest_sale->month;
        $latest_sale_year = $latest_sale->year;

        $sales_report = Sale::query()
            ->selectRaw('month, sum(gross_amount) as gross_sales, year, station')
            ->where('station', '=', $station)
            ->where('year', $latest_sale_year)
            ->orderBy('year', 'desc')
            ->orderBy('month', 'desc')
            ->groupBy(['month', 'year', 'station'])
            ->get();

        // if no "year" parameter in the request, use the latest year instead of date('Y') function
        $month = $request['month'] ? $request['month'] : $latest_sale_month;
        $year = $request['year'] ? $request['year'] : $latest_sale_year;

        $gross_sales = Sale::query()
            ->where('station', '=', $station)
            ->where('month', $latest_sale_month)
            ->where('year', $latest_sale_year)
            ->sum('gross_amount');

        if ($filter) {
            $sales_report = Sale::query()
                ->selectRaw('month, sum(gross_amount) as gross_sales, year, station')
                ->where('station', '=', $station)
                ->where('year', $year)
                ->orderBy('year', 'desc')
                ->orderBy('month')
                ->groupBy(['month', 'year', 'station'])
                ->get();

            $gross_sales = Sale::query()
                ->where('station', '=', $station)
                ->where('month', $month)
                ->where('year', $year)
                ->sum('gross_amount');
        }

        foreach ($sales_report as $sales) {
            $sales->month = $sales->month.' - '.$this->convertNumberToDate($sales->month);
            $sales->gross_sales = ! $sales->gross_sales ? '₱'.'0.00' : '₱'.number_format($sales->gross_sales, 2);
        }

        if ($refresh) {
            $gross_sales = ! $gross_sales
                ? $month.' Gross Sales: <div class="text-primary h3">₱0.00</div>'
                : $month.' Gross Sales: <div class="text-primary h3">₱'.number_format($gross_sales, 2).'</div>';

            return response()->json(['sales_reports' => $sales_report, 'gross_sales' => $gross_sales]);
        }

        return response()->json([
            'sales_report' => $sales_report,
            'gross_sales' => $gross_sales,
            'months' => $months,
            'years' => $years,
            'month' => $month,
            'year' => $year,
            'filter' => $filter,
            'latest_sale_month' => $latest_sale_month,
        ]);
    }

    public function getExecutives(Request $request)
    {
        $request->validate([
            'refresh' => 'nullable|in:true,false,1,0',
        ]);

        $latest_sale = Sale::query()
            ->orderBy('created_at', 'desc')
            ->first(['year']);

        if (! $latest_sale) {
            return response()->json([
                'sales_report' => [],
                'gross_sales' => '0.00',
            ]);
        }

        $latest_sale_year = $latest_sale->year;

        $sales_report = Sale::with('Employee')
            ->selectRaw('month, year, employee_id, sum(gross_amount) as gross_sales')
            ->where('year', $latest_sale_year)
            ->orderBy('year', 'desc')
            ->orderBy('month')
            ->groupBy(['month', 'year', 'employee_id'])
            ->get();

        foreach ($sales_report as $sales) {
            $sales->month = $sales->month.' - '.$this->convertNumberToDate($sales->month);
            $sales->gross_sales = ! $sales->gross_sales ? '₱'.'0.00' : '₱'.number_format($sales->gross_sales, 2);
        }

        $gross_sales = number_format(Sale::query()
            ->where('year', $latest_sale_year)
            ->sum('gross_amount'), 2);

        foreach ($sales_report as $sales) {
            if (! $sales->Employee) {
                $sales->name = '';
            } elseif (! $sales->Employee->middle_name) {
                $sales->name = $sales->Employee->first_name.' '.$sales->Employee->last_name;
            } else {
                $sales->name = $sales->Employee->first_name.' '.$sales->Employee->middle_name[0].'. '.$sales->Employee->last_name;
            }
        }

        if ($this->requestBoolean($request, 'refresh')) {
            return response()->json([
                'sales_report' => $sales_report,
            ]);
        }

        return response()->json([
            'sales_report' => $sales_report,
            'gross_sales' => $gross_sales,
        ]);
    }

    public function getAccounting(Request $request)
    {
        $request->validate([
            'station' => 'nullable|string|max:255',
            'month' => ['nullable', 'regex:/^(0?[1-9]|1[0-2])$/'],
            'year' => 'nullable|integer|digits:4',
        ]);
        $this->normalizeMonthInput($request);

        $station = $request['station'] == null ? 'Manila' : $request['station'];

        $station_sales = Sale::query()->whereIn('station', [ucfirst(strtolower($station)), strtolower($station), $station]);
        $latest_sale = (clone $station_sales)->latest()
            ->whereRaw("COALESCE(TRIM(invoice_no), '') <> ''")
            ->first(['month', 'year']);

        // if there are no sales with invoice number, load default.
        if (! $latest_sale) {
            $latest_sale = (clone $station_sales)->latest()->first(['month', 'year']);
        }

        $years_data = (clone $station_sales)->distinct()->orderByDesc('year')->pluck('year');

        if (! $latest_sale) {
            return response()->json([
                'years' => $years_data,
                'station' => $station,
                'sales_report' => [],
                'traffic_gross_sales' => 0,
                'national_sales' => 0,
                'difference' => 0,
                'cash' => 0,
                'ex_deal' => 0,
                'percentage' => '0.00',
                'month_name' => null,
                'month' => $request->input('month'),
                'year' => $request->input('year'),
                'kpis' => ['traffic' => 0, 'accounting' => 0, 'adjustment' => 0, 'cash' => 0, 'ex_deals' => 0],
            ]);
        }

        $latest_sale_month = $latest_sale->month;
        $latest_sale_year = $latest_sale->year;

        // if there's no "year" parameter in the request, use the latest_sale_month/year value.
        $month = ! $request['month'] ? $latest_sale_month : $request['month'];
        $year = ! $request['year'] ? $latest_sale_year : $request['year'];

        $period_sales = $station_sales->whereIn('month', [(string) (int) $month, str_pad($month, 2, '0', STR_PAD_LEFT)])
            ->where('year', $year);
        $kpis = SalesReportTotals::amounts(SalesReportTotals::select(clone $period_sales)->first());
        $traffic_sales_report = $period_sales->with('Contract.Sale', 'Agency', 'Advertiser', 'Employee')
            ->orderBy('month', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        foreach ($traffic_sales_report as $sale) {
            if (! $sale->Contract) {
                $sale->breakdown_amount = 0;
                $sale->invoice_amount = 0;
                $sale->invoice_numbers = '';
                $sale->invoice_dates = '';
                $sale->invoice_info = 'unbilled';
                $sale->start_of_broadcast = null;
                $sale->end_of_broadcast = null;
                $sale->account_executive = $sale->Employee ? $sale->Employee->first_name.' '.$sale->Employee->last_name : '';

                continue;
            }

            $month_start = date('m', strtotime($sale->Contract->commencement));
            $month_end = date('m', strtotime($sale->Contract->end_of_broadcast));
            $year_start = date('Y', strtotime($sale->Contract->commencement));
            $year_end = date('Y', strtotime($sale->Contract->end_of_broadcast));
            $invoice_numbers = implode(', ', $sale->Contract->Sale->whereNotNull('invoice_no')->pluck('invoice_no')->toArray());
            $billing_dates = implode(', ', $sale->Contract->Sale->whereNotNull('invoice_date')->pluck('invoice_date')->toArray());

            // getting the breakdown amount
            $sale->breakdown_amount = array_sum($sale->Contract->Sale->pluck('gross_amount')->toArray());
            // getting the total amount of invoice
            $sale->invoice_amount = array_sum($sale->Contract->Sale->pluck('invoice_amount')->toArray());
            $sale->invoice_numbers = $invoice_numbers;
            $sale->invoice_dates = $billing_dates;

            // getting the invoice information
            // For getting invoice number to determine if the contract is billed, unbilled or has discrepancy.
            if (trim((string) $sale->invoice_no, ' ') !== '') {
                $hasDecimal = $this->hasDecimal($sale->breakdown_amount);
                $breakdownAmount = $sale->breakdown_amount;

                // if the amount does not have decimal places, use ceil to round off the nearest hundredth or round to the nearest integer
                if (! $hasDecimal) {
                    $breakdownAmount = ceil($breakdownAmount / 100) * 100;
                } else {
                    $breakdownAmount = round($breakdownAmount);
                }

                if ($breakdownAmount != $sale->invoice_amount) {
                    $sale->invoice_info = 'discrepancy';
                } else {
                    $sale->invoice_info = 'billed';
                }
            } else {
                $sale->invoice_info = 'unbilled';
            }

            if ($month_start === $month_end && $year_start === $year_end) {
                $sale->start_of_broadcast = date('M d', strtotime($sale->Contract->commencement));
                $sale->end_of_broadcast = date('d, Y', strtotime($sale->Contract->end_of_broadcast));
            }

            if ($month_start !== $month_end && $year_start === $year_end) {
                $sale->start_of_broadcast = date('M d', strtotime($sale->Contract->commencement));
                $sale->end_of_broadcast = date('M d, Y', strtotime($sale->Contract->end_of_broadcast));
            }

            if ($year_start !== $year_end) {
                $sale->start_of_broadcast = date('M d, Y', strtotime($sale->Contract->commencement));
                $sale->end_of_broadcast = date('M d, Y', strtotime($sale->Contract->end_of_broadcast));
            }

            $sale->account_executive = $sale->Employee ? $sale->Employee->first_name.' '.$sale->Employee->last_name : '';
        }

        $percentage = $kpis['traffic'] > 0
            ? number_format($kpis['accounting'] / $kpis['traffic'] * 100, 2)
            : '0.00';

        $month_name = $this->convertNumberToDate($month);

        return response()->json([
            'years' => $years_data,
            'station' => $station,
            'sales_report' => $traffic_sales_report,
            'traffic_gross_sales' => $kpis['traffic'],
            'national_sales' => $kpis['accounting'],
            'difference' => $kpis['adjustment'],
            'cash' => $kpis['cash'],
            'ex_deal' => $kpis['ex_deals'],
            'percentage' => $percentage,
            'month_name' => $month_name,
            'month' => str_pad($month, 2, '0', STR_PAD_LEFT),
            'year' => $year,
            'kpis' => $kpis,
        ]);
    }

    private function requestBoolean(Request $request, string $key): bool
    {
        return filter_var($request->input($key, false), FILTER_VALIDATE_BOOLEAN);
    }

    private function normalizeMonthInput(Request $request): void
    {
        if ($request->filled('month')) {
            $request->merge([
                'month' => str_pad($request->input('month'), 2, '0', STR_PAD_LEFT),
            ]);
        }
    }
}
