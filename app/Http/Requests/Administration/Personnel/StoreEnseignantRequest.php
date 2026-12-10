<?php

namespace App\Http\Requests\Administration\Personnel;

use App\Http\Requests\Administration\Personnel\Concerns\ValidatesTeacherHierarchy;
use App\Http\Requests\Administration\Personnel\Concerns\ValidatesTeacherIdentity;
use App\Models\Parametrage\CorpsEnseignant;
use App\Models\Parametrage\Diplome;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreEnseignantRequest extends FormRequest
{
    use ValidatesTeacherHierarchy, ValidatesTeacherIdentity;

    protected function prepareForValidation(): void
    {
        if ($this->has('compte_bancaire')) {
            $this->merge(['compte_bancaire' => \App\Support\TeacherRib::prepare($this->input('compte_bancaire'))]);
        }
        $this->prepareTeacherIdentity();
        $this->prepareTeacherSituation();
        if ($this->has('nombre_femmes') && ! $this->filled('nombre_femmes')) {
            $this->merge(['nombre_femmes' => 0]);
        }
        if ($this->has('compte_bancaire.type_virement') && ! $this->filled('compte_bancaire.type_virement')) {
            $this->merge(['compte_bancaire' => array_merge($this->input('compte_bancaire', []), ['type_virement' => 'unitaire'])]);
        }
        $compteBancaire = $this->input('compte_bancaire');
        if (is_array($compteBancaire)
            && collect(['code_banque', 'code_guichet', 'numero_compte', 'cle_rib'])
                ->every(fn (string $field): bool => isset($compteBancaire[$field]) && is_string($compteBancaire[$field]))) {
            $compteBancaire['rib'] = implode('', array_map(
                fn (string $field): string => $compteBancaire[$field],
                ['code_banque', 'code_guichet', 'numero_compte', 'cle_rib'],
            ));
            $this->merge(['compte_bancaire' => $compteBancaire]);
        }
        $this->prepareTeacherCorps();
        $marie = $this->boolean('est_en_couple');
        $enfants = max(0, $this->integer('nombre_enfants'));
        $conjointTravaille = $marie && $this->boolean('conjoint_travaille');
        $diplome = $this->filled('diplome_id') ? Diplome::find($this->integer('diplome_id')) : null;
        $categorieId = $this->filled('categorie_id') ? $this->integer('categorie_id') : null;
        if ($diplome && $categorieId && (int) $diplome->categorie_id !== $categorieId) {
            $correspondance = Diplome::query()
                ->whereRaw('UPPER(TRIM(libelle)) = ?', [mb_strtoupper(trim($diplome->libelle), 'UTF-8')])
                ->where('categorie_id', $categorieId)
                ->orderBy('id')
                ->first();
            if ($correspondance) {
                $diplome = $correspondance;
                $this->merge(['diplome_id' => $diplome->id]);
            }
        }
        $this->merge([
            'nombre_femmes' => $marie ? ($this->input('nombre_femmes') ?? 0) : 0,
            'conjoint_travaille' => $conjointTravaille,
            'nombre_parts_fiscales' => $this->teacherTaxParts($this->input('situation_matrimoniale') === 'celibataire', $enfants, $conjointTravaille),
            'salaire_brut' => $this->corpsEstVacataire() ? 150000 : ($diplome && (($categorieId && (int) $diplome->categorie_id === $categorieId) || (!$categorieId && !$this->corpsEstContractuel())) ? $diplome->salaire_brut : null),
        ]);
        $this->clearInapplicableTeacherFields();
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'indice' => ['nullable', 'integer', 'min:0', 'max:100000'],

            // =========================
            // IDENTITÉ
            // =========================

            ...$this->teacherIdentityRules(),

            'nom' => [
                'required',
                'string',
                'max:50', "regex:/\A\p{L}[\p{L}\p{M} ’'-]*\z/u"],

            'prenom' => [
                'required',
                'string',
                'max:50', "regex:/\A\p{L}[\p{L}\p{M} ’'-]*\z/u"],


            'date_naissance' => [
                'required',
                'date',
                'before_or_equal:'.now()->subYears(18)->format('Y-m-d'),
            ],

            'lieu_naissance' => [
                'nullable',
                'string',
                'max:100',
            ],

            'genre' => [
                'nullable',
                Rule::in([
                    'M',
                    'F',
                    'masculin',
                    'feminin',
                ]),
            ],

            'telephone' => [
                'required',
                'string',
                'max:20', "regex:/\A\+?[0-9][0-9 ()-]*\z/"],

            'email' => [
                // Obligatoire : le compte SICORE de l'enseignant est créé avec cette adresse.
                'required',
                'email',
                'max:100',
                Rule::unique('enseignants', 'email'),
                // Le compte enseignant est créé à l'enrôlement avec cet e-mail.
                Rule::unique('users', 'email'),
            ],

            'adresse' => [
                'nullable',
                'string',
                'max:255',
            ],

            'cni' => ['required', 'string', 'regex:'.\App\Models\Personnel\Enseignant::CNI_REGEX, Rule::unique('enseignants', 'cni')],
            'diplome_id' => ['nullable', 'integer', 'exists:diplomes,id', function ($attribute, $value, $fail): void {
                $diplome = Diplome::find($value);
                if ($this->filled('categorie_id') && $diplome && (int) $diplome->categorie_id !== $this->integer('categorie_id')) {
                    $fail('Aucun salaire brut paramétré pour ce diplôme et cette catégorie.');
                }
            }],
            'lieu_service_id' => ['nullable', 'integer', Rule::exists('lieu_de_services', 'id')->whereNull('deleted_at')],
            'lieu_paiement_id' => ['nullable', 'integer'],
            'salaire_brut' => ['nullable', 'numeric', 'min:0'],
            'annee_recrutement' => ['nullable', 'integer', 'min:1900', 'max:'.now()->year],
            'situation_matrimoniale' => [Rule::requiredIf(fn () => ! $this->teacherIsFonctionnaire()), 'nullable', Rule::in(['celibataire', 'marie', 'veuf', 'divorce'])],
            'date_fin_contrat' => ['nullable', 'date', 'after_or_equal:date_recrutement'],
            'est_en_couple' => ['nullable', 'boolean'],
            'nombre_enfants' => [Rule::requiredIf(fn () => ! $this->teacherIsFonctionnaire()), 'nullable', 'integer', 'min:0'],
            'nombre_femmes' => ['nullable', 'integer', 'min:0'],
            'nombre_parts_fiscales' => ['required', 'numeric', 'min:1', 'max:5'],
            'conjoint_travaille' => ['nullable', 'boolean'],

            // =========================
            // ADMINISTRATION
            // =========================

            'date_recrutement' => [
                'nullable',
                'date',
            ],

            // La paie retient la prise de service, à défaut le recrutement
            // (Enseignant::scopeEligiblePourPeriode) : l'une des deux est exigée pour PC/VAC.
            'date_prise_service' => [
                Rule::requiredIf(fn () => ($this->corpsEstContractuel() || $this->corpsEstVacataire())
                    && ! $this->filled('date_recrutement')),
                'nullable',
                'date',
            ],

            'ia_id' => [
                'required',
                'integer',
                Rule::exists('ias', 'id')->whereNull('deleted_at'),
            ],

            'ief_id' => [
                'required',
                'integer',
                Rule::exists('iefs', 'id')->whereNull('deleted_at'),
            ],

            'corps_id' => $this->teacherCorpsRules(),

            'categorie_id' => [
                Rule::requiredIf(fn () => $this->corpsEstContractuel()),
                'nullable',
                'integer',
                Rule::exists('categories', 'id')->where(fn ($query) => $query->where('corps_id', $this->integer('corps_id'))),
            ],

            'discipline_id' => [
                'nullable',
                'integer',
                'exists:disciplines,id',
            ],

            'statut_enseignant_id' => [
                'required',
                'integer',
                'exists:statuts_enseignant,id',
            ],

            'statut' => [
                'nullable',
                Rule::in([
                    'en_activite',
                    'retraite',
                    'suspension_provisoire',
                    'abandon',
                    'decede',
                    'integre',
                    'radie',
                    'cessation_paiement',
                ]),
            ],

            'date_statut' => ['nullable', 'date', 'before_or_equal:today'],

            'est_actif' => [
                'required',
                'boolean',
            ],

            // =========================
            // COMPTE BANCAIRE
            // =========================

            'compte_bancaire' => [
                'required',
                'array',
            ],

            'compte_bancaire.institut_financier_id' => [
                'nullable',
                'integer',
                'exists:instituts_financieres,id',
            ],

            'compte_bancaire.code_banque' => ['required', 'string', 'size:5', 'regex:/\ASN[0-9]{3}\z/'],
            'compte_bancaire.code_guichet' => ['required', 'string', 'size:5', 'regex:/\A[0-9]{5}\z/', \App\Support\TeacherRib::keyRule($this->input('compte_bancaire'), 'code_guichet')],
            'compte_bancaire.numero_compte' => ['required', 'string', 'size:12', 'regex:/\A[0-9]{12}\z/', \App\Support\TeacherRib::keyRule($this->input('compte_bancaire'), 'numero_compte')],

            'compte_bancaire.rib' => [
                'required',
                'string',
                'size:24',
                Rule::unique('comptes_bancaires_enseignants', 'rib'),
            ],

            'compte_bancaire.cle_rib' => [
                'required',
                'string',
                'size:2',
                "regex:/\A[0-9]+\z/",
                // Clé saisie comparée à la clé calculée par le système.
                \App\Support\TeacherRib::keyRule($this->input('compte_bancaire')),
            ],

            'compte_bancaire.iban' => [
                'nullable',
                'string',
                'max:34',
            ],

            'compte_bancaire.bic' => [
                'nullable',
                'string',
                'max:11',
            ],

            'compte_bancaire.titulaire_compte' => [
                'nullable',
                'string',
                'max:100',
            ],

            'compte_bancaire.type_virement' => [
                'nullable',
                Rule::in([
                'unitaire',
                'masse',
                ]),
            ],

            

            'compte_bancaire.est_principal' => [
                'nullable',
                'boolean',
            ],

            // =========================
            // SYNDICAT
            // =========================

            'syndicat' => [
                'nullable',
                'array',
            ],

            'syndicat.syndicat_id' => [
                'nullable',
                'integer',
                'exists:syndicats,id',
            ],

            'syndicat.taux_personnalise' => [
                'nullable',
                'numeric',
                'min:0',
            ],

            'syndicat.date_adhesion' => [
                'nullable',
                'date',
            ],

            'syndicat.date_resiliation' => [
                'nullable',
                'date',
                'after_or_equal:syndicat.date_adhesion',
            ],

            'syndicat.numero_affiliation' => [
                'nullable',
                'string',
                'max:50',
            ],

            // =========================
            // MUTUELLE
            // =========================

            'mutuelle' => [
                'nullable',
                'array',
            ],

            'mutuelle.mutuelle_id' => [
                'nullable',
                'integer',
                'exists:mutuelles,id',
            ],

            'mutuelle.numero_affiliation' => [
                'nullable',
                'string',
                'max:50',
            ],

            'mutuelle.date_adhesion' => [
                'nullable',
                'date',
            ],

            'mutuelle.date_resiliation' => [
                'nullable',
                'date',
                'after_or_equal:mutuelle.date_adhesion',
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'email.required' => 'L’adresse e-mail est obligatoire : elle sert à créer le compte SICORE de l’enseignant.',
            'email.email' => 'Veuillez saisir une adresse e-mail valide.',
            'date_naissance.required' => 'La date de naissance est obligatoire.',
            'date_statut.before_or_equal' => 'La date du changement de statut ne peut pas être dans le futur.',
            ...$this->teacherIdentityMessages(),
            'nombre_femmes.integer' => 'Le nombre de femmes doit être un nombre entier.',
            'nombre_femmes.min' => 'Le nombre de femmes ne peut pas être négatif.',
            'nombre_enfants.integer' => 'Le nombre d’enfants doit être un nombre entier.',
            'nombre_enfants.min' => 'Le nombre d’enfants ne peut pas être négatif.',
            'date_fin_contrat.after_or_equal' => 'La fin du contrat doit être postérieure ou égale à la date de recrutement.',
            'date_prise_service.required' => 'La date de prise de service (ou, à défaut, la date de recrutement) est obligatoire pour un contractuel ou un vacataire : sans elle, l’enseignant ne peut pas être payé.',
            'diplome_id.exists' => 'Le diplôme sélectionné n’existe plus. Veuillez le sélectionner à nouveau.',
            'salaire_brut.min' => 'Le salaire brut ne peut pas être négatif.',
            'cni.regex' => 'Le numéro de carte d’identité doit contenir entre 13 et 15 chiffres.',
            'cni.unique' => 'Ce numéro de carte d’identité est déjà utilisé par un autre enseignant.',
            'email.unique' => 'Cette adresse e-mail est déjà utilisée par un autre enseignant ou un compte utilisateur.',
            'compte_bancaire.rib.unique' => 'Ce RIB complet est déjà associé à un autre enseignant.',
            'matricule.required' =>
                'Le matricule est obligatoire.',

            'matricule.unique' =>
                'Ce matricule existe déjà.',

            'nom.required' =>
                'Le nom est obligatoire.',

            'prenom.required' =>
                'Le prénom est obligatoire.',

            'corps_id.required' =>
                'Le corps est obligatoire.',

            'ia_id.required' =>
                'L’Inspection académique est obligatoire.',

            'ief_id.required' =>
                'L’Inspection de l’Éducation et de la Formation est obligatoire.',

            'date_naissance.before_or_equal' =>
                'L’enseignant doit avoir au moins 18 ans.',

            'genre.in' =>
                'Le genre doit être M, F, masculin ou feminin.',

            'ia_id.exists' =>
                'L’IA sélectionnée n’existe pas.',

            'ief_id.exists' =>
                'L’IEF sélectionnée n’existe pas.',

            'corps_id.exists' =>
                'Le corps sélectionné n’existe pas.',

            'categorie_id.exists' =>
                'La catégorie sélectionnée n’appartient pas au corps choisi.',

            'categorie_id.required' =>
                'La catégorie est obligatoire pour un enseignant contractuel du corps PC.',

            'discipline_id.exists' =>
                'La spécialité sélectionnée n’existe pas.',

            'statut_enseignant_id.exists' =>
                'Le statut enseignant sélectionné n’existe pas.',

            'compte_bancaire.institut_financier_id.exists' =>
                'L’institut financier sélectionné n’existe pas.',
            
            'compte_bancaire.code_banque.size' => 'Le code banque doit comporter exactement 5 caractères.',
            'compte_bancaire.code_guichet.size' => 'Le code guichet doit comporter exactement 5 caractères.',
            'compte_bancaire.numero_compte.size' => 'Le numéro de compte doit comporter exactement 12 caractères.',
            'compte_bancaire.cle_rib.size' => 'La clé RIB doit comporter exactement 2 caractères.',
            'compte_bancaire.required' => 'Les coordonnées bancaires (RIB complet de 24 caractères) sont obligatoires.',
            'compte_bancaire.numero_compte.max' =>
                'Le numéro de compte ne doit pas dépasser 11 caractères.',

            'syndicat.syndicat_id.exists' =>
                'Le syndicat sélectionné n’existe pas.',

            'mutuelle.mutuelle_id.exists' =>
                'La mutuelle sélectionnée n’existe pas.',
        ];
    }

    private function corpsEstContractuel(): bool
    {
        return \App\Models\Parametrage\StatutEnseignant::query()
            ->whereKey($this->integer('statut_enseignant_id'))
            ->where(function ($query): void {
                $query->whereRaw('LOWER(libelle) = ?', ['contractuel'])
                    ->orWhereRaw('LOWER(code) = ?', ['contractuel']);
            })
            ->exists();
    }

    private function corpsEstVacataire(): bool
    {
        return \App\Models\Parametrage\StatutEnseignant::query()
            ->whereKey($this->integer('statut_enseignant_id'))
            ->where(function ($query): void {
                $query->whereRaw('LOWER(libelle) LIKE ?', ['%vacat%'])
                    ->orWhereRaw('LOWER(code) = ?', ['vac'])
                    ->orWhereRaw('LOWER(code) LIKE ?', ['%vacat%']);
            })
            ->exists();
    }
}
