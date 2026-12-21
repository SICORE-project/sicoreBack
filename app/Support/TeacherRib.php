<?php

namespace App\Support;

use Closure;

/**
 * RIB enseignant (UEMOA) : code banque (SN + 3 chiffres), code guichet (5),
 * numéro de compte (12), clé (2). La clé est saisie par l'utilisateur et
 * contrôlée par rapport à la clé calculée : un écart révèle une erreur sur le
 * code guichet, le numéro de compte ou la clé elle-même.
 *
 * Copie identique dans sicoreFront/app/Support/TeacherRib.php et logique
 * équivalente dans sicoreFront/public/assets/js/teacher-rib.js.
 */
final class TeacherRib
{
    public static function key(string $bank, string $branch, string $account): ?string
    {
        if (! preg_match('/\ASN[0-9]{3}\z/', $bank)
            || ! preg_match('/\A[0-9]{5}\z/', $branch)
            || ! preg_match('/\A[0-9]{12}\z/', $account)) {
            return null;
        }

        $sum = 17 * (int) ('25'.substr($bank, 2)) + 53 * (int) $branch
            + 81 * (int) substr($account, 0, 6) + 3 * (int) substr($account, 6, 6);

        return str_pad((string) (97 - $sum % 97), 2, '0', STR_PAD_LEFT);
    }

    /**
     * Normalise le compte et construit le RIB complet. La clé saisie est
     * conservée (elle est contrôlée par keyRule) ; si elle est absente
     * (import CSV sans colonne clé), la clé calculée est utilisée.
     */
    public static function prepare(mixed $account): mixed
    {
        if (! is_array($account)) {
            return $account;
        }
        if (is_string($account['code_banque'] ?? null)) {
            $account['code_banque'] = strtoupper(trim($account['code_banque']));
        }
        if (is_string($account['cle_rib'] ?? null)) {
            $account['cle_rib'] = trim($account['cle_rib']);
        }
        $fields = ['code_banque', 'code_guichet', 'numero_compte'];
        foreach ($fields as $field) {
            if (! is_string($account[$field] ?? null)) {
                return $account;
            }
        }
        $key = self::key($account['code_banque'], $account['code_guichet'], $account['numero_compte']);
        if ($key !== null) {
            if (($account['cle_rib'] ?? '') === '' || $account['cle_rib'] === null) {
                $account['cle_rib'] = $key;
            }
            if (is_string($account['cle_rib'])) {
                $account['rib'] = $account['code_banque'].$account['code_guichet'].$account['numero_compte'].$account['cle_rib'];
            }
        }

        return $account;
    }

    /** Clé calculée quand elle diffère de la clé saisie, sinon null. */
    public static function mismatch(mixed $account): ?string
    {
        if (! is_array($account) || ! is_string($account['cle_rib'] ?? null)) {
            return null;
        }
        $expected = self::key(
            (string) ($account['code_banque'] ?? ''),
            (string) ($account['code_guichet'] ?? ''),
            (string) ($account['numero_compte'] ?? ''),
        );

        return $expected !== null && $account['cle_rib'] !== $expected ? $expected : null;
    }

    /**
     * Règle de validation. Sur la clé : message avec clé saisie et clé calculée.
     * Sur le code guichet et le numéro de compte : signalement « à vérifier ».
     */
    public static function keyRule(mixed $account, string $field = 'cle_rib'): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($account, $field): void {
            $expected = self::mismatch($account);
            if ($expected === null) {
                return;
            }
            $fail(match ($field) {
                'code_guichet' => 'Code guichet à vérifier : il ne correspond pas à la clé RIB saisie.',
                'numero_compte' => 'Numéro de compte à vérifier : il ne correspond pas à la clé RIB saisie.',
                default => 'La clé RIB saisie ('.$account['cle_rib'].') ne correspond pas à la clé calculée par le système ('
                    .$expected.'). Vérifiez le code guichet, le numéro de compte et la clé.',
            });
        };
    }
}
