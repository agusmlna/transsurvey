<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Agent penangani tiket TransCXP pada undangan CSAT.
     *
     * Datanya opsional dan dipakai untuk menampilkan agent di daftar respons,
     * laporan, dan tabel status CSAT tanpa bergantung pada sesi SSO.
     */
    public function up(): void
    {
        Schema::table('invitations', function (Blueprint $table) {
            $table->string('agent_id', 191)->nullable();
            $table->string('agent_name', 255)->nullable();
            $table->string('agent_email', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invitations', function (Blueprint $table) {
            $table->dropColumn(['agent_id', 'agent_name', 'agent_email']);
        });
    }
};
