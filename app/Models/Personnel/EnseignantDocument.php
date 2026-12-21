<?php

namespace App\Models\Personnel;

use App\Models\Admin\User;
use Illuminate\Database\Eloquent\Model;

/** Pièce justificative du dossier enseignant (fichier privé, disque local). */
class EnseignantDocument extends Model
{
    /** Types de pièces acceptés (même liste côté front : App\Support\TeacherDocuments). */
    public const TYPES = [
        'cni' => 'Carte d’identité',
        'diplome' => 'Diplôme',
        'acte_nomination' => 'Arrêté, contrat ou acte de nomination',
        'prise_service' => 'Certificat de prise de service',
        'rib' => 'RIB ou attestation bancaire',
        'acte_mariage' => 'Acte ou certificat de mariage',
        'extrait_naissance' => 'Extrait de naissance (enfant)',
        'autre' => 'Autre pièce',
    ];

    public const MIMES = ['pdf', 'jpg', 'jpeg', 'png'];

    /** Taille maximale d'un fichier, en Ko (5 Mo). */
    public const MAX_KO = 5120;

    /** Nombre maximal de fichiers par envoi. */
    public const MAX_PAR_ENVOI = 10;

    protected $table = 'enseignant_documents';

    protected $fillable = ['enseignant_id', 'teacher_submission_id', 'type', 'nom_original', 'chemin', 'mime_type', 'taille', 'depose_par'];

    protected $casts = ['taille' => 'integer'];

    public function enseignant()
    {
        return $this->belongsTo(Enseignant::class);
    }

    public function deposePar()
    {
        return $this->belongsTo(User::class, 'depose_par');
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'type_libelle' => self::TYPES[$this->type] ?? $this->type,
            'nom_original' => $this->nom_original,
            'mime_type' => $this->mime_type,
            'taille' => $this->taille,
            'depose_le' => $this->created_at?->format('Y-m-d H:i'),
            'depose_par' => $this->relationLoaded('deposePar') && $this->deposePar
                ? trim(($this->deposePar->prenom ?? '').' '.($this->deposePar->nom ?? '')) ?: $this->deposePar->email
                : null,
        ];
    }
}
