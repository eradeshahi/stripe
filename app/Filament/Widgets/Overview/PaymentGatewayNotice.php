<?php

namespace App\Filament\Widgets\Overview;

use App\Billing\Payments\Gateways\GatewayResolver;
use App\Billing\Support\BillingContext;
use App\Filament\Resources\PaymentGateways\PaymentGatewayResource;
use Filament\Widgets\Widget;

/** Shown while nothing can take payments online in this mode: billing still works on merchant payment reports. */
class PaymentGatewayNotice extends Widget
{
    protected string $view = 'filament.widgets.payment-gateway-notice';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = -15;

    protected static bool $isLazy = false;

    public static function canView(): bool
    {
        return app(BillingContext::class)->active() && app(GatewayResolver::class)->none();
    }

    protected function getViewData(): array
    {
        return ['url' => PaymentGatewayResource::getUrl('index')];
    }
}
