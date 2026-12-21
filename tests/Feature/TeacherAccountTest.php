<?php

namespace Tests\Feature;

use App\Mail\TeacherAccountWelcomeMail;
use App\Models\Admin\Role;
use App\Models\Admin\User;
use App\Models\Personnel\Enseignant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use App\Services\Administration\Personnel\TeacherAccountService;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TeacherAccountTest extends TestCase
{
    private User $admin;
    private Enseignant $teacher;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['2026_07_04_000000_create_users_table', '2026_07_27_235253_create_roles_table', '2026_07_07_120005_create_enseignants_table', '2026_09_24_000001_make_user_teacher_unique'] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
        $role = Role::create(['nom' => 'Administrateur', 'slug' => 'super_admin', 'est_actif' => true]);
        Role::create(['nom' => 'Enseignant', 'slug' => 'enseignant', 'est_actif' => true]);
        $this->admin = User::create(['nom' => 'Admin', 'prenom' => 'Test', 'email' => 'admin@example.test', 'password' => 'password123', 'role_id' => $role->id]);
        Sanctum::actingAs($this->admin);
        $this->teacher = Enseignant::create(['nom' => 'Ndiaye', 'prenom' => 'Awa', 'matricule' => '001234/F', 'email' => 'awa@example.test']);
        config(['services.sicore.frontend_url' => 'https://sicore.example.test']);
        Mail::fake();
    }

    private function provision(?Enseignant $teacher = null): ?User
    {
        return app(TeacherAccountService::class)->provision($teacher ?? $this->teacher, $this->admin->id);
    }

    public function test_enrolment_creates_teacher_account_and_sends_welcome(): void
    {
        $user = $this->provision();
        $this->assertNotNull($user);
        $this->assertSame('enseignant', $user->role->slug);
        $this->assertSame('Ndiaye', $user->nom);
        $this->assertSame('awa@example.test', $user->email);
        $this->assertSame('actif', $user->statut);
        $this->assertSame($this->admin->id, $user->created_by);
        Mail::assertSent(TeacherAccountWelcomeMail::class, function ($mail) use ($user) {
            $html = $mail->render();
            $this->assertStringContainsString('001234/F', $html);
            $this->assertStringContainsString('https://sicore.example.test/forgot-password?', $html);
            $this->assertStringNotContainsString($user->password, $html);
            return $mail->hasTo('awa@example.test');
        });
    }

    public function test_welcome_is_sent_only_after_commit_and_not_on_rollback(): void
    {
        try {
            DB::transaction(function () {
                $this->provision();
                throw new \RuntimeException('enrolment failed');
            });
        } catch (\RuntimeException) {
        }
        $this->assertDatabaseMissing('users', ['enseignant_id' => $this->teacher->id]);
        Mail::assertNothingSent();
    }

    public function test_no_account_without_email_then_created_when_email_is_added(): void
    {
        $teacher = Enseignant::create(['nom' => 'Sow', 'prenom' => 'Ali', 'matricule' => 'M-2']);
        $this->assertNull($this->provision($teacher));
        $this->assertDatabaseMissing('users', ['enseignant_id' => $teacher->id]);
        $teacher->update(['email' => 'ali@example.test']);
        $this->assertNotNull($this->provision($teacher));
        Mail::assertSent(TeacherAccountWelcomeMail::class, fn ($mail) => $mail->hasTo('ali@example.test'));
    }

    public function test_existing_or_archived_account_is_not_duplicated(): void
    {
        $this->provision()->delete();
        $this->assertNull($this->provision());
        $this->assertSame(1, User::withTrashed()->where('enseignant_id', $this->teacher->id)->count());
        Mail::assertSentCount(1);
    }

    public function test_email_already_used_or_missing_role_create_no_account(): void
    {
        $this->teacher->update(['email' => $this->admin->email]);
        $this->assertNull($this->provision());
        $this->teacher->update(['email' => 'awa@example.test']);
        Role::where('slug', 'enseignant')->update(['est_actif' => false]);
        $this->assertNull($this->provision());
        $this->assertDatabaseCount('users', 1);
        Mail::assertNothingSent();
    }

    public function test_manual_creation_endpoints_are_removed(): void
    {
        // 405 : seules les routes /users/{user} (GET/PUT/DELETE) correspondent encore.
        $this->assertContains($this->postJson('/api/admin/users/teacher-accounts', ['enseignant_id' => $this->teacher->id, 'email' => 'awa@example.test'])->status(), [404, 405]);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_mail_failure_preserves_account_and_resend_does_not_create_another(): void
    {
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('Mail unavailable'));
        $user = $this->provision();
        $hash = $user->password;
        Mail::swap(new \Illuminate\Mail\MailManager($this->app));
        Mail::fake();
        $this->postJson("/api/admin/users/{$user->id}/teacher-invitation")->assertOk();
        $this->assertDatabaseCount('users', 2);
        $this->assertSame($hash, $user->fresh()->password);
        Mail::assertSent(TeacherAccountWelcomeMail::class);
    }

    public function test_users_without_permission_cannot_resend(): void
    {
        $user = $this->provision();
        Mail::fake();
        // No role implies no permissions without requiring the permissions schema.
        $this->admin->role_id = null;
        $this->admin->unsetRelation('role');
        $this->postJson('/api/admin/users/'.$user->id.'/teacher-invitation')->assertForbidden();
        Mail::assertNothingSent();
    }

    public function test_welcome_recipient_can_define_password_using_existing_otp_flow(): void
    {
        foreach (['2026_08_17_162420_create_password_reset_otps_table', '2026_07_30_135016_create_personal_access_tokens_table'] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
        $user = $this->provision();
        $this->assertNull($user->password_changed_at);
        $this->postJson('/api/admin/users/'.$user->id.'/teacher-invitation')->assertOk();
        $this->postJson('/api/send-otp', ['email' => 'awa@example.test'])->assertOk();
        $otp = Mail::sent(\App\Mail\OtpMail::class)->first()->otp;
        $verification = $this->postJson('/api/verify-otp', ['email' => 'awa@example.test', 'otp' => $otp])->assertOk();
        $this->assertNull($user->fresh()->password_changed_at);
        $this->postJson('/api/reset-password-otp', [
            'email' => 'awa@example.test', 'reset_token' => $verification->json('reset_token'),
            'password' => 'NouveauSecret123!', 'password_confirmation' => 'NouveauSecret123!',
        ])->assertOk();
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('NouveauSecret123!', $user->fresh()->password));
        $this->assertNotNull($user->fresh()->password_changed_at);
        Mail::fake();
        $this->postJson('/api/admin/users/'.$user->id.'/teacher-invitation')->assertUnprocessable();
        Mail::assertNothingSent();
    }
}
