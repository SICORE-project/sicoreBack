<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pièces justificatives du dossier enseignant (CNI, diplôme, acte de nomination…),
 * chargées à l'enrôlement ou lors d'une mise à jour.
 * Un dossier soumis par un gestionnaire IA porte ses pièces via teacher_submission_id ;
 * elles sont rattachées à l'enseignant (enseignant_id) quand la DAGE valide le dossier.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('enseignant_documents')) {
            return;
        }

        Schema::create('enseignant_documents', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('enseignant_id')->nullable();
            $table->unsignedBigInteger('teacher_submission_id')->nullable();
            $table->string('type', 40);
            $table->string('nom_original');
            $table->string('chemin');
            $table->string('mime_type', 100)->nullable();
            $table->unsignedBigInteger('taille')->nullable();
            $table->unsignedBigInteger('depose_par')->nullable();
            $table->timestamps();

            $table->index('enseignant_id');
            $table->index('teacher_submission_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enseignant_documents');
    }
};
