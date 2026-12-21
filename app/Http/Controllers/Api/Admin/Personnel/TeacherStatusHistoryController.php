<?php

namespace App\Http\Controllers\Api\Admin\Personnel;

use App\Http\Controllers\Controller;
use App\Services\Administration\Personnel\EnseignantService;
use Illuminate\Http\JsonResponse;

/** Historique des statuts d'un enseignant (périmètre du gestionnaire). */
class TeacherStatusHistoryController extends Controller
{
    public function __construct(private EnseignantService $teachers)
    {
    }

    public function index(int $id): JsonResponse
    {
        $teacher = $this->teachers->find($id);

        return response()->json(['data' => $this->teachers->statutHistorique($teacher)]);
    }
}
