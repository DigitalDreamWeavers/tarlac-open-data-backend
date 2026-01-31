<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('contributes', function (Blueprint $table) {
            $table->string('map_header')->nullable()->after('map_icon');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('contributes', function (Blueprint $table) {
            $table->dropColumn('map_header');
        });
    }
};
