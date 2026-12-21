<?php

use App\Support\TeacherEngagement;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * L'Édition se valide séparément par corps (contractuels, vacataires), dans
 * l'ordre choisi par le gestionnaire. Une validation = un mois, une IA, un corps.
 *
 * Décision du 08/12/2026 : les validations faites avant cette séparation
 * (qui couvraient les deux corps) restent acquises pour les CONTRACTUELS
 * seulement ; les vacataires de ces mois sont à valider à part. Les totaux
 * enregistrés sont recalculés sur les seuls bulletins contractuels.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payroll_edition_validations', 'corps')) {
            Schema::table('payroll_edition_validations', function (Blueprint $table): void {
                $table->string('corps', 20)->default('contractuel')->after('ia_id');
            });
            Schema::table('payroll_edition_validations', function (Blueprint $table): void {
                // Nouvel index d'abord : il sert aussi à la clé étrangère payroll_period_id.
                $table->unique(['payroll_period_id', 'ia_id', 'corps'], 'payroll_edition_validations_period_ia_corps_unique');
            });
            Schema::table('payroll_edition_validations', function (Blueprint $table): void {
                $table->dropUnique(['payroll_period_id', 'ia_id']);
            });
        }

        $contractuels = TeacherEngagement::filter(DB::table('enseignants')->select('enseignants.id'), 'contractuel');
        foreach (DB::table('payroll_edition_validations')->where('corps', 'contractuel')->get() as $validation) {
            $slips = DB::table('payroll_payslips')->where('payroll_period_id', $validation->payroll_period_id)
                ->where('ia_id', $validation->ia_id)->whereIn('enseignant_id', clone $contractuels);
            DB::table('payroll_edition_validations')->where('id', $validation->id)->update([
                'payslip_count' => (clone $slips)->count(),
                'total_net' => (float) (clone $slips)->sum('net_amount'),
            ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('payroll_edition_validations', 'corps')) {
            return;
        }
        // Retour à une validation par mois et par IA : on garde la ligne des contractuels.
        DB::table('payroll_edition_validations')->where('corps', '<>', 'contractuel')->delete();
        Schema::table('payroll_edition_validations', function (Blueprint $table): void {
            $table->unique(['payroll_period_id', 'ia_id']);
        });
        Schema::table('payroll_edition_validations', function (Blueprint $table): void {
            $table->dropUnique('payroll_edition_validations_period_ia_corps_unique');
            $table->dropColumn('corps');
        });
    }
};
