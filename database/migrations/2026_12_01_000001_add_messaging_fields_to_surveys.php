<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Wording email dan pilihan template WhatsApp per template CSAT.
     *
     * Kolom email nullable: kosong berarti memakai konten default. Pilihan WA
     * juga nullable supaya workspace yang belum memilih tetap mengikuti
     * konfigurasi server (CXP_WA_TEMPLATE_ID / CXP_WA_TEMPLATE_IDS).
     */
    public function up(): void
    {
        Schema::table('surveys', function (Blueprint $table) {
            $table->string('csat_email_subject', 255)->nullable();
            $table->text('csat_email_body')->nullable();
            $table->string('csat_wa_template_id', 191)->nullable();
            $table->string('csat_wa_template_name', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('surveys', function (Blueprint $table) {
            $table->dropColumn([
                'csat_email_subject',
                'csat_email_body',
                'csat_wa_template_id',
                'csat_wa_template_name',
            ]);
        });
    }
};
