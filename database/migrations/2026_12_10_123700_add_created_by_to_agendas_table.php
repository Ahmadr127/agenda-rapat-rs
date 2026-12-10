<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tambah created_by pada agendas untuk fitur "Agenda Saya" (agenda yang dibuat oleh user).
     */
    public function up(): void
    {
        if (! Schema::hasTable('agendas')) {
            return;
        }

        if (! Schema::hasColumn('agendas', 'created_by')) {
            Schema::table('agendas', function (Blueprint $table) {
                $table->foreignId('created_by')
                    ->nullable()
                    ->after('id')
                    ->constrained('users')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('agendas') || ! Schema::hasColumn('agendas', 'created_by')) {
            return;
        }

        Schema::table('agendas', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
        });
    }
};
