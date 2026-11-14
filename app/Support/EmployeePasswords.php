<?php

namespace App\Support;

use App\Models\Employee;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;
use Laravel\Passport\Passport;

class EmployeePasswords
{
    public const CHANGED_MESSAGE = 'Password successfully changed. Please sign in again.';

    public static function rules(): array
    {
        return [
            'bail', 'required', 'string', 'min:8', 'confirmed',
            function (string $attribute, #[\SensitiveParameter] string $value, Closure $fail): void {
                if (strlen($value) > 72 || str_contains($value, "\0")) {
                    $fail('The password must be at most 72 bytes and contain no null characters.');
                }
            },
        ];
    }

    public static function matches(#[\SensitiveParameter] string $password, ?string $hash): bool
    {
        return $hash !== null && password_verify($password, $hash);
    }

    // Call while holding the employee row lock in a transaction.
    public function replace(
        Employee $employee,
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] ?string $currentPassword = null,
    ): ?string {
        if ($currentPassword !== null && ! self::matches($currentPassword, $employee->password)) {
            return 'current_password_incorrect';
        }

        $hashes = array_filter(
            [$employee->password, ...($employee->password_history ?? [])],
            fn (?string $hash): bool => $hash !== null && password_get_info($hash)['algoName'] !== 'unknown',
        );

        foreach ($hashes as $hash) {
            if (self::matches($password, $hash)) {
                return 'password_reused';
            }
        }

        $employee->forceFill([
            'password' => Hash::make($password),
            'password_history' => array_slice($hashes, 0, 2),
            'remember_token' => null,
            'password_reset_digest' => null,
            'password_reset_expires_at' => null,
            'verification_challenge' => null,
            'verification_expires_at' => null,
            ...RegistrationOtp::CLEAR,
        ])->save();

        self::revokeTokens($employee);

        return null;
    }

    public static function revokeTokens(Employee $employee): void
    {
        $tokens = $employee->tokens();
        Passport::refreshToken()->newQuery()->whereIn('access_token_id', (clone $tokens)->select('id'))
            ->update(['revoked' => true]);
        $tokens->update(['revoked' => true]);

    }

    public static function failure(string $code): JsonResponse
    {
        [$field, $message] = match ($code) {
            'current_password_incorrect' => ['current_password', 'The current password is incorrect.'],
            'password_reused' => ['password', 'Choose a password different from your current password and your two previous passwords.'],
            'invalid_reset_token' => ['token', 'This password reset link is invalid or has expired. Request a new link.'],
        };

        return response()->json([
            'status' => 'error',
            'code' => $code,
            'message' => $message,
            'errors' => [$field => [$message]],
        ], 422);
    }
}
