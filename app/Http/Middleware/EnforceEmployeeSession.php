<?php

namespace App\Http\Middleware;

use App\Support\EmployeeSessions;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;

class EnforceEmployeeSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $employee = $request->user();
        $accessToken = $employee->currentAccessToken();
        $id = $accessToken instanceof AccessToken ? ($accessToken->toArray()['oauth_access_token_id'] ?? null) : null;

        if ($id === null || ! $employee->is_active || $employee->email_verified_at === null) {
            return $this->expired();
        }

        $now = now();
        $valid = Passport::token()->newQuery()->whereKey($id)->where('revoked', false)
            ->where('idle_expires_at', '>', $now)->where('expires_at', '>', $now);

        if ($request->routeIs('authentication.activity')) {
            $until = $now->copy()->addSeconds(EmployeeSessions::IDLE_SECONDS);
            (clone $valid)->where('idle_expires_at', '<', $until)->update(['idle_expires_at' => $until]);
        }

        $token = $valid->first(['idle_expires_at', 'expires_at']);
        if ($token === null) {
            Passport::token()->newQuery()->whereKey($id)->where('revoked', false)->where(function ($query) use ($now) {
                $query->whereNull('idle_expires_at')->orWhere('idle_expires_at', '<=', $now)->orWhere('expires_at', '<=', $now);
            })->update(['revoked' => true]);

            return $this->expired();
        }

        $request->attributes->set('idle_expires_at', Carbon::parse($token->idle_expires_at)->min($token->expires_at)->toIso8601String());

        return $next($request);
    }

    private function expired(): Response
    {
        return response()->json([
            'status' => 'error',
            'code' => 'session_expired',
            'message' => 'Your session has expired. Please sign in again.',
        ], 401);
    }
}
