<?php

namespace App\Http\Middleware;

use App\Services\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Models\Tenant;
use App\Models\SaasSubscription;
use App\Models\BillingCharge;
use App\Models\BillingPayment;

class ResolveTenant
{
    public function __construct(
        private TenantContext $tenantContext
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->tenantContext->clear();

        $user = $request->user();

        if (!$user) {
            return response()->json([
                'message' => 'Não autenticado.',
            ], 401);
        }

        if ($user->isSuperAdmin()) {
            if (!$request->hasSession()) {
                return $next($request);
            }

            $tenantId =
                $request->session()
                ->get('tenant_id');

            if (!$tenantId) {
                return $next($request);
            }

            $tenant = Tenant::query()
                ->whereKey($tenantId)
                ->where('ativo', true)
                ->first();

            if (!$tenant) {
                $request->session()
                    ->forget('tenant_id');

                $this->tenantContext
                    ->clear();

                return response()->json([
                    'message' =>
                    'A organização selecionada não está disponível.',
                ], 403);
            }

            $this->tenantContext
                ->set($tenant->id);

            $request->attributes
                ->set(
                    'tenant_id',
                    $tenant->id
                );

            return $next($request);
        }

        if (!$request->hasSession()) {
            return response()->json([
                'message' => 'Sessão necessária para resolver a organização.',
            ], 401);
        }

        $tenantId = $request->session()->get('tenant_id');

        if (!$tenantId) {
            $tenant = $user->tenants()
                ->where('tenants.ativo', true)
                ->wherePivot('status', 'ativo')
                ->orderByDesc('tenant_users.principal')
                ->first();

            if (!$tenant) {
                return response()->json([
                    'message' => 'Nenhuma organização ativa associada a este utilizador.',
                ], 403);
            }

            $tenantId = $tenant->id;

            $request->session()->put('tenant_id', $tenantId);
        }

        $authorized = $user->tenants()
            ->where('tenants.id', $tenantId)
            ->where('tenants.ativo', true)
            ->wherePivot('status', 'ativo')
            ->exists();

        if (!$authorized) {
            $request->session()->forget('tenant_id');
            $this->tenantContext->clear();

            return response()->json([
                'message' => 'Acesso à organização não autorizado.',
            ], 403);
        }

        $this->tenantContext->set($tenantId);

        $request->attributes->set('tenant_id', $tenantId);

        // O estado comercial nunca e recebido do cliente.
        // A verificacao utiliza exclusivamente o tenant
        // previamente autorizado e resolvido pelo servidor.
        $subscription = SaasSubscription::query()
            ->where('tenant_id', $tenantId)
            ->first();

        $requiresCheckout = $subscription && (
            $subscription->status ===
                SaasSubscription::STATUS_PENDING_PAYMENT ||
            (bool) data_get(
                $subscription->metadata,
                'checkout_required',
                false
            ) ||
            in_array($subscription->status, [
                SaasSubscription::STATUS_PAST_DUE,
                SaasSubscription::STATUS_SUSPENDED,
                SaasSubscription::STATUS_CANCELED,
            ], true) ||
            (
                $subscription->status ===
                    SaasSubscription::STATUS_ACTIVE &&
                (
                    !$subscription->current_period_ends_at ||
                    $subscription->current_period_ends_at->lte(now())
                )
            ) ||
            (
                $subscription->status ===
                    SaasSubscription::STATUS_TRIALING &&
                (
                    !$subscription->trial_ends_at ||
                    $subscription->trial_ends_at->lte(now())
                )
            )
        );

        if (
            $requiresCheckout &&
            ! $this->hasCommercialAccess($subscription) &&
            ! $this->allowedWhilePaymentPending($request)
        ) {
            return response()->json([
                'message' => 'A subscrição não possui acesso comercial válido.',
                'code' => 'SAAS_PAYMENT_REQUIRED',
                'subscription_status' => $subscription->status,
                'checkout_url' =>
                    $subscription->status ===
                        SaasSubscription::STATUS_PENDING_PAYMENT
                            ? '/checkout'
                            : '/renovacao',
            ], 402);
        }

        return $next($request);
    }

    private function hasCommercialAccess(
        SaasSubscription $subscription
    ): bool {
        $now = now();

        if (
            $subscription->status === SaasSubscription::STATUS_TRIALING
        ) {
            return $subscription->trial_ends_at !== null &&
                $subscription->trial_ends_at->gt($now);
        }

        if (
            $subscription->status !== SaasSubscription::STATUS_ACTIVE ||
            $subscription->current_period_starts_at === null ||
            $subscription->current_period_ends_at === null ||
            $subscription->current_period_starts_at->gt($now) ||
            ! $subscription->current_period_ends_at->gt($now)
        ) {
            return false;
        }

        return $subscription->billingCharges()
            ->where('status', BillingCharge::STATUS_PAID)
            ->where(
                'paid_at',
                '>=',
                $subscription->current_period_starts_at
            )
            ->where(
                'paid_at',
                '<',
                $subscription->current_period_ends_at
            )
            ->whereHas('payments', function ($query): void {
                $query->where(
                    'status',
                    BillingPayment::STATUS_PAID
                );
            })
            ->exists();
    }

    private function allowedWhilePaymentPending(Request $request): bool
    {
        $path = $request->path();
        $method = $request->method();

        if (
            $method === 'GET' &&
            in_array($path, [
                'api/saas/renovacao',
                'api/saas/renovacao/historico/creditos',
                'api/saas/renovacao/credito/misto/estado',
            ], true)
        ) {
            return true;
        }

        if (
            $method === 'POST' &&
            in_array($path, [
                'api/saas/renovacao/referencia',
                'api/saas/renovacao/cupao/cotacao',
                'api/saas/renovacao/cupao/ativar',
                'api/saas/renovacao/credito/cotacao',
                'api/saas/renovacao/credito/confirmar',
                'api/saas/renovacao/credito/misto/cotacao',
                'api/saas/renovacao/credito/misto/confirmar',
                'api/saas/renovacao/credito/misto/cancelar',
            ], true)
        ) {
            return true;
        }

        // Identidade e permissoes necessarias para apresentar
        // o ecrã de onboarding e pagamento.
        if (
            $method === 'GET' &&
            in_array($path, [
                // Consultar o tenant nao concede acesso comercial.
                // A associacao do utilizador e validada antes
                // desta lista de excecoes.
                'api/tenant-context',
                'api/portal/identity',
                'api/permissoes-atuais',
                'api/onboarding',
                'api/onboarding/progresso',
            ], true)
        ) {
            return true;
        }

        // O cliente pode terminar o preenchimento inicial
        // sem obter acesso aos modulos comerciais.
        if (
            $method === 'PATCH' &&
            $path === 'api/onboarding'
        ) {
            return true;
        }

        // Ajuda e suporte continuam acessiveis.
        if (
            $method === 'GET' &&
            (
                $path === 'api/ajuda' ||
                str_starts_with($path, 'api/ajuda/')
            )
        ) {
            return true;
        }

        if (
            in_array($method, ['GET', 'POST'], true) &&
            (
                $path === 'api/helpdesk' ||
                str_starts_with($path, 'api/helpdesk/')
            )
        ) {
            return true;
        }

        // Reservado aos proximos blocos de checkout.
        // A declaracao nao cria estas rotas.
        if (
            in_array($method, ['GET', 'POST'], true) &&
            $path === 'api/saas/checkout'
        ) {
            return true;
        }

        if (
            $method === 'POST' &&
            $path === 'api/saas/checkout/cupao/cotacao'
        ) {
            return true;
        }

        return false;
    }
}
