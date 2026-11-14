<?php

namespace App\Http\Controllers;

use App\Http\Traits\LogTrait;
use App\Http\Traits\SystemDefaultsTrait;
use App\Models\Employee;
use App\Support\EmployeeSessions;
use App\Support\PasswordAttemptThrottle;
use App\Support\RegistrationOtp;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Stevebauman\Location\Facades\Location;

class AuthenticationController extends Controller
{
    use LogTrait;
    use SystemDefaultsTrait;

    public function login(Request $request, PasswordAttemptThrottle $throttle, RegistrationOtp $otp, EmployeeSessions $sessions): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ]);

        $employee = null;
        $code = null;
        $response = $throttle->run('login', $validated['email'], function () use ($validated, $otp, $sessions, &$employee, &$code) {
            return DB::transaction(function () use ($validated, $otp, $sessions, &$employee, &$code) {
                $guard = Auth::guard('web');
                $email = strtolower($validated['email']);
                $ids = Employee::query()->where('login_email', $email)->limit(2)->pluck('id');
                $id = $ids->count() === 1 ? $ids->first() : 0;
                $credentials = [
                    'id' => $id,
                    'login_email' => $email,
                    'password' => $validated['password'],
                    static fn ($query) => $query->lockForUpdate(),
                ];

                if (! $guard->validate($credentials) || ! ($user = $guard->getLastAttempted())->is_active || ! $user->Job?->is_active) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'The email or password is incorrect.',
                        'code' => 'failed_attempt',
                    ], 400);
                }

                $employee = $user;
                if ($user->email_verified_at === null) {
                    if (! $user->verification_expires_at?->isFuture()) {
                        $user->forceFill([
                            ...RegistrationOtp::CLEAR,
                            'verification_challenge' => bin2hex(random_bytes(32)),
                            'verification_expires_at' => now()->addMinutes(30),
                        ]);
                    }
                    if (! $user->otp_expires_at?->isFuture()) {
                        $code = $otp->issue($user, $user->verificationBinding());
                    }

                    return response()->json([
                        'status' => 'verification_required',
                        'challenge' => $user->id.':'.$user->verification_challenge,
                        'email' => $user->email,
                    ], 202, ['Cache-Control' => 'private, no-store']);
                }

                return $sessions->issue($user, (bool) ($validated['remember'] ?? false));
            });
        });

        if ($response->status() === 202 && $code !== null && ! $otp->send($employee, $code)) {
            return RegistrationOtp::mailFailure();
        }

        if ($response->status() === 200) {
            $ip = $request->ip();
            $location = $this->formatLocation($ip, Location::get($ip));
            $employee->Logs()->create([
                'job_id' => $employee->job_id,
                'action' => 'Successful login at IP: '.$ip.', Location: '.$location,
            ]);
        }

        return $response;
    }

    public function logout(Request $request)
    {
        $ip = $request->ip();
        $ipLocation = Location::get($ip);
        $location = $this->formatLocation($ip, $ipLocation);
        $user = $request->user();

        $this->Log('Successful logout at IP: '.$ip.', Location: '.$location, $this->authenticatedUser('id'));

        try {
            $user->token()->revoke();
        } catch (Exception $exception) {
            return response()->json([
                'status' => 'error',
                'message' => $exception->getMessage(),
            ], 400);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'User logged out successfully!',
        ]);
    }

    private function formatLocation(string $ip, $location): string
    {
        $localAddresses = [
            '127.0.0.1',
            '172.19.0.1',
            '172.20.0.1',
            '192.168.65.1',
        ];

        if (in_array($ip, $localAddresses, true)) {
            return 'Local Machine';
        }

        if (! $location) {
            return 'Unknown Location';
        }

        return trim(sprintf(
            '%s, %s',
            $location->cityName ?? 'Unknown City',
            $location->zipCode ?? 'Unknown ZIP'
        ));
    }
}
