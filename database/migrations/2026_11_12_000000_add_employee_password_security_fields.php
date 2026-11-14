<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $columns = Schema::getColumnListing('employees');
        $definitions = [
            'password_history' => fn (Blueprint $table) => $table->text('password_history')->nullable(),
            'password_reset_digest' => fn (Blueprint $table) => $table->char('password_reset_digest', 64)->nullable(),
            'password_reset_expires_at' => fn (Blueprint $table) => $table->timestamp('password_reset_expires_at')->nullable(),
        ];

        foreach (array_diff_key($definitions, array_flip($columns)) as $definition) {
            Schema::table('employees', $definition);
        }
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table): void {
            $table->dropColumn(['password_history', 'password_reset_digest', 'password_reset_expires_at']);
        });
    }
};
