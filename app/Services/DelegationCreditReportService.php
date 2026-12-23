<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DelegationCreditReportService
{
    /**
     * Consulter les délégations de crédits
     * selon les critères sélectionnés.
     *
     * Ce service fonctionne uniquement en lecture.
     */
    public function consulter(array $filters): array
    {
        /*
        |--------------------------------------------------------------------------
        | Vérification du type d'édition
        |--------------------------------------------------------------------------
        */

        if (($filters['type_edition'] ?? 'salaire') !== 'salaire') {
            throw ValidationException::withMessages([
                'type_edition' =>
                    'Ce type d’édition n’est pas encore disponible.',
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Vérification du corps d'enseignant
        |--------------------------------------------------------------------------
        */

        $corps = DB::table('corps_enseignant')
            ->where('id', $filters['corps_enseignant_id'])
            ->whereIn('code', ['VAC', 'PC'])
            ->first();

        if (!$corps) {
            throw ValidationException::withMessages([
                'corps_enseignant_id' =>
                    'Veuillez sélectionner un corps d’enseignant valide.',
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Construction de la requête
        |--------------------------------------------------------------------------
        */

        $query = DB::table('ventilations_credits as vc')

            ->join(
                'delegations_credits as dc',
                'dc.id',
                '=',
                'vc.delegation_credit_id'
            )

            ->join(
                'corps_enseignant as ce',
                'ce.id',
                '=',
                'vc.corps_enseignant_id'
            )

            ->join(
                'annee_academiques as aa',
                'aa.id',
                '=',
                'dc.annee_academique_id'
            )

            ->leftJoin(
                'ias as ia',
                'ia.id',
                '=',
                'vc.ia_id'
            )

            ->leftJoin(
                'iefs as ief',
                'ief.id',
                '=',
                'vc.ief_id'
            )

            ->where(
                'dc.annee_academique_id',
                $filters['annee_academique_id']
            )

            ->where(
                'vc.corps_enseignant_id',
                $filters['corps_enseignant_id']
            )

            ->where('vc.type_ventilation', 'salaire');

        /*
        |--------------------------------------------------------------------------
        | Filtre par IA
        |--------------------------------------------------------------------------
        */

        if (!empty($filters['ia_id'])) {
            $query->where(
                'vc.ia_id',
                $filters['ia_id']
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Filtre par IEF
        |--------------------------------------------------------------------------
        */

        if (!empty($filters['ief_id'])) {
            $query->where(
                'vc.ief_id',
                $filters['ief_id']
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Filtre par intervalle de dates
        |--------------------------------------------------------------------------
        */

        if (!empty($filters['date_debut'])) {
            $query->whereDate(
                'dc.date_delegation',
                '>=',
                $filters['date_debut']
            );
        }

        if (!empty($filters['date_fin'])) {
            $query->whereDate(
                'dc.date_delegation',
                '<=',
                $filters['date_fin']
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Récupération des ventilations
        |--------------------------------------------------------------------------
        */

        $records = $query
            ->select([
                'vc.id as ventilation_id',
                'dc.id as delegation_id',

                'dc.annee_academique_id',
                'aa.libelle as annee_academique',

                'dc.reference_lettre',
                'dc.objet',
                'dc.date_delegation',
                'dc.periode_paie',

                'vc.corps_enseignant_id',
                'ce.code as corps_code',
                'ce.libelle as corps_libelle',

                'vc.ia_id',
                'ia.code as ia_code',
                'ia.libelle as ia_libelle',

                'vc.ief_id',
                'ief.code as ief_code',
                'ief.libelle as ief_libelle',

                'vc.centre_execution',
                'vc.budget',
                'vc.activite',
                'vc.imputation_budgetaire',

                'vc.numero_autorisation',
                'vc.numero_carton',
                'vc.type_ventilation',

                'vc.montant',
            ])
            ->orderBy('dc.date_delegation')
            ->orderBy('dc.id')
            ->orderBy('ia.libelle')
            ->orderBy('vc.id')
            ->get();

        /*
        |--------------------------------------------------------------------------
        | Calcul des statistiques
        |--------------------------------------------------------------------------
        */

        $montantTotal = '0.00';

        foreach ($records as $record) {
            $record->montant = bcadd(
                (string) $record->montant,
                '0',
                2
            );

            $montantTotal = bcadd(
                $montantTotal,
                $record->montant,
                2
            );
        }

        $nombreVentilations = $records->count();

        $nombreDelegations = $records
            ->pluck('delegation_id')
            ->unique()
            ->count();

        $nombreIas = $records
            ->pluck('ia_id')
            ->filter()
            ->unique()
            ->count();

        $nombreIefs = $records
            ->pluck('ief_id')
            ->filter()
            ->unique()
            ->count();

        /*
        |--------------------------------------------------------------------------
        | Résultat de la consultation
        |--------------------------------------------------------------------------
        */

        return [
            'filters' => $filters,

            'stats' => [
                'nombre_delegations' => $nombreDelegations,
                'nombre_ventilations' => $nombreVentilations,
                'nombre_ias' => $nombreIas,
                'nombre_iefs' => $nombreIefs,
                'montant_total' => $montantTotal,
            ],

            'data' => $records->values(),
        ];
    }
}
