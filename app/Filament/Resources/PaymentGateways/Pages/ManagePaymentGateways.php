<?php

namespace App\Filament\Resources\PaymentGateways\Pages;

use App\Billing\Payments\Gateways\GatewayDefinition;
use App\Billing\Payments\Gateways\GatewayRegistry;
use App\Billing\Payments\Gateways\GatewayResolver;
use App\Filament\Resources\PaymentGateways\PaymentGatewayManager;
use App\Filament\Resources\PaymentGateways\PaymentGatewayResource;
use App\Filament\Support\SensitiveAction;
use App\Filament\Support\ServiceCall;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ManageRecords;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;

class ManagePaymentGateways extends ManageRecords
{
    protected static string $resource = PaymentGatewayResource::class;

    public function getTitle(): string|Htmlable
    {
        return __('Payment gateways');
    }

    public function getSubheading(): ?string
    {
        $returnUrl = __('Return URL to allow at the gateway: :url', ['url' => url('/pay/return').'/…']);

        return app(GatewayResolver::class)->none()
            ? __('No payment gateway is active: customers cannot pay online. Billing keeps working; report payments with POST /v1/invoices/{id}/pay or "Mark paid".').' '.$returnUrl
            : $returnUrl;
    }

    protected function getHeaderActions(): array
    {
        return [$this->connectAction()];
    }

    public function connectAction(): Action
    {
        $definitions = app(GatewayRegistry::class)->definitions();

        return SensitiveAction::protect(Action::make('connect'), [
            Select::make('driver')->label('Gateway')->required()->live()
                ->options(array_map(fn (GatewayDefinition $d) => $d->label, $definitions)),
            ...PaymentGatewayResource::settingsFields(),
            ...array_values(array_map(
                fn (GatewayDefinition $d) => Fieldset::make(__('Credentials'))->visible(fn (Get $get) => $get('driver') === $d->key)
                    ->schema(PaymentGatewayResource::credentialInputs($d, "credentials.{$d->key}", false)),
                $definitions,
            )),
        ])->label('Connect a gateway')->icon('heroicon-o-plus')
            ->visible(fn () => Gate::allows('settings.write') && $definitions !== [])
            ->modalHeading(__('Connect a payment gateway'))
            ->action(fn (array $data, Action $action) => PaymentGatewayResource::notifyRegistration(ServiceCall::run($action, fn () => app(PaymentGatewayManager::class)->create([
                'driver' => $data['driver'],
                'name' => $data['name'] ?? null,
                'active' => (bool) ($data['active'] ?? true),
                'is_default' => (bool) ($data['is_default'] ?? false),
                'currencies' => $data['currencies'] ?? null,
                'credentials' => array_filter((array) ($data['credentials'][$data['driver']] ?? []), 'filled'),
            ]), 'Payment gateway connected')));
    }
}
