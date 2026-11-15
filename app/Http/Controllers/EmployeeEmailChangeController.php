<?php

namespace App\Http\Controllers;

use App\Http\Traits\LogTrait;
use App\Models\Employee;
use App\Models\EmployeeEmailChange;
use App\Support\EmployeePasswords;
use App\Support\RegistrationOtp;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EmployeeEmailChangeController extends Controller
{
    use LogTrait;

    public function sendCode(Request $request, RegistrationOtp $otp): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'current_password' => ['required', 'string'],
        ]);
        $email = strtolower(trim($validated['email']));

        $result = DB::transaction(function () use ($request, $otp, $validated, $email): array|JsonResponse {
            $employee = Employee::query()->lockForUpdate()->findOrFail($request->user()->id);
            if (! EmployeePasswords::matches($validated['current_password'], $employee->password)) {
                return EmployeePasswords::failure('current_password_incorrect');
            }
            if ($email === strtolower(trim($employee->email))) {
                return RegistrationOtp::error('email_unchanged', 'Enter a different email address.');
            }

            $change = EmployeeEmailChange::query()->firstOrNew(['employee_id' => $employee->id]);
            if ($seconds = max($otp->resendDelay($change), $otp->blockedFor($change))) {
                return RegistrationOtp::cooldown($seconds);
            }
            if ($this->emailInUse($email, $employee)) {
                return $this->emailUnavailable();
            }

            $change->email = $email;

            return [$change, $otp->issue($change, $change->verificationBinding($employee))];
        }, attempts: 3);

        if ($result instanceof JsonResponse) {
            return $result;
        }

        [$change, $code] = $result;

        return $otp->send($change, $code)
            ? response()->json(['message' => 'A verification code was sent to your new email address.'])
            : RegistrationOtp::mailFailure();
    }

    public function verify(Request $request, RegistrationOtp $otp): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'otp' => ['required', 'string', 'regex:/\A[0-9]{6}\z/'],
        ]);
        $email = strtolower(trim($validated['email']));

        try {
            return DB::transaction(function () use ($request, $otp, $email, $validated): JsonResponse {
                $employee = Employee::query()->lockForUpdate()->findOrFail($request->user()->id);
                $change = EmployeeEmailChange::query()->where('employee_id', $employee->id)->first();
                if ($change === null || $change->email !== $email) {
                    return RegistrationOtp::error('email_change_unavailable', 'Request a verification code for this email address.', 410);
                }
                if ($failure = $otp->check($change, $change->verificationBinding($employee), $validated['otp'])) {
                    return $failure;
                }
                if ($this->emailInUse($email, $employee)) {
                    return $this->emailUnavailable();
                }

                $employee->forceFill([
                    ...RegistrationOtp::CLEAR,
                    'email' => $email,
                    'email_verified_at' => now(),
                    'verification_challenge' => null,
                    'verification_expires_at' => null,
                    'remember_token' => null,
                    'password_reset_digest' => null,
                    'password_reset_expires_at' => null,
                ])->save();

                $change->delete();
                EmployeePasswords::revokeTokens($employee);
                $this->Log('Changed their sign-in email address', $employee->id);

                return response()->json(['message' => 'Email updated. Sign in with your new email address.']);
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            return $this->emailUnavailable();
        }
    }

    private function emailInUse(string $email, Employee $employee): bool
    {
        return Employee::query()->where('login_email', $email)->whereKeyNot($employee->id)
            ->lockForUpdate()->first() !== null;
    }

    private function emailUnavailable(): JsonResponse
    {
        return RegistrationOtp::error('email_in_use', 'This email is already assigned to another employee.', 409);
    }
}
