<?php

namespace App\Services\Administration\Personnel;

use App\Models\Personnel\EnseignantDocument;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pièces justificatives du dossier enseignant : dépôt, liste, téléchargement, suppression.
 * Fichiers stockés sur le disque privé « local », jamais exposés directement.
 */
class TeacherDocumentService
{
    private const DISK = 'local';

    public function rules(): array
    {
        return [
            'documents' => ['required', 'array', 'min:1', 'max:'.EnseignantDocument::MAX_PAR_ENVOI],
            'documents.*.type' => ['required', 'string', Rule::in(array_keys(EnseignantDocument::TYPES))],
            'documents.*.fichier' => ['required', 'file', 'mimes:'.implode(',', EnseignantDocument::MIMES), 'max:'.EnseignantDocument::MAX_KO],
        ];
    }

    public function messages(): array
    {
        return [
            'documents.required' => 'Ajoutez au moins une pièce justificative.',
            'documents.max' => 'Dix pièces au maximum par envoi.',
            'documents.*.type.required' => 'Choisissez le type de chaque pièce.',
            'documents.*.type.in' => 'Type de pièce inconnu.',
            'documents.*.fichier.required' => 'Choisissez le fichier de chaque pièce.',
            'documents.*.fichier.file' => 'Le fichier de la pièce n’a pas pu être reçu.',
            'documents.*.fichier.mimes' => 'Les pièces doivent être au format PDF, JPG ou PNG.',
            'documents.*.fichier.max' => 'Chaque pièce doit peser 5 Mo au maximum.',
        ];
    }

    /** Valide la requête multipart et enregistre les pièces pour un enseignant ou un dossier soumis. */
    public function storeFromRequest(Request $request, array $owner): Collection
    {
        $request->validate($this->rules(), $this->messages());

        $documents = collect($request->input('documents', []))
            ->map(fn (array $item, $index) => ['type' => $item['type'], 'fichier' => $request->file("documents.$index.fichier")]);

        return $this->store($documents->all(), $owner, $request->user()?->id);
    }

    /**
     * @param  array<int, array{type: string, fichier: UploadedFile}>  $documents
     * @param  array{enseignant_id?: int, teacher_submission_id?: int}  $owner
     */
    public function store(array $documents, array $owner, ?int $userId): Collection
    {
        $folder = isset($owner['enseignant_id'])
            ? 'enseignants/'.$owner['enseignant_id'].'/documents'
            : 'enseignants/soumissions/'.$owner['teacher_submission_id'].'/documents';
        $saved = collect();
        $paths = [];

        try {
            DB::transaction(function () use ($documents, $owner, $userId, $folder, $saved, &$paths) {
                foreach ($documents as $document) {
                    /** @var UploadedFile $file */
                    $file = $document['fichier'];
                    $path = $file->store($folder, self::DISK);
                    abort_if($path === false, 500, 'Le fichier n’a pas pu être enregistré.');
                    $paths[] = $path;
                    $saved->push(EnseignantDocument::create($owner + [
                        'type' => $document['type'],
                        'nom_original' => mb_substr($file->getClientOriginalName(), 0, 255),
                        'chemin' => $path,
                        'mime_type' => $file->getMimeType(),
                        'taille' => $file->getSize(),
                        'depose_par' => $userId,
                    ]));
                }
            });
        } catch (\Throwable $exception) {
            // Pas de fichier orphelin si l'enregistrement échoue.
            Storage::disk(self::DISK)->delete($paths);
            throw $exception;
        }

        return $saved;
    }

    public function forTeacher(int $teacherId): Collection
    {
        return EnseignantDocument::query()->with('deposePar')->where('enseignant_id', $teacherId)
            ->latest('id')->get()->map->toApi();
    }

    public function forSubmission(int $submissionId): Collection
    {
        return EnseignantDocument::query()->with('deposePar')->where('teacher_submission_id', $submissionId)
            ->latest('id')->get()->map->toApi();
    }

    /** Validation d'un dossier IA : ses pièces passent à l'enseignant créé. */
    public function attachSubmissionToTeacher(int $submissionId, int $teacherId): void
    {
        EnseignantDocument::query()->where('teacher_submission_id', $submissionId)
            ->update(['enseignant_id' => $teacherId]);
    }

    public function download(EnseignantDocument $document): StreamedResponse
    {
        abort_unless(Storage::disk(self::DISK)->exists($document->chemin), 404, 'Fichier introuvable.');

        return Storage::disk(self::DISK)->download($document->chemin, $document->nom_original, [
            'Content-Type' => $document->mime_type ?: 'application/octet-stream',
        ]);
    }

    public function delete(EnseignantDocument $document): void
    {
        $path = $document->chemin;
        $document->delete();
        Storage::disk(self::DISK)->delete($path);
    }
}
