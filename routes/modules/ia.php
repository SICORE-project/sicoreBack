<?php

use App\Http\Controllers\Api\IaController;
use App\Http\Controllers\Paie\EtatSalaire\EtatSalaireController;
use App\Http\Controllers\PayrollPageController;
use Illuminate\Support\Facades\Route;

Route::prefix('ia')->middleware('role:gestionnaire_ia')->group(function () {


    // État des salaires : contrôleur dédié, déclaré avant les routes génériques {slug}.
    Route::get('payroll/pages/paie-etat-salaires', [EtatSalaireController::class, 'index']);
    Route::get('payroll/pages/paie-etat-salaires/export', [EtatSalaireController::class, 'download']);
    Route::get('payroll/pages/{slug}', [PayrollPageController::class, 'show']);
    Route::get('payroll/pages/{slug}/export', [PayrollPageController::class, 'export']);
    Route::get('payroll/payslips/{payslip}', [PayrollPageController::class, 'payslip'])
        ->middleware('permission:paie.bulletins.read');

    Route::get('dashboard', [IaController::class, 'dashboard']);

    Route::post('teachers/import', [\App\Http\Controllers\Api\Admin\Personnel\TeacherImportController::class, 'store'])->middleware('permission:enseignants.create');
    Route::get('teacher-options', [\App\Http\Controllers\Api\TeacherSubmissionController::class, 'options'])->middleware('permission:enseignants.read');
    Route::get('teacher-submissions', [\App\Http\Controllers\Api\TeacherSubmissionController::class, 'index'])->middleware('permission:enseignants.read');
    Route::post('teacher-submissions', [\App\Http\Controllers\Api\TeacherSubmissionController::class, 'store'])->middleware('permission:enseignants.read');
    Route::get('teacher-submissions/{id}/documents', [\App\Http\Controllers\Api\Admin\Personnel\TeacherDocumentController::class, 'submissionIndex'])->whereNumber('id')->middleware('permission:enseignants.read');
    Route::post('teacher-submissions/{id}/documents', [\App\Http\Controllers\Api\Admin\Personnel\TeacherDocumentController::class, 'submissionStore'])->whereNumber('id')->middleware('permission:enseignants.read');
    Route::get('teacher-submissions/{id}/documents/{document}', [\App\Http\Controllers\Api\Admin\Personnel\TeacherDocumentController::class, 'submissionDownload'])->whereNumber(['id', 'document'])->middleware('permission:enseignants.read');
    // Pièces justificatives des enseignants de l'IA.
    Route::get('enseignants/alertes-retraite', [\App\Http\Controllers\Api\Admin\Personnel\TeacherRetirementController::class, 'ia'])->middleware('permission:enseignants.read');
    Route::post('enseignants/{id}/retraite', [\App\Http\Controllers\Api\Admin\Personnel\TeacherRetirementController::class, 'declareIa'])->whereNumber('id')->middleware('permission:enseignants.update');
    Route::get('enseignants/{id}/statuts', [\App\Http\Controllers\Api\Admin\Personnel\TeacherStatusHistoryController::class, 'index'])->whereNumber('id')->middleware('permission:enseignants.read');
    Route::get('enseignants/{id}/documents', [\App\Http\Controllers\Api\Admin\Personnel\TeacherDocumentController::class, 'index'])->whereNumber('id')->middleware('permission:enseignants.read');
    Route::post('enseignants/{id}/documents', [\App\Http\Controllers\Api\Admin\Personnel\TeacherDocumentController::class, 'store'])->whereNumber('id')->middleware('permission:enseignants.update');
    Route::get('enseignants/{id}/documents/{document}', [\App\Http\Controllers\Api\Admin\Personnel\TeacherDocumentController::class, 'download'])->whereNumber(['id', 'document'])->middleware('permission:enseignants.read');
    Route::delete('enseignants/{id}/documents/{document}', [\App\Http\Controllers\Api\Admin\Personnel\TeacherDocumentController::class, 'destroy'])->whereNumber(['id', 'document'])->middleware('permission:enseignants.update');
    Route::post('enseignants/check-identity', [\App\Http\Controllers\Api\Admin\Personnel\EnseignantController::class, 'checkIdentity'])->middleware('permission:enseignants.read');
    Route::get('enseignants', [IaController::class, 'teachers'])
        ->middleware('permission:enseignants.read');
    Route::get('enseignants/{id}', [IaController::class, 'teacher'])
        ->whereNumber('id')
        ->middleware('permission:enseignants.read');
    Route::get('referentiels', [IaController::class, 'references'])
        ->middleware('permission:enseignants.read');

    Route::get('paie', [IaController::class, 'payroll'])
        ->middleware('permission:paie.bulletins.read');
    Route::get('paie/export', [IaController::class, 'payroll'])
        ->name('ia.payroll.export')
        ->middleware('permission:paie.bulletins.export');
    Route::get('paie/{id}', [IaController::class, 'payslip'])
        ->whereNumber('id')
        ->middleware('permission:paie.bulletins.read');

   
    Route::put('payroll/pages/{slug}', [PayrollPageController::class, 'update']);

    // Lignes d'une page (états de présence, cotisations, etc.)
    Route::post('payroll/pages/{slug}/lignes', [PayrollPageController::class, 'storeLine']);
    Route::put('payroll/pages/{slug}/lignes/{ligne}', [PayrollPageController::class, 'updateLine'])
        ->whereNumber('ligne');
    Route::delete('payroll/pages/{slug}/lignes/{ligne}', [PayrollPageController::class, 'destroyLine'])
        ->whereNumber('ligne');

    // Délégations de crédit
    Route::put('paie/delegations/{delegation}', [IaController::class, 'updateDelegation'])
        ->whereNumber('delegation')
        ->middleware('permission:paie.delegations.update');

    

    // Engagements
    Route::put('paie/engagements/{engagement}', [IaController::class, 'updateEngagement'])
        ->whereNumber('engagement')
        ->middleware('permission:paie.engagements.update');

    // Fiches enseignants modifiées par l'IA (Gestion du personnel > Enseignants).
    Route::get('enseignants/{id}/formulaire', [\App\Http\Controllers\Api\IaEditionController::class, 'teacherForm'])
        ->whereNumber('id')
        ->middleware('permission:enseignants.update');
    Route::put('enseignants/{id}', [\App\Http\Controllers\Api\IaEditionController::class, 'updateTeacher'])
        ->whereNumber('id')
        ->middleware('permission:enseignants.update');
    // Validation de l'Édition du mois (avant l'État des salaires).
    Route::post('edition/valider', [\App\Http\Controllers\Api\IaEditionController::class, 'validateEdition'])
        ->middleware('permission:paie.edition.update');
    Route::post('etat-salaires/genere', [\App\Http\Controllers\Api\IaEditionController::class, 'statementGenerated'])
        ->middleware('permission:paie.bulletins.read');
});