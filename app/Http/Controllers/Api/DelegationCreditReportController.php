<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Paie\AnneeAcademique;
use App\Models\Parametrage\Ia;
use App\Models\Parametrage\Ief;
use App\Services\DelegationCreditReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DelegationCreditReportController extends Controller
{
    public function __construct(
        private readonly DelegationCreditReportService $service
    ) {
    }

    /**
     * Vérifier l'accès national au module.
     */
    private function verifierAcces(Request $request): void
    {
        $user = $request->user();

        abort_unless($user, 401);

        abort_if(
            $user->hasRole('gestionnaire_ia'),
            403,
            'Ce module est réservé à l’administration centrale.'
        );

        abort_unless(
            $user->hasRole('super_admin')
                || $user->hasPermission('paie.edition-delegation.read'),
            403,
            'Vous ne disposez pas de cette permission.'
        );

        abort_unless(
            $user->perimetre() === null,
            403,
            'Ce module nécessite un accès national.'
        );
    }

    /**
     * Charger les référentiels du formulaire.
     */
    public function options(Request $request): JsonResponse
    {
        $this->verifierAcces($request);

        return response()->json([

            'annees_academiques' => AnneeAcademique::query()
                ->orderByDesc('date_debut')
                ->get([
                    'id',
                    'libelle',
                    'est_active',
                ]),

            'corps_enseignants' => DB::table('corps_enseignant')
                ->whereIn('code', ['VAC', 'PC'])
                ->orderBy('libelle')
                ->get([
                    'id',
                    'code',
                    'libelle',
                ]),

            'ias' => Ia::query()
                ->where('est_actif', true)
                ->orderBy('libelle')
                ->get([
                    'id',
                    'code',
                    'libelle',
                ]),

            'iefs' => Ief::query()
                ->where('est_actif', true)
                ->orderBy('libelle')
                ->get([
                    'id',
                    'code',
                    'libelle',
                    'ia_id',
                ]),

            'types_edition' => [
                [
                    'value' => 'salaire',
                    'label' => 'État sur salaire',
                    'enabled' => true,
                ],
                [
                    'value' => 'prime_scolaire',
                    'label' => 'État sur prime scolaire',
                    'enabled' => false,
                ],
            ],
        ]);
    }

    /**
     * Consulter l'état des délégations de crédits.
     */
    public function index(Request $request): JsonResponse
    {
        $this->verifierAcces($request);

        $filters = $request->validate([

            'annee_academique_id' => [
                'required',
                'integer',
                'exists:annee_academiques,id',
            ],

            'corps_enseignant_id' => [
                'required',
                'integer',
                Rule::exists('corps_enseignant', 'id')
                    ->whereIn('code', ['VAC', 'PC']),
            ],

            'ia_id' => [
                'nullable',
                'integer',
                Rule::exists('ias', 'id')
                    ->whereNull('deleted_at'),
            ],

            'ief_id' => [
                'nullable',
                'integer',
                Rule::exists('iefs', 'id')
                    ->whereNull('deleted_at'),
            ],

            'date_debut' => [
                'nullable',
                'date_format:Y-m-d',
            ],

            'date_fin' => [
                'nullable',
                'date_format:Y-m-d',
            ],

            'type_edition' => [
                'required',
                Rule::in(['salaire']),
            ],
        ]);

        /*
        |--------------------------------------------------------------------------
        | Vérification de l'intervalle de dates
        |--------------------------------------------------------------------------
        */

        if (
            !empty($filters['date_debut'])
            && !empty($filters['date_fin'])
            && $filters['date_fin'] < $filters['date_debut']
        ) {
            throw ValidationException::withMessages([
                'date_fin' =>
                    'La date de fin doit être supérieure ou égale à la date de début.',
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Vérification de la cohérence IA / IEF
        |--------------------------------------------------------------------------
        */

        if (!empty($filters['ief_id'])) {

            $ief = Ief::query()
                ->findOrFail($filters['ief_id']);

            if (
                !empty($filters['ia_id'])
                && (int) $ief->ia_id !== (int) $filters['ia_id']
            ) {
                throw ValidationException::withMessages([
                    'ief_id' =>
                        'Cette IEF ne correspond pas à l’IA sélectionnée.',
                ]);
            }

            $filters['ia_id'] = (int) $ief->ia_id;
        }

        /*
        |--------------------------------------------------------------------------
        | Consultation des délégations
        |--------------------------------------------------------------------------
        */

        return response()->json(
            $this->service->consulter($filters)
        );
    }
}
