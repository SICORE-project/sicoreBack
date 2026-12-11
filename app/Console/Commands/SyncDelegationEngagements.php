<?php

namespace App\Console\Commands;

use App\Services\DelegationCreditConsumptionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class SyncDelegationEngagements extends Command
{
    protected $signature = 'delegations:sync-engagements
                            {--period= : Identifiant de la période}
                            {--ia= : Identifiant de l’IA}
                            {--corps= : contractuel ou vacataire}
                            {--apply : Enregistrer les nouveaux engagements}';

    protected $description =
        'Contrôler et synchroniser les engagements des délégations de crédits';

    public function handle(
        DelegationCreditConsumptionService $service
    ): int {

        $apply = (bool) $this->option('apply');
        $corpsFiltre = $this->option('corps');
        if ($corpsFiltre !== null && !in_array($corpsFiltre, ['contractuel', 'vacataire'], true)) {
            $this->error('Corps invalide.');
            return self::FAILURE;
        }

        $this->info(
            '===== ENGAGEMENTS DES DELEGATIONS DE CREDITS ====='
        );

        if ($apply) {
            $this->warn(
                'Mode application : enregistrement des nouveaux engagements.'
            );
        } else {
            $this->info(
                'Mode simulation : aucune écriture financière.'
            );
        }

        $query = DB::table('payroll_edition_validations as v')
            ->join(
                'payroll_periods as p',
                'p.id',
                '=',
                'v.payroll_period_id'
            )
            ->whereNotNull('v.validated_at')
            ->whereNotNull('v.statement_generated_at')
            ->select(
                'v.payroll_period_id',
                'v.ia_id',
                'v.corps',
                'v.total_net',
                'p.label as periode',
                'p.start_date',
                'p.annee_academique_id'
            );

        if ($this->option('period') !== null) {
            $query->where(
                'v.payroll_period_id',
                $this->option('period')
            );
        }

        if ($this->option('ia') !== null) {
            $query->where(
                'v.ia_id',
                $this->option('ia')
            );
        }

        if ($corpsFiltre !== null) {
            $query->where('v.corps', $corpsFiltre);
        }

        $validations = $query
            ->orderBy('p.start_date')
            ->orderBy('v.ia_id')
            ->orderBy('v.corps')
            ->get();

        if ($validations->isEmpty()) {

            $this->warn(
                'Aucun état des salaires validé et généré.'
            );

            return self::SUCCESS;
        }

        $this->info(
            'Nombre d’états détectés : '
            . $validations->count()
        );

        $lignes = [];

        $simules = 0;
        $enregistres = 0;
        $conformes = 0;
        $regularisations = 0;
        $ignores = 0;
        $bloques = 0;

        $perimetresBloques = [];

        foreach ($validations as $validation) {

            $periodId = (int) $validation->payroll_period_id;
            $iaId = (int) $validation->ia_id;
            $corps = (string) $validation->corps;

            $perimetre = implode(':', [
                $validation->annee_academique_id,
                $iaId,
                $corps,
            ]);

            $montantDemande = '0.00';

            try {

                if (isset($perimetresBloques[$perimetre])) {

                    $bloques++;

                    $lignes[] = [
                        $validation->periode,
                        $iaId,
                        $corps,
                        '-',
                        '-',
                        '-',
                        'Période précédente à traiter',
                    ];

                    continue;
                }

                /*
                |--------------------------------------------------------------------------
                | Récupérer les besoins éligibles
                |--------------------------------------------------------------------------
                */

                $besoins = $service->recupererMontants(
                    $periodId,
                    $iaId,
                    $corps
                );

                foreach ($besoins as $besoin) {

                    $montantDemande = bcadd(
                        $montantDemande,
                        (string) $besoin['montant'],
                        2
                    );
                }

                /*
                |--------------------------------------------------------------------------
                | Vérifier les engagements existants
                |--------------------------------------------------------------------------
                */

                $engagements = DB::table(
                    'engagements_credits as e'
                )
                    ->join(
                        'ventilations_credits as vc',
                        'vc.id',
                        '=',
                        'e.ventilation_credit_id'
                    )
                    ->where(
                        'e.payroll_period_id',
                        $periodId
                    )
                    ->where(
                        'vc.ia_id',
                        $iaId
                    )
                    ->where('vc.corps_enseignant_id', $service->corpsId($corps))
                    ->where('vc.type_ventilation', 'salaire');

                $dejaEngage = (clone $engagements)->exists();

                $montantEngage = bcadd(
                    (string) (clone $engagements)
                        ->sum('e.montant'),
                    '0',
                    2
                );

                /*
                |--------------------------------------------------------------------------
                | Contrôler les engagements existants
                |--------------------------------------------------------------------------
                */

                if ($dejaEngage) {

                    $difference = bcsub(
                        $montantDemande,
                        $montantEngage,
                        2
                    );

                    if (bccomp($difference, '0', 2) === 0) {

                        $conformes++;

                        $lignes[] = [
                            $validation->periode,
                            $iaId,
                        $corps,
                            $montantDemande,
                            $montantEngage,
                            '0.00',
                            'Total conforme',
                        ];

                    } else {

                        $regularisations++;

                        $perimetresBloques[$perimetre] = true;

                        $lignes[] = [
                            $validation->periode,
                            $iaId,
                        $corps,
                            $montantDemande,
                            $montantEngage,
                            $difference,
                            'Régularisation nécessaire',
                        ];

                        $this->warn(
                            'Écart détecté — période '
                            . $periodId
                            . ', IA '
                            . $iaId
                            . ' : '
                            . $difference
                            . ' FCFA.'
                        );
                    }

                    continue;
                }

                /*
                |--------------------------------------------------------------------------
                | Ignorer les états sans besoin éligible
                |--------------------------------------------------------------------------
                */

                if (
                    empty($besoins)
                    || bccomp($montantDemande, '0', 2) === 0
                ) {

                    $ignores++;

                    $lignes[] = [
                        $validation->periode,
                        $iaId,
                        $corps,
                        '0.00',
                        '0.00',
                        '0.00',
                        'Aucun besoin éligible',
                    ];

                    continue;
                }

                /*
                |--------------------------------------------------------------------------
                | Simuler la répartition FIFO
                |--------------------------------------------------------------------------
                */

                $simulation = $service->repartirBesoins(
                    $periodId,
                    $besoins
                );

                if (!$simulation['credit_suffisant']) {

                    $bloques++;

                    $perimetresBloques[$perimetre] = true;

                    $lignes[] = [
                        $validation->periode,
                        $iaId,
                        $corps,
                        $simulation['montant_demande'],
                        $simulation['montant_couvert'],
                        $simulation['montant_non_couvert'],
                        'Crédit insuffisant',
                    ];

                    continue;
                }

                /*
                |--------------------------------------------------------------------------
                | Enregistrer uniquement en mode application
                |--------------------------------------------------------------------------
                */

                if ($apply) {

                    $resultat = $service->enregistrerEngagement(
                        $periodId,
                        $iaId,
                    $corps
                    );

                    $enregistres++;

                    $lignes[] = [
                        $validation->periode,
                        $iaId,
                        $corps,
                        $montantDemande,
                        $resultat['montant_engage'],
                        '0.00',
                        'Engagement enregistré',
                    ];

                } else {

                    $simules++;

                    $lignes[] = [
                        $validation->periode,
                        $iaId,
                        $corps,
                        $simulation['montant_demande'],
                        $simulation['montant_couvert'],
                        $simulation['montant_non_couvert'],
                        'Crédit suffisant',
                    ];
                }

            } catch (ValidationException $e) {

                $bloques++;

                $perimetresBloques[$perimetre] = true;

                $lignes[] = [
                    $validation->periode,
                    $iaId,
                        $corps,
                    $montantDemande,
                    '-',
                    '-',
                    'Bloqué',
                ];

                $this->error(
                    collect($e->errors())
                        ->flatten()
                        ->implode(' | ')
                );

            } catch (Throwable $e) {

                $bloques++;

                $perimetresBloques[$perimetre] = true;

                report($e);

                $lignes[] = [
                    $validation->periode,
                    $iaId,
                        $corps,
                    $montantDemande,
                    '-',
                    '-',
                    'Erreur technique',
                ];

                $this->error(
                    'Erreur technique — période '
                    . $periodId
                    . ', IA '
                    . $iaId
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Afficher le bilan de synchronisation
        |--------------------------------------------------------------------------
        */

        $this->table(
            [
                'Période',
                'IA',
                'Corps',
                'Montant demandé',
                'Montant couvert / engagé',
                'Écart / Non couvert',
                'Situation',
            ],
            $lignes
        );

        $this->newLine();

        $this->info(
            'Engagements conformes : ' . $conformes
        );

        $this->info(
            'Nouveaux engagements simulés : ' . $simules
        );

        $this->info(
            'Nouveaux engagements enregistrés : ' . $enregistres
        );

        $this->warn(
            'Régularisations nécessaires : ' . $regularisations
        );

        $this->info(
            'États ignorés : ' . $ignores
        );

        $this->warn(
            'États bloqués : ' . $bloques
        );

        if (!$apply) {

            $this->info(
                'Simulation terminée : aucun engagement enregistré.'
            );

            if ($simules > 1) {

                $this->warn(
                    'Les simulations sont indépendantes : '
                    . 'les crédits simulés ne sont pas réservés '
                    . 'entre les périodes.'
                );
            }
        }

        return ($bloques > 0 || $regularisations > 0)
            ? self::FAILURE
            : self::SUCCESS;
    }
}
