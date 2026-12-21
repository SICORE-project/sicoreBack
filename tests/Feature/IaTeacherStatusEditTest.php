<?php

namespace Tests\Feature;

use App\Http\Requests\Ia\UpdateIaTeacherRequest;
use App\Models\Admin\User;
use App\Services\Administration\IaScope;
use App\Services\Administration\Personnel\EnseignantService;
use App\Services\PayrollEditionService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsTeacherSchema;
use Tests\TestCase;

/** Le gestionnaire IA modifie le statut (situation) d'un enseignant de son IA. */
class IaTeacherStatusEditTest extends TestCase
{
    use BuildsTeacherSchema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildTeacherSchema();
        if (! Schema::hasTable('payroll_edition_changes')) {
            Schema::create('payroll_edition_changes', function (Blueprint $t) {
                $t->id(); $t->integer('payroll_period_id')->nullable(); $t->integer('ia_id'); $t->integer('enseignant_id');
                $t->json('changes'); $t->integer('changed_by')->nullable(); $t->timestamps();
            });
        }
        if (! Schema::hasTable('enseignant_syndicat')) {
            Schema::create('enseignant_syndicat', function (Blueprint $t) {
                $t->id(); $t->integer('enseignant_id'); $t->integer('syndicat_id'); $t->boolean('est_actif')->default(true); $t->timestamps();
            });
        }
        // Gestionnaire rattaché à l'IA 1.
        $this->app->instance(IaScope::class, new class extends IaScope {
            public function id(User $user): int { return 1; }
        });
    }

    public function test_status_is_open_to_ia_manager(): void
    {
        $this->assertContains('statut', UpdateIaTeacherRequest::EDITABLE);
        $this->assertContains('date_statut', UpdateIaTeacherRequest::EDITABLE);
    }

    public function test_ia_manager_changes_status_with_trace_deactivation_and_journal(): void
    {
        $this->travelTo('2026-12-09 10:00:00');
        $teacher = app(EnseignantService::class)->create([
            'matricule' => '202600001/A', 'nom' => 'Diop', 'prenom' => 'Awa', 'statut_enseignant_id' => 2,
            'ia_id' => 1, 'ief_id' => 2, 'statut' => 'en_activite', 'est_actif' => true,
        ], 8);
        $user = new User();
        $user->id = 8;

        $service = app(PayrollEditionService::class);
        $result = $service->updateTeacher($user, $teacher->id, ['statut' => 'decede', 'date_statut' => '2026-12-02']);

        $fresh = $teacher->fresh();
        $this->assertSame('decede', $fresh->statut);
        $this->assertSame('2026-12-02', $fresh->date_statut->toDateString());
        $this->assertSame(8, $fresh->statut_modifie_par);
        $this->assertFalse($fresh->est_actif);
        $this->assertSame(['avant' => 'en_activite', 'apres' => 'decede'], array_intersect_key($result['changes']['statut'], ['avant' => 1, 'apres' => 1]));
        $this->assertSame(1, DB::table('payroll_edition_changes')->where('enseignant_id', $teacher->id)->count());
        $this->assertSame(1, DB::table('payroll_audit_logs')->where('action', 'teacher.status_changed')->count());

        // Formulaire : statut courant et liste proposée.
        $form = $service->teacherForm($user, $teacher->id);
        $this->assertSame('decede', $form['values']['statut']);
        $this->assertSame('2026-12-02', $form['values']['date_statut']);
        $this->assertContains('retraite', collect($form['options']['statuts'])->pluck('value')->all());
    }
}
