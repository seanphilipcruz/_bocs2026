<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class HideAdministratorLogs
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($response instanceof JsonResponse && (string) $request->user()?->Job?->level === '1') {
            $response->setData($this->withoutLogs($response->getData(true)));
        }

        return $response;
    }

    private function withoutLogs(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $child) {
            if (in_array(strtolower(str_replace('_', '', (string) $key)), ['logs', 'contractlogs', 'salelogs', 'employeelogs', 'agencylogs', 'advertiserlogs'], true)) {
                unset($value[$key]);
            } else {
                $value[$key] = $this->withoutLogs($child);
            }
        }

        return $value;
    }
}
