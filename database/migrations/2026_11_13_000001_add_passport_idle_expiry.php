<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('passport.connection');
    }

    public function up(): void
    {
        $schema = Schema::connection($this->getConnection());
        if ($schema->hasColumn('oauth_access_tokens', 'idle_expires_at')) {
            return;
        }

        $schema->table('oauth_access_tokens', function (Blueprint $table): void {
            $table->timestamp('idle_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->getConnection());
        if (! $schema->hasColumn('oauth_access_tokens', 'idle_expires_at')) {
            return;
        }

        $schema->table('oauth_access_tokens', function (Blueprint $table): void {
            $table->dropColumn('idle_expires_at');
        });
    }
};
