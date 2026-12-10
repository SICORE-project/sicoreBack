<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PayrollPeriod;
use App\Models\Paie\AnneeAcademique;
use App\Models\Parametrage\Ia;
use App\Models\Parametrage\Ief;
use App\Services\DelegationEngagementReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DelegationEngagementController extends Controller
{
    public function __construct(
        private readonly DelegationEngagementReportService $service
    ) {
    }

    /**
     * Vérifier l'accès national au module.
     */
    private function verifierAcces(Request $request): void
    {
        $user = $request->user();

        abort_unless($user, 401);

        // Les gestionnaires IA ne peuvent pas accéder au module.
        abort_if(
            $user->hasRole('gestionnaire_ia'),
            403,
            'Ce module est réservé à l’administration centrale.'
        );

        // Vérifier la permission de consultation.
        abort_unless(
            $user->hasRole('super_admin')
                || $user->hasPermission('paie.edition-engagement.read'),
            403,
            'Vous ne disposez pas de cette permission.'
        );

        // Refuser les profils ayant un périmètre géographique limité.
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
     * Consulter les engagements par délégation.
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
                    ->whereNull('deleted_at'),
            ],

            'ief_id' => [
                'nullable',
                'integer',
                Rule::exists('iefs', 'id')
                    ->whereNull('deleted_at'),
            ],

            'numero_carton' => [
                'nullable',
                'string',
                'max:255',
            ],

            'type_edition' => [
                'required',
                Rule::in(['salaire']),
            ],
        ]);

        /*
        |--------------------------------------------------------------------------
        | Vérifier la cohérence de la période de paie
        |--------------------------------------------------------------------------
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
                    'La période de paie ne correspond pas à l’année académique.',
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Vérifier la cohérence IA / IEF
        |--------------------------------------------------------------------------
        */

        if (! empty($filters['ief_id'])) {

            $ief = Ief::query()
                ->findOrFail($filters['ief_id']);

            if (
                ! empty($filters['ia_id'])
                && (int) $ief->ia_id !== (int) $filters['ia_id']
            ) {
                throw ValidationException::withMessages([
                    'ief_id' =>
                        'Cette IEF ne correspond pas à l’IA sélectionnée.',
                ]);
            }

            // Déduire automatiquement l'IA si seule l'IEF est sélectionnée.
            $filters['ia_id'] = (int) $ief->ia_id;
        }

        /*
        |--------------------------------------------------------------------------
        | Normaliser le numéro de carton
        |--------------------------------------------------------------------------
        */

        if (isset($filters['numero_carton'])) {
            $filters['numero_carton'] = trim(
                (string) $filters['numero_carton']
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Consultation des engagements enregistrés
        |--------------------------------------------------------------------------
        */

        return response()->json(
            $this->service->consulter($filters)
        );
    }
}
