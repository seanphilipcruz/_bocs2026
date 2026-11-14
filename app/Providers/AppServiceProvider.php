<?php

namespace App\Providers;

use App\Models\Employee;
use App\Models\Job;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Docker uses a managed volume for secure key permissions. Production
        // can omit this setting and use Passport's default storage directory.
        if ($keyPath = config('auth.passport_key_path')) {
            Passport::loadKeysFrom($keyPath);
        }

        // The imported Passport 10 database uses incremental integer client IDs.
        Passport::$clientUuids = false;

        Gate::define('manage-employee-accounts', fn (Employee $employee): bool => in_array((string) $employee->Job?->level, ['0', '1'], true)
        );

        Gate::define('view-employee-account', fn (Employee $employee, string $id): bool => (string) $employee->getAuthIdentifier() === $id
            || Gate::forUser($employee)->allows('manage-employee-accounts')
        );

        // Changing a job's level also changes the access of its assigned accounts.
        Gate::define('manage-job-levels', fn (Employee $employee): bool => (string) $employee->Job?->level === '0'
        );

        Gate::define('manage-employee-target', fn (Employee $actor, Employee $target): bool => (string) $actor->Job?->level === '0'
            || ((string) $actor->Job?->level === '1' && in_array((string) $target->Job?->level, ['1', '2', '3', '4', '5'], true))
        );

        Gate::define('assign-employee-job', fn (Employee $actor, Job $job): bool => (string) $actor->Job?->level === '0'
            || ((string) $actor->Job?->level === '1' && in_array((string) $job->level, ['1', '2', '3', '4', '5'], true))
        );

        Gate::define('view-activity-logs', fn (Employee $actor): bool => (string) $actor->Job?->level === '0'
            || ((string) $actor->Job?->level === '2' && request()->query('logs') === 'sales')
        );

        Gate::define('view-sales-kpis', fn (Employee $employee): bool => in_array((string) $employee->Job?->level, ['0', '1', '2'], true)
        );
    }
}
