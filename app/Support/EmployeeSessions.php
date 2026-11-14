<?php

namespace App\Support;

use App\Models\Employee;
use Illuminate\Http\JsonResponse;

class EmployeeSessions
{
    public const IDLE_SECONDS = 300;

    public function issue(Employee $employee, bool $remember): JsonResponse
    {
        $token = $employee->createToken($remember ? 'bocs-remembered' : 'bocs-session');
        $expiresAt = $remember
            ? now()->addDays(config('auth.token_lifetimes.remember_days'))
            : now()->addHours(config('auth.token_lifetimes.session_hours'));
        $idleUntil = now()->addSeconds(self::IDLE_SECONDS)->min($expiresAt);
        $token->token->forceFill(['expires_at' => $expiresAt, 'idle_expires_at' => $idleUntil])->save();

        return response()->json([
            'status' => 'success',
            'user' => $employee->load('Job'),
            'access_token' => $token->accessToken,
            'expires_at' => $expiresAt->toIso8601String(),
            'idle_expires_at' => $idleUntil->toIso8601String(),
            'remember' => $remember,
        ])->header('Cache-Control', 'private, no-store');
    }
}
