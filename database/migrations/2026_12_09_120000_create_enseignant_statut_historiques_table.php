<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Historique des statuts (situations) des enseignants : une ligne par statut pris
 * (création du dossier, puis chaque changement). Sert aux statistiques
 * (intégrations / mises en solde, décès, abandons, retraites… par période et par IA).
 * L'IA, l'IEF et le type d'enseignant sont figés au moment du changement.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enseignant_statut_historiques', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('enseignant_id')->index();
            $table->string('ancien_statut', 40)->nullable();
            $table->string('nouveau_statut', 40)->index();
            $table->date('date_statut')->index();
            $table->boolean('est_actif_avant')->nullable();
            $table->boolean('est_actif_apres');
            $table->unsignedBigInteger('statut_enseignant_id')->nullable();
            $table->unsignedBigInteger('ia_id')->nullable()->index();
            $table->unsignedBigInteger('ief_id')->nullable();
            $table->string('origine', 20)->default('saisie'); // creation | saisie | reprise
            $table->unsignedBigInteger('modifie_par')->nullable();
            $table->timestamps();
        });

        $this->backfill();
    }

    /**
     * Reprise de l'existant : les changements déjà journalisés (teacher.status_changed)
     * puis, pour chaque enseignant, son statut de départ.
     */
    private function backfill(): void
    {
        if (! Schema::hasTable('enseignants') || ! Schema::hasColumn('enseignants', 'statut')) {
            return;
        }
        $hasDate = Schema::hasColumn('enseignants', 'date_statut');
        $logs = Schema::hasTable('payroll_audit_logs')
            ? DB::table('payroll_audit_logs')->where('action', 'teacher.status_changed')->orderBy('id')->get()->groupBy('auditable_id')
            : collect();
        $now = now();

        DB::table('enseignants')->orderBy('id')->chunkById(500, function ($teachers) use ($logs, $hasDate, $now) {
            $rows = [];
            foreach ($teachers as $t) {
                $changes = $logs->get($t->id, collect());
                $first = $changes->first();
                $initial = $first ? (json_decode($first->before, true) ?: []) : null;
                $base = [
                    'enseignant_id' => $t->id,
                    'statut_enseignant_id' => $t->statut_enseignant_id ?? null,
                    'ia_id' => $t->ia_id ?? null,
                    'ief_id' => $t->ief_id ?? null,
                    'origine' => 'reprise',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                $created = substr((string) ($t->created_at ?? $now), 0, 10);
                $rows[] = $base + [
                    'ancien_statut' => null,
                    'nouveau_statut' => $initial['statut'] ?? ($t->statut ?: 'en_activite'),
                    'date_statut' => $initial['date_statut'] ?? ($first ? $created : (($hasDate ? $t->date_statut : null) ?: $created)),
                    'est_actif_avant' => null,
                    'est_actif_apres' => (bool) ($initial['est_actif'] ?? ($t->est_actif ?? true)),
                    'modifie_par' => $first ? null : ($t->statut_modifie_par ?? null),
                ];
                foreach ($changes as $log) {
                    $before = json_decode($log->before, true) ?: [];
                    $after = json_decode($log->after, true) ?: [];
                    $rows[] = array_replace($base, [
                        'ancien_statut' => $before['statut'] ?? null,
                        'nouveau_statut' => $after['statut'] ?? ($t->statut ?: 'en_activite'),
                        'date_statut' => $after['date_statut'] ?? substr((string) $log->created_at, 0, 10),
                        'est_actif_avant' => isset($before['est_actif']) ? (bool) $before['est_actif'] : null,
                        'est_actif_apres' => (bool) ($after['est_actif'] ?? true),
                        'modifie_par' => $log->user_id,
                        'created_at' => $log->created_at ?? $now,
                    ]);
                }
            }
            DB::table('enseignant_statut_historiques')->insert($rows);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enseignant_statut_historiques');
    }
};
