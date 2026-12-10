<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Traçabilité du statut (situation) de l'enseignant : date_statut existe déjà,
 * on ajoute l'auteur du dernier changement. L'historique complet est dans
 * payroll_audit_logs (action teacher.status_changed).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('enseignants', 'statut_modifie_par')) {
            Schema::table('enseignants', function (Blueprint $table): void {
                $table->foreignId('statut_modifie_par')->nullable()->after('date_statut')
                    ->constrained('users')->nullOnDelete();
            });
        }

        // Un enseignant décédé, en abandon ou retraité ne travaille plus.
        DB::table('enseignants')->whereIn('statut', ['decede', 'abandon', 'retraite'])
            ->where('est_actif', true)->update(['est_actif' => false]);
    }

    public function down(): void
    {
        if (! Schema::hasColumn('enseignants', 'statut_modifie_par')) {
            return;
        }
        Schema::table('enseignants', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('statut_modifie_par');
        });
    }
};
