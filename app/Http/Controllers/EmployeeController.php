<?php

namespace App\Http\Controllers;

use App\Http\Traits\LogTrait;
use App\Http\Traits\ProcessorTrait;
use App\Http\Traits\SystemDefaultsTrait;
use App\Models\Employee;
use App\Models\Job;
use App\Support\EmployeePasswords;
use App\Support\RegistrationOtp;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class EmployeeController extends Controller
{
    use LogTrait;
    use ProcessorTrait;
    use SystemDefaultsTrait;

    public function index(Request $request)
    {
        $employees = Employee::with('Job', 'Logs')->get();
        foreach ($employees as $employee) {
            $employee->can_manage_account = Gate::allows('manage-employee-target', $employee);
        }

        return response()->json([
            'employees' => $employees,
        ]);
    }

    public function show($id)
    {
        $employee = Employee::with('Job', 'Logs')->findOrFail($id);

        if ($employee['color'] != null || $employee['color'] === '') {
            $hex_color = $this->hexToRGB($employee['color']);

            $color = 'rgb('.implode(',', $hex_color).')';

            $employee['rgb_color'] = $color;
        }

        return response()->json([
            'employee' => $employee,
        ]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $profile = $request->validate([
            'first_name' => ['required', 'string', 'max:255'],
            'middle_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'birthday' => ['nullable', 'date_format:Y-m-d'],
            'color' => ['nullable', 'regex:/\A#[a-fA-F0-9]{6}(?:[a-fA-F0-9]{2})?\z/'],
            'email' => ['prohibited'],
        ]);

        return DB::transaction(function () use ($request, $profile): JsonResponse {
            $employee = Employee::query()->lockForUpdate()->findOrFail($request->user()->id);
            $employee->fill($profile);
            if ($employee->isDirty()) {
                $employee->save();
                $this->Log('Updated their profile information', $employee->id);
            }

            return response()->json([
                'message' => 'Your information has been updated.',
                'user' => $employee->load('Job'),
            ]);
        }, attempts: 3);
    }

    public function update($id, Request $request)
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => strtolower(trim($request->input('email')))]);
        }
        $validator = Validator::make($request->all(), [
            'last_name' => 'required',
            'first_name' => 'required',
            'birthday' => ['nullable', 'date_format:Y-m-d'],
            'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('employees', 'login_email')->ignore((int) $id)],
            'job_id' => ['required', 'integer', 'exists:jobs,id'],
            'color' => 'required',
        ]);

        if ($validator->passes()) {
            try {
                return DB::transaction(fn () => $this->updateEmployee($id, $request), attempts: 3);
            } catch (UniqueConstraintViolationException) {
                return RegistrationOtp::error('email_in_use', 'This email is already assigned to another employee.', 409);
            }
        }

        return $this->validationError($validator);
    }

    private function updateEmployee($id, Request $request)
    {
        Gate::authorize('assign-employee-job', Job::findOrFail($request->input('job_id')));
        $employee = Employee::with('Job')->lockForUpdate()->findOrFail($id);
        Gate::authorize('manage-employee-target', $employee);

        if ((int) $request->user()->id === (int) $employee->id && $request->has('email')
            && $request->input('email') !== strtolower(trim($employee->email))) {
            return RegistrationOtp::error('email_verification_required', 'Change your email address from Account Settings.');
        }

        if ($request->has('email') && Employee::query()->where('login_email', $request->input('email'))
            ->whereKeyNot($employee->id)->lockForUpdate()->first() !== null) {
            return RegistrationOtp::error('email_in_use', 'This email is already assigned to another employee.', 409);
        }

        if ($employee['first_name'] !== $request['first_name']) {
            $this->Log(
                'Updated '.$employee['first_name'].'\'s First Name to '.$request['first_name'], $this->authenticatedUser('id'));
        }

        if ($employee['middle_name'] !== $request['middle_name']) {
            $this->Log(
                'Updated '.$employee['first_name'].'\'s Middle Name to '.$request['middle_name'],
                $this->authenticatedUser('id')
            );
        }

        if ($employee['last_name'] !== $request['last_name']) {
            $this->Log(
                'Updated '.$employee['first_name'].'\'s Last Name to '.$request['last_name'],
                $this->authenticatedUser('id')
            );
        }

        if ($employee['job_id'] !== $request['job_id']) {
            $this->Log(
                'Updated '.$employee['first_name'].'\'s Level from '.$employee->Job->title.' to '.Job::with('Logs')->where('id', $request['job_id'])->first()->title,
                $this->authenticatedUser('id')
            );
        }

        if ($employee['color'] !== $request['color']) {
            $this->Log(
                'Updated '.$employee['first_name'].'\'s User Color from '.$employee['color'].' to '.$request['color'],
                $this->authenticatedUser('id')
            );
        }

        if ($employee['birthday'] !== $request['birthday']) {
            $this->Log(
                'Updated '.$employee['first_name'].'\'s Birthday to '.$request['birthday'],
                $this->authenticatedUser('id')
            );
        }

        $employee->fill($request->only([
            'last_name',
            'first_name',
            'middle_name',
            'nickname',
            'email',
            'birthday',
            'color',
            'job_id',
        ]));
        $emailChanged = $employee->isDirty('email') && strtolower(trim($employee->getOriginal('email'))) !== $employee->email;

        if ($emailChanged) {
            $employee->forceFill([
                ...RegistrationOtp::CLEAR,
                'email_verified_at' => null,
                'verification_challenge' => null,
                'verification_expires_at' => null,
                'password_reset_digest' => null,
                'password_reset_expires_at' => null,
            ]);
        }

        $employee->save();
        if ($emailChanged) {
            EmployeePasswords::revokeTokens($employee);
        }

        if ($this->authenticatedUser('id') == $id) {
            $user = Employee::with('Job')->findOrFail($this->authenticatedUser('id'));

            return response()->json([
                'status' => 'success',
                'message' => 'Your information has been updated!',
                'user' => $user,
            ]);
        } else {
            return response()->json([
                'status' => 'success',
                'message' => 'An employee\'s information has been updated!',
            ]);
        }
    }

    public function setStatus($id, Request $request)
    {
        $request->validate([
            'status' => ['required', 'integer', 'in:0,1'],
        ]);

        $authenticated_user = Auth::user();
        $user_level = (string) $authenticated_user->Job->level;

        if (! in_array($user_level, ['0', '1'], true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'You are not authorized to change employee access.',
            ], 403);
        }

        if ((int) $authenticated_user->id === (int) $id) {
            return response()->json([
                'status' => 'error',
                'message' => 'You cannot change your own account status.',
            ], 422);
        }

        $employee = Employee::with('Job', 'Logs')->findOrFail($id);
        Gate::authorize('manage-employee-target', $employee);
        $status = (int) $request->input('status');

        if ((int) $employee->is_active === $status) {
            return response()->json([
                'status' => 'success',
                'message' => $status === 1
                    ? 'The employee account is already active.'
                    : 'The employee account is already inactive.',
                'employee' => [
                    'id' => $employee->id,
                    'is_active' => (int) $employee->is_active,
                ],
            ]);
        }

        $employee->is_active = $status;
        $employee->password_reset_digest = null;
        $employee->password_reset_expires_at = null;
        $employee->save();

        $action = $status === 1 ? 'Activated' : 'Deactivated';
        $this->Log(
            $action.' '.$employee->first_name.' '.$employee->last_name.'\'s BOCS account.',
            $authenticated_user->id
        );

        return response()->json([
            'status' => 'success',
            'message' => $status === 1
                ? 'The employee account has been activated.'
                : 'The employee account has been deactivated.',
            'employee' => [
                'id' => $employee->id,
                'is_active' => (int) $employee->is_active,
            ],
        ]);
    }

    public function destroy($id)
    {
        // Obsolete, no deletion. company policy
    }

    public function changePassword($id, Request $request, EmployeePasswords $passwords)
    {
        $authenticatedUser = Auth::user();

        return DB::transaction(function () use ($id, $request, $passwords, $authenticatedUser) {
            $employee = Employee::query()->lockForUpdate()->findOrFail($id);
            $isOwnPassword = (int) $authenticatedUser->id === (int) $employee->id;

            if (! $isOwnPassword && Gate::denies('manage-employee-target', $employee)) {
                return response()->json([
                    'status' => 'error',
                    'code' => 'password_reset_forbidden',
                    'message' => 'You are not authorized to reset this employee\'s password.',
                ], 403);
            }

            $rules = ['password' => EmployeePasswords::rules()];
            if ($isOwnPassword) {
                $rules['current_password'] = ['required', 'string'];
            }
            $validated = $request->validate($rules);
            $failure = $passwords->replace($employee, $validated['password'], $isOwnPassword ? $validated['current_password'] : null);

            if ($failure !== null) {
                return EmployeePasswords::failure($failure);
            }

            $this->Log(
                ($isOwnPassword ? 'Changed ' : 'Reset ').$employee->first_name.'\'s password',
                $authenticatedUser->id
            );

            return response()->json([
                'status' => 'success',
                'message' => $isOwnPassword
                    ? EmployeePasswords::CHANGED_MESSAGE
                    : 'Password successfully reset. The employee must sign in again.',
            ]);
        });
    }
}
