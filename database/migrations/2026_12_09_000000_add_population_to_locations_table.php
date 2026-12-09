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
        // Placed right after is_province_capital, i.e. before center (MySQL/MariaDB only;
        // other drivers ignore column positioning and append it at the end).
        Schema::table($this->tableName, function (Blueprint $table) {
            $table->unsignedBigInteger('population')->nullable()->after('is_province_capital');
        });
    }

    public function down(): void
    {
        Schema::table($this->tableName, function (Blueprint $table) {
            $table->dropColumn('population');
        });
    }
};
