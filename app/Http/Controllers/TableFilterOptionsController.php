<?php

namespace App\Http\Controllers;

use App\Models\Advertiser;
use App\Models\Agency;
use App\Models\Employee;
use App\Support\ContractTableQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TableFilterOptionsController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $request->validate(['page' => ['required', 'in:contracts,sales']]);
        $contracts = ContractTableQuery::scoped($request, $request->input('page') === 'sales');
        $executives = Employee::query()->whereIn('id', (clone $contracts)->select('employee_id'))
            ->orderBy('first_name')->get(['id', 'first_name', 'last_name'])
            ->map(fn ($employee) => ['id' => $employee->id, 'name' => trim($employee->first_name.' '.$employee->last_name)]);
        $agencies = Agency::query()->whereIn('id', (clone $contracts)->select('agency_id'))->orderBy('name')->get(['id', 'name']);
        $advertisers = Advertiser::query()->whereIn('id', (clone $contracts)->select('advertiser_id'))->orderBy('name')->get(['id', 'name']);

        return response()->json(compact('executives', 'agencies', 'advertisers'))->header('Cache-Control', 'private, no-store');
    }
}
