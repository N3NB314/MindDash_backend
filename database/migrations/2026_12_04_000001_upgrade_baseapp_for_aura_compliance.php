<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

return new class extends Migration {
    public function up(): void
    {
        $sqlPath = database_path('sql/upgrade_aura_compliance.sql');
        if (File::exists($sqlPath)) {
            $statements = array_filter(array_map('trim', explode(';', File::get($sqlPath))));
            foreach ($statements as $statement) {
                if ($statement !== '' && ! str_starts_with($statement, '--')) {
                    DB::unprepared($statement);
                }
            }
        }
    }

    public function down(): void
    {
        // Migración acumulativa sobre BD productiva; no destructiva en rollback.
    }
};
