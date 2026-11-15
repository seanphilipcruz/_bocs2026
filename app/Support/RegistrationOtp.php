<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\EmployeeEmailChange;
use App\Models\EmployeeInvitation;
use App\Notifications\EmployeeInvitationLink;
use App\Notifications\EmployeeRegistrationCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Notification;
use LogicException;
use Throwable;

class RegistrationOtp
{
    public const CLEAR = [
        'otp_digest' => null,
        'otp_expires_at' => null,
        'otp_sent_at' => null,
        'otp_attempts' => 0,
    ];

    public function issue(Employee|EmployeeInvitation|EmployeeEmailChange $record, string $binding): string
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $record->forceFill([
            'otp_digest' => $this->digest($binding, $code),
            'otp_expires_at' => now()->addMinutes(10),
            'otp_sent_at' => now(),
            'otp_attempts' => $record->otp_expires_at?->isFuture() ? $record->otp_attempts : 0,
        ])->save();

        return $code;
    }

    public function send(Employee|EmployeeInvitation|EmployeeEmailChange $record, #[\SensitiveParameter] string $code): bool
    {
        $sent = self::deliver($record->email, new EmployeeRegistrationCode(
            $code,
            $record instanceof EmployeeEmailChange ? 'Verify your new BOCS email address' : 'BOCS Registration',
        ));
        if (! $sent) {
            $record->newQuery()->whereKey($record->id)->where('otp_digest', $record->otp_digest)
                ->update(['otp_digest' => null, 'otp_expires_at' => null, 'otp_sent_at' => null]);
        }

        return $sent;
    }

    public function resendDelay(Employee|EmployeeInvitation|EmployeeEmailChange $record): int
    {
        return max(0, ($record->otp_sent_at?->timestamp ?? 0) + 60 - now()->timestamp);
    }

    // An exhausted code can be replaced after its original ten-minute window.
    public function blockedFor(Employee|EmployeeInvitation|EmployeeEmailChange $record): int
    {
        return $record->otp_attempts >= 5
            ? max(0, ($record->otp_expires_at?->timestamp ?? 0) - now()->timestamp)
            : 0;
    }

    public function check(Employee|EmployeeInvitation|EmployeeEmailChange $record, string $binding, #[\SensitiveParameter] string $code): ?JsonResponse
    {
        if ($seconds = $this->blockedFor($record)) {
            return self::cooldown($seconds);
        }

        if (! $record->otp_digest || ! $record->otp_expires_at?->isFuture()) {
            return self::error('otp_expired', 'This code has expired. Request a new code.');
        }

        if (! hash_equals($record->otp_digest, $this->digest($binding, $code))) {
            $record->increment('otp_attempts');

            return $this->blockedFor($record)
                ? self::cooldown($this->blockedFor($record))
                : self::error('invalid_otp', 'That code is incorrect.');
        }

        return null;
    }

    public static function cooldown(int $seconds): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'code' => 'otp_throttled',
            'message' => "Try again in $seconds seconds.",
            'retry_after' => $seconds,
        ], 429, ['Retry-After' => $seconds]);
    }

    public static function error(string $code, string $message, int $status = 422): JsonResponse
    {
        return response()->json(['status' => 'error', 'code' => $code, 'message' => $message], $status);
    }

    public static function deliver(string $email, EmployeeRegistrationCode|EmployeeInvitationLink $notification): bool
    {
        try {
            if (app()->isProduction() && (parse_url(config('auth.frontend_url'), PHP_URL_SCHEME) !== 'https'
                || in_array(config('mail.default'), ['array', 'log'], true))) {
                throw new LogicException('Registration requires HTTPS and a delivery mailer.');
            }

            Notification::route('mail', $email)->notify($notification);

            return true;
        } catch (Throwable $exception) {
            logger()->error('BOCS registration email could not be sent.', ['exception_type' => $exception::class]);

            return false;
        }
    }

    public static function mailFailure(): JsonResponse
    {
        return self::error('registration_email_failed', 'The email could not be sent. Please try again.', 503);
    }

    private function digest(string $binding, #[\SensitiveParameter] string $code): string
    {
        return hash_hmac('sha256', $binding.'|'.$code, config('app.key'));
    }
}
