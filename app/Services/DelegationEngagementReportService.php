<?php

namespace App\Services;

use App\Models\PayrollPeriod;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DelegationEngagementReportService
{
    /**
     * Consulter les engagements enregistrés.
     *
     * Ce service fonctionne exclusivement en lecture.
     */
    public function consulter(array $filters): array
    {
        $period = PayrollPeriod::query()
            ->findOrFail($filters['period_id']);

        $anneeId = (int) $filters['annee_academique_id'];

        if ((int) $period->annee_academique_id !== $anneeId) {
            throw ValidationException::withMessages([
                'period_id' => 'La période ne correspond pas à l’année académique.',
            ]);
        }

        $type = $filters['type_edition'] ?? 'salaire';

        if ($type !== 'salaire') {
            throw ValidationException::withMessages([
                'type_edition' => 'Ce type d’édition n’est pas encore disponible.',
            ]);
        }

        $corpsId = (int) $filters['corps_enseignant_id'];

        $corpsValide = DB::table('corps_enseignant')
            ->where('id', $corpsId)
            ->whereIn('code', ['VAC', 'PC'])
            ->exists();

        if (! $corpsValide) {
            throw ValidationException::withMessages([
                'corps_enseignant_id' => 'Veuillez sélectionner un corps valide.',
            ]);
        }

        $datePeriode = $period->start_date->toDateString();

        $moisSelectionne = $period->start_date->format('Y-m');

        /*
        |--------------------------------------------------------------------------
        | Périodes appartenant à l’année académique
        |--------------------------------------------------------------------------
        */

        $moisAutorises = PayrollPeriod::query()
            ->where('annee_academique_id', $anneeId)
            ->where('start_date', '<=', $datePeriode)
            ->get(['start_date'])
            ->map(fn ($p) => $p->start_date->format('Y-m'))
            ->unique()
            ->values()
            ->all();

        /*
        |--------------------------------------------------------------------------
        | Agrégation des engagements par ventilation
        |--------------------------------------------------------------------------
        */

        $engagements = DB::table('engagements_credits as ec')
            ->join(
                'payroll_periods as pp',
                'pp.id',
                '=',
                'ec.payroll_period_id'
            )
            ->where('pp.annee_academique_id', $anneeId)
            ->where(function ($query) use ($datePeriode, $period) {
                $query->where('pp.start_date', '<', $datePeriode)
                    ->orWhere('pp.id', $period->id);
            })
            ->select('ec.ventilation_credit_id')
            ->selectRaw(
                'SUM(CASE WHEN pp.start_date < ?
                    THEN ec.montant ELSE 0 END)
                    AS engagement_anterieur',
                [$datePeriode]
            )
            ->selectRaw(
                'SUM(CASE WHEN pp.id = ?
                    THEN ec.montant ELSE 0 END)
                    AS engagement_periode',
                [$period->id]
            )
            ->groupBy('ec.ventilation_credit_id');

        /*
        |--------------------------------------------------------------------------
        | Ventilations et informations administratives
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
            ->leftJoin('ias as ia', 'ia.id', '=', 'vc.ia_id')
            ->leftJoin('iefs as ief', 'ief.id', '=', 'vc.ief_id')
            ->leftJoinSub(
                $engagements,
                'eng',
                fn ($join) => $join->on(
                    'eng.ventilation_credit_id',
                    '=',
                    'vc.id'
                )
            )
            ->where('dc.annee_academique_id', $anneeId)
            ->where('vc.corps_enseignant_id', $corpsId)
            ->where('vc.type_ventilation', 'salaire');

        /*
        |--------------------------------------------------------------------------
        | Filtres complémentaires
        |--------------------------------------------------------------------------
        */

        if (! empty($filters['ia_id'])) {
            $query->where('vc.ia_id', $filters['ia_id']);
        }

        if (! empty($filters['ief_id'])) {
            $query->where('vc.ief_id', $filters['ief_id']);
        }

        if (isset($filters['numero_carton'])
            && trim((string) $filters['numero_carton']) !== '') {
            $query->where(
                'vc.numero_carton',
                trim((string) $filters['numero_carton'])
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Récupération des données
        |--------------------------------------------------------------------------
        */

        $ventilations = $query
            ->select([
                'vc.id as ventilation_credit_id',
                'vc.delegation_credit_id',
                'dc.reference_lettre',
                'dc.objet',
                'dc.date_delegation',
                'dc.periode_paie',
                'dc.annee_academique_id',

                'vc.corps_enseignant_id',
                'ce.code as corps_code',
                'ce.libelle as corps',

                'vc.ia_id',
                'ia.libelle as ia',

                'vc.ief_id',
                'ief.libelle as ief',

                'vc.centre_execution',
                'vc.budget',
                'vc.activite',
                'vc.imputation_budgetaire',
                'vc.numero_autorisation',
                'vc.numero_carton',
                'vc.type_ventilation',

                'vc.montant as montant_ventile',
            ])
            ->selectRaw(
                'COALESCE(eng.engagement_anterieur, 0)
                    AS engagement_anterieur'
            )
            ->selectRaw(
                'COALESCE(eng.engagement_periode, 0)
                    AS engagement_periode'
            )
            ->orderBy('ia.libelle')
            ->orderBy('dc.date_delegation')
            ->orderBy('vc.id')
            ->get();

        /*
        |--------------------------------------------------------------------------
        | Statistiques financières
        |--------------------------------------------------------------------------
        */

        $stats = [
            'nombre_ventilations' => 0,
            'montant_ventile' => '0.00',
            'engagement_anterieur' => '0.00',
            'engagement_periode' => '0.00',
            'engagement_cumule' => '0.00',
            'montant_disponible' => '0.00',
        ];

        $rows = [];

        $anomalies = [];

        foreach ($ventilations as $ventilation) {

            $moisDelegation = $this->normaliserPeriode(
                (string) $ventilation->periode_paie
            );

            // Exclure les périodes invalides ou hors année académique.
            if (
                $moisDelegation === null
                || ! in_array($moisDelegation, $moisAutorises, true)
            ) {
                if (
                    bccomp((string) $ventilation->engagement_anterieur, '0', 2) !== 0
                    || bccomp((string) $ventilation->engagement_periode, '0', 2) !== 0
                ) {
                    $anomalies[] = [
                        'ventilation_credit_id' => $ventilation->ventilation_credit_id,
                        'message' => 'Engagement associé à une période de délégation non éligible.',
                    ];
                }

                continue;
            }

            // Ne jamais inclure une délégation future.
            if ($moisDelegation > $moisSelectionne) {
                continue;
            }

            $montantVentile = bcadd(
                (string) $ventilation->montant_ventile,
                '0',
                2
            );

            $engagementAnterieur = bcadd(
                (string) $ventilation->engagement_anterieur,
                '0',
                2
            );

            $engagementPeriode = bcadd(
                (string) $ventilation->engagement_periode,
                '0',
                2
            );

            $engagementCumule = bcadd(
                $engagementAnterieur,
                $engagementPeriode,
                2
            );

            $montantDisponible = bcsub(
                $montantVentile,
                $engagementCumule,
                2
            );

            $row = (array) $ventilation;

            $row['montant_ventile'] = $montantVentile;
            $row['engagement_anterieur'] = $engagementAnterieur;
            $row['engagement_periode'] = $engagementPeriode;
            $row['engagement_cumule'] = $engagementCumule;
            $row['montant_disponible'] = $montantDisponible;

            $row['est_engage'] = bccomp(
                $engagementCumule,
                '0.00',
                2
            ) > 0;

            $row['credit_depasse'] = bccomp(
                $montantDisponible,
                '0.00',
                2
            ) < 0;

            $rows[] = $row;

            $stats['nombre_ventilations']++;

            foreach ([
                'montant_ventile',
                'engagement_anterieur',
                'engagement_periode',
                'engagement_cumule',
                'montant_disponible',
            ] as $champ) {
                $stats[$champ] = bcadd(
                    $stats[$champ],
                    $row[$champ],
                    2
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Résultat final
        |--------------------------------------------------------------------------
        */

        return [
            'periode' => [
                'id' => $period->id,
                'code' => $period->code,
                'label' => $period->label,
                'start_date' => $datePeriode,
                'annee_academique_id' => $anneeId,
            ],

            'filters' => $filters,

            'stats' => $stats,

            'data' => $rows,

            'anomalies' => $anomalies,
        ];
    }

    /**
     * Convertir une période de délégation en YYYY-MM.
     *
     * Exemple : NOVEMBRE 2027 => 2027-11.
     */
    private function normaliserPeriode(string $periode): ?string
    {
        $periode = Str::upper(
            Str::ascii(trim($periode))
        );

        $mois = [
            'JANVIER' => '01',
            'FEVRIER' => '02',
            'MARS' => '03',
            'AVRIL' => '04',
            'MAI' => '05',
            'JUIN' => '06',
            'JUILLET' => '07',
            'AOUT' => '08',
            'SEPTEMBRE' => '09',
            'OCTOBRE' => '10',
            'NOVEMBRE' => '11',
            'DECEMBRE' => '12',
        ];

        if (! preg_match(
            '/^([A-Z]+)\s+(\d{4})$/',
            $periode,
            $matches
        )) {
            return null;
        }

        $numeroMois = $mois[$matches[1]] ?? null;

        if ($numeroMois === null) {
            return null;
        }

        return $matches[2].'-'.$numeroMois;
    }
}
