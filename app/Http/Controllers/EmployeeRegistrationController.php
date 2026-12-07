<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Models\EmployeeInvitation;
use App\Models\Job;
use App\Notifications\EmployeeInvitationLink;
use App\Support\EmployeePasswords;
use App\Support\FrontendUrl;
use App\Support\RegistrationOtp;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;

class EmployeeRegistrationController extends Controller
{
    public function index(): JsonResponse
    {
        $invitations = EmployeeInvitation::with(['job' => fn ($query) => $query->withTrashed()])->latest()->get()
            ->filter(fn (EmployeeInvitation $invite): bool => $invite->job !== null && Gate::allows('assign-employee-job', $invite->job))
            ->values();

        return response()->json(['invitations' => $invitations]);
    }

    public function invite(Request $request): JsonResponse
    {
        $request->merge(['email' => is_string($request->input('email')) ? strtolower(trim($request->input('email'))) : $request->input('email')]);
        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('employees', 'login_email'), Rule::unique('employee_invitations')],
            'job_id' => ['required', 'integer', Rule::exists('jobs', 'id')->where('is_active', true)->withoutTrashed()],
        ]);
        Gate::authorize('assign-employee-job', Job::findOrFail($validated['job_id']));

        $invite = new EmployeeInvitation([...$validated, 'invited_by' => $request->user()->id]);

        try {
            $token = $this->renew($invite);
        } catch (UniqueConstraintViolationException) {
            return RegistrationOtp::error('invitation_exists', 'An invitation already exists for this email address.', 409);
        }

        return $this->deliver($invite, $token, 201);
    }

    public function reissue(Request $request, int $id): JsonResponse
    {
        [$invite, $token] = DB::transaction(function () use ($request, $id) {
            $invite = EmployeeInvitation::query()->lockForUpdate()->findOrFail($id);
            $job = Job::query()->where('is_active', true)->findOrFail($invite->job_id);
            Gate::authorize('assign-employee-job', $job);

            $invite->invited_by = $request->user()->id;

            return [$invite, $this->renew($invite)];
        });

        return $this->deliver($invite, $token, 200);
    }

    public function destroy(int $id): JsonResponse
    {
        DB::transaction(function () use ($id): void {
            $invite = EmployeeInvitation::query()->lockForUpdate()->findOrFail($id);
            Gate::authorize('assign-employee-job', Job::withTrashed()->findOrFail($invite->job_id));
            $invite->delete();
        });

        return response()->json(['status' => 'success', 'message' => 'Invitation cancelled.']);
    }

    public function inspect(Request $request): JsonResponse
    {
        return $this->withInvitation($request, fn (EmployeeInvitation $invite): JsonResponse => response()->json([
            'status' => 'success',
            'email' => $invite->email,
            'otp_sent' => $invite->otp_expires_at?->isFuture() ?? false,
        ]));
    }

    public function sendCode(Request $request, RegistrationOtp $otp): JsonResponse
    {
        $recipient = null;
        $code = null;
        $response = $this->withInvitation($request, function (EmployeeInvitation $invite) use ($otp, &$recipient, &$code): JsonResponse {
            if ($seconds = max($otp->resendDelay($invite), $otp->blockedFor($invite))) {
                return RegistrationOtp::cooldown($seconds);
            }

            $recipient = $invite;
            $code = $otp->issue($invite, 'invite:'.$invite->token_digest);

            return response()->json(['status' => 'success', 'message' => 'A code was sent to your email.']);
        });

        return $response->isSuccessful() && ! $otp->send($recipient, $code) ? RegistrationOtp::mailFailure() : $response;
    }

    public function complete(Request $request, RegistrationOtp $otp): JsonResponse
    {
        $validated = $request->validate([
            'otp' => ['required', 'string', 'regex:/\A[0-9]{6}\z/'],
            'password' => EmployeePasswords::rules(),
        ]);

        try {
            return $this->withInvitation($request, function (EmployeeInvitation $invite) use ($otp, $validated): JsonResponse {
                if ($failure = $otp->check($invite, 'invite:'.$invite->token_digest, $validated['otp'])) {
                    return $failure;
                }

                if (Employee::query()->where('login_email', $invite->email)->lockForUpdate()->first() !== null) {
                    return RegistrationOtp::error('account_exists', 'An account already exists for this email. Contact your BOCS administrator.', 409);
                }

                $employee = new Employee([
                    'first_name' => $invite->first_name,
                    'last_name' => $invite->last_name,
                    'nickname' => $invite->first_name,
                    'email' => $invite->email,
                    'job_id' => $invite->job_id,
                    'password' => Hash::make($validated['password']),
                    'is_active' => true,
                ]);
                $employee->email_verified_at = now();
                $employee->save();
                $employee->Logs()->create(['job_id' => $employee->job_id, 'action' => 'Completed invitation registration']);
                $invite->delete();

                return response()->json(['status' => 'success', 'message' => 'Registration complete. You can now sign in.'], 201);
            });
        } catch (UniqueConstraintViolationException) {
            return RegistrationOtp::error('account_exists', 'An account already exists for this email. Contact your BOCS administrator.', 409);
        }
    }

    private function withInvitation(Request $request, Closure $action): JsonResponse
    {
        $validated = $request->validate(['token' => ['required', 'string', 'regex:/\A[a-f0-9]{64}\z/']]);

        return DB::transaction(function () use ($validated, $action) {
            $invite = EmployeeInvitation::query()->where('token_digest', hash('sha256', $validated['token']))->lockForUpdate()->first();

            if ($invite === null || ! $invite->expires_at->isFuture()) {
                return RegistrationOtp::error('invitation_expired', 'This invitation is invalid or has expired. Ask your BOCS administrator to send a new one.', 410);
            }

            $inviter = $invite->inviter;
            if (! $inviter?->is_active || ! $invite->job?->is_active
                || Gate::forUser($inviter)->denies('assign-employee-job', $invite->job)) {
                return RegistrationOtp::error('invitation_unavailable', 'This invitation is unavailable. Ask your BOCS administrator to send a new one.', 410);
            }

            return $action($invite);
        });
    }

    private function renew(EmployeeInvitation $invite): string
    {
        $token = bin2hex(random_bytes(32));
        $invite->forceFill([
            ...RegistrationOtp::CLEAR,
            'token_digest' => hash('sha256', $token),
            'expires_at' => now()->addHours(48),
        ])->save();

        return $token;
    }

    private function deliver(EmployeeInvitation $invite, #[\SensitiveParameter] string $token, int $status): JsonResponse
    {
        $url = FrontendUrl::base().'/register#token='.$token;
        if (! RegistrationOtp::deliver($invite->email, new EmployeeInvitationLink($url))) {
            return RegistrationOtp::error('invitation_email_failed', 'The invitation was saved but the email could not be sent. Reissue it from Pending Invitations.', 503);
        }

        return response()->json(['status' => 'success', 'message' => 'Invitation sent.'], $status);
    }
}
