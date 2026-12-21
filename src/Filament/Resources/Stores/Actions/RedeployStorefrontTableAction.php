<?php

declare(strict_types=1);

namespace Misaf\VendraConsole\Filament\Resources\Stores\Actions;

use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;
use Misaf\VendraConsole\Filament\Resources\Stores\Actions\Concerns\InteractsWithStoreRecord;
use Misaf\VendraStore\Actions\RedeployStoreStorefrontAction;
use Misaf\VendraStore\Filament\Schemas\StorefrontConfigurationFields;
use Misaf\VendraStore\Models\Store;
use Misaf\VendraStore\Models\StorefrontDeployment;

final class RedeployStorefrontTableAction extends Action
{
    use InteractsWithStoreRecord;

    public static function getDefaultName(): string
    {
        return 'redeployStorefront';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this
            ->label(__('vendra-console::actions.redeploy_storefront'))
            ->icon(Heroicon::OutlinedCloudArrowUp)
            ->schema([StorefrontConfigurationFields::journalToggle()])
            ->fillForm(fn (Store $record): array => [
                'storefront_journal_enabled' => ($record->storefrontDeployment?->configuration['journalEnabled'] ?? false) === true,
            ])
            ->requiresConfirmation()
            ->visible(fn (Store $record): bool => $record->storefrontDeployment instanceof StorefrontDeployment && ! $record->keepsStorefrontDown())
            ->action(function (Store $record, array $data, RedeployStoreStorefrontAction $redeployStorefront): void {
                $deployment = $record->storefrontDeployment;

                if (! $deployment instanceof StorefrontDeployment) {
                    self::notifyUnavailable();

                    return;
                }

                self::run(
                    function () use ($redeployStorefront, $deployment, $data): void {
                        $redeployStorefront->execute($deployment, Arr::boolean($data, 'storefront_journal_enabled'));
                    },
                    __('vendra-console::messages.storefront_redeployment_queued'),
                );
            });
    }
}
