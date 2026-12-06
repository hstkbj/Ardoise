<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Motif de révocation : « new_year » = code expiré au changement d'année scolaire. */
    public function up(): void
    {
        Schema::table('parent_access_codes', function (Blueprint $table) {
            $table->string('revoked_reason', 20)->nullable()->after('revoked_at');
        });
    }

    public function down(): void
    {
        Schema::table('parent_access_codes', function (Blueprint $table) {
            $table->dropColumn('revoked_reason');
        });
    }
};
