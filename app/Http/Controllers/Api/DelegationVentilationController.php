<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DelegationCredit;
use App\Models\VentilationCredit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
//use App\Services\DelegationEngagementService;

class DelegationVentilationController extends Controller
{
    /**
     * Liste des ventilations d'une délégation.
     */
   /**
 * Liste des ventilations d'une délégation
 * avec les engagements cumulés.
 */
public function index(
    DelegationCredit $delegation
): JsonResponse {

    $ventilations = $delegation->ventilations()
        ->withSum(
            'engagements as montant_engage',
            'montant'
        )
        ->orderByDesc('id')
        ->get();

    $montantTotal = '0.00';
    $montantTotalEngage = '0.00';
    $montantTotalDisponible = '0.00';

    foreach ($ventilations as $ventilation) {

        $montant = (string) $ventilation->montant;

        $engagement = bcadd(
            (string) (
                $ventilation->montant_engage
                ?? '0.00'
            ),
            '0',
            2
        );

        $disponible = bcsub(
            $montant,
            $engagement,
            2
        );

        // Engagement cumulé de la ventilation.

        $ventilation->setAttribute(
            'engagement',
            $engagement
        );

        // Crédit restant disponible.

        $ventilation->setAttribute(
            'montant_disponible',
            $disponible
        );

        // Indicateur de protection.

        $ventilation->setAttribute(
            'est_engage',
            $ventilation->montant_engage !== null
        );

        // Calcul des totaux de la délégation.

        $montantTotal = bcadd(
            $montantTotal,
            $montant,
            2
        );

        $montantTotalEngage = bcadd(
            $montantTotalEngage,
            $engagement,
            2
        );

        $montantTotalDisponible = bcadd(
            $montantTotalDisponible,
            $disponible,
            2
        );
    }

    return response()->json([

        'data' => $ventilations,

        'delegation' => $delegation->load(
            'anneeAcademique'
        ),

        'stats' => [

            'total' => $ventilations->count(),

            'montant_total' => $montantTotal,

            'montant_engage' =>
                $montantTotalEngage,

            'montant_disponible' =>
                $montantTotalDisponible,
        ],
    ]);
}


    /**
     * Options du formulaire.
     */
    public function options(DelegationCredit $delegation): JsonResponse
    {
        $centres = config('delegation-ventilations.centres_execution', []);
$budgets = config('delegation-ventilations.budgets', []);
$activites = config('delegation-ventilations.activites', []);
        return response()->json([
            'delegation' => $delegation->load('anneeAcademique'),

            'corps_enseignants' => DB::table('corps_enseignant')
                ->orderBy('libelle')
                ->get(['id', 'code', 'libelle']),

            'ias' => DB::table('ias')
                ->where('est_actif', 1)
                ->whereNull('deleted_at')
                ->orderBy('libelle')
                ->get(['id', 'code', 'libelle']),

            'iefs' => DB::table('iefs')
                ->where('est_actif', 1)
                ->whereNull('deleted_at')
                ->orderBy('libelle')
                ->get(['id', 'ia_id', 'code', 'libelle']),

            'types_ventilation' => [
                ['value' => 'salaire', 'label' => 'Salaire'],
                ['value' => 'prime_scolaire', 'label' => 'Prime scolaire'],
            ],

            'centres_execution' => collect($centres)
    ->map(fn ($item, $code) => [
        'code' => (string) $code,
        'libelle' => $item['libelle'],
        'ia_code' => $item['ia_code'],
    ])->values()->all(),

'budgets' => collect($budgets)
    ->map(fn ($item, $code) => [
        'code' => (string) $code,
        'libelle' => $item['libelle'],
    ])->values()->all(),

'activites' => collect($activites)
    ->map(fn ($item, $code) => [
        'code' => (string) $code,
        'libelle' => $item['libelle'],
    ])->values()->all(),
        ]);
    }

    /**
     * Afficher une ventilation.
     */
    public function show(
        DelegationCredit $delegation,
        VentilationCredit $ventilation
    ): JsonResponse {
        $this->ensureBelongsToDelegation($delegation, $ventilation);

        return response()->json([
            'data' => $ventilation,
        ]);
    }

    /**
     * Ajouter une ventilation.
     */
    public function store(
        Request $request,
        DelegationCredit $delegation
    ): JsonResponse {
        $validated = $this->validateVentilation($request);
// Récupération automatique du numéro de carton
$validated['numero_carton'] = $validated['numero_autorisation'];
        $ventilation = DB::transaction(function () use (
            $delegation,
            $validated
        ) {
            $delegation = DelegationCredit::query()
                ->lockForUpdate()
                ->findOrFail($delegation->id);

            $ventilation = $delegation->ventilations()
                ->create($validated);

            $this->updateMontantTotal($delegation);

            return $ventilation;
        });

        return response()->json([
            'message' => 'Ventilation créée avec succès.',
            'data' => $ventilation,
        ], 201);
    }

    /**
     * Modifier une ventilation.
     */
    public function update(
        Request $request,
        DelegationCredit $delegation,
        VentilationCredit $ventilation
    ): JsonResponse {
        $this->ensureBelongsToDelegation($delegation, $ventilation);

        $validated = $this->validateVentilation($request);
        // Synchroniser le numéro de carton avec le numéro d'autorisation
$validated['numero_carton'] = $validated['numero_autorisation'];

        $ventilation = DB::transaction(function () use (
            $delegation,
            $ventilation,
            $validated
        ) {
            $delegation = DelegationCredit::query()
                ->lockForUpdate()
                ->findOrFail($delegation->id);

                $ventilation = $delegation->ventilations()
                ->whereKey($ventilation->id)
                ->lockForUpdate()
                ->firstOrFail();
            
            // Protection des crédits déjà engagés.
            
            $this->protectEngagedVentilation(
                $ventilation,
                $validated
            );
            
            $ventilation->update($validated);

            $this->updateMontantTotal($delegation);

            return $ventilation->refresh();
        });

        return response()->json([
            'message' => 'Ventilation modifiée avec succès.',
            'data' => $ventilation,
        ]);
    }



    public function recuperer(
        DelegationCredit $delegation,
        VentilationCredit $ventilation
    ): JsonResponse {
    
        $this->ensureBelongsToDelegation(
            $delegation,
            $ventilation
        );
    
        $ventilation = DB::transaction(function () use (
            $delegation,
            $ventilation
        ) {
            $ventilation = $delegation->ventilations()
                ->whereKey($ventilation->id)
                ->lockForUpdate()
                ->firstOrFail();
    
            if (blank($ventilation->numero_autorisation)) {
                throw ValidationException::withMessages([
                    'numero_autorisation' =>
                        "Le numéro d'autorisation est obligatoire pour la récupération.",
                ]);
            }
            $this->protectEngagedVentilation(
                $ventilation,
                [
                    'numero_carton' =>
                        $ventilation->numero_autorisation,
            
                    'montant' =>
                        $ventilation->montant,
                ]
            );
            $ventilation->numero_carton =
                $ventilation->numero_autorisation;
    
            $ventilation->save();
    
            return $ventilation->refresh();
        });
    
        return response()->json([
            'message' => 'Ventilation récupérée avec succès.',
            'data' => $ventilation,
        ]);
    }
    /**
     * Supprimer une ventilation.
     */
    public function destroy(
        DelegationCredit $delegation,
        VentilationCredit $ventilation
    ): JsonResponse {
        $this->ensureBelongsToDelegation($delegation, $ventilation);

        DB::transaction(function () use ($delegation, $ventilation) {
            $delegation = DelegationCredit::query()
                ->lockForUpdate()
                ->findOrFail($delegation->id);

            $ventilation = $delegation->ventilations()
                ->whereKey($ventilation->id)
                ->lockForUpdate()
                ->firstOrFail();
// Empêcher la suppression d'un crédit déjà engagé.

$engagement = $ventilation->engagements()
    ->orderBy('id')
    ->lockForUpdate()
    ->first();

if ($engagement !== null) {

    throw ValidationException::withMessages([
        'engagement' =>
            'Suppression impossible : cette ventilation '
            . 'possède déjà des engagements.',
    ]);
}

$ventilation->delete();

            $this->updateMontantTotal($delegation);
        });

        return response()->json([
            'message' => 'Ventilation supprimée avec succès.',
        ]);
    }

    /**
     * Validation des champs.
     */
    private function validateVentilation(Request $request): array
    {
        $validated = $request->validate([
            'corps_enseignant_id' => [
                'required',
                'integer',
                Rule::exists('corps_enseignant', 'id'),
            ],

            'ia_id' => [
                'required',
                'integer',
                Rule::exists('ias', 'id')
                    ->where('est_actif', 1)
                    ->whereNull('deleted_at'),
            ],

          'ief_id' => ['nullable', 'integer', 'exists:iefs,id'],

            'centre_execution' => [
                'required', 'string', 'max:255',
            ],

            'budget' => [
                'required', 'string', 'max:255',
            ],

            'activite' => [
                'required', 'string', 'max:255',
            ],

            'imputation_budgetaire' => [
                'required', 'string', 'max:255',
            ],

            'numero_autorisation' => [
                'required', 'string', 'max:255',
            ],

         

            'type_ventilation' => [
                'required',
                Rule::in(['salaire', 'prime_scolaire']),
            ],

            'montant' => [
                'required', 'numeric', 'gt:0',
                'decimal:0,2',
                'max:9999999999999.99',
            ],
        ]);

      
        // L'IEF est facultative.
        // La vérification s'effectue uniquement si une IEF est sélectionnée.

        $iefId = $validated['ief_id'] ?? null;

        if ($iefId !== null && $iefId !== '') {

            $iefBelongsToIa = DB::table('iefs')
                ->where('id', $iefId)
                ->where('ia_id', $validated['ia_id'])
                ->exists();

            if (!$iefBelongsToIa) {
                throw ValidationException::withMessages([
                    'ief_id' => "L'IEF sélectionnée n'appartient pas à l'IA choisie.",
                ]);
            }
        }

        // Enregistrement au niveau de l'IA uniquement
        // lorsqu'aucune IEF n'est renseignée.
        $validated['ief_id'] = $iefId;




        return $validated;


       
    }

    /**
     * Empêcher l'accès à une ventilation
     * appartenant à une autre délégation.
     */
    private function ensureBelongsToDelegation(
        DelegationCredit $delegation,
        VentilationCredit $ventilation
    ): void {
        abort_unless(
            (int) $ventilation->delegation_credit_id === (int) $delegation->id,
            404
        );
    }


    /**
 * Protéger une ventilation ayant déjà des engagements.
 */
private function protectEngagedVentilation(
    VentilationCredit $ventilation,
    array $validated
): void {

    $engagements = $ventilation->engagements()
        ->orderBy('id')
        ->lockForUpdate()
        ->get();

    // Aucun engagement : modification normale.

    if ($engagements->isEmpty()) {
        return;
    }

    // Calcul exact du montant déjà engagé.

    $montantEngage = '0.00';

    foreach ($engagements as $engagement) {

        $montantEngage = bcadd(
            $montantEngage,
            (string) $engagement->montant,
            2
        );
    }

    // Champs qui ne doivent plus être modifiés.

    $champsProteges = [
        'corps_enseignant_id',
        'ia_id',
        'ief_id',
        'centre_execution',
        'budget',
        'activite',
        'imputation_budgetaire',
        'numero_autorisation',
        'numero_carton',
        'type_ventilation',
    ];

    $errors = [];

    foreach ($champsProteges as $champ) {

        if (!array_key_exists($champ, $validated)) {
            continue;
        }

        $ancienneValeur = $ventilation->getAttribute($champ);
        $nouvelleValeur = $validated[$champ];

        if (
            ($ancienneValeur === null) !==
            ($nouvelleValeur === null)
            || (string) $ancienneValeur !==
               (string) $nouvelleValeur
        ) {

            $errors[$champ] =
                'Ce champ ne peut plus être modifié : '
                . 'la ventilation possède des engagements.';
        }
    }

    // Le montant ne peut pas devenir inférieur
    // au total déjà engagé.

    if (
        bccomp(
            (string) $validated['montant'],
            $montantEngage,
            2
        ) < 0
    ) {

        $errors['montant'] =
            'Le montant du crédit ne peut pas être inférieur '
            . 'au montant déjà engagé de '
            . $montantEngage
            . ' FCFA.';
    }

    if (!empty($errors)) {

        throw ValidationException::withMessages($errors);
    }
}

    /**
     * Recalculer le montant total de la délégation.
     */
    private function updateMontantTotal(
        DelegationCredit $delegation
    ): void {
        $total = $delegation->ventilations()->sum('montant');

        $delegation->update([
            'montant_total' => $total,
        ]);
    }
}