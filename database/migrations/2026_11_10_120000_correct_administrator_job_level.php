<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('jobs')->whereRaw('LOWER(TRIM(title)) = ?', ['administrator'])
            ->where('level', '0')->update(['level' => '1']);
    }

    public function down(): void
    {
        // A rollback must not silently restore Developer privileges to Administrators.
    }
};
