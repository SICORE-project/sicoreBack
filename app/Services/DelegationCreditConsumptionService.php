<?php

namespace App\Services;

use App\Models\VentilationCredit;
use App\Support\TeacherEngagement;
use App\Models\EngagementCredit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Models\PayrollPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class DelegationCreditConsumptionService
{
    /**
     * Total des engagements enregistrés.
     */
    public function montantEngage(
        VentilationCredit $ventilation
    ): string {
        return (string) EngagementCredit::query()
            ->where('ventilation_credit_id', $ventilation->id)
            ->sum('montant');
    }

    /**
     * Solde disponible de la ventilation.
     */
    public function montantDisponible(
        VentilationCredit $ventilation,
        ?int $periodeExclue = null
    ): string {
    
        $query = EngagementCredit::query()
            ->where(
                'ventilation_credit_id',
                $ventilation->id
            );
    
        if ($periodeExclue !== null) {
    
            $query->where(
                'payroll_period_id',
                '!=',
                $periodeExclue
            );
        }
    
        $montantEngage = (string) $query->sum('montant');
    
        return bcsub(
            (string) $ventilation->montant,
            $montantEngage,
            2
        );
    }

    /**
 * Récupérer les montants à engager pour une IA
 * et une période de paie validée et générée.
 */
/**
 * Récupérer les engagements à partir des bulletins
 * validés et de leur profil historique.
 */
public function recupererMontants(
    int $periodId,
    int $iaId,
    string $corps
): array {

    $this->corpsId($corps);
    $validation = DB::table('payroll_edition_validations')
        ->where('payroll_period_id', $periodId)
        ->where('ia_id', $iaId)
        ->where('corps', $corps)
        ->whereNotNull('validated_at')
        ->whereNotNull('statement_generated_at')
        ->first();

    if (!$validation) {
        throw ValidationException::withMessages([
            'engagement' =>
                'Aucun état des salaires validé et généré.',
        ]);
    }

    $bulletins = DB::table('payroll_payslips')
        ->where('payroll_period_id', $periodId)
        ->where('ia_id', $iaId)
        ->whereIn('enseignant_id', TeacherEngagement::filter(
            DB::table('enseignants')->select('enseignants.id'), $corps
        ))
        ->select(
            'id',
            'ia_id',
            'ief_id',
            'net_amount',
            'profile_snapshot'
        )
        ->get();

    $totalNet = '0.00';

    $montants = [];

    foreach ($bulletins as $bulletin) {

        $net = (string) $bulletin->net_amount;

        if (
            !preg_match('/^\d+(\.\d{1,2})?$/', $net)
        ) {
            throw ValidationException::withMessages([
                'engagement' =>
                    'Montant net invalide pour le bulletin '
                    . $bulletin->id,
            ]);
        }

        $totalNet = bcadd($totalNet, $net, 2);

        $snapshot = json_decode(
            $bulletin->profile_snapshot ?? '{}',
            true
        );

        $type = strtolower(trim((string) (
            data_get($snapshot, 'engagement_type') ?? ''
        )));

        $typeHistorique = strtolower(trim((string) (
            data_get(
                $snapshot,
                'administrative_source.engagement_type'
            ) ?? ''
        )));

        // Vérifier la cohérence du profil historique.
        if (
            $type !== ''
            && $typeHistorique !== ''
            && $type !== $typeHistorique
        ) {
            throw ValidationException::withMessages([
                'engagement' =>
                    'Profil historique incohérent pour le bulletin '
                    . $bulletin->id,
            ]);
        }

        if ($type === '') {
            $type = $typeHistorique;
        }

        // Les fonctionnaires ne sont pas concernés
        // par ces ventilations de salaires.
        if ($type !== $corps) {
            throw ValidationException::withMessages([
                'engagement' => 'Corps historique incompatible pour le bulletin ' . $bulletin->id,
            ]);
        }

        if (!in_array(
            $type,
            ['vacataire', 'contractuel'],
            true
        )) {
            throw ValidationException::withMessages([
                'engagement' =>
                    'Type historique non reconnu pour le bulletin '
                    . $bulletin->id,
            ]);
        }

        $statutCode = match ($type) {
            'vacataire' => 'VACATAIRE',
            'contractuel' => 'CONTRACTUEL',
        };

        $corpsCode = match ($type) {
            'vacataire' => 'VAC',
            'contractuel' => 'PC',
        };

        $budget = match ($type) {
            'vacataire' => 'BF36237',
            'contractuel' => 'BF36238',
        };

        $cle = implode(':', [
            $bulletin->ia_id,
            $bulletin->ief_id ?? 'IA',
            $statutCode,
        ]);

        if (!isset($montants[$cle])) {

            $montants[$cle] = [
                'ia_id' => (int) $bulletin->ia_id,

                'ief_id' => $bulletin->ief_id !== null
                    ? (int) $bulletin->ief_id
                    : null,

                'statut_code' => $statutCode,

                'corps_code' => $corpsCode,

                'budget' => $budget,

                'nombre_bulletins' => 0,

                'montant' => '0.00',
            ];
        }

        $montants[$cle]['nombre_bulletins']++;

        $montants[$cle]['montant'] = bcadd(
            $montants[$cle]['montant'],
            $net,
            2
        );
    }

    // Rapprochement avec la validation de paie.
    if (
        $bulletins->count() !== (int) $validation->payslip_count
        || bccomp(
            $totalNet,
            (string) $validation->total_net,
            2
        ) !== 0
    ) {
        throw ValidationException::withMessages([
            'engagement' =>
                'Les bulletins ne correspondent plus '
                . 'à la validation de l’état des salaires.',
        ]);
    }

    return array_values($montants);
}


/**
 * Simuler la répartition FIFO sur les crédits éligibles.
 *
 * Les ventilations doivent être préalablement filtrées
 * et classées de la plus ancienne à la plus récente.
 *
 * Aucun engagement n'est enregistré.
 */
public function repartirFIFO(
    iterable $ventilations,
    string $montant
): array {

    if (
        !preg_match('/^\d+(\.\d{1,2})?$/', $montant)
    ) {
        throw ValidationException::withMessages([
            'engagement' => 'Montant à engager invalide.',
        ]);
    }

    $reste = bcadd($montant, '0', 2);

    $repartition = [];

    $ventilationsTraitees = [];

    foreach ($ventilations as $ventilation) {

        if (bccomp($reste, '0', 2) <= 0) {
            break;
        }

        if (isset($ventilationsTraitees[$ventilation->id])) {
            continue;
        }

        $ventilationsTraitees[$ventilation->id] = true;

        $disponible = $this->montantDisponible(
            $ventilation
        );

        if (bccomp($disponible, '0', 2) <= 0) {
            continue;
        }

        $aEngager = bccomp(
            $disponible,
            $reste,
            2
        ) >= 0
            ? $reste
            : $disponible;

        $repartition[] = [
            'ventilation_credit_id' => $ventilation->id,

            'montant_initial' =>
                (string) $ventilation->montant,

            'disponible_avant' => $disponible,

            'montant_engage' => $aEngager,

            'disponible_apres' => bcsub(
                $disponible,
                $aEngager,
                2
            ),
        ];

        $reste = bcsub(
            $reste,
            $aEngager,
            2
        );
    }

    return [
        'montant_demande' => bcadd($montant, '0', 2),

        'montant_couvert' => bcsub(
            $montant,
            $reste,
            2
        ),

        'montant_non_couvert' => $reste,

        'credit_suffisant' =>
            bccomp($reste, '0', 2) === 0,

        'repartition' => $repartition,
    ];
}

private function normaliserPeriode(
    string $periode
): ?string {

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

    if (!preg_match(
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

    return $matches[2] . '-' . $numeroMois;
}

/**
 * Rechercher les ventilations éligibles
 * au financement d'un état des salaires.
 */
public function ventilationsEligibles(
    int $periodId,
    array $besoin,
    string $imputationBudgetaire
): Collection {

    $period = PayrollPeriod::findOrFail($periodId);

    $corpsId = DB::table('corps_enseignant')
        ->where('code', $besoin['corps_code'])
        ->value('id');

    if (!$corpsId || !$period->annee_academique_id) {
        throw ValidationException::withMessages([
            'engagement' =>
                'Corps ou année académique introuvable.',
        ]);
    }

    if (trim($imputationBudgetaire) === '') {
        throw ValidationException::withMessages([
            'engagement' =>
                'Imputation budgétaire obligatoire.',
        ]);
    }

    $periodePaie = $period->start_date->format('Y-m');

    $ventilations = VentilationCredit::query()

        ->join(
            'delegations_credits as d',
            'd.id',
            '=',
            'ventilations_credits.delegation_credit_id'
        )

        ->where(
            'd.annee_academique_id',
            $period->annee_academique_id
        )

        ->where(
            'ventilations_credits.ia_id',
            $besoin['ia_id']
        )

        ->where(
            'ventilations_credits.corps_enseignant_id',
            $corpsId
        )

        ->where(
            'ventilations_credits.type_ventilation',
            'salaire'
        )

        ->where(
            'ventilations_credits.budget',
            $besoin['budget']
        )

        ->where(
            'ventilations_credits.imputation_budgetaire',
            $imputationBudgetaire
        )

        ->where(function ($query) use ($besoin) {

            $query->whereNull(
                'ventilations_credits.ief_id'
            );

            if (!empty($besoin['ief_id'])) {
                $query->orWhere(
                    'ventilations_credits.ief_id',
                    $besoin['ief_id']
                );
            }
        })

        ->select(
            'ventilations_credits.*',
            'd.periode_paie as delegation_periode',
            'd.date_delegation as delegation_date'
        )

        ->orderBy('d.date_delegation')

        ->orderBy('ventilations_credits.id')

        ->get();

    return $ventilations

        ->filter(function ($ventilation) use (
            $period,
            $periodePaie
        ) {

            $periodeDelegation = $this->normaliserPeriode(
                (string) $ventilation->delegation_periode
            );

            if ($periodeDelegation === null) {
                return false;
            }

            if ($periodeDelegation > $periodePaie) {
                return false;
            }

            $periodeExiste = PayrollPeriod::query()
                ->where(
                    'annee_academique_id',
                    $period->annee_academique_id
                )
                ->where('code', $periodeDelegation)
                ->exists();

            return $periodeExiste;
        })

        ->values();
}

/**
 * Enregistrer une première consommation de crédit.
 *
 * Version initiale : un seul groupe de besoins.
 */
public function enregistrerEngagement(
    int $periodId,
    int $iaId,
    string $corps,
    ?string $imputationBudgetaire = null
): array {

    return DB::transaction(function () use (
        $periodId,
        $iaId,
        $corps,
        $imputationBudgetaire
    ) {

        // 1. Verrouiller la période de paie.

        $period = PayrollPeriod::query()
            ->whereKey($periodId)
            ->lockForUpdate()
            ->firstOrFail();

        // 2. Vérifier et verrouiller la validation.

        $validation = DB::table(
            'payroll_edition_validations'
        )
            ->where('payroll_period_id', $periodId)
            ->where('ia_id', $iaId)
            ->where('corps', $corps)
            ->whereNotNull('validated_at')
            ->whereNotNull('statement_generated_at')
            ->lockForUpdate()
            ->first();

        if (!$validation) {

            throw ValidationException::withMessages([
                'engagement' =>
                    'État des salaires non validé ou non généré.',
            ]);
        }

        // 3. Verrouiller les bulletins concernés.

        DB::table('payroll_payslips')
            ->where('payroll_period_id', $periodId)
            ->where('ia_id', $iaId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);

        // 4. Verrouiller les ventilations de l'IA
        // avant de lire les crédits disponibles.

        $ventilationsVerrouillees =
            VentilationCredit::query()
                ->where('ia_id', $iaId)
                ->where('corps_enseignant_id', $this->corpsId($corps))
                ->where('type_ventilation', 'salaire')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

        $ventilationIds =
            $ventilationsVerrouillees->keys()->all();

        // 5. Vérifier les engagements existants.

        $dejaEngage = EngagementCredit::query()
            ->where('payroll_period_id', $periodId)
            ->whereIn(
                'ventilation_credit_id',
                $ventilationIds
            )
            ->exists();

        if ($dejaEngage) {

            throw ValidationException::withMessages([
                'engagement' =>
                    'Cette période possède déjà un engagement.',
            ]);
        }

        // 6. Empêcher un engagement rétroactif
        // lorsqu'une période ultérieure est engagée.

        $engagementUlterieur =
            EngagementCredit::query()
                ->join(
                    'payroll_periods as p',
                    'p.id',
                    '=',
                    'engagements_credits.payroll_period_id'
                )
                ->whereIn(
                    'engagements_credits.ventilation_credit_id',
                    $ventilationIds
                )
                ->where(
                    'p.annee_academique_id',
                    $period->annee_academique_id
                )
                ->where(
                    'p.start_date',
                    '>',
                    $period->start_date
                )
                ->exists();

        if ($engagementUlterieur) {

            throw ValidationException::withMessages([
                'engagement' =>
                    'Une période ultérieure est déjà engagée.',
            ]);
        }

        // 7. Récupérer tous les besoins de l'IA.

        $besoins = $this->recupererMontants(
            $periodId,
            $iaId,
        $corps
        );

        if (empty($besoins)) {

            throw ValidationException::withMessages([
                'engagement' =>
                    'Aucun engagement vacataire ou contractuel trouvé.',
            ]);
        }

        // 8. Simuler la répartition de tous les besoins.

        $resultat = $this->repartirBesoins(
            $periodId,
            $besoins,
            $imputationBudgetaire
        );

        // 9. Vérifier que tous les crédits sont couverts.

        if (!$resultat['credit_suffisant']) {

            throw ValidationException::withMessages([
                'engagement' =>
                    'Crédit insuffisant. Montant non couvert : '
                    . $resultat['montant_non_couvert']
                    . ' FCFA.',
            ]);
        }

        // 10. Enregistrer une seule ligne par
        // ventilation et période de paie.

        foreach ($resultat['reservations'] as $ligne) {

            $ventilationId =
                $ligne['ventilation_credit_id'];

            if (
                !$ventilationsVerrouillees
                    ->has($ventilationId)
            ) {

                throw ValidationException::withMessages([
                    'engagement' =>
                        'Les ventilations ont changé. Réessayez.',
                ]);
            }

            EngagementCredit::create([
                'ventilation_credit_id' =>
                    $ventilationId,

                'payroll_period_id' =>
                    $periodId,

                'montant' =>
                    $ligne['montant'],
            ]);
        }

        // 11. Retourner le résultat.

        return [
            'payroll_period_id' => $periodId,

            'ia_id' => $iaId,

            'statut' => 'enregistre',

            'nombre_besoins' => count($besoins),

            'nombre_ventilations' =>
                count($resultat['reservations']),

            'montant_engage' =>
                $resultat['montant_couvert'],

            'repartition' =>
                $resultat['reservations'],

            'details' =>
                $resultat['details'],
        ];

    }, 3);
}

/**
 * Simuler plusieurs besoins en tenant compte
 * des crédits déjà réservés pendant la simulation.
 *
 * Aucune écriture en base de données.
 */
public function repartirBesoins(
    int $periodId,
    array $besoins,
    ?string $imputationBudgetaire = null,
    ?int $periodeExclue = null
): array {

    $reservations = [];

    $details = [];

    $totalDemande = '0.00';

    $totalCouvert = '0.00';

    foreach ($besoins as $besoin) {

        $montant = (string) $besoin['montant'];

        if (!preg_match(
            '/^\d+(\.\d{1,2})?$/',
            $montant
        )) {
            throw ValidationException::withMessages([
                'engagement' =>
                    'Montant du besoin invalide.',
            ]);
        }

        $reste = bcadd($montant, '0', 2);

        $totalDemande = bcadd(
            $totalDemande,
            $reste,
            2
        );

        if (bccomp($reste, '0', 2) === 0) {
            continue;
        }

        $imputation = $imputationBudgetaire
        ?? $this->resoudreImputation(
            $periodId,
            $besoin,
            $periodeExclue
        );
    
    $ventilations = $this->ventilationsEligibles(
        $periodId,
        $besoin,
        $imputation
    );

        // Priorité proposée :
        // crédit spécifique IEF, puis crédit global IA.
        // L'ordre FIFO est conservé dans chaque groupe.

        $specifiques = $ventilations->filter(
            fn ($v) => $v->ief_id !== null
        );

        $globales = $ventilations->filter(
            fn ($v) => $v->ief_id === null
        );

        $ventilations = $specifiques
            ->concat($globales)
            ->values();

        foreach ($ventilations as $ventilation) {

            if (bccomp($reste, '0', 2) <= 0) {
                break;
            }

            $id = $ventilation->id;

            $dejaReserve = $reservations[$id]['montant']
                ?? '0.00';

            $disponible = bcsub(
                $this->montantDisponible(
                    $ventilation,
                    $periodeExclue
                ),
                $dejaReserve,
                2
            );

            if (bccomp($disponible, '0', 2) <= 0) {
                continue;
            }

            $aEngager = bccomp(
                $disponible,
                $reste,
                2
            ) >= 0
                ? $reste
                : $disponible;

            if (!isset($reservations[$id])) {

                $reservations[$id] = [
                    'ventilation_credit_id' => $id,

                    'montant_initial' =>
                        (string) $ventilation->montant,

                   'disponible_avant' =>
    $this->montantDisponible(
        $ventilation,
        $periodeExclue
    ),

                    'montant' => '0.00',
                ];
            }

            $reservations[$id]['montant'] = bcadd(
                $reservations[$id]['montant'],
                $aEngager,
                2
            );

            $reservations[$id]['disponible_apres'] =
                bcsub(
                    $disponible,
                    $aEngager,
                    2
                );

            $details[] = [
                'ventilation_credit_id' => $id,

                'ia_id' => $besoin['ia_id'],

                'ief_id' => $besoin['ief_id'],

                'corps_code' => $besoin['corps_code'],
                'imputation_budgetaire' => $imputation,

                'montant_engage' => $aEngager,
            ];

            $reste = bcsub(
                $reste,
                $aEngager,
                2
            );

            $totalCouvert = bcadd(
                $totalCouvert,
                $aEngager,
                2
            );
        }
    }

    $nonCouvert = bcsub(
        $totalDemande,
        $totalCouvert,
        2
    );

    return [
        'montant_demande' => $totalDemande,

        'montant_couvert' => $totalCouvert,

        'montant_non_couvert' => $nonCouvert,

        'credit_suffisant' =>
            bccomp($nonCouvert, '0', 2) === 0,

        'reservations' =>
            array_values($reservations),

        'details' => $details,
    ];
}

/**
 * Identifier les imputations budgétaires éligibles
 * pour un besoin de paie.
 *
 * Aucune écriture en base de données.
 */
public function rechercherImputations(
    int $periodId,
    array $besoin,
    ?int $periodeExclue = null
): array {

    $period = PayrollPeriod::findOrFail($periodId);

    $corpsId = DB::table('corps_enseignant')
        ->where('code', $besoin['corps_code'])
        ->value('id');

    if (!$corpsId || !$period->annee_academique_id) {

        throw ValidationException::withMessages([
            'engagement' =>
                'Corps ou année académique introuvable.',
        ]);
    }

    $imputations = VentilationCredit::query()
        ->join(
            'delegations_credits as d',
            'd.id',
            '=',
            'ventilations_credits.delegation_credit_id'
        )
        ->where(
            'd.annee_academique_id',
            $period->annee_academique_id
        )
        ->where(
            'ventilations_credits.ia_id',
            $besoin['ia_id']
        )
        ->where(
            'ventilations_credits.corps_enseignant_id',
            $corpsId
        )
        ->where(
            'ventilations_credits.type_ventilation',
            'salaire'
        )
        ->where(
            'ventilations_credits.budget',
            $besoin['budget']
        )
        ->whereNotNull(
            'ventilations_credits.imputation_budgetaire'
        )
        ->distinct()
        ->pluck(
            'ventilations_credits.imputation_budgetaire'
        );

    $resultats = [];

    foreach ($imputations as $imputation) {

        if (trim((string) $imputation) === '') {
            continue;
        }

        $ventilations = $this->ventilationsEligibles(
            $periodId,
            $besoin,
            (string) $imputation
        );

        if ($ventilations->isEmpty()) {
            continue;
        }

        $disponible = '0.00';

        foreach ($ventilations as $ventilation) {

            $solde = $this->montantDisponible(
                $ventilation,
                $periodeExclue
            );

            if (bccomp($solde, '0', 2) > 0) {

                $disponible = bcadd(
                    $disponible,
                    $solde,
                    2
                );
            }
        }

        $resultats[] = [
            'imputation_budgetaire' =>
                (string) $imputation,

            'nombre_ventilations' =>
                $ventilations->count(),

            'ventilation_ids' =>
                $ventilations->pluck('id')->all(),

            'montant_disponible' =>
                $disponible,
        ];
    }

    return $resultats;
}

/**
 * Identifier une imputation unique pour chaque
 * besoin de paie.
 */
public function resoudreImputation(
    int $periodId,
    array $besoin,
    ?int $periodeExclue = null
): string {
    $imputations = $this->rechercherImputations(
        $periodId,
        $besoin,
        $periodeExclue
    );

    if (count($imputations) === 0) {

        throw ValidationException::withMessages([
            'engagement' =>
                'Aucune imputation budgétaire éligible '
                . 'pour le corps '
                . $besoin['corps_code']
                . ', IA '
                . $besoin['ia_id']
                . ', IEF '
                . ($besoin['ief_id'] ?? 'Toutes')
                . '.',
        ]);
    }

    if (count($imputations) > 1) {

        throw ValidationException::withMessages([
            'engagement' =>
                'Plusieurs imputations budgétaires '
                . 'éligibles pour le corps '
                . $besoin['corps_code']
                . '. Une règle d’affectation est nécessaire.',
        ]);
    }

    return (string) $imputations[0][
        'imputation_budgetaire'
    ];
}

/**
 * Comparer les besoins actuels de paie avec
 * les engagements déjà enregistrés.
 *
 * Cette méthode ne modifie aucune donnée.
 */
public function controlerEngagement(
    int $periodId,
    int $iaId,
    string $corps
): array {

    $besoins = $this->recupererMontants(
        $periodId,
        $iaId,
        $corps
    );

    $montantActuel = '0.00';

    foreach ($besoins as $besoin) {

        $montantActuel = bcadd(
            $montantActuel,
            (string) $besoin['montant'],
            2
        );
    }

    $engagements = EngagementCredit::query()
        ->join(
            'ventilations_credits as vc',
            'vc.id',
            '=',
            'engagements_credits.ventilation_credit_id'
        )
        ->where(
            'engagements_credits.payroll_period_id',
            $periodId
        )
        ->where('vc.ia_id', $iaId)
        ->where('vc.corps_enseignant_id', $this->corpsId($corps))
        ->where('vc.type_ventilation', 'salaire')
        ->select('engagements_credits.*')
        ->get();

    $montantEnregistre = '0.00';

    foreach ($engagements as $engagement) {

        $montantEnregistre = bcadd(
            $montantEnregistre,
            (string) $engagement->montant,
            2
        );
    }

    $difference = bcsub(
        $montantActuel,
        $montantEnregistre,
        2
    );

    if ($engagements->isEmpty()) {

        $statut = bccomp(
            $montantActuel,
            '0',
            2
        ) === 0
            ? 'aucun_besoin'
            : 'nouvel_engagement';

    } elseif (bccomp($difference, '0', 2) === 0) {

        $statut = 'total_identique';

    } elseif (bccomp($difference, '0', 2) > 0) {

        $statut = 'augmentation';

    } else {

        $statut = 'diminution';
    }

    return [
        'payroll_period_id' => $periodId,

        'ia_id' => $iaId,

        'nombre_besoins' => count($besoins),

        'nombre_engagements' =>
            $engagements->count(),

        'montant_actuel' =>
            $montantActuel,

        'montant_enregistre' =>
            $montantEnregistre,

        'difference' =>
            $difference,

        'statut' =>
            $statut,
    ];
}

/**
 * Préparer le plan de régularisation des engagements.
 *
 * Aucune écriture en base de données.
 */
public function preparerRegularisation(
    int $periodId,
    int $iaId,
    string $corps
): array {

    // 1. Récupérer les besoins actuels de paie.

    $besoins = $this->recupererMontants(
        $periodId,
        $iaId,
        $corps
    );

    // 2. Récupérer les anciens engagements.

    $anciens = EngagementCredit::query()
        ->join(
            'ventilations_credits as vc',
            'vc.id',
            '=',
            'engagements_credits.ventilation_credit_id'
        )
        ->where(
            'engagements_credits.payroll_period_id',
            $periodId
        )
        ->where('vc.ia_id', $iaId)
        ->where('vc.corps_enseignant_id', $this->corpsId($corps))
        ->where('vc.type_ventilation', 'salaire')
        ->select('engagements_credits.*')
        ->get()
        ->keyBy('ventilation_credit_id');

    // 3. Recalculer la répartition en excluant
    // virtuellement les anciens engagements.

    $resultat = $this->repartirBesoins(
        $periodId,
        $besoins,
        null,
        $periodId
    );

    if (!$resultat['credit_suffisant']) {

        throw ValidationException::withMessages([
            'engagement' =>
                'Régularisation impossible. Crédit insuffisant : '
                . $resultat['montant_non_couvert']
                . ' FCFA.',
        ]);
    }

    // 4. Indexer les nouvelles réservations.

    $nouveaux = collect(
        $resultat['reservations']
    )->keyBy('ventilation_credit_id');

    // 5. Regrouper toutes les ventilations concernées.

    $ventilationIds = $anciens->keys()
        ->merge($nouveaux->keys())
        ->unique()
        ->sort()
        ->values();

    $operations = [];

    $totalAncien = '0.00';
    $totalNouveau = '0.00';

    // 6. Comparer chaque ventilation.

    foreach ($ventilationIds as $id) {

        $ancien = (string) (
            $anciens->get($id)?->montant
            ?? '0.00'
        );

        $nouveau = (string) (
            $nouveaux->get($id)['montant']
            ?? '0.00'
        );

        $difference = bcsub(
            $nouveau,
            $ancien,
            2
        );

        $totalAncien = bcadd(
            $totalAncien,
            $ancien,
            2
        );

        $totalNouveau = bcadd(
            $totalNouveau,
            $nouveau,
            2
        );

        $comparaison = bccomp(
            $difference,
            '0',
            2
        );

        $operation = match (true) {

            $comparaison === 0 =>
                'inchange',

            $comparaison > 0 =>
                'debiter',

            default =>
                'restituer',
        };

        $operations[] = [
            'ventilation_credit_id' => $id,

            'ancien_engagement' => $ancien,

            'nouvel_engagement' => $nouveau,

            'difference' => $difference,

            'operation' => $operation,
        ];
    }

    // 7. Retourner le plan de régularisation.

    return [
        'payroll_period_id' => $periodId,

        'ia_id' => $iaId,

        'ancien_total' => $totalAncien,

        'nouveau_total' => $totalNouveau,

        'difference' => bcsub(
            $totalNouveau,
            $totalAncien,
            2
        ),

        'operations' => $operations,

        'details' => $resultat['details'],
    ];
}

/**
 * Appliquer la régularisation des engagements
 * d'une période de paie pour une IA.
 */
public function regulariserEngagement(
    int $periodId,
    int $iaId,
    string $corps
): array {

    return DB::transaction(function () use (
        $periodId,
        $iaId,
        $corps
    ) {

        // 1. Verrouiller la période de paie.

        $period = PayrollPeriod::query()
            ->whereKey($periodId)
            ->lockForUpdate()
            ->firstOrFail();

        // 2. Vérifier la validation de l'état des salaires.

        $validation = DB::table(
            'payroll_edition_validations'
        )
            ->where('payroll_period_id', $periodId)
            ->where('ia_id', $iaId)
            ->where('corps', $corps)
            ->whereNotNull('validated_at')
            ->whereNotNull('statement_generated_at')
            ->lockForUpdate()
            ->first();

        if (!$validation) {

            throw ValidationException::withMessages([
                'engagement' =>
                    'État des salaires non validé ou non généré.',
            ]);
        }

        // 3. Verrouiller les bulletins concernés.

        DB::table('payroll_payslips')
            ->where('payroll_period_id', $periodId)
            ->where('ia_id', $iaId)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);

        // 4. Verrouiller les ventilations de l'IA.

        $ventilations = VentilationCredit::query()
            ->where('ia_id', $iaId)
            ->where('corps_enseignant_id', $this->corpsId($corps))
            ->where('type_ventilation', 'salaire')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $ventilationIds = $ventilations
            ->keys()
            ->all();

        // 5. Verrouiller les engagements existants.

        $engagements = EngagementCredit::query()
            ->whereIn(
                'ventilation_credit_id',
                $ventilationIds
            )
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        // 6. Vérifier qu'un engagement existe déjà.

        $engagementsPeriode = $engagements
            ->where('payroll_period_id', $periodId)
            ->keyBy('ventilation_credit_id');

        if ($engagementsPeriode->isEmpty()) {

            throw ValidationException::withMessages([
                'engagement' =>
                    'Aucun engagement existant à régulariser.',
            ]);
        }

        // 7. Préparer le plan dans la transaction.

        $plan = $this->preparerRegularisation(
            $periodId,
            $iaId,
        $corps
        );

        $operations = collect($plan['operations'])
            ->filter(
                fn ($operation) =>
                    $operation['operation'] !== 'inchange'
            )
            ->values();

        // 8. Ne rien modifier si le plan est identique.

        if ($operations->isEmpty()) {

            return array_merge($plan, [
                'statut' => 'inchange',
                'nombre_modifications' => 0,
            ]);
        }

        // 9. Protéger les engagements des mois suivants.

        $engagementUlterieur = EngagementCredit::query()
            ->join(
                'payroll_periods as p',
                'p.id',
                '=',
                'engagements_credits.payroll_period_id'
            )
            ->whereIn(
                'engagements_credits.ventilation_credit_id',
                $ventilationIds
            )
            ->where(
                'p.annee_academique_id',
                $period->annee_academique_id
            )
            ->where(
                'p.start_date',
                '>',
                $period->start_date
            )
            ->exists();

        if ($engagementUlterieur) {

            throw ValidationException::withMessages([
                'engagement' =>
                    'Régularisation bloquée : une période '
                    . 'ultérieure est déjà engagée.',
            ]);
        }

        // 10. Appliquer les opérations.

        foreach ($operations as $operation) {

            $ventilationId =
                $operation['ventilation_credit_id'];

            $nouveauMontant =
                $operation['nouvel_engagement'];

            if (!$ventilations->has($ventilationId)) {

                throw ValidationException::withMessages([
                    'engagement' =>
                        'Ventilation non verrouillée.',
                ]);
            }

            $existant = $engagementsPeriode
                ->get($ventilationId);

            // Vérifier que le crédit reste suffisant.

            $disponible = $this->montantDisponible(
                $ventilations->get($ventilationId),
                $periodId
            );

            if (
                bccomp($nouveauMontant, '0', 2) < 0
                || bccomp(
                    $nouveauMontant,
                    $disponible,
                    2
                ) > 0
            ) {

                throw ValidationException::withMessages([
                    'engagement' =>
                        'Montant de régularisation invalide '
                        . 'ou crédit insuffisant.',
                ]);
            }

            // Supprimer l'affectation devenue nulle.

            if (
                bccomp($nouveauMontant, '0', 2) === 0
            ) {

                $existant?->delete();

                continue;
            }

            // Modifier ou créer l'engagement.

            EngagementCredit::query()->updateOrCreate(
                [
                    'ventilation_credit_id' =>
                        $ventilationId,

                    'payroll_period_id' =>
                        $periodId,
                ],
                [
                    'montant' =>
                        $nouveauMontant,
                ]
            );
        }

        // 11. Retourner le résultat.

        return array_merge($plan, [
            'statut' => 'regularise',

            'nombre_modifications' =>
                $operations->count(),
        ]);

    }, 3);
}
    public function corpsId(string $corps): int
    {
        $code = match ($corps) {
            'contractuel' => 'PC',
            'vacataire' => 'VAC',
            default => throw ValidationException::withMessages(['corps' => 'Corps non reconnu.']),
        };
        $ids = DB::table('corps_enseignant')->where('code', $code)->pluck('id');
        if ($ids->count() !== 1) {
            throw ValidationException::withMessages(['corps' => 'Corps budgétaire introuvable ou ambigu.']);
        }
        return (int) $ids->first();
    }
}
