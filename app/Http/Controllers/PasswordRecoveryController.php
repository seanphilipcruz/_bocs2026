<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Notifications\EmployeePasswordReset;
use App\Support\EmployeePasswords;
use App\Support\FrontendUrl;
use App\Support\PasswordAttemptThrottle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

class PasswordRecoveryController extends Controller
{
    public function sendLink(Request $request, PasswordAttemptThrottle $throttle): JsonResponse
    {
        $validated = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $email = strtolower($validated['email']);
        $recipient = null;
        $token = null;
        $expiresInMinutes = config('auth.passwords.employees.expire');

        $response = $throttle->run('recovery-ip', $request->ip(), function () use ($throttle, $email, $expiresInMinutes, &$recipient, &$token) {
            return $throttle->run('recovery-email', $email, function () use ($email, $expiresInMinutes, &$recipient, &$token) {
                $matches = Employee::query()->where('login_email', $email)->limit(2)->pluck('id');

                if ($matches->count() === 1) {
                    $recipient = DB::transaction(function () use ($matches, $email, $expiresInMinutes, &$token) {
                        $employee = Employee::query()->where('login_email', $email)->where('is_active', true)
                            ->lockForUpdate()->find($matches->first());

                        if ($employee !== null) {
                            $token = $employee->id.':'.bin2hex(random_bytes(32));
                            $employee->forceFill([
                                'password_reset_digest' => $this->digest($employee, $token),
                                'password_reset_expires_at' => now()->addMinutes($expiresInMinutes),
                            ])->save();
                        }

                        return $employee;
                    });
                }

                if ($recipient === null) {
                    return response()->json([
                        'status' => 'error',
                        'code' => 'email_not_found',
                        'message' => 'No active account was found for this email address.',
                        'errors' => ['email' => ['No active account was found for this email address.']],
                    ], 404);
                }

                return response()->json([
                    'status' => 'success',
                    'message' => 'A password reset link was sent to your email address.',
                ]);
            }, countSuccessful: true);
        }, countSuccessful: true);

        if ($response->isSuccessful()) {
            try {
                $frontend = FrontendUrl::base();
                if (app()->isProduction() && (parse_url($frontend, PHP_URL_SCHEME) !== 'https'
                    || in_array(config('mail.default'), ['log', 'array'], true))) {
                    throw new LogicException('Password reset email requires an HTTPS frontend and a delivery mailer.');
                }

                $recipient->notify(new EmployeePasswordReset(
                    $frontend.'/reset-password#token='.rawurlencode($token),
                    $expiresInMinutes,
                ));
            } catch (Throwable $exception) {
                Employee::query()->whereKey($recipient->id)
                    ->where('password_reset_digest', $this->digest($recipient, $token))
                    ->update(['password_reset_digest' => null, 'password_reset_expires_at' => null]);

                // Transport debug output can contain the message body and reset link.
                logger()->error('BOCS password reset email could not be sent.', ['exception_type' => $exception::class]);

                return response()->json([
                    'status' => 'error',
                    'code' => 'reset_email_failed',
                    'message' => 'The password reset email could not be sent. Please try again later.',
                ], 503);
            }
        }

        return $response;
    }

    public function reset(Request $request, PasswordAttemptThrottle $throttle, EmployeePasswords $passwords): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,19}:[a-f0-9]{64}\z/'],
            'password' => EmployeePasswords::rules(),
        ]);

        [$employeeId] = explode(':', $validated['token'], 2);

        return $throttle->run('recovery-reset', $validated['token'], function () use ($employeeId, $validated, $passwords) {
            return DB::transaction(function () use ($employeeId, $validated, $passwords) {
                $employee = Employee::query()->where('is_active', true)->lockForUpdate()->find($employeeId);

                if ($employee?->password_reset_digest === null
                    || ! hash_equals($employee->password_reset_digest, $this->digest($employee, $validated['token']))
                    || ! $employee->password_reset_expires_at?->isFuture()) {
                    return EmployeePasswords::failure('invalid_reset_token');
                }

                $failure = $passwords->replace($employee, $validated['password']);
                if ($failure !== null) {
                    return EmployeePasswords::failure($failure);
                }

                $employee->Logs()->create([
                    'job_id' => $employee->job_id,
                    'action' => 'Changed password using an emailed reset link',
                ]);

                return response()->json([
                    'status' => 'success',
                    'message' => EmployeePasswords::CHANGED_MESSAGE,
                ]);
            });
        });
    }

    private function digest(Employee $employee, #[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $employee->email.'|'.$token);
    }
}
