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
use Misaf\VendraStore\Support\StorefrontConfigurationMap;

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
            ->schema([StorefrontConfigurationFields::journalToggle(), ...StorefrontConfigurationFields::commerceToggles()])
            ->fillForm(fn (Store $record): array => [
                'storefront_journal_enabled' => ($record->storefrontDeployment?->configuration['journalEnabled'] ?? false) === true,
                ...array_map(fn (string $key): bool => ($record->storefrontDeployment?->configuration[$key] ?? false) === true, StorefrontConfigurationMap::COMMERCE_FIELDS),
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
                        $commerceForm = [];
                        foreach (array_keys(StorefrontConfigurationMap::COMMERCE_FIELDS) as $field) {
                            if (array_key_exists($field, $data)) {
                                $commerceForm[$field] = $data[$field] === true;
                            }
                        }

                        $redeployStorefront->execute($deployment, Arr::boolean($data, 'storefront_journal_enabled'), $commerceForm);
                    },
                    __('vendra-console::messages.storefront_redeployment_queued'),
                );
            });
    }
}
