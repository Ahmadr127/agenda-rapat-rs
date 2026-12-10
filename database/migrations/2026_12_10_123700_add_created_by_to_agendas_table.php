<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tambah created_by pada agendas untuk fitur "Agenda Saya" (agenda yang dibuat oleh user).
     * Backfill best-effort dari event_leader -> employee.user_id untuk data prod yang sudah ada.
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

        // Backfill best-effort: agenda lama dianggap dibuat oleh user yang tertaut ke pimpinan agenda.
        if (Schema::hasTable('employees') && Schema::hasColumn('employees', 'user_id')) {
            $agendas = DB::table('agendas')
                ->whereNull('created_by')
                ->whereNotNull('event_leader_id')
                ->select('id', 'event_leader_id')
                ->get();

            foreach ($agendas as $agenda) {
                $userId = DB::table('employees')
                    ->where('id', $agenda->event_leader_id)
                    ->value('user_id');

                if ($userId) {
                    DB::table('agendas')->where('id', $agenda->id)->update(['created_by' => $userId]);
                }
            }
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
