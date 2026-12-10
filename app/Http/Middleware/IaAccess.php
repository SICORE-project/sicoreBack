<?php

namespace App\Http\Middleware;

use App\Services\Administration\IaScope;
use App\Services\RecruitmentAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class IaAccess
{
    /**
     * Actions de paie que le gestionnaire IA peut faire pour sa seule IA,
     * avec les permissions acceptées (une seule suffit).
     * Calcul, validations, ouverture et clôture de période restent nationales.
     */
    public const PAYROLL_ACTIONS = [
        'save-attendance' => ['paie.jours_travailles.update', 'paie.etats_presence.update'],
        'add-element' => ['paie.retenue_rappel.update', 'paie.heures_sup.update', 'paie.sommes_percues.update'],
        'configure-teacher-payroll' => ['paie.generation_individuelle.update'],
        'apply-tabaski-advance' => ['paie.avance_tabaski.update'],
        'apply-tabaski-deduction' => ['paie.retenue_tabaski.update'],
        'exempt-element' => ['paie.exemptions.update'],
        'mark-paid' => ['paie.bulletins.validate'],
    ];

    public static function allowsPayrollAction($user, string $action): bool
    {
        return isset(self::PAYROLL_ACTIONS[$action])
            && $user->hasAnyPermission(self::PAYROLL_ACTIONS[$action]);
    }

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (! $user?->hasRole('gestionnaire_ia') || $request->is('api/logout')) {
            return $next($request);
        }
        try {
            $ia = app(IaScope::class)->id($user);
            abort_if($request->has('ia_id') && (! is_scalar($request->input('ia_id')) || (string) $request->input('ia_id') !== (string) $ia), 403);
            // Les opérations nationales utilisent d'autres interfaces et autorisations.
            $payrollAction = $request->is('api/payroll/actions/*') ? (string) $request->route('action') : null;
            abort_unless(
                $request->is('api/ia/*', 'api/recruitment/*', 'api/me')
                || ($payrollAction !== null && self::allowsPayrollAction($user, $payrollAction)),
                403
            );
            if ($payrollAction !== null) {
                $this->assertPayrollScope($request, $payrollAction, $ia, $user);
            }
            foreach (['ief_id' => 'iefs', 'lieu_service_id' => 'lieu_de_services'] as $field => $table) {
                if ($request->filled($field)) {
                    abort_unless(is_scalar($request->input($field)) && DB::table($table)->where('id', $request->input($field))->where('ia_id', $ia)->whereNull('deleted_at')->exists(), 403);
                }
            }
            if ($request->is('api/recruitment/*')) {
                $members = app(RecruitmentAccess::class)->members($user);
                if ($request->route('member')) {
                    abort_unless((clone $members)->where('m.id', $request->route('member'))->exists(), 403);
                }
                if ($request->is('api/recruitment/batches/*')) {
                    abort_unless((clone $members)->where('m.batch_id', $request->route('id'))->exists(), 403);
                }
                if ($request->route('event')) {
                    $event = DB::table('recruitment_events')->find($request->route('event'));
                    abort_unless($event && (clone $members)->where('m.batch_id', $event->batch_id)
                        ->when($event->member_id, fn ($q) => $q->where('m.id', $event->member_id))->exists(), 403);
                    if (! $event->member_id) {
                        // Un document commun peut contenir tous les agents du lot.
                        abort_unless((clone $members)->where('m.batch_id', $event->batch_id)->count()
                            === DB::table('recruitment_members')->where('batch_id', $event->batch_id)->count(), 403);
                    }
                }
            }

            return DB::transaction(function () use ($request, $next, $user) {
                $response = $next($request);
                if ($response->getStatusCode() === 403) {
                    DB::table('personnel_audit_logs')->insert([
                        'user_id' => $user->id, 'action' => 'acces_refuse', 'route' => $request->path(), 'created_at' => now(),
                    ]);
                }
                if ($response->getStatusCode() < 400) {
                    DB::table('personnel_audit_logs')->insert([
                        'user_id' => $user->id, 'action' => $request->method(), 'route' => $request->path(),
                        'changed_fields' => $request->isMethodSafe() ? null : json_encode(array_keys($request->except(['password', 'token', 'document']))),
                        'created_at' => now(),
                    ]);
                }

                return $response;
            });
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() === 403) {
                DB::table('personnel_audit_logs')->insert([
                    'user_id' => $user->id, 'action' => 'acces_refuse', 'route' => $request->path(), 'created_at' => now(),
                ]);
            }
            throw $exception;
        }
    }

    /** Vérifie que l'action de paie ne vise que l'IA du gestionnaire. */
    private function assertPayrollScope(Request $request, string $action, int $ia, $user): void
    {
        switch ($action) {
            case 'save-attendance':
            case 'add-element':
            case 'configure-teacher-payroll':
                // ia_id est comparé plus haut ; le service vérifie que l'enseignant appartient à cette IA et IEF.
                abort_unless($request->filled('ia_id'), 403);
                break;

            case 'apply-tabaski-advance':
            case 'apply-tabaski-deduction':
                $ids = $request->input('ia_ids');
                abort_unless(is_array($ids) && count($ids) === 1
                    && is_scalar(reset($ids)) && (string) reset($ids) === (string) $ia, 403);
                break;

            case 'exempt-element':
                $element = DB::table('payroll_elements')->where('id', $request->input('payroll_element_id'))->first();
                abort_unless($element, 403);
                // Même périmètre que les pages : IA figée sur le bulletin du mois, sinon affectation actuelle.
                $frozenIa = DB::table('payroll_payslips')->where('payroll_period_id', $element->payroll_period_id)
                    ->where('enseignant_id', $element->enseignant_id)->whereNotNull('ia_id')->value('ia_id');
                $teacherIa = $frozenIa ?? DB::table('enseignants')->where('id', $element->enseignant_id)
                    ->whereNull('deleted_at')->value('ia_id');
                abort_unless((string) $teacherIa === (string) $ia, 403);
                break;

            case 'mark-paid':
                abort_unless(app(IaScope::class)->payslips($user)->where('p.id', $request->input('payroll_payslip_id'))->exists(), 403);
                break;

            default:
                abort(403);
        }
    }
}
