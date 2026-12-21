<?php

namespace Tests\Feature;

use App\Models\Personnel\Enseignant;
use App\Services\Administration\Personnel\EnseignantService;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsTeacherSchema;
use Tests\TestCase;

class TeacherStatusTraceTest extends TestCase
{
    use BuildsTeacherSchema;

    private EnseignantService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildTeacherSchema();
        $this->service = app(EnseignantService::class);
    }

    private function teacher(array $changes = []): Enseignant
    {
        return $this->service->create(array_replace([
            'matricule' => '202600001/A', 'nom' => 'Diop', 'prenom' => 'Awa', 'statut_enseignant_id' => 2,
            'ia_id' => 1, 'ief_id' => 2, 'statut' => 'en_activite', 'est_actif' => true,
        ], $changes), 8);
    }

    public function test_creation_records_status_date_and_author(): void
    {
        $this->travelTo('2026-12-08 10:00:00');
        $teacher = $this->teacher();
        $this->assertSame('2026-12-08', $teacher->date_statut->toDateString());
        $this->assertSame(8, $teacher->statut_modifie_par);
        $this->assertTrue($teacher->est_actif);
    }

    public function test_deceased_abandoned_or_retired_teacher_is_deactivated_at_creation(): void
    {
        $teacher = $this->teacher(['statut' => 'decede', 'date_statut' => '2026-11-30']);
        $this->assertFalse($teacher->fresh()->est_actif);
        $this->assertSame('2026-11-30', $teacher->fresh()->date_statut->toDateString());
    }

    public function test_status_change_is_traced_audited_and_deactivates_then_reactivates(): void
    {
        $this->travelTo('2026-12-01 09:00:00');
        $teacher = $this->teacher();
        $this->travelTo('2026-12-08 09:00:00');

        // Le formulaire renvoie la date de l'ancien statut : c'est la date du jour qui est retenue.
        $this->service->update($teacher->fresh(), ['statut' => 'retraite', 'date_statut' => '2026-12-01'], 8);
        $fresh = $teacher->fresh();
        $this->assertSame('retraite', $fresh->statut);
        $this->assertFalse($fresh->est_actif);
        $this->assertSame('2026-12-08', $fresh->date_statut->toDateString());
        $this->assertSame(8, $fresh->statut_modifie_par);
        $log = DB::table('payroll_audit_logs')->where('action', 'teacher.status_changed')->sole();
        $this->assertSame(['statut' => 'en_activite', 'date_statut' => '2026-12-01', 'est_actif' => true], json_decode($log->before, true));
        $this->assertSame('retraite', json_decode($log->after, true)['statut']);

        // Retour en activité (erreur de saisie corrigée).
        $this->service->update($fresh, ['statut' => 'en_activite', 'date_statut' => '2026-12-05'], 8);
        $this->assertTrue($teacher->fresh()->est_actif);
        $this->assertSame('2026-12-05', $teacher->fresh()->date_statut->toDateString());
    }

    public function test_unrelated_update_neither_touches_status_trace_nor_logs(): void
    {
        $teacher = $this->teacher(['statut' => 'abandon', 'date_statut' => '2026-10-01']);
        $this->service->update($teacher->fresh(), ['nom' => 'Ndiaye', 'statut' => 'abandon', 'est_actif' => true], 8);
        $fresh = $teacher->fresh();
        $this->assertSame('2026-10-01', $fresh->date_statut->toDateString());
        $this->assertFalse($fresh->est_actif);
        $this->assertSame(0, DB::table('payroll_audit_logs')->where('action', 'teacher.status_changed')->count());
    }

    public function test_integration_mise_en_solde_deactivates_and_is_historised(): void
    {
        $this->travelTo('2026-01-05 09:00:00');
        $teacher = $this->teacher();
        $this->travelTo('2026-12-09 09:00:00');

        $this->service->update($teacher->fresh(), ['statut' => 'integre', 'date_statut' => '2026-11-01'], 8);
        $fresh = $teacher->fresh();
        $this->assertSame('integre', $fresh->statut);
        $this->assertSame('Intégré (mis en solde)', $fresh->statut_libelle);
        $this->assertFalse($fresh->est_actif, 'Mis en solde : sort de la paie SICORE.');
        $this->assertSame('2026-11-01', $fresh->date_statut->toDateString());

        $history = DB::table('enseignant_statut_historiques')->where('enseignant_id', $teacher->id)->orderBy('id')->get();
        $this->assertCount(2, $history);
        $this->assertSame(['creation', null, 'en_activite', '2026-01-05'], [$history[0]->origine, $history[0]->ancien_statut, $history[0]->nouveau_statut, substr($history[0]->date_statut, 0, 10)]);
        $this->assertSame(['saisie', 'en_activite', 'integre', '2026-11-01', 1], [$history[1]->origine, $history[1]->ancien_statut, $history[1]->nouveau_statut, substr($history[1]->date_statut, 0, 10), (int) $history[1]->ia_id]);
        $this->assertSame([1, 0], [(int) $history[1]->est_actif_avant, (int) $history[1]->est_actif_apres]);
        $this->assertSame(8, (int) $history[1]->modifie_par);

        // Historique exposé (plus récent d'abord).
        $api = $this->service->statutHistorique($fresh);
        $this->assertSame('integre', $api[0]['nouveau_statut']);
        $this->assertSame('Intégré (mis en solde)', $api[0]['nouveau_statut_libelle']);
        $this->assertSame('En activité', $api[0]['ancien_statut_libelle']);

        // Annulation (erreur de saisie) : réactivé, et l'annulation est elle aussi historisée.
        $this->service->update($fresh, ['statut' => 'en_activite'], 8);
        $this->assertTrue($teacher->fresh()->est_actif);
        $this->assertSame(3, DB::table('enseignant_statut_historiques')->where('enseignant_id', $teacher->id)->count());
    }

    public function test_unchanged_status_adds_no_history(): void
    {
        $teacher = $this->teacher();
        $this->service->update($teacher->fresh(), ['nom' => 'Ndiaye', 'statut' => 'en_activite'], 8);
        $this->assertSame(1, DB::table('enseignant_statut_historiques')->where('enseignant_id', $teacher->id)->count());
    }
}
