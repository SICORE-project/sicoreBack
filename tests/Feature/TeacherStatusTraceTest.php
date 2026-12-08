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
}
