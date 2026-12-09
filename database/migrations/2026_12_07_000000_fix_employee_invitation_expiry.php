<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_invitations', function (Blueprint $table): void {
            // Legacy MySQL can add ON UPDATE to a table's first TIMESTAMP.
            $table->dateTime('expires_at')->change();
        });
    }

    public function down(): void
    {
        Schema::table('employee_invitations', function (Blueprint $table): void {
            // An explicit default also prevents automatic updates on rollback.
            $table->timestamp('expires_at')->useCurrent()->change();
        });
    }
};
