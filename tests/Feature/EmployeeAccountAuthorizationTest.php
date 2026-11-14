<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Job;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EmployeeAccountAuthorizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(\App\Http\Middleware\EnforceEmployeeSession::class);

        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('level')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->string('last_name');
            $table->string('first_name');
            $table->string('middle_name')->nullable();
            $table->string('nickname')->nullable();
            $table->date('birthday');
            $table->string('email');
            $table->string('color')->default('#00c9ff');
            $table->string('password');
            $table->unsignedBigInteger('job_id');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        $migration = require database_path('migrations/2026_11_12_000000_add_employee_password_security_fields.php');
        $migration->up();
        (require database_path('migrations/2026_11_13_000000_add_employee_registration.php'))->up();

        foreach (['advertiser_logs' => 'advertiser_id', 'agency_logs' => 'agency_id', 'contract_logs' => 'contract_id', 'sale_logs' => 'sales_id'] as $name => $foreignKey) {
            Schema::create($name, function (Blueprint $table) use ($foreignKey): void {
                $table->id();
                $table->unsignedBigInteger($foreignKey);
                $table->unsignedBigInteger('employee_id');
                $table->text('action');
                $table->timestamps();
            });
        }
        Schema::create('logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('job_id');
            $table->string('action');
            $table->timestamps();
        });
    }

    private function employee(string|int|null $level): Employee
    {
        $job = Job::create(['title' => 'Fixture role', 'level' => $level, 'is_active' => 1]);

        return Employee::create([
            'last_name' => 'Fixture',
            'first_name' => 'Account',
            'middle_name' => null,
            'nickname' => 'Account',
            'birthday' => '2000-01-01',
            'email' => 'account-'.$job->id.'@example.test',
            'color' => '#00c9ff',
            'password' => 'Fixture-password-123',
            'job_id' => $job->id,
            'is_active' => 1,
        ]);
    }

    public static function nonPrivilegedRoles(): array
    {
        return [
            'executive' => ['2'],
            'traffic' => ['3'],
            'accounting' => ['4'],
            'unknown role' => ['9'],
            'missing level' => [null],
        ];
    }

    public static function accountManagers(): array
    {
        return [
            'developer' => ['0'],
            'administrator' => ['1'],
            'numeric developer' => [0],
            'numeric administrator' => [1],
        ];
    }

    #[DataProvider('nonPrivilegedRoles')]
    public function test_other_roles_cannot_manage_accounts_or_change_job_levels(?string $level): void
    {
        $employee = $this->employee($level);
        $other = $this->employee('2');
        $password = $employee->password;
        Passport::actingAs($employee);

        $requests = [
            ['GET', '/api/employees'],
            ['GET', '/api/employees/show/'.$other->id],
            ['POST', '/api/employees/store'],
            ['PUT', '/api/employees/update/'.$employee->id],
            ['PATCH', '/api/employees/update/'.$other->id],
            ['PATCH', '/api/employees/'.$other->id.'/status'],
            ['POST', '/api/jobs/store'],
            ['PUT', '/api/jobs/update/'.$employee->job_id],
        ];

        foreach ($requests as [$method, $uri]) {
            $this->json($method, $uri, ['job_id' => $other->job_id, 'level' => '0', 'status' => 0])
                ->assertForbidden()
                ->assertJsonPath('code', 'forbidden');
        }

        $this->assertDatabaseCount('employees', 2);
        $this->assertDatabaseCount('jobs', 2);
        $this->assertDatabaseCount('logs', 0);
        $this->assertSame($employee->job_id, $employee->fresh()->job_id);
        $this->assertSame($password, $employee->fresh()->password);
        $this->assertEquals(1, $other->fresh()->is_active);
    }

    #[DataProvider('accountManagers')]
    public function test_administrators_and_developers_can_edit_employee_accounts(string|int $level): void
    {
        $manager = $this->employee($level);
        $target = $this->employee('2');
        Passport::actingAs($manager);

        $this->getJson('/api/employees')->assertOk();
        $this->getJson('/api/employees/show/'.$target->id)->assertOk();

        $this->putJson('/api/employees/update/'.$target->id, [
            'last_name' => 'Updated',
            'first_name' => $target->first_name,
            'middle_name' => null,
            'nickname' => $target->nickname,
            'birthday' => '2000-01-01',
            'email' => $target->email,
            'color' => '#00c9ff',
            'job_id' => $target->job_id,
        ])->assertOk();

        $this->assertSame('Updated', $target->fresh()->last_name);

        $this->patchJson('/api/employees/'.$target->id.'/status', ['status' => 0])->assertOk();
        $this->assertEquals(0, $target->fresh()->is_active);

        \Illuminate\Support\Facades\Notification::fake();
        $this->postJson('/api/employees/store', [
            'last_name' => 'Created',
            'first_name' => 'Account',
            'nickname' => 'Account',
            'birthday' => '2000-01-01',
            'email' => 'created@example.test',
            'job_id' => $target->job_id,
        ])->assertCreated();

        $this->assertDatabaseHas('employee_invitations', ['email' => 'created@example.test']);
        $this->assertDatabaseMissing('employees', ['email' => 'created@example.test']);
    }

    public function test_regular_users_can_still_view_their_own_profile(): void
    {
        $employee = $this->employee('2');
        Passport::actingAs($employee);

        $this->getJson('/api/employees/show/'.$employee->id)
            ->assertOk()
            ->assertJsonPath('employee.id', $employee->id)
            ->assertJsonMissingPath('employee.password');
    }

    public function test_a_missing_job_fails_closed(): void
    {
        $employee = $this->employee('2');
        $employee->setRelation('Job', null);
        Passport::actingAs($employee);

        $this->getJson('/api/employees')->assertForbidden();
        $this->postJson('/api/jobs/store', ['title' => 'Admin', 'level' => '0'])->assertForbidden();
    }

    public function test_only_developers_can_change_job_definitions(): void
    {
        $developer = $this->employee('0');
        Passport::actingAs($developer);

        $this->postJson('/api/jobs/store', ['title' => 'New role', 'level' => '3'])->assertCreated();
        $this->putJson('/api/jobs/update/'.$developer->job_id, [
            'title' => 'Developer role',
            'level' => '0',
        ])->assertOk();

        Passport::actingAs($this->employee('1'));
        $this->postJson('/api/jobs/store', ['title' => 'Forbidden role', 'level' => '0'])->assertForbidden();
        $this->putJson('/api/jobs/update/'.$developer->job_id, ['title' => 'Forbidden', 'level' => '1'])
            ->assertForbidden();
    }

    public function test_anonymous_requests_still_require_authentication(): void
    {
        $this->getJson('/api/employees')->assertUnauthorized();
        $this->putJson('/api/employees/update/1', [])->assertUnauthorized();
        $this->postJson('/api/jobs/store', [])->assertUnauthorized();
    }

    public function test_existing_self_service_password_validation_remains_available(): void
    {
        $employee = $this->employee('2');
        Passport::actingAs($employee);

        $this->postJson('/api/employees/change/password/'.$employee->id, [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['password', 'current_password']);
    }

    public function test_administrators_cannot_grant_developer_access_or_edit_developer_accounts(): void
    {
        $admin = $this->employee('1');
        $developer = $this->employee('0');
        $target = $this->employee('2');
        Passport::actingAs($admin);
        $payload = ['first_name' => 'Updated', 'last_name' => 'Fixture', 'birthday' => '2000-01-01', 'email' => 'fixture@example.test', 'color' => '#00c9ff', 'job_id' => $developer->job_id];
        $this->postJson('/api/employees/store', $payload)->assertForbidden();
        $this->putJson('/api/employees/update/'.$target->id, $payload)->assertForbidden();
        $payload['job_id'] = $target->job_id;
        $this->putJson('/api/employees/update/'.$developer->id, $payload)->assertForbidden();
        $this->patchJson('/api/employees/'.$developer->id.'/status', ['status' => 0])->assertForbidden();
        $this->postJson('/api/employees/change/password/'.$developer->id, ['password' => 'Fixture-new-123', 'password_confirmation' => 'Fixture-new-123'])->assertForbidden();
        $this->assertSame('0', $developer->fresh()->Job->level);
    }

    public function test_admin_has_no_log_endpoint_access_and_no_embedded_log_payloads(): void
    {
        $admin = $this->employee('1');
        Passport::actingAs($admin);
        foreach (['employees', 'advertisers', 'agencies', 'contracts', 'sales'] as $type) {
            $this->getJson('/api/logs?logs='.$type)->assertForbidden();
        }
        $this->getJson('/api/employees')->assertOk()->assertJsonMissingPath('employees.0.logs');
        $this->getJson('/api/me')->assertOk()->assertJsonPath('user.job.level', '1');
    }

    public function test_developers_keep_log_access_and_executives_only_have_sales_logs(): void
    {
        Passport::actingAs($this->employee('0'));
        foreach (['employees', 'advertisers', 'agencies', 'contracts', 'sales'] as $type) {
            $this->getJson('/api/logs?logs='.$type)->assertOk();
        }
        $this->getJson('/api/employees')->assertOk()->assertJsonStructure(['employees' => [['logs']]]);
        Passport::actingAs($this->employee('2'));
        $this->getJson('/api/logs?logs=sales')->assertOk();
        $this->getJson('/api/logs?logs=contracts,sales')->assertForbidden();
        foreach (['employees', 'advertisers', 'agencies', 'contracts'] as $type) {
            $this->getJson('/api/logs?logs='.$type)->assertForbidden();
        }
    }

    public function test_canonical_administrator_role_is_corrected_and_cannot_be_saved_as_developer(): void
    {
        $adminJob = Job::create(['title' => 'Administrator', 'level' => '0', 'is_active' => 1]);
        $migration = require database_path('migrations/2026_11_10_120000_correct_administrator_job_level.php');
        $migration->up();
        $migration->up();
        $this->assertSame('1', $adminJob->fresh()->level);
        $developer = $this->employee('0');
        Passport::actingAs($developer);
        $this->putJson('/api/jobs/update/'.$adminJob->id, ['title' => 'Administrator', 'level' => '0'])->assertUnprocessable();
        $this->assertSame('1', $adminJob->fresh()->level);
    }
}
