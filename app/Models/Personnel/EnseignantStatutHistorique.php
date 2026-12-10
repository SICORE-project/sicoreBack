<?php

namespace App\Models\Personnel;

use App\Models\Admin\User;
use Illuminate\Database\Eloquent\Model;

/** Un statut pris par un enseignant (création du dossier ou changement), pour l'historique et les statistiques. */
class EnseignantStatutHistorique extends Model
{
    protected $table = 'enseignant_statut_historiques';

    protected $guarded = ['id'];

    protected $casts = [
        'date_statut' => 'date',
        'est_actif_avant' => 'boolean',
        'est_actif_apres' => 'boolean',
    ];

    public function modifiePar()
    {
        return $this->belongsTo(User::class, 'modifie_par');
    }

    public function toApi(): array
    {
        $user = $this->modifiePar;

        return [
            'id' => $this->id,
            'ancien_statut' => $this->ancien_statut,
            'ancien_statut_libelle' => $this->ancien_statut ? Enseignant::libelleStatut($this->ancien_statut) : null,
            'nouveau_statut' => $this->nouveau_statut,
            'nouveau_statut_libelle' => Enseignant::libelleStatut($this->nouveau_statut),
            'date_statut' => $this->date_statut?->toDateString(),
            'est_actif_apres' => $this->est_actif_apres,
            'origine' => $this->origine,
            'modifie_par' => $user ? (trim(($user->prenom ?? '').' '.($user->nom ?? '')) ?: ($user->name ?? $user->email ?? null)) : null,
            'enregistre_le' => $this->created_at?->toDateTimeString(),
        ];
    }
}
