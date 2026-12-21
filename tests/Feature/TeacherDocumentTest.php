<?php

namespace Tests\Feature;

use App\Models\Personnel\EnseignantDocument;
use App\Services\Administration\Personnel\TeacherDocumentService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class TeacherDocumentTest extends TestCase
{
    private TeacherDocumentService $service;

    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_12_09_100000_create_enseignant_documents_table.php'))->up();
        \Illuminate\Support\Facades\Schema::create('users', function ($table) {
            $table->id();
            $table->string('email')->nullable();
            $table->softDeletes();
        });
        \Illuminate\Support\Facades\DB::table('users')->insert(['id' => 3, 'email' => 'agent@example.com']);
        Storage::fake('local');
        $this->service = app(TeacherDocumentService::class);
    }

    private function pdf(string $name = 'cni.pdf', int $ko = 100): UploadedFile
    {
        return UploadedFile::fake()->create($name, $ko, 'application/pdf');
    }

    public function test_documents_are_stored_privately_and_listed_for_the_teacher(): void
    {
        $saved = $this->service->store([
            ['type' => 'cni', 'fichier' => $this->pdf()],
            ['type' => 'diplome', 'fichier' => UploadedFile::fake()->create('diplome.jpg', 50, 'image/jpeg')],
        ], ['enseignant_id' => 7], 3);

        $this->assertCount(2, $saved);
        Storage::disk('local')->assertExists($saved->first()->chemin);
        $this->assertStringStartsWith('enseignants/7/documents/', $saved->first()->chemin);
        $list = $this->service->forTeacher(7);
        $this->assertSame(['diplome', 'cni'], $list->pluck('type')->all());
        $this->assertSame('Carte d’identité', $list->last()['type_libelle']);
        $this->assertSame('cni.pdf', $list->last()['nom_original']);
        $this->assertSame('agent@example.com', $list->last()['depose_par']);
        $this->assertCount(0, $this->service->forTeacher(8));
    }

    public function test_submission_documents_follow_the_teacher_when_the_dage_approves(): void
    {
        $this->service->store([['type' => 'cni', 'fichier' => $this->pdf()]], ['teacher_submission_id' => 4], 3);
        $this->assertCount(1, $this->service->forSubmission(4));
        $this->assertCount(0, $this->service->forTeacher(12));

        $this->service->attachSubmissionToTeacher(4, 12);

        $this->assertCount(1, $this->service->forTeacher(12));
    }

    public function test_download_and_delete_remove_the_file(): void
    {
        $document = $this->service->store([['type' => 'rib', 'fichier' => $this->pdf('rib.pdf')]], ['enseignant_id' => 7], 3)->first();

        $response = $this->service->download($document);
        $this->assertStringContainsString('rib.pdf', $response->headers->get('Content-Disposition'));

        $this->service->delete($document);
        Storage::disk('local')->assertMissing($document->chemin);
        $this->assertSame(0, EnseignantDocument::count());
    }

    public function test_rules_accept_pdf_and_images_only_up_to_5_mo(): void
    {
        $validate = fn (array $documents) => Validator::make(['documents' => $documents], $this->service->rules());

        $this->assertTrue($validate([['type' => 'cni', 'fichier' => $this->pdf()]])->passes());
        $this->assertTrue($validate([['type' => 'autre', 'fichier' => UploadedFile::fake()->create('scan.png', 50, 'image/png')]])->passes());
        $this->assertTrue($validate([['type' => 'cni', 'fichier' => UploadedFile::fake()->create('cni.exe', 10)]])->fails());
        $this->assertTrue($validate([['type' => 'cni', 'fichier' => $this->pdf('lourd.pdf', 6000)]])->fails());
        $this->assertTrue($validate([['type' => 'inconnu', 'fichier' => $this->pdf()]])->fails());
        $this->assertTrue($validate([])->fails());
    }

    public function test_identity_number_of_14_digits_is_accepted(): void
    {
        $rule = ['cni' => ['regex:'.\App\Models\Personnel\Enseignant::CNI_REGEX]];
        foreach (['1234567890123', '12345678901234', '123456789012345'] as $cni) {
            $this->assertTrue(Validator::make(['cni' => $cni], $rule)->passes(), $cni);
        }
        foreach (['123456789012', '1234567890123456', '1234567890123A'] as $cni) {
            $this->assertTrue(Validator::make(['cni' => $cni], $rule)->fails(), $cni);
        }
    }
}
