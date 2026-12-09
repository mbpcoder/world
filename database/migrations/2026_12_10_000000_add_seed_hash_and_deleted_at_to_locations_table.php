<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private string $tableName;

    public function __construct()
    {
        $this->tableName = config('world.table_name');
    }

    public function up(): void
    {
        // Column positions apply on MySQL/MariaDB only; other drivers append.
        Schema::table($this->tableName, function (Blueprint $table) {
            // Hash of the values the seeder last wrote; a mismatch means the row was edited.
            $table->string('seed_hash', 64)->nullable()->after('priority');
            $table->timestamp('deleted_at')->nullable()->index()->after('updated_at');
        });
    }

    public function down(): void
    {
        Schema::table($this->tableName, function (Blueprint $table) {
            $table->dropIndex(['deleted_at']);
            $table->dropColumn(['seed_hash', 'deleted_at']);
        });
    }
};
