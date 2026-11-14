<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Support\EmployeeSessions;
use App\Support\RegistrationOtp;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EmployeeEmailVerificationController extends Controller
{
    public function resend(Request $request, RegistrationOtp $otp): JsonResponse
    {
        $recipient = null;
        $code = null;
        $response = $this->withChallenge($request, function (Employee $employee) use ($otp, &$recipient, &$code): JsonResponse {
            if ($seconds = max($otp->resendDelay($employee), $otp->blockedFor($employee))) {
                return RegistrationOtp::cooldown($seconds);
            }

            $recipient = $employee;
            $code = $otp->issue($employee, $employee->verificationBinding());

            return response()->json(['status' => 'success', 'message' => 'A code was sent to your email.']);
        });

        return $response->isSuccessful() && ! $otp->send($recipient, $code) ? RegistrationOtp::mailFailure() : $response;
    }

    public function verify(Request $request, RegistrationOtp $otp, EmployeeSessions $sessions): JsonResponse
    {
        $validated = $request->validate([
            'otp' => ['required', 'string', 'regex:/\A[0-9]{6}\z/'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        return $this->withChallenge($request, function (Employee $employee) use ($validated, $otp, $sessions): JsonResponse {
            if ($failure = $otp->check($employee, $employee->verificationBinding(), $validated['otp'])) {
                return $failure;
            }

            $employee->forceFill([
                ...RegistrationOtp::CLEAR,
                'verification_challenge' => null,
                'verification_expires_at' => null,
                'email_verified_at' => now(),
            ])->save();

            $employee->Logs()->create(['job_id' => $employee->job_id, 'action' => 'Verified email and signed in']);

            return $sessions->issue($employee, (bool) ($validated['remember'] ?? false));
        });
    }

    private function withChallenge(Request $request, Closure $action): JsonResponse
    {
        $validated = $request->validate(['challenge' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,19}:[a-f0-9]{64}\z/']]);
        [$id, $secret] = explode(':', $validated['challenge'], 2);

        return DB::transaction(function () use ($id, $secret, $action) {
            $employee = Employee::query()->where('is_active', true)->whereNull('email_verified_at')->lockForUpdate()->find($id);

            if (! $employee?->verification_expires_at?->isFuture() || ! $employee->Job?->is_active
                || $employee->verification_challenge === null
                || ! hash_equals($employee->verification_challenge, $secret)) {
                return RegistrationOtp::error('verification_unavailable', 'This verification request is invalid. Please sign in again.', 410);
            }

            return $action($employee);
        });
    }
}
