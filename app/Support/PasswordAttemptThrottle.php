<?php

namespace App\Support;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class PasswordAttemptThrottle
{
    private const COOLDOWNS = [600, 1800, 3600];

    public function run(string $scope, string $identifier, Closure $attempt, bool $countSuccessful = false): JsonResponse
    {
        $key = 'password-attempts:'.$scope.':'.hash('sha256', Str::lower($identifier));

        try {
            return Cache::lock($key.':lock', 30)->block(2, function () use ($key, $attempt, $countSuccessful): JsonResponse {
                $state = Cache::get($key, ['attempts' => 0, 'tier' => 0, 'until' => 0]);
                $remaining = $state['until'] - now()->timestamp;

                if ($remaining > 0) {
                    return $this->lockedResponse($remaining);
                }

                $response = $attempt();
                $successful = $response->isSuccessful();

                if ($successful && ! $countSuccessful) {
                    Cache::forget($key);

                    return $response;
                }

                if (++$state['attempts'] === 3) {
                    $remaining = self::COOLDOWNS[$state['tier']];
                    $state = [
                        'attempts' => 0,
                        'tier' => min($state['tier'] + 1, count(self::COOLDOWNS) - 1),
                        'until' => now()->timestamp + $remaining,
                    ];
                }

                Cache::put($key, $state, now()->addDay());

                return $remaining > 0 && ! $successful ? $this->lockedResponse($remaining) : $response;
            });
        } catch (LockTimeoutException) {
            return $this->lockedResponse(2);
        }
    }

    private function lockedResponse(int $seconds): JsonResponse
    {
        $minutes = (int) ceil($seconds / 60);
        $wait = $seconds < 60 ? "$seconds seconds" : trans_choice('{1} :count minute|[2,*] :count minutes', $minutes);

        return response()->json([
            'status' => 'error',
            'code' => 'too_many_attempts',
            'message' => "Too many attempts. Try again in $wait.",
            'retry_after' => $seconds,
        ], 429, ['Retry-After' => $seconds]);
    }
}
