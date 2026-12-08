<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Admin\User;
use App\Services\Administration\Personnel\TeacherAccountService;

/**
 * Les comptes enseignants sont créés à l'enrôlement (TeacherAccountService) ;
 * seul le renvoi de l'invitation reste une action manuelle.
 */
class TeacherAccountController extends Controller
{
    public function resend(User $user, TeacherAccountService $accounts)
    {
        abort_unless($user->enseignant_id && $user->statut === 'actif', 422, 'Un compte enseignant actif est nécessaire.');
        abort_if($user->password_changed_at !== null, 422, 'Cet enseignant a déjà défini son mot de passe.');
        $sent = $accounts->sendWelcome($user);

        return response()->json([
            'success' => $sent,
            'message' => $sent ? 'L’invitation a été transmise au serveur de messagerie ; sa réception dans la boîte du destinataire n’est pas encore confirmée. Vérifiez également les courriers indésirables.' : 'Envoi impossible. Vérifiez la configuration du service de messagerie puis réessayez.',
        ], $sent ? 200 : 503);
    }
}
