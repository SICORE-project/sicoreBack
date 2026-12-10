<?php

namespace App\Http\Controllers\Api\Admin\Personnel;

use App\Http\Controllers\Controller;
use App\Models\Personnel\Enseignant;
use App\Services\Administration\IaScope;
use App\Services\Administration\Personnel\EnseignantService;
use App\Services\PayrollEditionService;
use App\Support\TeacherRetirement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Alertes de départ à la retraite (60 ans, un mois avant la date) dans le périmètre
 * du gestionnaire. Persistantes : l'enseignant reste listé tant qu'il n'est pas
 * déclaré retraité (ou sorti : décédé, abandon, intégré, radié).
 */
class TeacherRetirementController extends Controller
{
    /** Administration (DRH, DAGE, IEF…) : périmètre de l'utilisateur. */
    public function index(Request $request): JsonResponse
    {
        return $this->alerts(Enseignant::query()->visibleTo($request->user()));
    }

    /** Gestionnaire IA : enseignants de son IA. */
    public function ia(Request $request, IaScope $scope): JsonResponse
    {
        return $this->alerts(Enseignant::query()->where('ia_id', $scope->id($request->user())));
    }

    /** Résolution de l'alerte : l'enseignant est déclaré retraité (administration). */
    public function declare(Request $request, int $id, EnseignantService $teachers): JsonResponse
    {
        $teacher = $teachers->find($id);
        $date = $this->retirementDate($request, $teacher);
        $teachers->update($teacher, ['statut' => 'retraite', 'date_statut' => $date], $request->user()?->id);

        return $this->declared($teacher->fresh());
    }

    /** Résolution de l'alerte par le gestionnaire IA (journalisée dans l'Édition de l'IA). */
    public function declareIa(Request $request, int $id, IaScope $scope, PayrollEditionService $edition): JsonResponse
    {
        $teacher = Enseignant::query()->where('ia_id', $scope->id($request->user()))->findOrFail($id);
        $date = $this->retirementDate($request, $teacher);
        $edition->updateTeacher($request->user(), $teacher->id, ['statut' => 'retraite', 'date_statut' => $date]);

        return $this->declared($teacher->fresh());
    }

    private function retirementDate(Request $request, Enseignant $teacher): string
    {
        abort_unless(TeacherRetirement::isAlert($teacher->date_naissance, $teacher->statut), 422,
            'Cet enseignant n’est pas en alerte de départ à la retraite (60 ans dans moins d’un mois, non encore déclaré).');
        $data = $request->validate([
            'date_statut' => ['required', 'date', 'before_or_equal:today'],
        ], [
            'date_statut.required' => 'Indiquez la date de départ à la retraite.',
            'date_statut.before_or_equal' => 'La date de départ à la retraite ne peut pas être dans le futur : déclarez-la à partir de cette date.',
        ]);

        return substr((string) $data['date_statut'], 0, 10);
    }

    private function declared(Enseignant $teacher): JsonResponse
    {
        return response()->json([
            'message' => trim($teacher->prenom.' '.$teacher->nom).' est déclaré(e) retraité(e) au '.$teacher->date_statut?->format('d/m/Y').' : l’alerte est levée et l’enseignant est désactivé.',
            'data' => ['id' => $teacher->id, 'statut' => $teacher->statut, 'date_statut' => $teacher->date_statut?->toDateString(), 'est_actif' => (bool) $teacher->est_actif],
        ]);
    }

    private function alerts($query): JsonResponse
    {
        $teachers = TeacherRetirement::scope($query)
            ->with(['ia:id,libelle', 'ief:id,libelle', 'statutEnseignant'])
            ->orderBy('date_naissance')->orderBy('id')
            ->limit(500)
            ->get();

        $rows = $teachers->map(fn (Enseignant $t) => [
            'id' => $t->id,
            'matricule' => $t->matricule,
            'prenom' => $t->prenom,
            'nom' => $t->nom,
            'date_naissance' => $t->date_naissance?->toDateString(),
            'statut' => $t->statut,
            'statut_libelle' => $t->statut_libelle,
            'type' => $t->statutEnseignant?->libelle,
            'ia' => $t->ia?->libelle,
            'ief' => $t->ief?->libelle,
        ] + TeacherRetirement::fields($t->date_naissance, $t->statut))->values();

        return response()->json([
            'data' => $rows,
            'meta' => [
                'total' => $rows->count(),
                'echues' => $rows->where('jours_avant_retraite', '<', 0)->count(),
                'age' => TeacherRetirement::AGE,
                'preavis_mois' => TeacherRetirement::PREAVIS_MOIS,
            ],
        ]);
    }
}
