<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Admin\Personnel\TeacherRetirementController;
use App\Models\Personnel\Enseignant;
use App\Services\Administration\Personnel\EnseignantService;
use App\Support\TeacherRetirement;
use Illuminate\Http\Request;
use Tests\Concerns\BuildsTeacherSchema;
use Tests\TestCase;

/** Alerte retraite : 60 ans, un mois avant la date, persistante jusqu'à la déclaration. */
class TeacherRetirementAlertTest extends TestCase
{
    use BuildsTeacherSchema;

    private EnseignantService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildTeacherSchema();
        $this->service = app(EnseignantService::class);
        $this->travelTo('2026-12-09 10:00:00');
    }

    private function teacher(string $matricule, ?string $birth, string $statut = 'en_activite'): Enseignant
    {
        return $this->service->create([
            'matricule' => $matricule, 'nom' => 'Diop', 'prenom' => 'Awa', 'statut_enseignant_id' => 2,
            'ia_id' => 1, 'ief_id' => 2, 'statut' => $statut, 'est_actif' => true, 'date_naissance' => $birth,
        ], 8);
    }

    public function test_alert_window_opens_one_month_before_sixty_and_persists_after(): void
    {
        $this->teacher('202600001/A', '1967-01-10');  // 60 ans le 10/01/2027 : plus d'un mois → pas encore
        $this->teacher('202600002/B', '1967-01-09');  // 60 ans le 09/01/2027 : exactement un mois → alerte
        $this->teacher('202600003/C', '1966-12-20');  // dans 11 jours → alerte
        $this->teacher('202600004/D', '1965-03-01');  // date dépassée, non déclaré → alerte persistante
        $this->teacher('202600005/E', '1965-03-01', 'retraite');  // résolu
        $this->teacher('202600006/F', '1960-01-01', 'decede');    // résolu (sorti)
        $this->teacher('202600007/G', null);                      // pas de date de naissance

        $alerts = TeacherRetirement::scope(Enseignant::query())->orderBy('matricule')->pluck('matricule')->all();
        $this->assertSame(['202600002/B', '202600003/C', '202600004/D'], $alerts);

        $this->assertSame(['date_retraite' => '2026-12-20', 'alerte_retraite' => true, 'jours_avant_retraite' => 11],
            TeacherRetirement::fields('1966-12-20', 'en_activite'));
        $this->assertSame(-648, TeacherRetirement::fields('1965-03-01', 'suspension_provisoire')['jours_avant_retraite']);
        $this->assertFalse(TeacherRetirement::fields('1967-01-10', 'en_activite')['alerte_retraite']);
        $this->assertSame('2027-01-10', TeacherRetirement::fields('1967-01-10', 'en_activite')['date_retraite']);
        $this->assertSame([null, false, null], array_values(TeacherRetirement::fields(null, 'en_activite')));
    }

    public function test_declaring_retirement_resolves_the_alert(): void
    {
        $teacher = $this->teacher('202600010/A', '1966-12-20');
        $this->assertSame(1, TeacherRetirement::scope(Enseignant::query())->count());

        $this->service->update($teacher->fresh(), ['statut' => 'retraite', 'date_statut' => '2026-12-20'], 8);

        $this->assertSame(0, TeacherRetirement::scope(Enseignant::query())->count());
        $this->assertFalse($teacher->fresh()->est_actif);
    }

    public function test_api_lists_alerts_with_retirement_date_and_overdue_count(): void
    {
        $this->teacher('202600020/A', '1966-12-20');
        $this->teacher('202600021/B', '1965-03-01');
        $this->teacher('202600022/C', '1980-05-05');

        $json = app(TeacherRetirementController::class)->index(Request::create('/x'))->getData(true);

        $this->assertSame(['202600021/B', '202600020/A'], array_column($json['data'], 'matricule'));
        $this->assertSame('2025-03-01', $json['data'][0]['date_retraite']);
        $this->assertSame(['total' => 2, 'echues' => 1, 'age' => 60, 'preavis_mois' => 1], $json['meta']);
    }

    public function test_declare_endpoint_resolves_alert_and_refuses_future_date_or_teacher_without_alert(): void
    {
        $teacher = $this->teacher('202600030/A', '1965-03-01');
        $young = $this->teacher('202600031/B', '1980-05-05');
        $controller = app(TeacherRetirementController::class);

        try {
            $controller->declare(Request::create('/x', 'POST', ['date_statut' => '2026-12-31']), $teacher->id, $this->service);
            $this->fail('Date future acceptée.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('date_statut', $e->errors());
        }
        try {
            $controller->declare(Request::create('/x', 'POST', ['date_statut' => '2026-12-01']), $young->id, $this->service);
            $this->fail('Enseignant hors alerte déclaré.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }

        $json = $controller->declare(Request::create('/x', 'POST', ['date_statut' => '2025-03-01']), $teacher->id, $this->service)->getData(true);
        $this->assertSame(['retraite', '2025-03-01', false], [$json['data']['statut'], $json['data']['date_statut'], $json['data']['est_actif']]);
        $this->assertSame(0, TeacherRetirement::scope(Enseignant::query())->count());
        $this->assertSame('retraite', \Illuminate\Support\Facades\DB::table('enseignant_statut_historiques')->where('enseignant_id', $teacher->id)->orderByDesc('id')->value('nouveau_statut'));
    }
}
