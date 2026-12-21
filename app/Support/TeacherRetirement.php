<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\Schema;

/**
 * Alerte de départ à la retraite.
 *
 * Âge de la retraite : 60 ans (date de retraite = date de naissance + 60 ans).
 * L'alerte s'ouvre un mois avant cette date et reste affichée, même après la date,
 * jusqu'à sa résolution : l'enseignant est déclaré retraité (ou sorti autrement :
 * décédé, abandon, intégré / mis en solde, radié). Rien n'est stocké : l'alerte est
 * recalculée à chaque lecture, elle disparaît d'elle-même dès que le statut change.
 */
final class TeacherRetirement
{
    public const AGE = 60;

    public const PREAVIS_MOIS = 1;

    /** Statuts qui résolvent l'alerte. */
    public const STATUTS_RESOLUS = ['retraite', 'decede', 'abandon', 'integre', 'radie'];

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::today();
    }

    /** Date de naissance limite : né ce jour-là ou avant → en alerte aujourd'hui. */
    public static function birthLimit(?CarbonImmutable $today = null): string
    {
        return ($today ?? self::today())->addMonthsNoOverflow(self::PREAVIS_MOIS)->subYearsNoOverflow(self::AGE)->toDateString();
    }

    public static function retirementDate(mixed $birth): ?CarbonImmutable
    {
        if (empty($birth)) {
            return null;
        }

        return CarbonImmutable::parse(substr((string) $birth, 0, 10))->addYearsNoOverflow(self::AGE);
    }

    /** Enseignants en alerte (Eloquent ou requête sur la table enseignants, alias facultatif). */
    public static function scope(EloquentBuilder|QueryBuilder $query, string $alias = 'enseignants'): EloquentBuilder|QueryBuilder
    {
        $column = fn (string $name) => $alias !== '' ? $alias.'.'.$name : $name;
        if (! self::available()) {
            // Schémas historiques ou de test sans date de naissance : aucune alerte.
            return $query->whereRaw('1 = 0');
        }

        return $query->whereNotNull($column('date_naissance'))
            ->whereDate($column('date_naissance'), '<=', self::birthLimit())
            ->where(fn ($q) => $q->whereNull($column('statut'))->orWhereNotIn($column('statut'), self::STATUTS_RESOLUS));
    }

    /** La table enseignants porte la date de naissance et le statut. */
    public static function available(): bool
    {
        return Schema::hasColumn('enseignants', 'date_naissance') && Schema::hasColumn('enseignants', 'statut');
    }

    public static function isAlert(mixed $birth, ?string $statut): bool
    {
        $date = self::retirementDate($birth);

        return $date !== null
            && ! in_array($statut, self::STATUTS_RESOLUS, true)
            && $date->subMonthsNoOverflow(self::PREAVIS_MOIS)->lte(self::today());
    }

    /** Champs ajoutés à un enseignant : date de retraite, alerte, jours restants (négatif = date dépassée). */
    public static function fields(mixed $birth, ?string $statut): array
    {
        $date = self::retirementDate($birth);
        $alert = self::isAlert($birth, $statut);

        return [
            'date_retraite' => $date?->toDateString(),
            'alerte_retraite' => $alert,
            'jours_avant_retraite' => $alert ? (int) self::today()->diffInDays($date, false) : null,
        ];
    }
}
