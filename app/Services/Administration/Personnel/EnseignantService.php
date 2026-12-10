<?php

namespace App\Services\Administration\Personnel;

use App\Models\Personnel\Enseignant;
use App\Models\Personnel\EnseignantStatutHistorique;
use App\Models\PayrollAuditLog;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class EnseignantService
{
    public function create(
        array $data,
        ?int $userId = null
    ): Enseignant {

        return DB::transaction(function () use ($data, $userId) {

            $compteBancaire =
                $data['compte_bancaire'] ?? null;

            $syndicat =
                $data['syndicat'] ?? null;

            $mutuelle =
                $data['mutuelle'] ?? null;

            $data = Arr::except($data, [
                'compte_bancaire',
                'syndicat',
                'mutuelle',
            ]);

            if (!empty($data['date_recrutement'])) {
                $data['annee_recrutement'] =
                    (int) date(
                        'Y',
                        strtotime($data['date_recrutement'])
                    );
            }

            $data['created_by'] = $userId;
            $data = $this->traceStatut($data, null, $userId);

            $enseignant = Enseignant::create($data);
            $this->historiserStatut($enseignant, null, null, $userId, 'creation');

            if (!empty($compteBancaire) && collect(Arr::except($compteBancaire, ['type_virement', 'est_principal', 'est_actif']))->filter(fn ($value) => $value !== null && $value !== '')->isNotEmpty()) {

                $compteBancaire['rib'] = implode('', array_map(
                    fn (string $field): string => (string) ($compteBancaire[$field] ?? ''),
                    ['code_banque', 'code_guichet', 'numero_compte', 'cle_rib'],
                ));

                $compteBancaire['est_principal'] =
                    $compteBancaire['est_principal'] ?? true;

                $compteBancaire['est_actif'] = true;

                $enseignant
                    ->comptesBancaires()
                    ->create($compteBancaire);
            }

            if (!empty($syndicat['syndicat_id'])) {

                $enseignant
                    ->syndicats()
                    ->attach(
                        $syndicat['syndicat_id'],
                        [
                            'taux_personnalise' =>
                                $syndicat['taux_personnalise'] ?? null,

                            'date_adhesion' =>
                                $syndicat['date_adhesion'] ?? null,

                            'date_resiliation' =>
                                $syndicat['date_resiliation'] ?? null,

                            'numero_affiliation' =>
                                $syndicat['numero_affiliation'] ?? null,

                            'est_actif' => true,
                        ]
                    );
            }

            if (!empty($mutuelle['mutuelle_id'])) {

                $enseignant
                    ->mutuelles()
                    ->attach(
                        $mutuelle['mutuelle_id'],
                        [
                            'numero_affiliation' =>
                                $mutuelle['numero_affiliation'] ?? null,

                            'date_adhesion' =>
                                $mutuelle['date_adhesion'] ?? null,

                            'date_resiliation' =>
                                $mutuelle['date_resiliation'] ?? null,

                            'est_actif' => true,
                        ]
                    );
            }

            app(TeacherAccountService::class)->provision($enseignant, $userId);

            PayrollAuditLog::create([
                'user_id' => $userId,
                'action' => 'teacher.created',
                'auditable_type' => Enseignant::class,
                'auditable_id' => $enseignant->id,
                'before' => null,
                'after' => $enseignant->getAttributes(),
                'ip_address' => request()->ip(),
                'user_agent' => mb_substr((string) request()->userAgent(), 0, 500),
            ]);

            return $enseignant->load([
                'statutModifiePar',
                'ia',
                'ief',
                'corps',
                'statutEnseignant',
                'categorie.corps',
                'discipline',
                'diplome.categorie.corps',
                'lieuService',
                'comptesBancaires.institutFinancier',
                'syndicats',
                'mutuelles',
            ]);
        });
    }

    public function find(int $id): Enseignant
    {
        return Enseignant::visibleTo(auth()->user())->with([
            'statutModifiePar',
            'ia',
            'ief',
            'corps',
            'statutEnseignant',
            'categorie.corps',
            'discipline',
            'diplome.categorie.corps',
            'lieuService',
            'comptesBancaires.institutFinancier',
            'syndicats',
            'mutuelles',
        ])->findOrFail($id);
    }

    public function update(Enseignant $enseignant, array $data, ?int $userId = null): Enseignant
    {
        $compteBancaire = $data['compte_bancaire'] ?? null;
        $syndicat = $data['syndicat'] ?? null;
        $data = Arr::except($data, ['compte_bancaire', 'syndicat', 'mutuelle']);
        if (!empty($data['date_recrutement'])) {
            $data['annee_recrutement'] = (int) date('Y', strtotime($data['date_recrutement']));
        }
        $data['updated_by'] = $userId;
        $data = $this->traceStatut($data, $enseignant, $userId);
        $avant = $enseignant->only(['statut', 'date_statut', 'est_actif']);
        $avant['date_statut'] = $enseignant->date_statut?->toDateString();
        $enseignant->update($data);
        if (array_key_exists('statut_modifie_par', $data)) {
            $this->historiserStatut($enseignant, $avant['statut'] ?? null, isset($avant['est_actif']) ? (bool) $avant['est_actif'] : null, $userId, 'saisie');
            PayrollAuditLog::create([
                'user_id' => $userId,
                'action' => 'teacher.status_changed',
                'auditable_type' => Enseignant::class,
                'auditable_id' => $enseignant->id,
                'before' => $avant,
                'after' => ['statut' => $enseignant->statut, 'date_statut' => $enseignant->date_statut?->toDateString(), 'est_actif' => (bool) $enseignant->est_actif],
                'ip_address' => request()->ip(),
                'user_agent' => mb_substr((string) request()->userAgent(), 0, 500),
            ]);
        }

        if (! empty($compteBancaire) && collect(Arr::except($compteBancaire, ['type_virement', 'est_principal', 'est_actif']))->filter(fn ($value) => $value !== null && $value !== '')->isNotEmpty()) {
            $compteBancaire['rib'] = implode('', array_map(
                fn (string $field): string => (string) ($compteBancaire[$field] ?? ''),
                ['code_banque', 'code_guichet', 'numero_compte', 'cle_rib'],
            ));
            $compte = $enseignant->comptesBancaires()->where('est_principal', true)->first()
                ?? $enseignant->comptesBancaires()->first();
            $values = array_merge($compteBancaire, ['est_principal' => true, 'est_actif' => true]);
            $compte ? $compte->update($values) : $enseignant->comptesBancaires()->create($values);
        }

        if (! empty($syndicat['syndicat_id'])) {
            $syndicatId = (int) $syndicat['syndicat_id'];
            $syndicats = $enseignant->syndicats();
            $existing = $syndicats->where('syndicats.id', $syndicatId)->first();
            $now = now();

            $syndicats->newPivotStatement()
                ->where('enseignant_id', $enseignant->id)
                ->where('est_actif', true)
                ->where('syndicat_id', '<>', $syndicatId)
                ->update([
                    'est_actif' => false,
                    'date_resiliation' => $now->toDateString(),
                    'updated_at' => $now,
                ]);

            $pivot = ['est_actif' => true, 'date_resiliation' => null];
            if ($existing) {
                $syndicats->updateExistingPivot($syndicatId, $pivot);
            } else {
                $syndicats->attach($syndicatId, [
                    ...$pivot,
                    'date_adhesion' => $now->toDateString(),
                ]);
            }
        }

        // Dossier enrôlé sans e-mail : le compte est créé dès que l'e-mail est renseigné.
        app(TeacherAccountService::class)->provision($enseignant, $userId);

        return $this->find($enseignant->id);
    }

    /**
     * Date et auteur du changement de statut ; un enseignant décédé, en abandon
     * ou retraité ne travaille plus et perd l'indicateur « actif ».
     */
    private function traceStatut(array $data, ?Enseignant $actuel, ?int $userId): array
    {
        $ancien = $actuel?->statut;
        $nouveau = $data['statut'] ?? $ancien ?? 'en_activite';
        $statutChange = $actuel === null || $nouveau !== $ancien;
        if ($statutChange && $actuel !== null && ($data['date_statut'] ?? null) === $actuel->date_statut?->toDateString()) {
            // Date de l'ancien statut renvoyée telle quelle par le formulaire.
            unset($data['date_statut']);
        }
        $dateChange = ! empty($data['date_statut']) && $actuel !== null
            && $data['date_statut'] !== $actuel->date_statut?->toDateString();

        if ($statutChange || $dateChange) {
            $data['date_statut'] = $data['date_statut'] ?? now()->toDateString();
            $data['statut_modifie_par'] = $userId;
        } else {
            unset($data['date_statut']);
        }

        if (in_array($nouveau, Enseignant::STATUTS_DESACTIVES, true)) {
            // Décès, abandon, retraite, intégration (mise en solde) : sortie du module et de la paie.
            $data['est_actif'] = false;
        } elseif ($statutChange && in_array($ancien, Enseignant::STATUTS_DESACTIVES, true) && $nouveau === 'en_activite') {
            // Retour en activité (correction d'une erreur de saisie, réintégration).
            $data['est_actif'] = true;
        }

        return $data;
    }

    /**
     * Une ligne d'historique par statut pris (création, changement de statut ou de sa date),
     * avec l'IA, l'IEF et le type d'enseignant du moment : base des statistiques.
     */
    private function historiserStatut(Enseignant $enseignant, ?string $ancien, ?bool $actifAvant, ?int $userId, string $origine): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('enseignant_statut_historiques')) {
            return;
        }
        EnseignantStatutHistorique::create([
            'enseignant_id' => $enseignant->id,
            'ancien_statut' => $ancien,
            'nouveau_statut' => $enseignant->statut ?: 'en_activite',
            'date_statut' => $enseignant->date_statut?->toDateString() ?? now()->toDateString(),
            'est_actif_avant' => $actifAvant,
            'est_actif_apres' => (bool) $enseignant->est_actif,
            'statut_enseignant_id' => $enseignant->statut_enseignant_id,
            'ia_id' => $enseignant->ia_id,
            'ief_id' => $enseignant->ief_id,
            'origine' => $origine,
            'modifie_par' => $userId,
        ]);
    }

    /** Historique des statuts d'un enseignant, du plus récent au plus ancien. */
    public function statutHistorique(Enseignant $enseignant): array
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('enseignant_statut_historiques')) {
            return [];
        }

        return $enseignant->statutHistoriques()->with('modifiePar')->get()->map->toApi()->all();
    }

    public function delete(Enseignant $enseignant): void
    {
        $enseignant->delete();
    }

    public function paginate(int $perPage = 20, array $filters = [], ?\App\Models\Admin\User $user = null)
    {
        $query = Enseignant::query()->visibleTo(auth()->user());
        foreach (preg_split('/\s+/u', trim($filters['search'] ?? ''), -1, PREG_SPLIT_NO_EMPTY) as $term) {
            $query->where(function ($identity) use ($term) {
                $value = '%'.mb_strtolower($term).'%';
                $identity->whereRaw('LOWER(prenom) LIKE ?', [$value])
                    ->orWhereRaw('LOWER(nom) LIKE ?', [$value])
                    ->orWhereRaw('LOWER(matricule) LIKE ?', [$value]);
            });
        }
        foreach (['prenom', 'nom'] as $field) {
            if (isset($filters[$field]) && trim($filters[$field]) !== '') {
                $query->whereRaw('LOWER('.$field.') LIKE ?', ['%'.mb_strtolower(trim($filters[$field])).'%']);
            }
        }
        foreach (['statut_enseignant_id', 'corps_id', 'diplome_id', 'ia_id', 'ief_id'] as $field) {
            if (!empty($filters[$field])) { $query->where($field, $filters[$field]); }
        }
        return $query->with([
                'ia',
                'ief',
                'corps',
                'statutEnseignant',
                'categorie.corps',
                'discipline',
                'diplome.categorie.corps',
                'lieuService',
                'comptesBancaires.institutFinancier',
                'syndicats',
                'mutuelles',
            ])
            ->latest('id')
            ->paginate($perPage);
    }

    /**
     * Statistiques des enseignants visibles par l'utilisateur connecté.
     */
    public function statistics(): array
    {
        $query = Enseignant::query()->visibleTo(auth()->user());

        return [
            'total' => (clone $query)->count(),
            'en_activite' => (clone $query)->where('statut', 'en_activite')->count(),
            // On part des comptes utilisateurs (peu nombreux) : rapide quel que soit le nombre d'enseignants.
            'avec_compte' => \App\Models\Admin\User::query()->whereNotNull('enseignant_id')
                ->whereHas('enseignant', fn ($teacher) => $teacher->visibleTo(auth()->user()))->count(),
            'ia_couvertes' => (clone $query)->whereNotNull('ia_id')->distinct()->count('ia_id'),
        ];
    }
}
