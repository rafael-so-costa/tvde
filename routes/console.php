<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command(
    'inspire',
    function () {
        $this->comment(
            Inspiring::quote()
        );
    }
)->purpose(
    'Display an inspiring quote'
);

Schedule::call(fn () => Artisan::call('alerts:evaluate'))
    ->name('alerts:evaluate')
    ->hourly()
    ->withoutOverlapping(30);

Schedule::call(fn () => Artisan::call('alerts:digests'))
    ->name('alerts:digests')
    ->hourly()
    ->withoutOverlapping(30);

Schedule::call(fn () => Artisan::call('nif:batches:process'))
    ->name('nif:batches:process')
    ->everyMinute()
    ->withoutOverlapping(15);

Schedule::call(fn () => Artisan::call('ads:sync-statuses'))
    ->name('ads:sync-statuses')
    ->everyMinute()
    ->withoutOverlapping(5);
Schedule::call(fn () => Artisan::call('notifications:sync'))
    ->name('notifications:sync')
    ->everyMinute()
    ->withoutOverlapping(5);


Artisan::command(
    'notifications:sync',
    function () {
        $result =
            app(
                \App\Services\NotificationCenterService::class
            )->syncDue();

        $this->info(
            sprintf(
                'Notificações sincronizadas: plataforma=%d, central_ajuda=%d',
                $result['platform'],
                $result['help_center']
            )
        );
    }
)->purpose(
    'Sincroniza comunicações agendadas e conteúdos publicados.'
);

Artisan::command(
    'billing:ifthenpay-reconcile',
    function () {
        $result =
            app(
                \App\Services\Billing\IfthenpayReconciliationService::class
            )->reconcilePending();

        $this->info(
            sprintf(
                'Ifthenpay: verificadas=%d, confirmadas=%d, pendentes=%d, erros=%d',
                $result['checked'],
                $result['confirmed'],
                $result['pending'],
                $result['errors']
            )
        );
    }
)->purpose(
    'Reconcilia pagamentos Multibanco pendentes com a Ifthenpay.'
);

Schedule::call(fn () => Artisan::call('billing:ifthenpay-reconcile'))
    ->name('billing:ifthenpay-reconcile')
    ->everyTenMinutes()
    ->withoutOverlapping(10);

Artisan::command(
    'billing:ifthenpay-late-reconcile',
    function () {
        if (!filled(config(
            'billing.providers.ifthenpay.backoffice_key'
        ))) {
            $this->warn(
                'Backoffice Key não configurada. Reconciliação tardia não executada.'
            );
            return;
        }

        $result = app(
            \App\Services\Billing\IfthenpayLatePaymentService::class
        )->reconcile();

        $this->info(sprintf(
            'Pagamentos tardios: verificados=%d, confirmados=%d, não confirmados=%d, erros=%d',
            $result['checked'],
            $result['verified'],
            $result['unconfirmed'],
            $result['errors']
        ));
    }
)->purpose(
    'Verifica na Ifthenpay pagamentos de referências expiradas e sinaliza regularização financeira.'
);

Schedule::call(fn () => Artisan::call('billing:ifthenpay-late-reconcile'))
    ->name('billing:ifthenpay-late-reconcile')
    ->everyTenMinutes()
    ->withoutOverlapping(10);