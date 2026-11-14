<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $birthday = collect(Schema::getColumns('employees'))->firstWhere('name', 'birthday');

        if ($birthday['nullable']) {
            return;
        }

        Schema::table('employees', function (Blueprint $table) use ($birthday): void {
            $column = match ($birthday['type_name']) {
                'varchar' => $table->string('birthday', (int) substr($birthday['type'], strlen('varchar('))),
                'date' => $table->date('birthday'),
                default => throw new RuntimeException('Unsupported employees.birthday column type.'),
            };
            $column->nullable()->change();
        });
    }

    public function down(): void
    {
        // Registered employees can have no birthday.
    }
};
