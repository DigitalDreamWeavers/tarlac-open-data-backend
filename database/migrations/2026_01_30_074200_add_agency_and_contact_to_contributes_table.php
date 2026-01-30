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
            $table->string('agency')->nullable()->after('organization');
            $table->string('contact_number')->nullable()->after('agency');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('contributes', function (Blueprint $table) {
            $table->dropColumn(['agency', 'contact_number']);
        });
    }
};
