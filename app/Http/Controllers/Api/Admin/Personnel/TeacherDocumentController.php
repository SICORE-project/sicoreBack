<?php

namespace App\Http\Controllers\Api\Admin\Personnel;

use App\Http\Controllers\Controller;
use App\Models\Personnel\EnseignantDocument;
use App\Models\Personnel\TeacherSubmission;
use App\Services\Administration\IaScope;
use App\Services\Administration\Personnel\EnseignantService;
use App\Services\Administration\Personnel\TeacherDocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pièces justificatives du dossier enseignant.
 * Le périmètre (IA / IEF) est celui de EnseignantService::find (scope visibleTo) :
 * un gestionnaire ne voit et ne charge que les pièces des enseignants de son périmètre.
 */
class TeacherDocumentController extends Controller
{
    public function __construct(
        private TeacherDocumentService $documents,
        private EnseignantService $teachers,
    ) {
    }

    public function index(int $id): JsonResponse
    {
        $teacher = $this->teachers->find($id);

        return response()->json(['data' => $this->documents->forTeacher($teacher->id)]);
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $teacher = $this->teachers->find($id);
        $saved = $this->documents->storeFromRequest($request, ['enseignant_id' => $teacher->id]);

        return response()->json([
            'message' => $saved->count() > 1 ? $saved->count().' pièces justificatives enregistrées.' : 'Pièce justificative enregistrée.',
            'data' => $this->documents->forTeacher($teacher->id),
        ], 201);
    }

    public function download(int $id, int $document)
    {
        $teacher = $this->teachers->find($id);

        return $this->documents->download($this->teacherDocument($teacher->id, $document));
    }

    public function destroy(int $id, int $document): JsonResponse
    {
        $teacher = $this->teachers->find($id);
        $this->documents->delete($this->teacherDocument($teacher->id, $document));

        return response()->json(['message' => 'Pièce justificative supprimée.', 'data' => $this->documents->forTeacher($teacher->id)]);
    }

    // ---- Dossiers soumis par un gestionnaire IA (avant validation DAGE) ----

    public function submissionIndex(Request $request, int $id): JsonResponse
    {
        $submission = $this->submission($request, $id);

        return response()->json(['data' => $this->documents->forSubmission($submission->id)]);
    }

    public function submissionStore(Request $request, int $id): JsonResponse
    {
        $submission = $this->submission($request, $id);
        abort_unless($submission->status === 'pending', 409, 'Ce dossier a déjà été traité : ajoutez les pièces depuis la fiche de l’enseignant.');
        $this->documents->storeFromRequest($request, ['teacher_submission_id' => $submission->id]);

        return response()->json([
            'message' => 'Pièces justificatives jointes au dossier.',
            'data' => $this->documents->forSubmission($submission->id),
        ], 201);
    }

    public function submissionDownload(Request $request, int $id, int $document)
    {
        $submission = $this->submission($request, $id);
        $file = EnseignantDocument::query()->where('teacher_submission_id', $submission->id)->findOrFail($document);

        return $this->documents->download($file);
    }

    private function teacherDocument(int $teacherId, int $document): EnseignantDocument
    {
        return EnseignantDocument::query()->where('enseignant_id', $teacherId)->findOrFail($document);
    }

    /** Super admin : tous les dossiers ; gestionnaire IA : ceux de son IA. */
    private function submission(Request $request, int $id): TeacherSubmission
    {
        $submission = TeacherSubmission::query()->findOrFail($id);
        $user = $request->user();
        if (! $user->hasRole('super_admin')) {
            abort_unless($user->hasRole('gestionnaire_ia')
                && (int) $submission->ia_id === app(IaScope::class)->id($user), 403);
        }

        return $submission;
    }
}
