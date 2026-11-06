<?php

namespace App\Filament\Resources\ApiKeys\Pages;

use App\Billing\Services\SignupService;
use App\Billing\Support\BillingContext;
use App\Filament\Resources\ApiKeys\ApiKeyManager;
use App\Filament\Resources\ApiKeys\ApiKeyResource;
use App\Filament\Support\SensitiveAction;
use App\Models\ApiKey;
use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Contracts\Support\Htmlable;

class ManageApiKeys extends ManageRecords
{
    protected static string $resource = ApiKeyResource::class;

    public function mount(): void
    {
        parent::mount();

        // A new signup's test key is shown once, on the first visit to the account it belongs to.
        $user = auth()->user();
        if ($user->account_id === app(BillingContext::class)->accountId() && ($key = app(SignupService::class)->pullRevealKey($user))) {
            $this->mountAction('reveal', ['key' => $key]);
        }
    }

    public function getTitle(): string|Htmlable
    {
        return __('API keys');
    }

    protected function getHeaderActions(): array
    {
        return [$this->createKeyAction()];
    }

    public function createKeyAction(): Action
    {
        return SensitiveAction::protect(Action::make('createKey'), ApiKeyResource::createForm())->label('Create key')
            ->modalHeading(__('Create API key'))
            ->action(function (array $data): void {
                $restricted = $data['type'] === ApiKey::RESTRICTED;

                $key = app(ApiKeyManager::class)->create(
                    $data['name'],
                    $data['type'],
                    $restricted ? $data['scopes'] ?? [] : null,
                    $data['expires_at'] ?? null,
                );

                $this->replaceMountedAction('reveal', ['key' => $key->plaintext]);
            });
    }

    public function revealAction(): Action
    {
        return Action::make('reveal')
            ->modalHeading(__('Copy your API key'))
            ->modalContent(fn (array $arguments) => view('filament.api-keys.reveal', ['key' => $arguments['key'] ?? '']))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Done'));
    }
}
