<?php

namespace Tests\Feature;

use App\Http\Middleware\EnforceEmployeeSession;
use App\Models\Employee;
use App\Models\EmployeeInvitation;
use App\Models\Job;
use App\Notifications\EmployeeInvitationLink;
use App\Notifications\EmployeePasswordReset;
use App\Notifications\EmployeeRegistrationCode;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Stevebauman\Location\Facades\Location;
use Tests\TestCase;

class EmployeePasswordFlowsTest extends TestCase
{
    private const ORIGINAL = 'Original password #1';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'auth.frontend_url' => 'https://bocs.example.test/BOCS',
        ]);

        foreach ([
            '2022_03_08_030609_create_employees_table.php' => \CreateEmployeesTable::class,
            '2022_03_08_030840_create_jobs_table.php' => \CreateJobsTable::class,
            '2022_03_08_031335_create_logs_table.php' => \CreateLogsTable::class,
            '2026_09_12_010012_create_oauth_access_tokens_table.php' => null,
            '2026_09_12_010013_create_oauth_refresh_tokens_table.php' => null,
            '2026_09_12_010014_create_oauth_clients_table.php' => null,
            '2026_11_12_000000_add_employee_password_security_fields.php' => null,
        ] as $file => $class) {
            $path = database_path('migrations/'.$file);
            if ($class !== null) {
                require_once $path;
                (new $class)->up();
            } else {
                (require $path)->up();
            }
        }

        foreach (['employees', 'jobs'] as $table) {
            Schema::table($table, fn (Blueprint $table) => $table->softDeletes());
        }

        (require database_path('migrations/2026_11_13_000000_add_employee_registration.php'))->up();
        (require database_path('migrations/2026_11_13_000001_add_passport_idle_expiry.php'))->up();
        (require database_path('migrations/2026_11_16_000000_create_employee_email_changes_table.php'))->up();
    }

    public function test_signed_in_change_requires_current_password_and_keeps_two_encrypted_hashes(): void
    {
        $employee = $this->employee();
        $this->withoutMiddleware(EnforceEmployeeSession::class);
        Passport::actingAs($employee);
        $endpoint = '/api/employees/change/password/'.$employee->id;
        $second = 'Second password #2';
        $third = 'Third password #3';
        $fourth = 'Fourth password #4';

        $this->postJson($endpoint, $this->credentials($second))->assertJsonValidationErrors('current_password');
        $this->postJson($endpoint, [...$this->credentials($second), 'password_confirmation' => 'Mismatch', 'current_password' => self::ORIGINAL])
            ->assertJsonValidationErrors('password');
        $this->postJson($endpoint, [...$this->credentials($second), 'current_password' => 'Incorrect current'])
            ->assertUnprocessable()->assertJsonPath('code', 'current_password_incorrect');

        $change = fn (string $current, string $new) => $this->postJson($endpoint, [
            ...$this->credentials($new), 'current_password' => $current,
        ]);

        $change(self::ORIGINAL, self::ORIGINAL)->assertUnprocessable()->assertJsonPath('code', 'password_reused');
        $change(self::ORIGINAL, $second)->assertOk();
        $change($second, $third)->assertOk();

        $record = $employee->fresh();
        [$previous, $older] = $record->password_history;
        $this->assertTrue(password_verify($second, $previous));
        $this->assertTrue(password_verify(self::ORIGINAL, $older));
        $rawHistory = $record->getRawOriginal('password_history');
        $this->assertStringNotContainsString($previous, $rawHistory);
        $this->assertStringNotContainsString($older, $rawHistory);
        $this->assertArrayNotHasKey('password_history', $record->toArray());

        $change($third, $second)->assertUnprocessable()->assertJsonPath('code', 'password_reused');
        $change($third, self::ORIGINAL)->assertUnprocessable()->assertJsonPath('code', 'password_reused');
        $change($third, $fourth)->assertOk();
        $change($fourth, self::ORIGINAL)->assertOk();
        $this->assertCount(2, $employee->fresh()->password_history);
    }

    public function test_login_cooldowns_escalate_after_each_three_failures_and_clear_after_success(): void
    {
        $employee = $this->employee();
        $this->setUpPassport();
        Location::shouldReceive('get')->once()->with('127.0.0.1')->andReturnFalse();
        $attempt = fn (string $password) => $this->postJson('/api/login', ['email' => $employee->email, 'password' => $password]);

        foreach ([600, 1800, 3600, 3600] as $seconds) {
            $attempt('Incorrect')->assertBadRequest();
            $attempt('Incorrect')->assertBadRequest();
            $attempt('Incorrect')->assertTooManyRequests()
                ->assertHeader('Retry-After', (string) $seconds)
                ->assertJsonPath('retry_after', $seconds);

            $this->travel($seconds - 1)->seconds();
            $attempt(self::ORIGINAL)->assertTooManyRequests()->assertHeader('Retry-After', '1');
            $this->travel(1)->second();
        }

        $attempt(self::ORIGINAL)->assertOk()->assertJsonStructure(['access_token', 'expires_at', 'user']);
        $attempt('Incorrect')->assertBadRequest();
        $attempt('Incorrect')->assertBadRequest();
        $attempt('Incorrect')->assertTooManyRequests()->assertHeader('Retry-After', '600');
    }

    public function test_guest_reset_requires_only_a_valid_token_and_revokes_sessions(): void
    {
        Notification::fake();
        $employee = $this->employee();
        $this->setUpPassport();
        $oldAccessToken = $employee->createToken('existing-session')->accessToken;
        $tokenId = $employee->tokens()->sole()->id;
        DB::table('oauth_refresh_tokens')->insert([
            'id' => 'fixture-refresh-token',
            'access_token_id' => $tokenId,
            'revoked' => false,
        ]);

        $this->postJson('/api/forgot-password', ['email' => 'missing@example.test'])
            ->assertNotFound()->assertJsonPath('code', 'email_not_found')->assertJsonStructure(['errors' => ['email']]);
        Notification::assertNothingSent();

        $token = $this->requestToken($employee);
        $record = $employee->fresh();
        $this->assertNotSame($token, $record->password_reset_digest);
        $this->assertArrayNotHasKey('password_reset_digest', $record->toArray());

        $this->postJson('/api/reset-password', ['token' => $token, ...$this->credentials(self::ORIGINAL)])
            ->assertUnprocessable()->assertJsonPath('code', 'password_reused');

        $newCredentials = ['token' => $token, ...$this->credentials('New guest password #2')];
        $this->postJson('/api/reset-password', $newCredentials)->assertOk()->assertJsonPath('status', 'success');
        $this->assertTrue(password_verify($newCredentials['password'], $employee->fresh()->password));
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $tokenId, 'revoked' => true]);
        $this->assertDatabaseHas('oauth_refresh_tokens', ['access_token_id' => $tokenId, 'revoked' => true]);

        $this->postJson('/api/reset-password', $newCredentials)
            ->assertUnprocessable()->assertJsonPath('code', 'invalid_reset_token');
        Auth::forgetGuards();
        $this->withToken($oldAccessToken)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_recovery_links_expire_and_new_links_replace_old_ones(): void
    {
        Notification::fake();
        $employee = $this->employee();
        $first = $this->requestToken($employee);
        $second = $this->requestToken($employee);
        $this->assertNotSame($first, $second);
        $credentials = $this->credentials('New guest password #2');

        $this->postJson('/api/reset-password', ['token' => $first, ...$credentials])
            ->assertUnprocessable()->assertJsonPath('code', 'invalid_reset_token');
        $this->travel(61)->minutes();
        $this->postJson('/api/reset-password', ['token' => $second, ...$credentials])
            ->assertUnprocessable()->assertJsonPath('code', 'invalid_reset_token');
        $this->assertTrue(password_verify(self::ORIGINAL, $employee->fresh()->password));
    }

    public function test_recovery_requests_are_throttled_across_addresses(): void
    {
        Notification::fake();
        $employee = $this->employee();

        foreach (['first@example.test', 'second@example.test'] as $email) {
            $this->postJson('/api/forgot-password', ['email' => $email])->assertNotFound();
        }

        $this->requestToken($employee);
        $this->postJson('/api/forgot-password', ['email' => $employee->email])
            ->assertTooManyRequests()->assertJsonPath('retry_after', 600);
        Notification::assertSentToTimes($employee, EmployeePasswordReset::class, 1);
    }

    public function test_invited_employee_can_register_after_the_otp_and_sign_in(): void
    {
        Notification::fake();
        $this->setUpPassport();
        $manager = $this->employee();
        $manager->Job->update(['level' => '1']);
        $job = Job::create(['title' => 'Traffic', 'level' => '3', 'is_active' => true]);
        $invitee = [
            'first_name' => 'New',
            'last_name' => 'Employee',
            'email' => 'INVITEE@example.test',
            'job_id' => $job->id,
        ];
        $this->postJson('/api/employees/store', $invitee)->assertUnauthorized();
        $this->postJson('/api/registration/complete', ['otp' => '123456', ...$this->credentials(self::ORIGINAL)])
            ->assertJsonValidationErrors('token');

        $this->signIn($manager);
        $this->postJson('/api/employees/store', $invitee)->assertCreated()->assertJsonMissingPath('token');
        $invite = EmployeeInvitation::sole();
        $invitationExpiresAt = $invite->expires_at;
        $this->assertDatabaseCount('employees', 1);
        $token = $this->invitationToken();
        $this->assertNotSame($token, $invite->token_digest);

        Auth::forgetGuards();
        $this->withoutToken();
        $this->postJson('/api/registration/invitation', ['token' => $token])
            ->assertOk()->assertJsonPath('email', 'invitee@example.test');
        $this->postJson('/api/registration/code', ['token' => $token])->assertOk();
        $this->assertTrue($invite->fresh()->expires_at->equalTo($invitationExpiresAt));
        $this->postJson('/api/registration/code', ['token' => $token])->assertTooManyRequests();
        $otp = $this->registrationCode('invitee@example.test');
        $this->assertNotSame($otp, $invite->fresh()->otp_digest);

        $password = 'Invitee chosen password';
        $payload = ['token' => $token, 'otp' => $otp, ...$this->credentials($password)];
        $this->postJson('/api/registration/complete', [...$payload, 'otp' => $otp === '000000' ? '111111' : '000000'])
            ->assertUnprocessable()->assertJsonPath('code', 'invalid_otp');
        $this->assertTrue($invite->fresh()->expires_at->equalTo($invitationExpiresAt));
        $this->postJson('/api/registration/complete', [
            ...$payload, 'email' => 'tampered@example.test', 'job_id' => $manager->job_id,
        ])->assertCreated()->assertJsonMissingPath('access_token');
        $employee = Employee::where('email', 'invitee@example.test')->sole();
        $this->assertEquals($job->id, $employee->job_id);
        $this->assertNull($employee->birthday);
        $this->assertNotNull($employee->email_verified_at);
        $this->assertTrue(password_verify($password, $employee->password));
        $this->postJson('/api/registration/complete', $payload)->assertGone();
        $this->signIn($employee, $password);
        $this->getJson('/api/me')->assertOk()->assertJsonPath('user.id', $employee->id);
    }

    public function test_invitation_expiry_repair_preserves_an_existing_invitation_and_verification_code(): void
    {
        Notification::fake();
        $manager = $this->employee();
        $manager->Job->update(['level' => '1']);
        $this->withoutMiddleware(EnforceEmployeeSession::class);
        Passport::actingAs($manager);
        $this->postJson('/api/employees/store', [
            'first_name' => 'New',
            'last_name' => 'Employee',
            'email' => 'invitee@example.test',
            'job_id' => $manager->job_id,
        ])->assertCreated();

        $token = $this->invitationToken();
        $this->postJson('/api/registration/code', ['token' => $token])->assertOk();
        $otp = $this->registrationCode('invitee@example.test');
        $invite = EmployeeInvitation::sole();
        $attributes = $invite->getRawOriginal();
        $migration = require database_path('migrations/2026_12_07_000000_fix_employee_invitation_expiry.php');
        $migration->up();
        $migration->up();
        $this->assertSame($attributes, $invite->fresh()->getRawOriginal());

        $this->travel(2)->minutes();
        $this->postJson('/api/registration/complete', ['token' => $token, 'otp' => $otp, ...$this->credentials('Invitee password #2')])
            ->assertCreated();
    }

    public function test_invitation_and_reissued_email_actions_include_the_domain_with_a_relative_frontend_setting(): void
    {
        Notification::fake();
        config(['auth.frontend_url' => '/BOCS', 'app.url' => 'https://rx931.com/_bocs', 'mail.default' => 'smtp']);
        app()->instance('env', 'production');
        $manager = $this->employee();
        $manager->Job->update(['level' => '1']);
        $this->withoutMiddleware(EnforceEmployeeSession::class);
        Passport::actingAs($manager);

        $this->postJson('https://rx931.com/api/employees/store', [
            'first_name' => 'New',
            'last_name' => 'Employee',
            'email' => 'invitee@example.test',
            'job_id' => $manager->job_id,
        ])->assertCreated();

        $first = Notification::sent(new AnonymousNotifiable, EmployeeInvitationLink::class)->last();
        $this->assertStringStartsWith('https://rx931.com/BOCS/register#token=', $first->toMail(new AnonymousNotifiable)->actionUrl);

        $this->postJson('https://rx931.com/api/employees/invitations/'.EmployeeInvitation::sole()->id.'/reissue')->assertOk();
        $second = Notification::sent(new AnonymousNotifiable, EmployeeInvitationLink::class)->last();
        $this->assertStringStartsWith('https://rx931.com/BOCS/register#token=', $second->toMail(new AnonymousNotifiable)->actionUrl);
        $this->assertNotSame($first->url, $second->url);
    }

    public function test_password_reset_email_uses_the_local_vue_origin_with_a_relative_frontend_setting(): void
    {
        Notification::fake();
        config(['auth.frontend_url' => '/BOCS', 'app.url' => 'http://localhost:9003']);
        $employee = $this->employee();

        $this->postJson('http://localhost:9003/api/forgot-password', ['email' => $employee->email], ['Origin' => 'http://localhost:8080'])->assertOk();

        $notification = Notification::sent($employee, EmployeePasswordReset::class)->last();
        $this->assertStringStartsWith('http://localhost:8080/BOCS/reset-password#token=', $notification->url);
    }

    public function test_expired_invitation_is_reissued_and_otp_attempts_are_limited(): void
    {
        $this->travelTo(now()->setMicrosecond(0));
        Notification::fake();
        $this->setUpPassport();
        $manager = $this->employee();
        $manager->Job->update(['level' => '1']);
        $this->signIn($manager);
        $this->postJson('/api/employees/store', [
            'first_name' => 'New', 'last_name' => 'Employee', 'email' => 'invitee@example.test', 'job_id' => $manager->job_id,
        ])->assertCreated();
        $invite = EmployeeInvitation::sole();
        $old = $this->invitationToken();
        $invite->forceFill(['expires_at' => now()->subSecond()])->save();
        Auth::forgetGuards();
        $this->postJson('/api/registration/invitation', ['token' => $old])->assertGone();
        $this->signIn($manager);
        $this->postJson('/api/employees/invitations/'.$invite->id.'/reissue')->assertOk();

        $token = $this->invitationToken();
        $this->assertNotSame($old, $token);
        $this->postJson('/api/registration/code', ['token' => $old])->assertGone();
        $this->postJson('/api/registration/code', ['token' => $token])->assertOk();
        $code = $this->registrationCode($invite->email);
        $payload = ['token' => $token, 'otp' => $code === '000000' ? '111111' : '000000', ...$this->credentials(self::ORIGINAL)];
        foreach (range(1, 4) as $attempt) {
            $this->postJson('/api/registration/complete', $payload)->assertUnprocessable();
        }
        $this->postJson('/api/registration/complete', $payload)->assertTooManyRequests()->assertHeader('Retry-After', '600');
        $this->postJson('/api/registration/complete', [...$payload, 'otp' => $code])->assertTooManyRequests();
        $this->travel(10)->minutes();
        $this->postJson('/api/registration/code', ['token' => $token])->assertOk();
        $this->postJson('/api/registration/complete', [...$payload, 'otp' => $this->registrationCode($invite->email)])->assertCreated();
    }

    public function test_existing_employee_gets_no_session_until_email_is_verified(): void
    {
        Notification::fake();
        $this->setUpPassport();
        $employee = $this->employee();
        $employee->forceFill(['email_verified_at' => null])->save();
        $credentials = ['email' => strtoupper($employee->email), 'password' => self::ORIGINAL];
        $this->postJson('/api/login', [...$credentials, 'password' => 'Incorrect'])->assertBadRequest();
        Notification::assertNothingSent();

        $challenge = $this->postJson('/api/login', $credentials)
            ->assertAccepted()->assertJsonMissingPath('access_token')->json('challenge');
        $this->postJson('/api/login', $credentials)->assertAccepted()->assertJsonPath('challenge', $challenge);
        Notification::assertSentOnDemandOnce(EmployeeRegistrationCode::class);
        $this->assertDatabaseCount('oauth_access_tokens', 0);
        $otp = $this->registrationCode($employee->email);
        $token = $this->postJson('/api/email-verification/verify', compact('challenge', 'otp'))
            ->assertOk()->assertJsonStructure(['access_token', 'idle_expires_at'])->json('access_token');
        $this->assertNotNull($employee->fresh()->email_verified_at);
        $this->postJson('/api/email-verification/verify', compact('challenge', 'otp'))->assertGone();
        $this->withToken($token)->getJson('/api/me')->assertOk();
    }

    public function test_session_expires_after_five_idle_minutes_even_when_remembered(): void
    {
        $this->travelTo(now()->setMicrosecond(0));
        $this->setUpPassport();
        $employee = $this->employee();
        $initialExpiry = now()->addMinutes(5)->toIso8601String();
        $this->signIn($employee, remember: true)->assertJsonPath('idle_expires_at', $initialExpiry);

        $this->travel(4)->minutes();
        $this->getJson('/api/me')->assertOk()->assertJsonPath('idle_expires_at', $initialExpiry);
        $renewedExpiry = now()->addMinutes(5)->toIso8601String();
        $this->postJson('/api/session/activity')->assertOk()->assertJsonPath('idle_expires_at', $renewedExpiry);
        $this->travel(299)->seconds();
        $this->getJson('/api/me')->assertOk()->assertJsonPath('idle_expires_at', $renewedExpiry);
        $this->travel(1)->second();
        $this->postJson('/api/session/activity')->assertUnauthorized()->assertJsonPath('code', 'session_expired');
        $this->assertDatabaseHas('oauth_access_tokens', ['user_id' => $employee->id, 'revoked' => true]);
        Auth::forgetGuards();
        $this->getJson('/api/me')->assertUnauthorized();
    }

    public function test_account_settings_saves_only_profile_fields_for_the_signed_in_employee(): void
    {
        $employee = $this->employee();
        $this->withoutMiddleware(EnforceEmployeeSession::class);
        Passport::actingAs($employee);

        $profile = ['first_name' => 'Updated', 'last_name' => 'Employee', 'middle_name' => null, 'birthday' => null, 'color' => '#00c9ff'];
        $this->patchJson('/api/me', [...$profile, 'email' => 'other@example.test'])->assertJsonValidationErrors('email');
        $this->assertSame('Test', $employee->fresh()->first_name);
        $this->patchJson('/api/me', [...$profile, 'job_id' => 100])->assertOk()->assertJsonPath('user.first_name', 'Updated');
        $this->assertSame($employee->job_id, $employee->fresh()->job_id);
    }

    public function test_signed_in_email_change_saves_only_after_verification_and_revokes_existing_tokens(): void
    {
        Notification::fake();
        $this->setUpPassport();
        $employee = $this->employee();
        $this->signIn($employee);
        $email = 'new-address@example.test';

        $this->postJson('/api/me/email/code', ['email' => $email, 'current_password' => 'Incorrect'])
            ->assertJsonValidationErrors('current_password');
        Notification::assertNothingSent();
        $this->postJson('/api/me/email/code', ['email' => strtoupper($email), 'current_password' => self::ORIGINAL])->assertOk();
        $otp = $this->registrationCode($email, 'Verify your new BOCS email address');
        $this->postJson('/api/me/email/verify', ['email' => $email, 'otp' => $otp === '000000' ? '111111' : '000000'])
            ->assertUnprocessable()->assertJsonPath('code', 'invalid_otp');
        $this->getJson('/api/me')->assertOk()->assertJsonPath('user.email', $employee->email);

        $this->postJson('/api/me/email/verify', compact('email', 'otp'))->assertOk();
        $this->assertSame($email, $employee->fresh()->email);
        $this->assertNotNull($employee->fresh()->email_verified_at);
        $this->assertDatabaseMissing('employee_email_changes', ['employee_id' => $employee->id]);
        $this->assertDatabaseHas('oauth_access_tokens', ['user_id' => $employee->id, 'revoked' => true]);
        Auth::forgetGuards();
        $this->getJson('/api/me')->assertUnauthorized();
        $this->signIn($employee->fresh());
    }

    public function test_email_change_rejects_an_expired_code_and_an_address_claimed_after_issuance(): void
    {
        Notification::fake();
        $employee = $this->employee();
        $this->withoutMiddleware(EnforceEmployeeSession::class);
        Passport::actingAs($employee);
        $email = 'new-address@example.test';

        $credentials = ['email' => $email, 'current_password' => self::ORIGINAL];
        $this->postJson('/api/me/email/code', $credentials)->assertOk();
        $otp = $this->registrationCode($email, 'Verify your new BOCS email address');
        $this->travel(11)->minutes();
        $this->postJson('/api/me/email/verify', compact('email', 'otp'))->assertUnprocessable()->assertJsonPath('code', 'otp_expired');
        $this->postJson('/api/me/email/code', $credentials)->assertOk();
        $otp = $this->registrationCode($email, 'Verify your new BOCS email address');

        $employee->replicate()->fill(['email' => $email])->save();
        $this->postJson('/api/me/email/verify', compact('email', 'otp'))->assertConflict()->assertJsonPath('code', 'email_in_use');
        $this->assertSame($employee->email, $employee->fresh()->email);
    }

    public function test_employee_administration_cannot_bypass_verification_for_ones_own_email(): void
    {
        $this->setUpPassport();
        $manager = $this->employee();
        $manager->Job->update(['level' => '1']);
        $this->signIn($manager);
        $tokenId = $manager->tokens()->sole()->id;

        $this->putJson('/api/employees/update/'.$manager->id, [
            'first_name' => $manager->first_name,
            'last_name' => $manager->last_name,
            'color' => '#00c9ff',
            'job_id' => $manager->job_id,
            'email' => 'new-address@example.test',
        ])->assertUnprocessable()->assertJsonPath('code', 'email_verification_required');

        $this->assertSame($manager->email, $manager->fresh()->email);
        $this->assertDatabaseHas('oauth_access_tokens', ['id' => $tokenId, 'revoked' => false]);
    }

    public function test_auth_schema_repair_preserves_existing_invitations_and_blocks_duplicate_login(): void
    {
        Notification::fake();
        $employee = $this->employee();
        $invite = (new EmployeeInvitation([
            'first_name' => 'New',
            'last_name' => 'Employee',
            'email' => 'invitee@example.test',
            'job_id' => $employee->job_id,
            'invited_by' => $employee->id,
        ]))->forceFill(['token_digest' => str_repeat('a', 64), 'expires_at' => now()->addDay()]);
        $invite->save();

        Schema::table('employees', function (Blueprint $table): void {
            $table->dropUnique(['login_email']);
            $table->dropColumn(['login_email', 'email_verified_at', 'password_reset_digest']);
        });
        Schema::table('oauth_access_tokens', fn (Blueprint $table) => $table->dropColumn('idle_expires_at'));

        $duplicate = $employee->replicate(['email_verified_at']);
        $duplicate->email = strtoupper($employee->email);
        $duplicate->save();

        $migration = require database_path('migrations/2026_11_14_235959_reconcile_employee_auth_schema.php');
        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasColumns('employees', ['login_email', 'email_verified_at', 'password_reset_digest']));
        $this->assertTrue(Schema::hasColumn('oauth_access_tokens', 'idle_expires_at'));
        $this->assertDatabaseCount('employees', 2);
        $this->assertDatabaseHas('employee_invitations', ['id' => $invite->id, 'token_digest' => $invite->token_digest]);

        $this->postJson('/api/login', ['email' => $employee->email, 'password' => self::ORIGINAL])
            ->assertBadRequest()->assertJsonPath('code', 'failed_attempt');
        $this->postJson('/api/forgot-password', ['email' => $employee->email])->assertNotFound();
        Notification::assertNothingSent();
    }

    private function invitationToken(): string
    {
        $notification = Notification::sent(new AnonymousNotifiable, EmployeeInvitationLink::class)->last();
        $this->assertStringStartsWith('https://bocs.example.test/BOCS/register#token=', $notification->url);
        parse_str(parse_url($notification->url, PHP_URL_FRAGMENT), $fragment);

        return $fragment['token'];
    }

    private function registrationCode(string $email, string $subject = 'BOCS Registration'): string
    {
        $last = Notification::sent(new AnonymousNotifiable, EmployeeRegistrationCode::class)->last();
        Notification::assertSentOnDemand(EmployeeRegistrationCode::class,
            fn ($notification, $channels, $notifiable): bool => $notification === $last && $notifiable->routes['mail'] === $email);
        $mail = $last->toMail(new AnonymousNotifiable);
        $this->assertSame($subject, $mail->subject);
        $this->assertSame('BOCS', $mail->from[1]);
        $this->assertMatchesRegularExpression("/^Here's your one time password: [0-9]{6} do not share with anyone\.$/", $mail->introLines[0]);
        preg_match('/[0-9]{6}/', $mail->introLines[0], $matches);

        return $matches[0];
    }

    private function signIn(Employee $employee, string $password = self::ORIGINAL, bool $remember = false): TestResponse
    {
        Auth::forgetGuards();
        Location::shouldReceive('get')->once()->with('127.0.0.1')->andReturnFalse();
        $response = $this->postJson('/api/login', ['email' => $employee->email, 'password' => $password, 'remember' => $remember])->assertOk();
        $this->withToken($response->json('access_token'));

        return $response;
    }

    private function employee(): Employee
    {
        $job = Job::create(['title' => 'Executive', 'level' => '2', 'is_active' => true]);

        $employee = Employee::create([
            'first_name' => 'Test',
            'last_name' => 'Employee',
            'email' => 'employee@example.test',
            'job_id' => $job->id,
            'password' => self::ORIGINAL,
        ]);
        $employee->forceFill(['email_verified_at' => now()])->save();

        return $employee;
    }

    private function credentials(string $password): array
    {
        return ['password' => $password, 'password_confirmation' => $password];
    }

    private function requestToken(Employee $employee): string
    {
        $this->postJson('/api/forgot-password', ['email' => $employee->email])->assertOk();
        $url = Notification::sent($employee, EmployeePasswordReset::class)->last()->url;
        $this->assertStringStartsWith('https://bocs.example.test/BOCS/reset-password#token=', $url);
        parse_str(parse_url($url, PHP_URL_FRAGMENT), $fragment);

        return $fragment['token'];
    }

    private function setUpPassport(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $privateKey);
        config([
            'passport.private_key' => $privateKey,
            'passport.public_key' => openssl_pkey_get_details($key)['key'],
        ]);
        app(ClientRepository::class)->createPersonalAccessGrantClient('Password flow test', 'employees');
    }
}
