<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('engagements_credits', function (Blueprint $table) {

            $table->id();

            $table->foreignId('ventilation_credit_id')
                ->constrained('ventilations_credits')
                ->restrictOnDelete();

            $table->foreignId('payroll_period_id')
                ->constrained('payroll_periods')
                ->restrictOnDelete();

            $table->decimal('montant', 15, 2);

            $table->timestamps();

            $table->unique(
                [
                    'ventilation_credit_id',
                    'payroll_period_id',
                ],
                'engagement_ventilation_periode_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('engagements_credits');
    }
};