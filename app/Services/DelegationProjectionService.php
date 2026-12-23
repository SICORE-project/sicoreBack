<?php

namespace App\Services;

use App\Models\PayrollPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use App\Models\Parametrage\Ia;

class DelegationProjectionService
{
    /**
     * Construire les périodes prévisionnelles
     * jusqu'à la fin du cycle de rémunération.
     *
     * Cycle : octobre à septembre.
     * Aucune écriture en base de données.
     */
    public function recupererCalendrier(
        int $anneeId,
        int $periodId,
        int $horizon = 12
    ): array {
        if ($horizon < 1 || $horizon > 12) {
            throw ValidationException::withMessages([
                'horizon' =>
                    'L’horizon doit être compris entre 1 et 12 mois.',
            ]);
        }

        $reference = PayrollPeriod::query()
            ->findOrFail($periodId);

        if (
            (int) $reference->annee_academique_id
            !== $anneeId
        ) {
            throw ValidationException::withMessages([
                'period_id' =>
                    'La période ne correspond pas à l’année académique.',
            ]);
        }

        $dateReference = CarbonImmutable::parse(
            $reference->start_date
        )->startOfMonth();

        /*
         * Déterminer la fin du cycle annuel.
         */
        $anneeFin = $dateReference->month >= 10
            ? $dateReference->year + 1
            : $dateReference->year;

        $finCycle = CarbonImmutable::create(
            $anneeFin,
            9,
            1
        )->startOfMonth();

        /*
         * Charger les périodes réelles.
         */
        $periodesExistantes = PayrollPeriod::query()
            ->where('annee_academique_id', $anneeId)
            ->orderBy('start_date')
            ->get()
            ->groupBy(
                fn ($periode) =>
                    $periode->start_date->format('Y-m')
            );

        $calendrier = [];

        $date = $dateReference->addMonth();

        while (
            $date->lessThanOrEqualTo($finCycle)
            && count($calendrier) < $horizon
        ) {
            $code = $date->format('Y-m');

            $correspondances = $periodesExistantes->get(
                $code,
                collect()
            );

            if ($correspondances->count() > 1) {
                throw ValidationException::withMessages([
                    'period_id' =>
                        'Plusieurs périodes existent pour le mois '.$code,
                ]);
            }

            $periode = $correspondances->first();

            $calendrier[] = [
                'period_id' => $periode?->id,
                'code' => $code,
                'label' => ucfirst(
                    $date->locale('fr')
                        ->translatedFormat('F Y')
                ),
                'start_date' => $date->toDateString(),
                'end_date' => $date->endOfMonth()
                    ->toDateString(),
                'est_virtuelle' => $periode === null,
            ];

            $date = $date->addMonth();
        }

        return [
            'annee_academique_id' => $anneeId,

            'periode_reference' => [
                'id' => $reference->id,
                'label' => $reference->label,
                'code' => $dateReference->format('Y-m'),
            ],

            'fin_cycle' => $finCycle
                ->endOfMonth()
                ->toDateString(),

            'horizon_demande' => $horizon,

            'nombre_periodes' => count($calendrier),

            'periodes' => $calendrier,
        ];
    }

        /**
     * Récupérer les crédits disponibles à la période
     * de référence, sans modifier les engagements.
     */
    public function recupererCredits(
        int $anneeId,
        int $periodId,
        int $corpsId,
        ?int $iaId = null
    ): array {
        $rapport = app(
            DelegationEngagementReportService::class
        )->consulter([
            'annee_academique_id' => $anneeId,
            'period_id' => $periodId,
            'corps_enseignant_id' => $corpsId,
            'ia_id' => $iaId,
            'type_edition' => 'salaire',
        ]);

        $enveloppes = [];

        foreach ($rapport['data'] as $row) {

            $credit = bcadd(
                (string) $row['montant_ventile'],
                '0',
                2
            );

            $engagement = bcadd(
                (string) $row['engagement_cumule'],
                '0',
                2
            );

            $disponible = bcsub(
                $credit,
                $engagement,
                2
            );

            $enveloppes[] = [
                'ventilation_credit_id' =>
                    (int) $row['ventilation_credit_id'],

                'delegation_credit_id' =>
                    (int) $row['delegation_credit_id'],

                'reference_lettre' =>
                    $row['reference_lettre'],

                'date_delegation' =>
                    $row['date_delegation'],

                'periode_paie' =>
                    $row['periode_paie'],

                'ia_id' => (int) $row['ia_id'],

                'ia' => $row['ia'],

                'ief_id' => $row['ief_id'] !== null
                    ? (int) $row['ief_id']
                    : null,

                'ief' => $row['ief'],

                'corps_id' =>
                    (int) $row['corps_enseignant_id'],

                'corps_code' => $row['corps_code'],

                'budget' => $row['budget'],

                'imputation_budgetaire' =>
                    $row['imputation_budgetaire'],

                'numero_carton' =>
                    $row['numero_carton'],

                'montant_ventile' => $credit,

                'engagement_cumule' => $engagement,

                'montant_disponible' => $disponible,

                'credit_depasse' => bccomp(
                    $disponible,
                    '0.00',
                    2
                ) < 0,
            ];
        }

        $stats = $rapport['stats'];

        $totalCredit = (string) $stats['montant_ventile'];

        $totalEngage = (string) $stats['engagement_cumule'];

        $tauxConsommation = bccomp(
            $totalCredit,
            '0.00',
            2
        ) > 0
            ? bcdiv(
                bcmul($totalEngage, '100', 6),
                $totalCredit,
                4
            )
            : null;

        return [
            'periode' => $rapport['periode'],

            'stats' => [
                'nombre_ventilations' =>
                    count($enveloppes),

                'montant_ventile' =>
                    $totalCredit,

                'engagement_cumule' =>
                    $totalEngage,

                'montant_disponible' =>
                    $stats['montant_disponible'],

                'taux_consommation' =>
                    $tauxConsommation,
            ],

            'enveloppes' => $enveloppes,

            'anomalies' => $rapport['anomalies'],
        ];
    }

        /**
     * Récupérer la dernière paie validée et générée
     * pour chaque IA et pour le corps sélectionné.
     *
     * Aucune écriture en base de données.
     */
    public function recupererPaiesReference(
        int $anneeId,
        int $periodId,
        int $corpsId,
        ?int $iaId = null
    ): array {
        $reference = PayrollPeriod::query()
            ->findOrFail($periodId);

        if (
            (int) $reference->annee_academique_id
            !== $anneeId
        ) {
            throw ValidationException::withMessages([
                'period_id' =>
                    'La période ne correspond pas à l’année académique.',
            ]);
        }

        $corpsCode = DB::table('corps_enseignant')
            ->where('id', $corpsId)
            ->value('code');

        $corps = match ($corpsCode) {
            'PC' => 'contractuel',
            'VAC' => 'vacataire',
            default => throw ValidationException::withMessages([
                'corps_enseignant_id' =>
                    'Corps enseignant non reconnu.',
            ]),
        };

        /*
         * Récupérer les IA concernées.
         */
        $ias = Ia::query()
            ->where('est_actif', true)
            ->when(
                $iaId !== null,
                fn ($query) => $query->where('id', $iaId)
            )
            ->orderBy('libelle')
            ->get(['id', 'libelle']);

        /*
         * Récupérer les validations jusqu'à
         * la période de référence.
         */
        $validations = DB::table(
            'payroll_edition_validations as v'
        )
            ->join(
                'payroll_periods as p',
                'p.id',
                '=',
                'v.payroll_period_id'
            )
            ->where(
                'p.annee_academique_id',
                $anneeId
            )
            ->where(
                'p.start_date',
                '<=',
                $reference->start_date->toDateString()
            )
            ->where('v.corps', $corps)
            ->whereNotNull('v.validated_at')
            ->whereNotNull('v.statement_generated_at')
            ->whereIn('v.ia_id', $ias->pluck('id'))
            ->orderByDesc('p.start_date')
            ->orderByDesc('p.id')
            ->get([
                'v.ia_id',
                'v.corps',
                'v.payroll_period_id',
                'v.payslip_count',
                'v.total_net',
                'v.validated_at',
                'v.statement_generated_at',
                'p.label',
                'p.start_date',
            ])
            ->groupBy('ia_id');

        $service = app(
            DelegationCreditConsumptionService::class
        );

        $resultats = [];

        $anomalies = [];

        $totalMensuel = '0.00';

        $nombreBulletins = 0;

        $nombreIaAvecReference = 0;

        foreach ($ias as $ia) {

            $validation = $validations
                ->get($ia->id, collect())
                ->first();

            $ligne = [
                'ia_id' => (int) $ia->id,
                'ia' => $ia->libelle,
                'corps_id' => $corpsId,
                'corps_code' => $corpsCode,
                'corps' => $corps,
                'period_id' => null,
                'periode_reference' => null,
                'nombre_bulletins' => null,
                'montant_mensuel' => null,
                'retard_mois' => null,
                'statut' => 'aucune_validation',
                'besoins' => [],
            ];

            /*
             * Une validation absente ne signifie
             * pas une masse salariale nulle.
             */
            if ($validation === null) {

                $anomalies[] = [
                    'ia_id' => (int) $ia->id,
                    'ia' => $ia->libelle,
                    'type' => 'aucune_validation',
                    'message' =>
                        'Aucune paie validée et générée disponible.',
                ];

                $resultats[] = $ligne;

                continue;
            }

            $ligne['period_id'] =
                (int) $validation->payroll_period_id;

            $ligne['periode_reference'] =
                $validation->label;

            /*
             * Réutiliser les contrôles existants
             * sur les bulletins et leurs montants.
             */
            try {
                $besoins = $service->recupererMontants(
                    (int) $validation->payroll_period_id,
                    (int) $ia->id,
                    $corps
                );

            } catch (ValidationException $exception) {

                $ligne['statut'] =
                    'validation_incoherente';

                $anomalies[] = [
                    'ia_id' => (int) $ia->id,
                    'ia' => $ia->libelle,
                    'type' => 'validation_incoherente',
                    'message' => collect(
                        $exception->errors()
                    )->flatten()->implode(' '),
                ];

                $resultats[] = $ligne;

                continue;
            }

            $dateValidation = CarbonImmutable::parse(
                $validation->start_date
            )->startOfMonth();

            $dateReference = CarbonImmutable::parse(
                $reference->start_date
            )->startOfMonth();

            $retard = (
                ($dateReference->year - $dateValidation->year)
                * 12
            ) + (
                $dateReference->month
                - $dateValidation->month
            );

            $montant = bcadd(
                (string) $validation->total_net,
                '0',
                2
            );

            $ligne['nombre_bulletins'] =
                (int) $validation->payslip_count;

            $ligne['montant_mensuel'] = $montant;

            $ligne['retard_mois'] = $retard;

            $ligne['besoins'] = $besoins;

            $ligne['statut'] = $retard > 0
                ? 'reference_ancienne'
                : 'reference_actuelle';

            if ($retard > 0) {

                $anomalies[] = [
                    'ia_id' => (int) $ia->id,
                    'ia' => $ia->libelle,
                    'type' => 'reference_ancienne',
                    'message' =>
                        'Dernière paie disponible : '
                        .$validation->label
                        .' ('.$retard.' mois de retard).',
                ];
            }

            $totalMensuel = bcadd(
                $totalMensuel,
                $montant,
                2
            );

            $nombreBulletins +=
                (int) $validation->payslip_count;

            $nombreIaAvecReference++;

            $resultats[] = $ligne;
        }

        return [
            'corps_id' => $corpsId,

            'corps_code' => $corpsCode,

            'stats' => [
                'nombre_ias' => $ias->count(),

                'nombre_ias_avec_reference' =>
                    $nombreIaAvecReference,

                'nombre_ias_sans_reference_exploitable' =>
                    $ias->count() - $nombreIaAvecReference,

                'nombre_bulletins' =>
                    $nombreBulletins,

                'masse_salariale_mensuelle_connue' =>
                    $totalMensuel,

                'donnees_completes' =>
                    $ias->isNotEmpty()
                    && $nombreIaAvecReference === $ias->count()
                    && empty($anomalies),
            ],

            'data' => $resultats,

            'anomalies' => $anomalies,
        ];
    }

        /**
     * Comparer les paies validées aux engagements
     * enregistrés jusqu'à la période de référence.
     *
     * Aucun engagement n'est créé ou modifié.
     */
    public function calculerBesoinsAnterieurs(
        int $anneeId,
        int $periodId,
        int $corpsId,
        ?int $iaId = null
    ): array {
        $reference = PayrollPeriod::query()
            ->findOrFail($periodId);

        if (
            (int) $reference->annee_academique_id
            !== $anneeId
        ) {
            throw ValidationException::withMessages([
                'period_id' =>
                    'La période ne correspond pas à l’année académique.',
            ]);
        }

        $corpsCode = DB::table('corps_enseignant')
            ->where('id', $corpsId)
            ->value('code');

        $corps = match ($corpsCode) {
            'PC' => 'contractuel',
            'VAC' => 'vacataire',
            default => throw ValidationException::withMessages([
                'corps_enseignant_id' =>
                    'Corps enseignant non reconnu.',
            ]),
        };

        /*
         * 1. Récupérer toutes les validations
         * jusqu'à la période sélectionnée.
         */
        $validations = DB::table(
            'payroll_edition_validations as v'
        )
            ->join(
                'payroll_periods as p',
                'p.id',
                '=',
                'v.payroll_period_id'
            )
            ->leftJoin(
                'ias as ia',
                'ia.id',
                '=',
                'v.ia_id'
            )
            ->where(
                'p.annee_academique_id',
                $anneeId
            )
            ->where(
                'p.start_date',
                '<=',
                $reference->start_date->toDateString()
            )
            ->where('v.corps', $corps)
            ->whereNotNull('v.validated_at')
            ->whereNotNull('v.statement_generated_at')
            ->when(
                $iaId !== null,
                fn ($query) =>
                    $query->where('v.ia_id', $iaId)
            )
            ->orderBy('p.start_date')
            ->orderBy('v.ia_id')
            ->get([
                'v.payroll_period_id',
                'v.ia_id',
                'v.total_net',
                'v.payslip_count',
                'p.label',
                'p.start_date',
                'ia.libelle as ia',
            ])
            ->keyBy(
                fn ($row) =>
                    $row->payroll_period_id
                    .':'.$row->ia_id
            );

        /*
         * 2. Récupérer les engagements réels.
         *
         * Plusieurs ventilations peuvent couvrir
         * une même paie.
         */
        $engagements = DB::table(
            'engagements_credits as ec'
        )
            ->join(
                'ventilations_credits as vc',
                'vc.id',
                '=',
                'ec.ventilation_credit_id'
            )
            ->join(
                'delegations_credits as dc',
                'dc.id',
                '=',
                'vc.delegation_credit_id'
            )
            ->join(
                'payroll_periods as p',
                'p.id',
                '=',
                'ec.payroll_period_id'
            )
            ->leftJoin(
                'ias as ia',
                'ia.id',
                '=',
                'vc.ia_id'
            )
            ->where(
                'p.annee_academique_id',
                $anneeId
            )
            ->where(
                'dc.annee_academique_id',
                $anneeId
            )
            ->where(
                'p.start_date',
                '<=',
                $reference->start_date->toDateString()
            )
            ->where(
                'vc.corps_enseignant_id',
                $corpsId
            )
            ->where(
                'vc.type_ventilation',
                'salaire'
            )
            ->when(
                $iaId !== null,
                fn ($query) =>
                    $query->where('vc.ia_id', $iaId)
            )
            ->groupBy(
                'ec.payroll_period_id',
                'vc.ia_id',
                'p.label',
                'p.start_date',
                'ia.libelle'
            )
            ->select([
                'ec.payroll_period_id',
                'vc.ia_id',
                'p.label',
                'p.start_date',
                'ia.libelle as ia',
            ])
            ->selectRaw(
                'SUM(ec.montant) as montant_engage'
            )
            ->get()
            ->keyBy(
                fn ($row) =>
                    $row->payroll_period_id
                    .':'.$row->ia_id
            );

        /*
         * 3. Réunir toutes les situations,
         * y compris les engagements sans validation.
         */
        $cles = $validations->keys()
            ->merge($engagements->keys())
            ->unique()
            ->values();

        $service = app(
            DelegationCreditConsumptionService::class
        );

        $resultats = [];
        $anomalies = [];

        $stats = [
            'nombre_etats_valides' =>
                $validations->count(),

            'nombre_etats_conformes' => 0,

            'nombre_etats_non_couverts' => 0,

            'nombre_regularisations' => 0,

            'nombre_engagements_sans_validation' => 0,

            'nombre_validations_incoherentes' => 0,

            'montant_valide' => '0.00',

            'montant_engage' => '0.00',

            'montant_restant_a_engager' => '0.00',

            'montant_a_regulariser' => '0.00',

            'montant_engage_sans_validation' => '0.00',
        ];

        foreach ($cles as $cle) {

            $validation = $validations->get($cle);

            $engagement = $engagements->get($cle);

            $source = $validation ?? $engagement;

            $montantEngage = bcadd(
                (string) (
                    $engagement?->montant_engage
                    ?? '0.00'
                ),
                '0',
                2
            );

            $stats['montant_engage'] = bcadd(
                $stats['montant_engage'],
                $montantEngage,
                2
            );

            $ligne = [
                'period_id' =>
                    (int) $source->payroll_period_id,

                'periode' => $source->label,

                'start_date' => $source->start_date,

                'ia_id' => (int) $source->ia_id,

                'ia' => $source->ia,

                'corps_id' => $corpsId,

                'corps_code' => $corpsCode,

                'montant_valide' => null,

                'montant_engage' => $montantEngage,

                'ecart' => null,

                'reste_a_engager' => null,

                'montant_a_regulariser' => null,

                'statut' => null,

                'besoins' => [],
            ];

            /*
             * 4. Engagement sans validation.
             *
             * Ne jamais restituer automatiquement
             * les crédits correspondants.
             */
            if ($validation === null) {

                $ligne['statut'] =
                    'engagement_sans_validation';

                $stats[
                    'nombre_engagements_sans_validation'
                ]++;

                $stats[
                    'montant_engage_sans_validation'
                ] = bcadd(
                    $stats[
                        'montant_engage_sans_validation'
                    ],
                    $montantEngage,
                    2
                );

                $anomalies[] = [
                    'ia_id' => $ligne['ia_id'],
                    'period_id' => $ligne['period_id'],
                    'type' =>
                        'engagement_sans_validation',
                    'message' =>
                        'Engagement enregistré sans '
                        .'validation générée correspondante.',
                ];

                $resultats[] = $ligne;

                continue;
            }

            /*
             * 5. Vérifier la cohérence des bulletins.
             */
            try {
                $besoins = $service->recupererMontants(
                    $ligne['period_id'],
                    $ligne['ia_id'],
                    $corps
                );

            } catch (ValidationException $exception) {

                $ligne['statut'] =
                    'validation_incoherente';

                $stats[
                    'nombre_validations_incoherentes'
                ]++;

                $anomalies[] = [
                    'ia_id' => $ligne['ia_id'],
                    'period_id' => $ligne['period_id'],
                    'type' => 'validation_incoherente',
                    'message' => collect(
                        $exception->errors()
                    )->flatten()->implode(' '),
                ];

                $resultats[] = $ligne;

                continue;
            }

            $montantValide = bcadd(
                (string) $validation->total_net,
                '0',
                2
            );

            $ecart = bcsub(
                $montantValide,
                $montantEngage,
                2
            );

            $ligne['montant_valide'] = $montantValide;

            $ligne['ecart'] = $ecart;

            $ligne['besoins'] = $besoins;

            $ligne['reste_a_engager'] = '0.00';

            $ligne['montant_a_regulariser'] = '0.00';

            $stats['montant_valide'] = bcadd(
                $stats['montant_valide'],
                $montantValide,
                2
            );

            /*
             * 6. Déterminer la situation financière.
             */
            $comparaison = bccomp(
                $ecart,
                '0.00',
                2
            );

            if ($comparaison > 0) {

                $ligne['statut'] =
                    'besoin_non_couvert';

                $ligne['reste_a_engager'] = $ecart;

                $stats[
                    'nombre_etats_non_couverts'
                ]++;

                $stats[
                    'montant_restant_a_engager'
                ] = bcadd(
                    $stats[
                        'montant_restant_a_engager'
                    ],
                    $ecart,
                    2
                );

            } elseif ($comparaison < 0) {

                $regularisation = bcsub(
                    '0.00',
                    $ecart,
                    2
                );

                $ligne['statut'] =
                    'regularisation_necessaire';

                $ligne['montant_a_regulariser'] =
                    $regularisation;

                $stats['nombre_regularisations']++;

                $stats[
                    'montant_a_regulariser'
                ] = bcadd(
                    $stats['montant_a_regulariser'],
                    $regularisation,
                    2
                );

            } else {

                $ligne['statut'] = 'conforme';

                $stats['nombre_etats_conformes']++;
            }

            $resultats[] = $ligne;
        }

        /*
         * 7. Trier les résultats chronologiquement.
         */
        $resultats = collect($resultats)
            ->sortBy([
                ['start_date', 'asc'],
                ['ia_id', 'asc'],
            ])
            ->values()
            ->all();

        return [
            'annee_academique_id' => $anneeId,

            'period_id' => $periodId,

            'corps_id' => $corpsId,

            'corps_code' => $corpsCode,

            'stats' => $stats,

            'data' => $resultats,

            'anomalies' => $anomalies,
        ];
    }

        /**
     * Répartir un besoin sur des enveloppes virtuelles.
     *
     * Priorité :
     * - même IA, corps et budget ;
     * - crédit spécifique IEF avant crédit global IA ;
     * - FIFO par date de délégation et identifiant.
     *
     * Les soldes sont modifiés uniquement en mémoire.
     */
    public function repartirBesoinVirtuel(
        array &$enveloppes,
        array $besoin,
        string $mois
    ): array {
        $montant = (string) $besoin['montant'];

        if (!preg_match('/^\d+(\.\d{1,2})?$/', $montant)) {
            throw ValidationException::withMessages([
                'montant' => 'Montant du besoin invalide.',
            ]);
        }

        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mois)) {
            throw ValidationException::withMessages([
                'periode' => 'Mois de projection invalide.',
            ]);
        }

        $demande = bcadd($montant, '0', 2);

        $reste = $demande;

        $resultat = [
            'montant_demande' => $demande,
            'montant_couvert' => '0.00',
            'montant_non_couvert' => $demande,
            'imputation_budgetaire' => null,
            'statut' => 'aucun_besoin',
            'details' => [],
        ];

        if (bccomp($demande, '0.00', 2) === 0) {
            return $resultat;
        }

        /*
         * 1. Identifier les enveloppes éligibles.
         */
        $eligibles = [];

        foreach ($enveloppes as $index => $enveloppe) {

            if (
                (int) $enveloppe['ia_id']
                !== (int) $besoin['ia_id']
            ) {
                continue;
            }

            if (
                $enveloppe['corps_code']
                !== $besoin['corps_code']
            ) {
                continue;
            }

            if (
                $enveloppe['budget']
                !== $besoin['budget']
            ) {
                continue;
            }

            /*
             * Une enveloppe spécifique IEF ne peut
             * couvrir que les besoins de cette IEF.
             */
            if (
                $enveloppe['ief_id'] !== null
                && (
                    $besoin['ief_id'] === null
                    || (int) $enveloppe['ief_id']
                        !== (int) $besoin['ief_id']
                )
            ) {
                continue;
            }

            /*
             * La période d'origine de la délégation
             * doit précéder ou correspondre au mois.
             */
            $periodeOrigine =
                $this->normaliserMoisProjection(
                    $enveloppe['periode_paie']
                );

            if (
                $periodeOrigine === null
                || $periodeOrigine > $mois
            ) {
                continue;
            }

            $eligibles[$index] = $enveloppe;
        }

        /*
         * 2. Identifier l'imputation budgétaire.
         *
         * Ne pas choisir arbitrairement entre
         * plusieurs imputations.
         */
        $imputations = collect($eligibles)
            ->pluck('imputation_budgetaire')
            ->unique()
            ->values();

        if ($imputations->isEmpty()) {

            $resultat['statut'] =
                'aucune_imputation_eligible';

            return $resultat;
        }

        if (
            $imputations->count() !== 1
            || trim((string) $imputations->first()) === ''
        ) {

            $resultat['statut'] =
                'imputation_indeterminee';

            return $resultat;
        }

        $imputation = $imputations->first();

        $resultat['imputation_budgetaire'] =
            $imputation;

        /*
         * 3. Priorité IEF puis FIFO.
         */
        uasort(
            $eligibles,
            static function (
                array $a,
                array $b
            ): int {
                return [
                    $a['ief_id'] === null ? 1 : 0,
                    $a['date_delegation'],
                    $a['ventilation_credit_id'],
                ] <=> [
                    $b['ief_id'] === null ? 1 : 0,
                    $b['date_delegation'],
                    $b['ventilation_credit_id'],
                ];
            }
        );

        /*
         * 4. Consommer progressivement les soldes.
         */
        foreach ($eligibles as $index => $enveloppe) {

            if (bccomp($reste, '0.00', 2) <= 0) {
                break;
            }

            $disponible = (string)
                $enveloppes[$index]['montant_disponible'];

            if (bccomp($disponible, '0.00', 2) <= 0) {
                continue;
            }

            $aConsommer = bccomp(
                $disponible,
                $reste,
                2
            ) >= 0
                ? $reste
                : $disponible;

            $nouveauSolde = bcsub(
                $disponible,
                $aConsommer,
                2
            );

            $enveloppes[$index]['montant_disponible'] =
                $nouveauSolde;

            $enveloppes[$index]['consommation_simulee'] =
                bcadd(
                    (string) (
                        $enveloppes[$index]
                            ['consommation_simulee']
                        ?? '0.00'
                    ),
                    $aConsommer,
                    2
                );

            $reste = bcsub(
                $reste,
                $aConsommer,
                2
            );

            $resultat['details'][] = [
                'ventilation_credit_id' =>
                    $enveloppe['ventilation_credit_id'],

                'numero_carton' =>
                    $enveloppe['numero_carton'],

                'ia_id' => $besoin['ia_id'],

                'ief_id' => $besoin['ief_id'],

                'imputation_budgetaire' =>
                    $imputation,

                'disponible_avant' =>
                    $disponible,

                'montant_simule' =>
                    $aConsommer,

                'disponible_apres' =>
                    $nouveauSolde,
            ];
        }

        $resultat['montant_couvert'] = bcsub(
            $demande,
            $reste,
            2
        );

        $resultat['montant_non_couvert'] = $reste;

        $resultat['statut'] = bccomp(
            $reste,
            '0.00',
            2
        ) === 0
            ? 'couvert'
            : 'credit_insuffisant';

        return $resultat;
    }

        /**
     * Convertir une période française en YYYY-MM.
     */
    private function normaliserMoisProjection(
        ?string $periode
    ): ?string {
        if ($periode === null) {
            return null;
        }

        $periode = trim(
            mb_strtolower($periode, 'UTF-8')
        );

        $periode = strtr($periode, [
            'é' => 'e',
            'è' => 'e',
            'ê' => 'e',
            'û' => 'u',
            'ù' => 'u',
            'ô' => 'o',
            'à' => 'a',
            'â' => 'a',
            'î' => 'i',
            'ï' => 'i',
        ]);

        $periode = preg_replace(
            '/\s+/u',
            ' ',
            $periode
        );

        if (
            preg_match(
                '/^\d{4}-(0[1-9]|1[0-2])$/',
                $periode
            )
        ) {
            return $periode;
        }

        $mois = [
            'janvier' => '01',
            'fevrier' => '02',
            'mars' => '03',
            'avril' => '04',
            'mai' => '05',
            'juin' => '06',
            'juillet' => '07',
            'aout' => '08',
            'septembre' => '09',
            'octobre' => '10',
            'novembre' => '11',
            'decembre' => '12',
        ];

        if (
            !preg_match(
                '/^([a-z]+) (\d{4})$/',
                $periode,
                $matches
            )
        ) {
            return null;
        }

        if (!isset($mois[$matches[1]])) {
            return null;
        }

        return $matches[2]
            .'-'.$mois[$matches[1]];
    }

    /**
     * Simule sur une copie des enveloppes, sans création d'engagement.
     * Priorité aux besoins validés antérieurs, puis aux mois projetés.
     */
    public function simulerProjections(
        array $calendrier,
        array $credits,
        array $paies,
        array $anterieurs
    ): array {
        $zero = '0.00';
        $additionner = static function (array $lignes, string $cle): string {
            $total = '0.00';
            foreach ($lignes as $ligne) {
                if (isset($ligne[$cle])) {
                    $total = bcadd($total, (string) $ligne[$cle], 2);
                }
            }
            return $total;
        };

        $enveloppes = array_values($credits['enveloppes']);
        foreach ($enveloppes as &$enveloppe) {
            $enveloppe['disponible_initial'] = $enveloppe['montant_disponible'];
            $enveloppe['consommation_simulee'] = $zero;
        }
        unset($enveloppe);

        $anomalies = array_merge(
            $credits['anomalies'] ?? [],
            $paies['anomalies'] ?? [],
            $anterieurs['anomalies'] ?? []
        );

        $references = collect($paies['data'])->keyBy('ia_id');
        $historiques = collect($anterieurs['data'])->groupBy('ia_id');
        $ias = [];

        // Inclure aussi les IA qui n'ont que des crédits ou des engagements.
        foreach (array_merge(
            $paies['data'],
            $credits['enveloppes'],
            $anterieurs['data']
        ) as $ligne) {
            $ias[(int) $ligne['ia_id']] = $ligne['ia'] ?? ('IA '.$ligne['ia_id']);
        }
        ksort($ias);

        $referenceMois = $calendrier['periode_reference']['code'];
        $dateReference = CarbonImmutable::createFromFormat('!Y-m', $referenceMois);
        $debutCycle = CarbonImmutable::create(
            $dateReference->month >= 10 ? $dateReference->year : $dateReference->year - 1,
            10,
            1
        );
        $moisHistoriques = [];
        for ($date = $debutCycle; $date->lessThanOrEqualTo($dateReference); $date = $date->addMonth()) {
            $moisHistoriques[] = $date->format('Y-m');
        }

        // Une affectation indéterminée ne doit pas être présentée comme
        // un manque de crédit certain. Elle ne consomme aucun solde virtuel.
        $repartir = function (
            array $besoins,
            string $montant,
            string $mois,
            array &$soldes,
            bool $bloque = false
        ) use ($zero, $additionner): array {
            $resultat = [
                'montant_demande' => $montant,
                'montant_couvert' => $zero,
                'montant_non_couvert' => $montant,
                'montant_a_affecter' => $zero,
                'details' => [],
                'statut' => 'aucun_besoin',
            ];

            if (bccomp($montant, $zero, 2) === 0) {
                return $resultat;
            }

            if ($bloque || bccomp($additionner($besoins, 'montant'), $montant, 2) !== 0) {
                $resultat['montant_a_affecter'] = $montant;
                $resultat['statut'] = 'affectation_a_verifier';
                return $resultat;
            }

            $imputationAbsente = false;
            foreach ($besoins as $besoin) {
                $allocation = $this->repartirBesoinVirtuel($soldes, $besoin, $mois);
                $resultat['montant_couvert'] = bcadd(
                    $resultat['montant_couvert'],
                    $allocation['montant_couvert'],
                    2
                );
                if ($allocation['statut'] === 'imputation_indeterminee') {
                    $resultat['montant_a_affecter'] = bcadd(
                        $resultat['montant_a_affecter'],
                        $allocation['montant_non_couvert'],
                        2
                    );
                }
                if ($allocation['statut'] === 'aucune_imputation_eligible') {
                    $imputationAbsente = true;
                }
                $resultat['details'][] = [
                    'besoin' => $besoin,
                    'allocation' => $allocation,
                ];
            }

            $resultat['montant_non_couvert'] = bcsub(
                $montant,
                $resultat['montant_couvert'],
                2
            );

            $resultat['statut'] = match (true) {
                bccomp($resultat['montant_a_affecter'], $zero, 2) > 0 => 'affectation_a_verifier',
                $imputationAbsente => 'aucune_imputation_eligible',
                bccomp($resultat['montant_non_couvert'], $zero, 2) > 0 => 'credit_insuffisant',
                default => 'couvert',
            };

            return $resultat;
        };

        $data = [];

        foreach ($ias as $iaId => $nomIa) {
            $reference = $references->get($iaId);
            $historique = $historiques->get($iaId, collect())->all();
            $soldes = array_values(array_filter(
                $enveloppes,
                static fn (array $e): bool => (int) $e['ia_id'] === $iaId
            ));

            $credit = $additionner($soldes, 'montant_ventile');
            $engage = $additionner($soldes, 'engagement_cumule');
            $initial = $additionner($soldes, 'disponible_initial');
            $mensuel = $reference['montant_mensuel'] ?? null;
            $bloque = false;
            $moisValides = [];

            // Empêcher une simulation trompeuse si le rapport de crédits
            // ne contient pas tous les engagements historiques du périmètre.
            if (bccomp($engage, $additionner($historique, 'montant_engage'), 2) !== 0) {
                $bloque = true;
                $anomalies[] = [
                    'ia_id' => $iaId,
                    'type' => 'engagements_non_rapproches',
                    'message' => 'Les engagements du rapport et ceux de l’historique diffèrent.',
                ];
            }

            foreach ($soldes as $solde) {
                if ($solde['credit_depasse']) {
                    $bloque = true;
                    $anomalies[] = [
                        'ia_id' => $iaId,
                        'type' => 'credit_depasse',
                        'message' => 'Une enveloppe présente un solde négatif.',
                        'ventilation_credit_id' => $solde['ventilation_credit_id'],
                    ];
                }
            }

            $lignesAnterieures = [];

            // Les états sont déjà triés chronologiquement par
            // calculerBesoinsAnterieurs().
            foreach ($historique as $etat) {
                $mois = CarbonImmutable::parse($etat['start_date'])->format('Y-m');

                if ($etat['montant_valide'] !== null) {
                    $moisValides[] = $mois;
                }

                // Une validation incohérente ou une régularisation à faire
                // n'autorise jamais une restitution automatique du crédit.
                if (in_array($etat['statut'], [
                    'validation_incoherente',
                    'regularisation_necessaire',
                    'engagement_sans_validation',
                ], true)) {
                    $bloque = true;
                }

                $reste = $etat['reste_a_engager'];
                if ($reste === null || bccomp($reste, $zero, 2) <= 0) {
                    continue;
                }

                // Les besoins détaillés portent sur l'état entier.
                // Si une partie a déjà été engagée, son reste doit être
                // rapproché par imputation avant une nouvelle affectation.
                $partiel = bccomp($etat['montant_engage'], $zero, 2) !== 0;
                $allocation = $repartir(
                    $etat['besoins'],
                    $reste,
                    $mois,
                    $soldes,
                    $bloque || $partiel
                );

                $lignesAnterieures[] = array_merge([
                    'period_id' => $etat['period_id'],
                    'code' => $mois,
                    'label' => $etat['periode'],
                    'montant_deja_engage' => $etat['montant_engage'],
                ], $allocation);

                if (bccomp($allocation['montant_a_affecter'], $zero, 2) > 0) {
                    $bloque = true;
                    $anomalies[] = [
                        'ia_id' => $iaId,
                        'period_id' => $etat['period_id'],
                        'type' => 'affectation_anterieure_a_verifier',
                        'message' => 'Un besoin antérieur doit être rapproché avant les affectations futures.',
                    ];
                }
            }

            $manquants = array_values(array_diff($moisHistoriques, $moisValides));
            if ($manquants !== []) {
                $anomalies[] = [
                    'ia_id' => $iaId,
                    'type' => 'historique_incomplet',
                    'mois' => $manquants,
                    'message' => 'Des mois du cycle n’ont pas de validation exploitable. Aucun besoin n’est inventé.',
                ];
            }

            $lignesFutures = [];
            foreach ($calendrier['periodes'] as $periode) {
                if ($mensuel === null) {
                    $allocation = [
                        'montant_demande' => null,
                        'montant_couvert' => null,
                        'montant_non_couvert' => null,
                        'montant_a_affecter' => null,
                        'details' => [],
                        'statut' => 'reference_absente',
                    ];
                } else {
                    $allocation = $repartir(
                        $reference['besoins'],
                        (string) $mensuel,
                        $periode['code'],
                        $soldes,
                        $bloque
                    );
                    if (bccomp($allocation['montant_a_affecter'], $zero, 2) > 0) {
                        $bloque = true;
                    }
                }

                $lignesFutures[] = array_merge($periode, $allocation, [
                    'montant_disponible_apres' => $additionner($soldes, 'montant_disponible'),
                ]);
            }

            $toutesLignes = array_merge($lignesAnterieures, $lignesFutures);
            $couvert = $additionner($toutesLignes, 'montant_couvert');
            $nonCouvert = $additionner($toutesLignes, 'montant_non_couvert');
            $aAffecter = $additionner($toutesLignes, 'montant_a_affecter');
            $final = $additionner($soldes, 'montant_disponible');
            $complet = ($reference['statut'] ?? null) === 'reference_actuelle'
                && $manquants === []
                && !$bloque
                && empty($credits['anomalies']);

            $data[] = [
                'ia_id' => $iaId,
                'ia' => $nomIa,
                'periode_reference_paie' => $reference['periode_reference'] ?? null,
                'statut_reference' => $reference['statut'] ?? 'reference_absente',
                'retard_mois' => $reference['retard_mois'] ?? null,
                'nombre_bulletins' => $reference['nombre_bulletins'] ?? null,
                'masse_salariale_mensuelle' => $mensuel,
                'montant_ventile' => $credit,
                'engagement_cumule' => $engage,
                'montant_disponible_initial' => $initial,
                'besoins_anterieurs' => $additionner($lignesAnterieures, 'montant_demande'),
                'besoins_futurs_connus' => $additionner($lignesFutures, 'montant_demande'),
                'besoins_totaux_connus' => $additionner($toutesLignes, 'montant_demande'),
                'montant_couvert' => $couvert,
                'montant_non_couvert' => $nonCouvert,
                'montant_a_affecter' => $aAffecter,
                'credit_complementaire_estime' => bcsub($nonCouvert, $aAffecter, 2),
                'montant_disponible_final' => $final,
                'donnees_completes' => $complet,
                'situation' => match (true) {
                    !$complet => 'projection_partielle',
                    bccomp($nonCouvert, $zero, 2) > 0 => 'credit_insuffisant',
                    default => 'credit_suffisant',
                },
                'mois_sans_validation' => $manquants,
                'anterieurs' => $lignesAnterieures,
                'periodes' => $lignesFutures,
                'enveloppes' => $soldes,
            ];
        }

        // Synthèse : additionner les résultats par IA, jamais leurs crédits
        // pour les remettre dans une enveloppe nationale commune.
        $stats = [];
        foreach ([
            'montant_ventile',
            'engagement_cumule',
            'montant_disponible_initial',
            'besoins_anterieurs',
            'besoins_futurs_connus',
            'besoins_totaux_connus',
            'montant_couvert',
            'montant_non_couvert',
            'montant_a_affecter',
            'credit_complementaire_estime',
            'montant_disponible_final',
        ] as $cle) {
            $stats[$cle] = $additionner($data, $cle);
        }

        $stats['masse_salariale_mensuelle_connue'] = $additionner($data, 'masse_salariale_mensuelle');
        $stats['nombre_ias'] = count($data);
        $stats['nombre_ias_sans_reference'] = count(array_filter(
            $data,
            static fn (array $ligne): bool => $ligne['masse_salariale_mensuelle'] === null
        ));
        $stats['nombre_ias_projection_partielle'] = count(array_filter(
            $data,
            static fn (array $ligne): bool => !$ligne['donnees_completes']
        ));
        $stats['donnees_completes'] = $data !== []
            && $stats['nombre_ias_projection_partielle'] === 0
            && $anomalies === [];
        $stats['taux_consommation_previsionnel'] =
            bccomp($stats['montant_ventile'], $zero, 2) > 0
                ? bcdiv(
                    bcmul(bcadd($stats['engagement_cumule'], $stats['montant_couvert'], 2), '100', 6),
                    $stats['montant_ventile'],
                    4
                )
                : null;

        $periodes = [];
        foreach ($calendrier['periodes'] as $index => $periode) {
            $lignes = array_map(
                static fn (array $ia): array => $ia['periodes'][$index],
                $data
            );
            $periodes[] = array_merge($periode, [
                'montant_demande_connu' => $additionner($lignes, 'montant_demande'),
                'montant_couvert' => $additionner($lignes, 'montant_couvert'),
                'montant_non_couvert' => $additionner($lignes, 'montant_non_couvert'),
                'montant_a_affecter' => $additionner($lignes, 'montant_a_affecter'),
                'montant_disponible_apres' => $additionner($lignes, 'montant_disponible_apres'),
                'nombre_ias_sans_reference' => $stats['nombre_ias_sans_reference'],
                'donnees_completes' => $stats['donnees_completes'],
            ]);
        }

        return [
            'stats' => $stats,
            'periodes' => $periodes,
            'data' => $data,
            'anomalies' => $anomalies,
        ];
    }

    /**
     * Point d'entrée du module Projection.
     * Simulation consultative : aucune écriture financière.
     */
    public function consulter(array $filters): array
    {
        $entier = static function (string $cle, mixed $valeur, int $max = PHP_INT_MAX): int {
            $resultat = filter_var($valeur, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 1, 'max_range' => $max],
            ]);
            if ($resultat === false) {
                throw ValidationException::withMessages([$cle => 'Valeur invalide.']);
            }
            return $resultat;
        };

        $anneeId = $entier('annee_academique_id', $filters['annee_academique_id'] ?? null);
        $periodId = $entier('period_id', $filters['period_id'] ?? null);
        $corpsId = $entier('corps_enseignant_id', $filters['corps_enseignant_id'] ?? null);
        $iaId = isset($filters['ia_id']) && $filters['ia_id'] !== ''
            ? $entier('ia_id', $filters['ia_id'])
            : null;
        $horizon = $entier('horizon', $filters['horizon'] ?? 12, 12);

        if (!empty($filters['ief_id'])) {
            throw ValidationException::withMessages([
                'ief_id' => 'La simulation doit couvrir toute une IA pour préserver ses crédits communs.',
            ]);
        }
        if (($filters['type_edition'] ?? 'salaire') !== 'salaire') {
            throw ValidationException::withMessages([
                'type_edition' => 'Seules les projections sur salaire sont disponibles.',
            ]);
        }
        if ($iaId !== null && !Ia::query()->where('est_actif', true)->whereKey($iaId)->exists()) {
            throw ValidationException::withMessages(['ia_id' => 'IA active introuvable.']);
        }

        return DB::transaction(function () use ($anneeId, $periodId, $corpsId, $iaId, $horizon): array {
            $calendrier = $this->recupererCalendrier($anneeId, $periodId, $horizon);

            $corpsCode = DB::table('corps_enseignant')->where('id', $corpsId)->value('code');
            $corps = match ($corpsCode) {
                'PC' => 'contractuel',
                'VAC' => 'vacataire',
                default => throw ValidationException::withMessages([
                    'corps_enseignant_id' => 'Corps enseignant non reconnu.',
                ]),
            };

            // La simulation part d'un solde à la période de référence.
            // Interdire de prévoir de nouveau des mois déjà validés ou
            // engagés après cette référence, dans le même périmètre.
            $dateReference = PayrollPeriod::query()->findOrFail($periodId)->start_date->toDateString();
            $validationUlterieure = DB::table('payroll_edition_validations as v')
                ->join('payroll_periods as p', 'p.id', '=', 'v.payroll_period_id')
                ->where('p.annee_academique_id', $anneeId)
                ->where('p.start_date', '>', $dateReference)
                ->where('v.corps', $corps)
                ->whereNotNull('v.validated_at')
                ->when($iaId !== null, fn ($q) => $q->where('v.ia_id', $iaId))
                ->exists();

            $engagementUlterieur = DB::table('engagements_credits as ec')
                ->join('ventilations_credits as vc', 'vc.id', '=', 'ec.ventilation_credit_id')
                ->join('payroll_periods as p', 'p.id', '=', 'ec.payroll_period_id')
                ->where('p.annee_academique_id', $anneeId)
                ->where('p.start_date', '>', $dateReference)
                ->where('vc.corps_enseignant_id', $corpsId)
                ->where('vc.type_ventilation', 'salaire')
                ->when($iaId !== null, fn ($q) => $q->where('vc.ia_id', $iaId))
                ->exists();

            if ($validationUlterieure || $engagementUlterieur) {
                throw ValidationException::withMessages([
                    'period_id' => 'Des validations ou engagements existent après cette période. Choisissez une période de référence plus récente.',
                ]);
            }

            $credits = $this->recupererCredits($anneeId, $periodId, $corpsId, $iaId);
            $paies = $this->recupererPaiesReference($anneeId, $periodId, $corpsId, $iaId);
            $anterieurs = $this->calculerBesoinsAnterieurs($anneeId, $periodId, $corpsId, $iaId);
            $simulation = $this->simulerProjections($calendrier, $credits, $paies, $anterieurs);

            return array_merge([
                'mode' => 'simulation',
                'filters' => [
                    'annee_academique_id' => $anneeId,
                    'period_id' => $periodId,
                    'corps_enseignant_id' => $corpsId,
                    'ia_id' => $iaId,
                    'horizon' => $horizon,
                    'type_edition' => 'salaire',
                ],
                'calendrier' => $calendrier,
                'credits' => $credits,
                'paies_reference' => $paies,
                'besoins_anterieurs' => $anterieurs,
            ], $simulation);
        });
    }

}
