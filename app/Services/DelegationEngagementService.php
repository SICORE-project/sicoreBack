<?php

namespace App\Services;

use App\Models\DelegationCredit;
use App\Models\VentilationCredit;
use App\Services\Administration\IaScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DelegationEngagementService
{
    public function __construct(
        private readonly PayrollPageService $payrollPageService
    ) {}

    public function calculate(
        DelegationCredit $delegation,
        VentilationCredit $ventilation
    ): ?float {

        if ($ventilation->type_ventilation !== 'salaire') {
            return null;
        }

        if (
            ! $delegation->annee_academique_id
            || ! $ventilation->ia_id
        ) {
            return null;
        }

        // Respecter le périmètre du gestionnaire IA.
        $user = request()->user();

        if ($user?->hasRole('gestionnaire_ia')) {
            $iaId = app(IaScope::class)->id($user);

            if (
                ! $user->hasPermission('paie.etat_salaires.read')
                || ! $iaId
                || (int) $iaId !== (int) $ventilation->ia_id
            ) {
                return null;
            }
        }

        // Identifier le mois de paie.
        $periode = Str::upper(
            Str::ascii(trim((string) $delegation->periode_paie))
        );

        $mois = [
            'JANVIER' => 1,
            'FEVRIER' => 2,
            'MARS' => 3,
            'AVRIL' => 4,
            'MAI' => 5,
            'JUIN' => 6,
            'JUILLET' => 7,
            'AOUT' => 8,
            'SEPTEMBRE' => 9,
            'OCTOBRE' => 10,
            'NOVEMBRE' => 11,
            'DECEMBRE' => 12,
        ];

        if (! preg_match(
            '/^([A-Z]+)(?:\s+(\d{4}))?$/',
            $periode,
            $matches
        )) {
            return null;
        }

        $month = $mois[$matches[1]] ?? null;

        if ($month === null) {
            return null;
        }

        // Correspondance corps et statut.
        $corpsCode = DB::table('corps_enseignant')
            ->where('id', $ventilation->corps_enseignant_id)
            ->value('code');

        $statutCode = match ($corpsCode) {
            'VAC' => 'VACATAIRE',
            'PC' => 'CONTRACTUEL',
            default => null,
        };

        if ($statutCode === null) {
            return null;
        }

        $statutId = DB::table('statuts_enseignant')
            ->where('code', $statutCode)
            ->value('id');

        if ($statutId === null) {
            return null;
        }

        // Utiliser les filtres existants de l'État des salaires.
        $filters = [
            'payroll_month' => $month,
            'academic_year_id' => (int) $delegation->annee_academique_id,
            'statut_enseignant_id' => (int) $statutId,
            'ia_id' => (int) $ventilation->ia_id,
        ];

        if ($ventilation->ief_id !== null) {
            $filters['ief_id'] = (int) $ventilation->ief_id;
        }

        // Vérifier la période exacte.
        $period = app(PayrollMonthResolver::class)->resolve(
            $month,
            (int) $delegation->annee_academique_id
        );

        if (! $period) {
            return null;
        }

        if (
            isset($matches[2])
            && $period->start_date->format('Y') !== $matches[2]
        ) {
            return null;
        }

        // Consommer le service existant sans le modifier.
        $report = $this->payrollPageService
            ->forIa((int) $ventilation->ia_id)
            ->page(
                'paie-etat-salaires',
                (int) $period->id,
                $filters
            );

        if (
            ! empty($report['statement_unavailable'])
            || empty($report['period'])
        ) {
            return null;
        }

        // Récupérer uniquement le net à payer.
        $rows = collect(
            data_get($report, 'salary_statement.rows', [])
        );

        if ($rows->isEmpty()) {
            return null;
        }

        return (float) $rows->sum('net');
    }
}