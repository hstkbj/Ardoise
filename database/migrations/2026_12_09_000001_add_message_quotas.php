<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Quotas mensuels de messages par plan (null = illimité, 0 = aucun) et compteur durable par école.
     * L'ancien compteur SMS en cache est perdu à chaque redéploiement : celui-ci est en base.
     */
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->unsignedInteger('sms_quota')->nullable();
            $table->unsignedInteger('whatsapp_quota')->nullable();
        });

        Schema::create('message_usages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('channel', 16);   // sms | whatsapp
            $table->string('period', 7);     // 2026-12
            $table->unsignedInteger('count')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'channel', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_usages');
        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn(['sms_quota', 'whatsapp_quota']);
        });
    }
};
