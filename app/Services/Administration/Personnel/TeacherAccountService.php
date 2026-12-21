<?php

namespace App\Services\Administration\Personnel;

use App\Mail\TeacherAccountWelcomeMail;
use App\Models\Admin\Role;
use App\Models\Admin\User;
use App\Models\Personnel\Enseignant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Crée le compte utilisateur d'un enseignant dès son enrôlement.
 *
 * La table users exige un e-mail : sans e-mail au dossier, le compte sera créé
 * au moment où l'e-mail est renseigné (mise à jour du dossier).
 */
class TeacherAccountService
{
    /**
     * Crée le compte s'il manque et que le dossier a un e-mail utilisable.
     * L'invitation part après la validation de la transaction englobante.
     */
    public function provision(Enseignant $teacher, ?int $createdBy = null): ?User
    {
        $email = trim((string) $teacher->email);
        if ($email === '' || User::withTrashed()->where('enseignant_id', $teacher->id)->exists()) {
            return null;
        }
        if (User::withTrashed()->where('email', $email)->exists()) {
            Log::warning('teacher_account.email_taken', ['enseignant_id' => $teacher->id]);

            return null;
        }
        $role = Role::where('slug', 'enseignant')->where('est_actif', true)->first();
        if (! $role) {
            Log::warning('teacher_account.role_missing', ['enseignant_id' => $teacher->id]);

            return null;
        }

        $user = User::create([
            'enseignant_id' => $teacher->id,
            'nom' => $teacher->nom,
            'prenom' => $teacher->prenom,
            'email' => $email,
            'password' => Str::random(64),
            'role_id' => $role->id,
            'statut' => 'actif',
            'fonction' => 'Enseignant',
            'created_by' => $createdBy,
        ]);

        DB::afterCommit(fn () => $this->sendWelcome($user));

        return $user;
    }

    public function sendWelcome(User $user): bool
    {
        try {
            $message = Mail::to($user->email)->send(new TeacherAccountWelcomeMail($user));
            Log::info('teacher_account.invitation_sent', [
                'user_id' => $user->id,
                'mailer' => config('mail.default'),
                'message_id' => $message?->getMessageId(),
            ]);

            return true;
        } catch (Throwable $exception) {
            Log::warning('teacher_account.invitation_failed', [
                'user_id' => $user->id,
                'mailer' => config('mail.default'),
                'exception_class' => get_class($exception),
            ]);
            report($exception);

            return false;
        }
    }
}
