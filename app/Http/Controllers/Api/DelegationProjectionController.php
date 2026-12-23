<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PayrollPeriod;
use App\Models\Paie\AnneeAcademique;
use App\Models\Parametrage\Ia;
use App\Services\DelegationProjectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DelegationProjectionController extends Controller
{
    public function __construct(
        private readonly DelegationProjectionService $service
    ) {
    }

    /**
     * Vérifier l'accès national au module Projection.
     */
    private function verifierAcces(Request $request): void
    {
        $user = $request->user();

        abort_unless($user, 401);

        abort_if(
            $user->hasRole('gestionnaire_ia')
            || $user->hasRole('agent_decpc'),
            403,
            'Ce module est réservé à l’administration centrale.'
        );

        abort_unless(
            $user->hasRole('super_admin')
            || $user->hasPermission('paie.projection.read'),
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

            'periodes_paie' => PayrollPeriod::query()
                ->orderBy('start_date')
                ->get([
                    'id',
                    'code',
                    'label',
                    'annee_academique_id',
                    'start_date',
                    'end_date',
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

            'horizons' => [
                [
                    'value' => 1,
                    'label' => '1 mois',
                ],
                [
                    'value' => 3,
                    'label' => '3 mois',
                ],
                [
                    'value' => 6,
                    'label' => '6 mois',
                ],
                [
                    'value' => 12,
                    'label' => 'Jusqu’à la fin du cycle',
                ],
            ],

            'types_edition' => [
                [
                    'value' => 'salaire',
                    'label' => 'Projection sur salaire',
                    'enabled' => true,
                ],
            ],

        ])->header('Cache-Control', 'private, no-store');
    }

    /**
     * Calculer les projections budgétaires.
     *
     * Aucune création ou modification d'engagement.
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

            'period_id' => [
                'required',
                'integer',
                'exists:payroll_periods,id',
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
                    ->whereNull('deleted_at')
                    ->where('est_actif', true),
            ],

            'horizon' => [
                'nullable',
                'integer',
                'min:1',
                'max:12',
            ],

            'type_edition' => [
                'nullable',
                Rule::in(['salaire']),
            ],

            'ief_id' => ['prohibited'],

            'numero_carton' => ['prohibited'],
        ]);

        /*
         * Vérifier la cohérence entre l'année académique
         * et la période de référence.
         */
        $periodeValide = PayrollPeriod::query()
            ->where('id', $filters['period_id'])
            ->where(
                'annee_academique_id',
                $filters['annee_academique_id']
            )
            ->exists();

        if (! $periodeValide) {
            throw ValidationException::withMessages([
                'period_id' =>
                    'La période ne correspond pas à l’année académique.',
            ]);
        }

        $filters['horizon'] = (int) (
            $filters['horizon'] ?? 12
        );

        $filters['type_edition'] =
            $filters['type_edition'] ?? 'salaire';

        return response()->json(
            $this->service->consulter($filters)
        )->header('Cache-Control', 'private, no-store');
    }
}