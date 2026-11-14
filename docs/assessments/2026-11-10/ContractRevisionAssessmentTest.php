<?php

namespace Tests\Assessment;

use App\Models\Contract;
use App\Models\ContractRevision;
use App\Models\Employee;
use App\Models\Job;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;
use Tests\TestCase;

// Assessment characterization only: assertions describe the existing defects.
// Keep outside the regression suite; replace these assertions when fixing versioning.
class ContractRevisionAssessmentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        Schema::create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('level');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('employees', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('job_id');
            $table->string('first_name');
            $table->string('last_name');
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('contract_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('contract_id');
            $table->unsignedBigInteger('employee_id');
            $table->text('action');
            $table->timestamps();
        });
        require_once database_path('migrations/2022_03_08_030553_create_contracts_table.php');
        require_once database_path('migrations/2022_03_08_030752_create_contract_revisions_table.php');
        (new \CreateContractsTable)->up();
        (new \CreateContractRevisionsTable)->up();
        Schema::table('contracts', fn (Blueprint $table) => $table->softDeletes());
    }

    private function employee(): Employee
    {
        $job = Job::create(['title' => 'Fixture', 'level' => '2']);

        return Employee::create(['first_name' => 'Fixture', 'last_name' => 'Executive', 'job_id' => $job->id]);
    }

    private function contract(Employee $owner): Contract
    {
        return Contract::create([
            'number' => 'ASSESSMENT', 'station' => 'DWRX Manila;', 'agency_id' => 1, 'advertiser_id' => 1,
            'product' => 'Original', 'bo_type' => 'normal', 'bo_number' => 'FIXTURE', 'detail' => 'Fixture',
            'employee_id' => $owner->id,
        ]);
    }

    public function test_existing_revision_numbers_repeat_and_note_is_not_saved(): void
    {
        $actor = $this->employee();
        $contract = $this->contract($actor);
        Passport::actingAs($actor);
        foreach (range(1, 4) as $edit) {
            $this->putJson('/api/contracts/update/'.$contract->id, [
                'station' => ['DWRX Manila;'], 'product' => 'Edit '.$edit, 'note' => 'Fixture reason',
            ])->assertOk();
        }
        $this->assertSame([1, 2, 1, 1], ContractRevision::orderBy('id')->pluck('version')->all());
        $this->assertSame(0, ContractRevision::whereNotNull('note')->count());
        $this->assertSame(['Original', 'Edit 1', 'Edit 2', 'Edit 3'], ContractRevision::orderBy('id')->pluck('product')->all());
    }

    public function test_existing_update_allows_an_executive_to_edit_another_owners_contract(): void
    {
        $actor = $this->employee();
        $owner = $this->employee();
        $contract = $this->contract($owner);
        Passport::actingAs($actor);
        $this->putJson('/api/contracts/update/'.$contract->id, ['station' => ['DWRX Manila;'], 'product' => 'Foreign edit'])->assertOk();
        $this->assertSame('Foreign edit', $contract->fresh()->product);
    }
}
