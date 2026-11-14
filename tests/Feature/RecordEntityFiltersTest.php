<?php

namespace Tests\Feature;

use App\Http\Middleware\EnforceEmployeeSession;
use App\Models\Contract;
use App\Models\Employee;
use App\Models\Job;
use App\Models\Sale;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RecordEntityFiltersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(EnforceEmployeeSession::class);

        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->travelTo(now()->setTimezone('Asia/Manila')->setDate(2026, 11, 10)->startOfDay());

        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('level')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('job_id');
            $table->boolean('is_active')->default(true);
            $table->string('first_name')->nullable();
            $table->string('middle_name')->nullable();
            $table->string('last_name')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        foreach (['agencies', 'advertisers'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->timestamps();
                $table->softDeletes();
            });
        }
        Schema::create('sale_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('sales_id');
        });
        Schema::create('contracts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('agency_id')->nullable();
            $table->unsignedBigInteger('advertiser_id')->nullable();
            $table->string('number');
            $table->string('bo_number')->nullable();
            $table->string('parent_bo')->nullable();
            $table->boolean('is_printed')->default(false);
            $table->string('station')->nullable();
            $table->string('bo_type')->default('normal');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('sales', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('contract_id')->nullable();
            $table->unsignedBigInteger('agency_id')->nullable();
            $table->unsignedBigInteger('advertiser_id')->nullable();
            $table->string('month');
            $table->integer('year');
            $table->string('station')->default('DWRX Manila;');
            $table->string('transaction')->default('Cash');
            $table->string('type')->default('airtime');
            $table->decimal('invoice_amount', 18, 2)->default(0);
            $table->string('invoice_no')->nullable();
            $table->decimal('gross_amount', 18, 2);
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function test_sales_monitoring_and_annual_report_share_kpi_definitions(): void
    {
        $executive = $this->employee();
        $other = $this->employee();
        $manager = $this->employee('1');
        $manila = ['station' => 'Manila'];
        $this->sale($executive, '1', 2025, '100.10', $manila + ['invoice_no' => 'INV-1', 'invoice_amount' => '90.00', 'transaction' => 'Production']);
        $this->sale($executive, '01', 2025, '25.00', $manila + ['invoice_no' => ' ', 'transaction' => 'Ex-Deal']);
        $this->sale($executive, '01', 2025, '10.00', $manila + ['invoice_no' => 'INV-2', 'transaction' => 'Ex-deal']);
        $this->sale($executive, '02', 2025, '5.05', $manila);
        $this->sale($executive, '01', 2025, '300.00', ['station' => 'Cebu']);
        $this->sale($executive, '01', 2024, '400.00', $manila);
        $this->sale($other, '02', 2025, '500.00', $manila);
        $this->sale($executive, '01', 2025, '999.00', $manila)->delete();

        Passport::actingAs($manager);
        $monitoring = $this->getJson('/api/sales/reports/accounting/monitoring?station=Manila&month=1&year=2025')
            ->assertOk()->assertJsonCount(3, 'sales_report')
            ->assertJsonPath('kpis.traffic', 135.1)
            ->assertJsonPath('kpis.accounting', 110.1)
            ->assertJsonPath('kpis.adjustment', 25)
            ->assertJsonPath('kpis.ex_deals', 35);

        Passport::actingAs($executive);
        $annual = $this->getJson('/api/sales/reports?type=annual&sort=true&station=manila&year=2025')
            ->assertOk()->assertJsonCount(4, 'sales_report')
            ->assertJsonPath('kpis.traffic', 140.15)
            ->assertJsonPath('breakdown.0.name', 'January')
            ->assertJsonPath('breakdown.1.name', 'February')
            ->assertJsonPath('breakdown.1.adjustment', 5.05);
        foreach ($monitoring->json('kpis') as $metric => $value) {
            $annual->assertJsonPath('breakdown.0.'.$metric, $value);
        }
    }

    public function test_entity_reports_show_all_sales_within_the_viewers_scope_and_allow_drill_down(): void
    {
        $executive = $this->employee();
        $other = $this->employee();
        $manager = $this->employee('1');
        foreach (['agencies', 'advertisers'] as $table) {
            foreach (range(1, 11) as $id) {
                DB::table($table)->insert(['id' => $id, 'name' => 'Account '.$id]);
            }
        }
        foreach (range(1, 11) as $id) {
            $this->sale($executive, '01', 2025, (string) $id, ['agency_id' => $id, 'advertiser_id' => $id]);
        }
        $this->sale($other, '01', 2025, '400', ['agency_id' => 1, 'advertiser_id' => 1]);

        foreach (['agencies' => 'agency_id', 'advertisers' => 'advertiser_id'] as $type => $filter) {
            $base = '/api/sales/reports?sort=true&year=2025&type='.$type;

            Passport::actingAs($manager);
            $this->getJson($base)->assertOk()->assertJsonCount(11, 'breakdown')
                ->assertJsonPath('breakdown.0.id', 1)
                ->assertJsonPath('breakdown.0.traffic', 401);

            Passport::actingAs($executive);
            $this->getJson($base)->assertOk()->assertJsonCount(11, 'breakdown')
                ->assertJsonPath('breakdown.0.id', 11)
                ->assertJsonPath('kpis.traffic', 66);
            $this->getJson($base.'&'.$filter.'=1')->assertOk()->assertJsonCount(1, 'sales_report')
                ->assertJsonPath('kpis.traffic', 1)
                ->assertJsonPath('breakdown.0.name', 'January');
        }
    }

    public function test_monthly_quarterly_and_executive_report_kpis_follow_their_filters(): void
    {
        $manager = $this->employee('1');
        $executive = $this->employee();
        $other = $this->employee();
        $this->sale($executive, '4', 2025, '100', ['station' => 'Manila', 'invoice_no' => 'INV-4']);
        $this->sale($executive, '04', 2025, '20', ['station' => 'Cebu', 'transaction' => 'Ex-deal']);
        $this->sale($executive, '06', 2025, '30');
        $this->sale($executive, '9', 2025, '40');
        $this->sale($executive, '10', 2024, '50');
        $this->sale($other, '04', 2025, '60', ['station' => 'manila']);

        $reports = '/api/sales/reports?sort=true&year=2025&type=';
        Passport::actingAs($manager);
        $this->getJson($reports.'monthly&month=4')->assertOk()
            ->assertJsonPath('month', '04')
            ->assertJsonCount(3, 'sales_report')
            ->assertJsonCount(2, 'breakdown')
            ->assertJsonPath('breakdown.0.name', 'Manila')
            ->assertJsonPath('breakdown.0.traffic', 160)
            ->assertJsonPath('kpis.accounting', 100)
            ->assertJsonPath('kpis.adjustment', 80)
            ->assertJsonPath('kpis.ex_deals', 20);
        $this->getJson($reports.'executive&employee_id='.$executive->id)->assertOk()
            ->assertJsonPath('employee_id', $executive->id)
            ->assertJsonPath('kpis.traffic', 190)
            ->assertJsonPath('breakdown.0.name', 'April')
            ->assertJsonPath('breakdown.2.name', 'September');

        Passport::actingAs($executive);
        $this->getJson($reports.'quarterly&quarter=2')->assertOk()
            ->assertJsonPath('quarter', 2)
            ->assertJsonCount(3, 'sales_report')
            ->assertJsonPath('breakdown.0.name', 'April')
            ->assertJsonPath('breakdown.1.name', 'June')
            ->assertJsonPath('kpis.traffic', 150)
            ->assertJsonPath('kpis.adjustment', 50);
        $this->getJson($reports.'executive&employee_id='.$other->id)->assertOk()
            ->assertJsonPath('employee_id', $executive->id)
            ->assertJsonCount(1, 'executives')
            ->assertJsonPath('kpis.traffic', 190);
        $this->getJson($reports.'monthly')->assertOk()
            ->assertJsonPath('summary', true)
            ->assertJsonPath('month', null)
            ->assertJsonPath('breakdown.0.name', 'April')
            ->assertJsonPath('breakdown.2.traffic', 40)
            ->assertJsonPath('kpis.traffic', 190);
        $this->getJson($reports.'quarterly')->assertOk()
            ->assertJsonPath('summary', true)
            ->assertJsonPath('breakdown.0.name', 'Q2')
            ->assertJsonPath('breakdown.0.traffic', 150)
            ->assertJsonPath('breakdown.1.name', 'Q3');
        $this->getJson('/api/sales/reports?sort=true&type=quarterly&year=2024')->assertOk()
            ->assertJsonPath('breakdown.0.name', 'Q4')
            ->assertJsonPath('kpis.traffic', 50);
        $this->getJson($reports.'monthly&month=12')->assertOk()
            ->assertJsonPath('month', '12')->assertJsonCount(0, 'breakdown')
            ->assertJsonPath('kpis.traffic', 0);
    }

    public function test_annual_history_defaults_to_four_years_and_can_include_earlier_sales(): void
    {
        $executive = $this->employee();
        $other = $this->employee();
        foreach ([2025, 2024, 2022, 2019] as $year) {
            $this->sale($executive, '01', $year, '100');
        }
        $this->sale($other, '01', 2026, '500');

        Passport::actingAs($executive);
        $report = '/api/sales/reports?sort=true&type=annual';
        $this->getJson($report)->assertOk()
            ->assertJsonPath('summary', true)
            ->assertJsonPath('from_year', 2022)
            ->assertJsonPath('year', 2025)
            ->assertJsonCount(3, 'breakdown')
            ->assertJsonPath('breakdown.0.name', '2022')
            ->assertJsonPath('kpis.traffic', 300);
        $this->getJson($report.'&from_year=2019')->assertOk()
            ->assertJsonPath('breakdown.0.name', '2019')
            ->assertJsonPath('kpis.traffic', 400);
        $this->getJson($report.'&year=2019')->assertOk()
            ->assertJsonPath('summary', false)
            ->assertJsonCount(1, 'sales_report')
            ->assertJsonPath('kpis.traffic', 100);
    }

    public function test_executive_counterparties_are_ranked_by_distinct_contracts_within_the_report_scope(): void
    {
        $executive = $this->employee();
        $other = $this->employee();
        foreach (['agencies', 'advertisers'] as $table) {
            DB::table($table)->insert([
                ['id' => 1, 'name' => 'Long campaign'],
                ['id' => 2, 'name' => 'Repeat customer'],
            ]);
        }
        $longCampaign = $this->contract($executive);
        foreach (['01', '02', '03'] as $month) {
            $this->sale($executive, $month, 2025, '100', ['contract_id' => $longCampaign->id, 'agency_id' => 1, 'advertiser_id' => 1]);
        }
        foreach (['01', '02'] as $month) {
            $contract = $this->contract($executive);
            $this->sale($executive, $month, 2025, '10', ['contract_id' => $contract->id, 'agency_id' => 2, 'advertiser_id' => 2]);
        }
        $this->sale($other, '01', 2025, '500', ['agency_id' => 1, 'advertiser_id' => 1]);
        $this->sale($executive, '01', 2024, '500', ['agency_id' => 1, 'advertiser_id' => 1]);

        Passport::actingAs($executive);
        $result = $this->getJson('/api/sales/reports?type=executive&sort=true&year=2025')->assertOk();
        foreach (['agencies', 'advertisers'] as $group) {
            $result->assertJsonPath('counterparties.'.$group.'.0.name', 'Repeat customer')
                ->assertJsonPath('counterparties.'.$group.'.0.contracts', 2)
                ->assertJsonPath('counterparties.'.$group.'.1.contracts', 1)
                ->assertJsonPath('counterparties.'.$group.'.1.traffic', 300);
        }
    }

    private function employee(?string $level = '2'): Employee
    {
        $job = Job::create(['title' => 'Fixture role', 'level' => $level]);

        return Employee::create(['job_id' => $job->id]);
    }

    private function sale(Employee $employee, string $month, int $year, string $amount, array $attributes = []): Sale
    {
        return Sale::create(array_merge([
            'employee_id' => $employee->id,
            'month' => $month,
            'year' => $year,
            'gross_amount' => $amount,
        ], $attributes));
    }

    private function contract(Employee $employee, array $attributes = []): Contract
    {
        $contract = Contract::create(array_merge(['employee_id' => $employee->id, 'number' => 'Fixture', 'station' => 'DWRX Manila;'], $attributes));
        $contract->created_at = '2024-01-01 00:00:00';
        $contract->save();

        return $contract;
    }

    public static function pages(): array
    {
        return [['contracts', 'contracts'], ['sales', 'contract']];
    }

    #[DataProvider('pages')]
    public function test_combined_filters_and_refresh_use_contract_entities(string $page, string $key): void
    {
        $manager = $this->employee('1');
        $one = $this->employee();
        $two = $this->employee();
        $match = $this->contract($one, ['agency_id' => 11, 'advertiser_id' => 21]);
        $mismatch = $this->contract($one, ['agency_id' => 12, 'advertiser_id' => 21]);
        $other = $this->contract($two, ['agency_id' => 11, 'advertiser_id' => 21]);
        foreach ([$match, $mismatch, $other] as $contract) {
            $this->sale($one, '11', 2026, '20', ['contract_id' => $contract->id]);
        }
        Passport::actingAs($manager);
        foreach (['true', 'false'] as $filter) {
            $this->getJson('/api/'.$page.'?filter='.$filter.'&contract_sales='.$filter.'&year=2024&employee_id='.$one->id.'&agency_id=11&advertiser_id=21')
                ->assertOk()->assertJsonCount(1, $key)->assertJsonPath($key.'.0.id', $match->id);
        }
        $this->getJson('/api/'.$page.'?year=2024&advertiser_id=99')->assertOk()->assertJsonCount(0, $key);
    }

    #[DataProvider('pages')]
    public function test_executive_filters_never_bypass_ownership_in_inactive_or_child_views(string $page, string $key): void
    {
        $actor = $this->employee();
        $other = $this->employee();
        foreach ([$actor, $other] as $owner) {
            foreach (['normal', 'parent', 'child'] as $type) {
                $contract = $this->contract($owner, ['is_active' => false, 'bo_type' => $type]);
                $this->sale($owner, '11', 2026, '20', ['contract_id' => $contract->id]);
            }
        }
        Passport::actingAs($actor);
        foreach (['inactive', 'inactive_parent', 'inactive_child', 'inactive_child_bo'] as $type) {
            $this->getJson('/api/'.$page.'?year=2024&contract_type='.$type)->assertOk()->assertJsonCount(1, $key)
                ->assertJsonPath($key.'.0.employee_id', $actor->id);
            $this->getJson('/api/'.$page.'?year=2024&contract_type='.$type.'&employee_id='.$other->id)
                ->assertOk()->assertJsonCount(0, $key);
        }
    }

    #[DataProvider('pages')]
    public function test_invalid_filter_ids_and_years_are_rejected(string $page, string $key): void
    {
        Passport::actingAs($this->employee());
        foreach (['employee_id=-1', 'agency_id=bad', 'advertiser_id[]=1', 'year=oops', 'contract_type=bad'] as $query) {
            $this->getJson('/api/'.$page.'?'.$query)->assertUnprocessable();
        }
    }

    public function test_sales_cards_respect_the_same_entities_year_and_status_as_the_table(): void
    {
        $actor = $this->employee('1');
        $owner = $this->employee();
        $other = $this->employee();
        $selected = ['agency_id' => 11, 'advertiser_id' => 21];
        $match = $this->contract($owner, $selected + ['is_active' => false]);
        foreach (['11' => '30.50', '10' => '20.25', '09' => '10.00'] as $month => $amount) {
            $this->sale($owner, (string) $month, 2024, $amount, ['contract_id' => $match->id]);
        }
        $this->sale($owner, '11', 2024, '950', ['contract_id' => $match->id])->delete();
        $this->sale($owner, '11', 2025, '950', ['contract_id' => $match->id]);
        $differentContracts = [
            $this->contract($owner, $selected),
            $this->contract($other, $selected + ['is_active' => false]),
            $this->contract($owner, ['agency_id' => 12, 'advertiser_id' => 21, 'is_active' => false]),
            $this->contract($owner, ['agency_id' => 11, 'advertiser_id' => 22, 'is_active' => false]),
            $this->contract($owner, $selected + ['is_active' => false, 'bo_type' => 'parent']),
        ];
        foreach ($differentContracts as $contract) {
            $this->sale($owner, '11', 2024, '900', ['contract_id' => $contract->id]);
        }
        $earlier = $this->contract($owner, $selected + ['is_active' => false]);
        $earlier->forceFill(['created_at' => '2023-01-01 00:00:00'])->save();
        $this->sale($owner, '11', 2024, '900', ['contract_id' => $earlier->id]);
        Passport::actingAs($actor);

        $url = '/api/sales?year=2024&contract_type=inactive&employee_id='.$owner->id.'&agency_id=11&advertiser_id=21';
        $response = $this->getJson($url)->assertOk()->assertJsonCount(1, 'contract')
            ->assertJsonPath('contract.0.id', $match->id)->assertJsonPath('kpis.labels.monthly', 'November 2024')
            ->assertJsonPath('kpis.labels.quarterly', 'Q4 2024')->assertJsonPath('kpis.labels.annual', '2024');
        $this->assertSame(30.5, (float) $response->json('kpis.monthly_sales'));
        $this->assertSame(50.75, (float) $response->json('kpis.quarterly_sales'));
        $this->assertSame(60.75, (float) $response->json('kpis.annual_sales'));

        foreach (['monthly' => 30.5, 'quarterly' => 50.75, 'annual' => 60.75] as $period => $amount) {
            $filtered = $this->getJson($url.'&period='.$period)->assertOk()->assertJsonCount(1, 'contract')
                ->assertJsonPath('sales_filter.period', $period);
            $this->assertSame($amount, (float) $filtered->json('contract.0.breakdown_amount'));
            $this->assertSame($response->json('kpis'), $filtered->json('kpis'));
        }
        $empty = $this->getJson($url.'&agency_id=99&period=annual')->assertOk()->assertJsonCount(0, 'contract');
        $this->assertSame(0.0, (float) $empty->json('kpis.annual_sales'));
    }

    public function test_sales_cards_limit_executives_to_their_own_contracts_and_sale_rows(): void
    {
        $actor = $this->employee();
        $other = $this->employee();
        $own = $this->contract($actor);
        $foreign = $this->contract($other);
        $this->sale($actor, '11', 2024, '11', ['contract_id' => $own->id]);
        $this->sale($other, '11', 2024, '99', ['contract_id' => $own->id]);
        $this->sale($actor, '11', 2024, '85', ['contract_id' => $foreign->id]);
        Passport::actingAs($actor);

        $response = $this->getJson('/api/sales?year=2024&period=monthly')->assertOk()->assertJsonCount(1, 'contract')
            ->assertJsonCount(1, 'contract.0.sale')->assertJsonPath('contract.0.id', $own->id);
        $this->assertSame(11.0, (float) $response->json('kpis.monthly_sales'));
        $this->assertSame(11.0, (float) $response->json('contract.0.breakdown_amount'));
        $filtered = $this->getJson('/api/sales?year=2024&employee_id='.$other->id)->assertOk()->assertJsonCount(0, 'contract');
        $this->assertSame(0.0, (float) $filtered->json('kpis.annual_sales'));
    }

    public function test_period_drill_down_excludes_contracts_with_sales_only_outside_the_period(): void
    {
        $owner = $this->employee('0');
        $match = $this->contract($owner);
        $outside = $this->contract($owner);
        $this->sale($owner, '1', 2024, '12', ['contract_id' => $match->id]);
        $this->sale($owner, '01', 2024, '16', ['contract_id' => $match->id]);
        $this->sale($owner, '04', 2024, '20', ['contract_id' => $outside->id]);
        $this->travelTo(Carbon::parse('2026-12-31 16:30:00', 'UTC'));
        Passport::actingAs($owner);

        $response = $this->getJson('/api/sales?year=2024&period=quarterly')->assertOk()->assertJsonCount(1, 'contract')
            ->assertJsonPath('contract.0.id', $match->id)->assertJsonPath('sales_filter.label', 'Q1 2024');
        $this->assertSame(28.0, (float) $response->json('kpis.quarterly_sales'));
        $this->assertSame(28.0, (float) $response->json('kpis.monthly_sales'));
        $this->assertSame(48.0, (float) $response->json('kpis.annual_sales'));
        $this->getJson('/api/sales?period=invalid')->assertUnprocessable();
    }

    public function test_other_roles_cannot_request_cards_or_drill_down_and_contract_endpoints_are_removed(): void
    {
        foreach (['3', '4', '5'] as $level) {
            Passport::actingAs($this->employee($level));
            $this->getJson('/api/sales')->assertOk()->assertJsonPath('kpis', null);
            $this->getJson('/api/sales?period=annual')->assertForbidden();
        }
        Passport::actingAs($this->employee('0'));
        $this->getJson('/api/contracts/kpis')->assertNotFound();
        $this->getJson('/api/contracts/sales-period')->assertNotFound();
    }

    public function test_dropdown_options_include_only_records_in_the_users_scope_and_return_minimal_fields(): void
    {
        $actor = $this->employee();
        $other = $this->employee();
        foreach (['agencies', 'advertisers'] as $table) {
            DB::table($table)->insert([['id' => 10, 'name' => 'Own'], ['id' => 20, 'name' => 'Other']]);
        }
        $own = $this->contract($actor, ['agency_id' => 10, 'advertiser_id' => 10]);
        $this->contract($other, ['agency_id' => 20, 'advertiser_id' => 20]);
        Passport::actingAs($actor);
        $this->getJson('/api/table-filter-options?page=contracts')->assertOk()
            ->assertJsonCount(1, 'executives')->assertJsonPath('executives.0.id', $actor->id)
            ->assertJsonMissingPath('executives.0.job_id')->assertJsonPath('agencies.0.id', 10)
            ->assertJsonCount(1, 'advertisers');
        $this->getJson('/api/table-filter-options?page=sales')->assertOk()->assertJsonCount(0, 'executives');
        $this->sale($actor, '11', 2026, '20', ['contract_id' => $own->id]);
        $this->getJson('/api/table-filter-options?page=sales')->assertOk()->assertJsonCount(1, 'executives');
    }

    #[DataProvider('pages')]
    public function test_empty_tables_return_a_valid_empty_list(string $page, string $key): void
    {
        Passport::actingAs($this->employee());
        $this->getJson('/api/'.$page)->assertOk()->assertJsonCount(0, $key);
    }

    public function test_unknown_roles_cannot_fall_through_to_company_wide_lists(): void
    {
        foreach (['9', null] as $level) {
            Passport::actingAs($this->employee($level));
            foreach (['/api/contracts', '/api/sales', '/api/table-filter-options?page=contracts', '/api/table-filter-options?page=sales'] as $path) {
                $this->getJson($path)->assertForbidden();
            }
        }
    }
}
