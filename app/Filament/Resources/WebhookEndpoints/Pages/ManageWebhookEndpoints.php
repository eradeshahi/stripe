<?php

namespace App\Filament\Resources\WebhookEndpoints\Pages;

use App\Filament\Resources\WebhookEndpoints\WebhookEndpointManager;
use App\Filament\Resources\WebhookEndpoints\WebhookEndpointResource;
use App\Filament\Support\SensitiveAction;
use App\Filament\Support\ServiceCall;
use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Gate;

class ManageWebhookEndpoints extends ManageRecords
{
    protected static string $resource = WebhookEndpointResource::class;

    public function getTitle(): string|Htmlable
    {
        return __('Webhooks');
    }

    protected function getHeaderActions(): array
    {
        return [$this->createEndpointAction()];
    }

    public function createEndpointAction(): Action
    {
        return SensitiveAction::protect(Action::make('createEndpoint'), WebhookEndpointResource::formFields(false))->label('Add endpoint')
            ->visible(fn () => Gate::allows('developers.write'))
            ->modalHeading(__('Add webhook endpoint'))
            ->action(function (array $data, Action $action): void {
                $endpoint = ServiceCall::run($action, fn () => app(WebhookEndpointManager::class)->create($data));

                $this->replaceMountedAction('reveal', ['secret' => $endpoint->secret]);
            });
    }

    public function revealAction(): Action
    {
        return Action::make('reveal')
            ->modalHeading(__('Signing secret'))
            ->modalContent(fn (array $arguments) => view('filament.webhooks.reveal-secret', ['secret' => $arguments['secret'] ?? '']))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Done'));
    }
}
