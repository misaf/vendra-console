<?php

declare(strict_types=1);

use Misaf\VendraConsole\Filament\Resources\Stores\StoreResource as ConsoleStoreResource;
use Misaf\VendraReseller\Filament\Resources\Stores\StoreResource as ResellerStoreResource;
use Misaf\VendraStore\Models\Store;
use Misaf\VendraStore\Models\StoreDomain;

it('opens the selected store admin from global search in either panel', function (): void {
    $store = Store::factory()->create();
    StoreDomain::factory()->for($store)->create(['name' => 'store.example.test', 'active' => true]);

    foreach ([ConsoleStoreResource::class, ResellerStoreResource::class] as $resource) {
        [$action] = $resource::getGlobalSearchResultActions($store);

        expect($action->getName())->toBe('openAdmin')
            ->and($action->getUrl())->toBe($store->adminUrl())
            ->and($action->shouldOpenUrlInNewTab())->toBeTrue();
    }
});
