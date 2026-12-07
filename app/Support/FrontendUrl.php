<?php

namespace App\Support;

use Illuminate\Http\Request;
use LogicException;

class FrontendUrl
{
    public static function base(): string
    {
        $configured = trim((string) config('auth.frontend_url'));
        if (filter_var($configured, FILTER_VALIDATE_URL) && in_array(parse_url($configured, PHP_URL_SCHEME), ['http', 'https'], true)) {
            return rtrim($configured, '/');
        }

        if ($configured !== '' && (! str_starts_with($configured, '/') || str_starts_with($configured, '//')
            || strpbrk($configured, '?#\\') !== false)) {
            throw new LogicException('BOCS_FRONTEND_URL must be an HTTP(S) URL or a root-relative path.');
        }

        $application = (string) config('app.url');
        $host = parse_url($application, PHP_URL_HOST);
        $scheme = parse_url($application, PHP_URL_SCHEME);
        if (! $host || ! in_array($scheme, ['http', 'https'], true)) {
            throw new LogicException('APP_URL must include an HTTP(S) origin.');
        }
        $port = parse_url($application, PHP_URL_PORT);
        $origin = $scheme.'://'.$host.($port === null ? '' : ':'.$port);

        if (app()->bound('request') && app(Request::class)->route() !== null) {
            $request = app(Request::class);
            $requestHost = strtolower($request->getHost());
            $localRequest = ! app()->isProduction() && self::isLoopback($requestHost);
            if ($requestHost === strtolower($host) || $localRequest) {
                $candidate = $request->header('Origin', $request->getSchemeAndHttpHost());
                $candidateHost = strtolower((string) parse_url($candidate, PHP_URL_HOST));
                if (filter_var($candidate, FILTER_VALIDATE_URL)
                    && in_array(parse_url($candidate, PHP_URL_SCHEME), ['http', 'https'], true)
                    && ! parse_url($candidate, PHP_URL_USER)
                    && ! parse_url($candidate, PHP_URL_PASS)
                    && ! parse_url($candidate, PHP_URL_QUERY)
                    && ! parse_url($candidate, PHP_URL_FRAGMENT)
                    && in_array(parse_url($candidate, PHP_URL_PATH), [null, '', '/'], true)
                    && ($candidateHost === $requestHost || ($localRequest && self::isLoopback($candidateHost)))) {
                    $origin = rtrim($candidate, '/');
                }
            }
        }

        return $origin.(rtrim($configured, '/') ?: '/BOCS');
    }

    private static function isLoopback(string $host): bool
    {
        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
    }
}
