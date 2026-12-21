<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Alertes de recrutement
|--------------------------------------------------------------------------
*/

Schedule::command('recruitment:alerts')
    ->daily()
    ->withoutOverlapping();

/*
|--------------------------------------------------------------------------
| Clôture des périodes de paie
|--------------------------------------------------------------------------
*/

Artisan::command('payroll:close-expired', function () {

    $result = app(
        \App\Services\PayrollPeriodAutoClosure::class
    )->run();

    $this->info(
        'La clôture automatique des périodes de paie est désactivée.'
    );

    return $result['failed'] ? 1 : 0;

})->purpose(
    'Clôturer les périodes de paie après leur date de fin'
);

/*
|--------------------------------------------------------------------------
| Inspire
|--------------------------------------------------------------------------
*/

Artisan::command('inspire', function () {

    $this->comment(Inspiring::quote());

})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Synchronisation automatique des engagements des crédits
|--------------------------------------------------------------------------
*/

/*
|--------------------------------------------------------------------------
| Synchronisation automatique des engagements des crédits
|--------------------------------------------------------------------------
*/

if (config('delegation-engagements.enabled', false)) {

    $parameters = config(
        'delegation-engagements.auto_apply',
        false
    ) ? ['--apply'] : [];

    Schedule::command(
        'delegations:sync-engagements',
        $parameters
    )
        ->everyMinute()
        ->environments(['local'])
        ->withoutOverlapping()
        ->appendOutputTo(
            storage_path('logs/delegation-engagements.log')
        );
}