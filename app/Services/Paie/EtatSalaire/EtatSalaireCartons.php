<?php

namespace App\Services\Paie\EtatSalaire;

use App\Models\PayrollPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;



class EtatSalaireCartons
{
    /**
     * @return array<int, array{numero: string, label: string, disponible: float}>
     */ 
    public function forStatement(?PayrollPeriod $period, ?int $iaId, ?int $statutId): array
    {
        if (! $period || $iaId === null
            || ! Schema::hasTable('ventilations_credits') || ! Schema::hasTable('delegations_credits')) {
            return [];
        }

        $academicYearId = $this->academicYearId($period);
        if ($academicYearId === null) {
            return [];

        }

        $statutLabels = DB::table('statuts_enseignant')->pluck('libelle', 'id');
        $corpsStatut = $this->corpsStatutMap($statutLabels);

        $ventilations = DB::table('ventilations_credits as v')
            ->join('delegations_credits as d', 'd.id', '=', 'v.delegation_credit_id')
            ->where('d.annee_academique_id', $academicYearId)
            ->where('v.ia_id', $iaId)
            ->where('v.type_ventilation', 'salaire')
            ->whereNotNull('v.numero_autorisation')
            ->where('v.numero_autorisation', '!=', '')
            ->orderBy('v.numero_autorisation')
            ->orderBy('v.id')
            ->get([
                'v.id', 'v.ief_id', 'v.corps_enseignant_id', 'v.numero_autorisation', 'v.montant',
            ])
            ->map(function (object $v) use ($corpsStatut): object {
                $v->statut_id = $corpsStatut->get((int) $v->corps_enseignant_id);

                return $v;
            })
            // Contractuels et vacataires ne se mélangent pas : même statut que l'état.
            ->filter(fn (object $v): bool => $v->statut_id !== null
                && ($statutId === null || (int) $v->statut_id === $statutId));

        // Montant déjà engagé par ventilation (table engagements_credits du module
        // Délégation, lue sans être modifiée).
        $engaged = $ventilations->isNotEmpty() && Schema::hasTable('engagements_credits')
            ? DB::table('engagements_credits')
                ->whereIn('ventilation_credit_id', $ventilations->pluck('id'))
                ->groupBy('ventilation_credit_id')
                ->selectRaw('ventilation_credit_id, SUM(montant) as total')
                ->pluck('total', 'ventilation_credit_id')
            : collect();

        // Un N° Carton par N° d'autorisation ; disponible = montant − déjà engagé,
        // comme la colonne « Disponible » de la liste des ventilations.
        return $ventilations
            ->groupBy('numero_autorisation')
            ->map(fn (Collection $group, string $numero): array => [
                'numero' => $numero,
                'label' => $numero,
                'disponible' => round((float) $group->sum(
                    fn (object $v): float => (float) $v->montant - (float) ($engaged[$v->id] ?? 0)
                ), 2),
            ])
            ->values()
            ->all();
    }

    /**
     * Corps → statut d'après les libellés de corps_enseignant et statuts_enseignant
     * (le libellé du statut doit figurer dans celui du corps ; le plus long l'emporte).
     *
     * @param  Collection<int, string>  $statutLabels
     * @return Collection<int, int> corps_enseignant.id → statuts_enseignant.id
     */
    private function corpsStatutMap(Collection $statutLabels): Collection
    {
        $statuts = $statutLabels->map(fn ($label) => $this->normalize($label))
            ->filter()
            ->sortByDesc(fn (string $label) => mb_strlen($label));

        return DB::table('corps_enseignant')->pluck('libelle', 'id')
            ->map(function ($libelle) use ($statuts): ?int {
                $words = ' '.$this->normalize($libelle).' ';
                $id = $statuts->search(fn (string $label) => str_contains($words, ' '.$label.' '));

                return $id === false ? null : (int) $id;
            })
            ->filter();
    }

    /**
     * Année académique de l'état : celle rattachée à la période de paie, sinon celle
     * dont les dates (annee_academiques) contiennent le début de la période.
     */
    private function academicYearId(PayrollPeriod $period): ?int
    {
        if ($period->annee_academique_id) {
            return (int) $period->annee_academique_id;
        }
        if (! $period->start_date) {
            return null;
        }

        $id = DB::table('annee_academiques')
            ->whereDate('date_debut', '<=', $period->start_date)
            ->whereDate('date_fin', '>=', $period->start_date)
            ->value('id');

        return $id !== null ? (int) $id : null;
    }


    /** Majuscules sans accents ni espaces superflus, pour comparer des libellés saisis. */
    private function normalize(mixed $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', Str::upper(Str::ascii((string) $value))));
    }

}
