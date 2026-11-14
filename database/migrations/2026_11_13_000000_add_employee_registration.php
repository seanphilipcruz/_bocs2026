<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $columns = Schema::getColumnListing('employees');
        $definitions = [
            'login_email' => fn (Blueprint $table) => $table->string('login_email')->nullable()
                ->virtualAs('case when deleted_at is null then lower(trim(email)) else null end'),
            'email_verified_at' => fn (Blueprint $table) => $table->timestamp('email_verified_at')->nullable(),
            'verification_challenge' => fn (Blueprint $table) => $table->text('verification_challenge')->nullable(),
            'verification_expires_at' => fn (Blueprint $table) => $table->timestamp('verification_expires_at')->nullable(),
            'otp_digest' => fn (Blueprint $table) => $table->char('otp_digest', 64)->nullable(),
            'otp_expires_at' => fn (Blueprint $table) => $table->timestamp('otp_expires_at')->nullable(),
            'otp_sent_at' => fn (Blueprint $table) => $table->timestamp('otp_sent_at')->nullable(),
            'otp_attempts' => fn (Blueprint $table) => $table->unsignedTinyInteger('otp_attempts')->default(0),
        ];
        foreach (array_diff_key($definitions, array_flip($columns)) as $definition) {
            Schema::table('employees', $definition);
        }

        if (! Schema::hasIndex('employees', ['login_email'])) {
            $duplicates = DB::table('employees')->whereNotNull('login_email')
                ->select('login_email')->groupBy('login_email')->havingRaw('count(*) > 1')->exists();

            Schema::table('employees', function (Blueprint $table) use ($duplicates): void {
                if ($duplicates) {
                    $table->index('login_email');
                } else {
                    $table->unique('login_email');
                }
            });
        }

        if (Schema::hasTable('employee_invitations')) {
            return;
        }

        Schema::create('employee_invitations', function (Blueprint $table): void {
            $table->id();
            $table->string('first_name');
            $table->string('last_name');
            $table->string('email')->unique();
            $table->unsignedBigInteger('job_id');
            $table->unsignedBigInteger('invited_by');
            $table->char('token_digest', 64)->unique();
            $table->timestamp('expires_at');
            $table->char('otp_digest', 64)->nullable();
            $table->timestamp('otp_expires_at')->nullable();
            $table->timestamp('otp_sent_at')->nullable();
            $table->unsignedTinyInteger('otp_attempts')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_invitations');
        Schema::table('employees', function (Blueprint $table): void {
            if (Schema::hasIndex('employees', ['login_email'], 'unique')) {
                $table->dropUnique(['login_email']);
            } else {
                $table->dropIndex(['login_email']);
            }
            $table->dropColumn(['login_email', 'email_verified_at', 'verification_challenge', 'verification_expires_at', 'otp_digest',
                'otp_expires_at', 'otp_sent_at', 'otp_attempts']);
        });
    }
};
