<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Imported databases can contain the migration records without the columns.
        foreach ([
            '2026_11_12_000000_add_employee_password_security_fields.php',
            '2026_11_13_000000_add_employee_registration.php',
            '2026_11_13_000001_add_passport_idle_expiry.php',
        ] as $file) {
            (require __DIR__.'/'.$file)->up();
        }
    }

    public function down(): void
    {
        // These columns belong to the original migrations and may contain live data.
    }
};
