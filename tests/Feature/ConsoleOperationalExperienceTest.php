<?php

declare(strict_types=1);

use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Misaf\DockerEngine\Transport\Request;
use Misaf\DockerEngine\Transport\Response;
use Misaf\DockerEngine\Transport\StreamResponse;
use Misaf\VendraConsole\Filament\Resources\StorefrontDeployments\Pages\ListStorefrontDeployments;
use Misaf\VendraConsole\Filament\Resources\StorefrontDeployments\Pages\ViewStorefrontDeployment;
use Misaf\VendraConsole\Filament\Resources\StorefrontDeployments\StorefrontDeploymentResource;
use Misaf\VendraConsole\Filament\Resources\StorefrontDeployments\Widgets\StorefrontRuntimeObservation;
use Misaf\VendraConsole\Filament\Resources\Stores\Pages\ListStores;
use Misaf\VendraConsole\Filament\Resources\Stores\StoreResource;
use Misaf\VendraConsole\Filament\Widgets\ContainerRuntimeHealth;
use Misaf\VendraConsole\Filament\Widgets\NeedsAttention;
use Misaf\VendraConsole\Models\Console;
use Misaf\VendraStore\Actions\DeployStoreStorefrontAction;
use Misaf\VendraStore\Actions\RecordStorefrontRuntimeHealthAction;
use Misaf\VendraStore\Actions\RecordStorefrontRuntimeSnapshotAction;
use Misaf\VendraStore\Enums\StorefrontDeploymentStatus;
use Misaf\VendraStore\Enums\StorefrontDesiredState;
use Misaf\VendraStore\Enums\StoreStatus;
use Misaf\VendraStore\Jobs\ProvisionStorefrontJob;
use Misaf\VendraStore\Jobs\ReconcileStorefrontJob;
use Misaf\VendraStore\Jobs\RecordStorefrontRuntimeSnapshotJob;
use Misaf\VendraStore\Jobs\RestartStorefrontJob;
use Misaf\VendraStore\Models\Store;
use Misaf\VendraStore\Models\StorefrontDeployment;
use Misaf\VendraStore\Support\StorefrontRuntimeHealthReport;
use Misaf\VendraStore\Support\StoreStatusCounts;
use Misaf\VendraSupport\Tenancy\Events\TenantProvisioned;
use Misaf\VendraUser\Models\User;

use function Pest\Laravel\actingAs;
use function Pest\Livewire\livewire;

beforeEach(function (): void {
    Event::fake([TenantProvisioned::class]);
    Artisan::shouldReceive('call')->andReturn(0);
    Config::set('container.drivers.docker.host', 'http://console-runtime.test');
    Config::set('vendra-store.storefront.network', 'traefik-public');
    Config::set('queue.default', 'database');
});

function actAsOperationalConsoleUser(): User
{
    $consoleUser = User::factory()->withAppAuthentication()->create(['tenant_id' => null]);

    Console::factory()->active()->for($consoleUser)->create();

    actingAs($consoleUser, 'console');
    Filament::setCurrentPanel(Filament::getPanel('console'));

    return $consoleUser;
}

it('keeps deployment operations behind the console guard', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('console'));
    $url = StorefrontDeploymentResource::getUrl('index');

    $this->get($url)->assertRedirect();

    actAsOperationalConsoleUser();

    $this->get($url)->assertOk();
    expect(StorefrontDeploymentResource::canCreate())->toBeFalse();
});

it('lists and filters storefront deployments by status, store, and requested date', function (): void {
    $store = Store::factory()->active()->create();
    $failed = StorefrontDeployment::factory()->for($store)->create([
        'status' => StorefrontDeploymentStatus::Failed,
        'requested_at' => '2026-08-20 10:00:00',
    ]);
    $ready = StorefrontDeployment::factory()->create([
        'status' => StorefrontDeploymentStatus::Ready,
        'requested_at' => '2026-07-01 10:00:00',
    ]);

    actAsOperationalConsoleUser();

    livewire(ListStorefrontDeployments::class)
        ->call('loadTable')
        ->assertCanSeeTableRecords([$failed, $ready])
        ->filterTable('status', StorefrontDeploymentStatus::Failed->value)
        ->assertCanSeeTableRecords([$failed])
        ->assertCanNotSeeTableRecords([$ready])
        ->resetTableFilters()
        ->filterTable('store_id', $store->getKey())
        ->assertCanSeeTableRecords([$failed])
        ->assertCanNotSeeTableRecords([$ready])
        ->resetTableFilters()
        ->filterTable('requested_at', [
            'from' => '2026-08-01',
            'until' => '2026-08-31',
        ])
        ->assertCanSeeTableRecords([$failed])
        ->assertCanNotSeeTableRecords([$ready]);
});

it('retries only failed deployments through the existing provisioning job', function (): void {
    Queue::fake();
    $failed = StorefrontDeployment::factory()->for(Store::factory()->active())->create(['status' => StorefrontDeploymentStatus::Failed]);
    $ready = StorefrontDeployment::factory()->create(['status' => StorefrontDeploymentStatus::Ready]);

    actAsOperationalConsoleUser();

    livewire(ListStorefrontDeployments::class)
        ->assertActionVisible(TestAction::make('retryDeployment')->table($failed))
        ->assertActionHidden(TestAction::make('retryDeployment')->table($ready))
        ->callAction(TestAction::make('retryDeployment')->table($failed))
        ->assertNotified();

    Queue::assertPushed(
        ProvisionStorefrontJob::class,
        fn (ProvisionStorefrontJob $job): bool => $job->deploymentId === $failed->id && ! $job->force,
    );
});

it('queues lifecycle operations and collects deployment logs on the storefront worker', function (): void {
    Queue::fake();
    $deployment = StorefrontDeployment::factory()->for(Store::factory()->active())->create([
        'status' => StorefrontDeploymentStatus::Ready,
        'slug' => 'contract-operated',
    ]);
    $runtime = fakeExistingStorefront(logs: "booted\nready");

    actAsOperationalConsoleUser();

    livewire(ListStorefrontDeployments::class)
        ->call('loadTable')
        ->callAction(TestAction::make('reconcileDeployment')->table($deployment))
        ->assertNotified()
        ->callAction(TestAction::make('restartDeployment')->table($deployment))
        ->assertNotified();

    $logs = livewire(ListStorefrontDeployments::class)
        ->call('loadTable')
        ->mountAction(TestAction::make('viewLogs')->table($deployment))
        ->call('forceRender')
        ->assertSee(__('vendra-console::messages.runtime_read_pending'));

    expect($runtime->transport->requests)->toBeEmpty();
    Queue::assertPushedOn(ProvisionStorefrontJob::QUEUE, RecordStorefrontRuntimeSnapshotJob::class, fn (RecordStorefrontRuntimeSnapshotJob $job): bool => $job->deploymentId === $deployment->id && $job->logs);

    new RecordStorefrontRuntimeSnapshotJob($deployment->id, logs: true)->handle(resolve(RecordStorefrontRuntimeSnapshotAction::class));

    $logs->call('forceRender')->assertSee('booted')->assertSee('ready');

    Queue::assertPushed(ReconcileStorefrontJob::class, fn (ReconcileStorefrontJob $job): bool => $job->deploymentId === $deployment->id);
    Queue::assertPushed(RestartStorefrontJob::class, fn (RestartStorefrontJob $job): bool => $job->deploymentId === $deployment->id);

    expect($runtime->calls)->toContain('logs:vendra-storefront-contract-operated')
        ->not->toContain('restart');
});

it('refreshes the runtime widget from worker snapshots without accessing the runtime in the web process', function (): void {
    Queue::fake([RecordStorefrontRuntimeSnapshotJob::class]);
    $deployment = StorefrontDeployment::factory()->create([
        'status' => StorefrontDeploymentStatus::Ready,
        'slug' => 'observed-runtime',
    ]);
    $runtime = fakeExistingStorefront();

    actAsOperationalConsoleUser();

    livewire(ViewStorefrontDeployment::class, ['record' => $deployment->id])
        ->assertOk()
        ->assertSeeLivewire(StorefrontRuntimeObservation::class);

    expect($runtime->transport->requests)->toBeEmpty();

    $widget = livewire(StorefrontRuntimeObservation::class, ['record' => $deployment])
        ->assertOk()
        ->assertSee(__('vendra-console::messages.runtime_read_pending'));

    expect($runtime->transport->requests)->toBeEmpty();
    Queue::assertPushedOn(ProvisionStorefrontJob::QUEUE, RecordStorefrontRuntimeSnapshotJob::class, fn (RecordStorefrontRuntimeSnapshotJob $job): bool => $job->deploymentId === $deployment->id && ! $job->logs);

    new RecordStorefrontRuntimeSnapshotJob($deployment->id)->handle(resolve(RecordStorefrontRuntimeSnapshotAction::class));
    $requestCount = count($runtime->transport->requests);

    $widget->call('$refresh')
        ->assertSee(__('vendra-console::attributes.runtime_state_running'))
        ->assertSee('ghcr.io/misaf/vendra-storefront-florist@sha256:abc123');

    expect($runtime->transport->requests)->toHaveCount($requestCount);
});

it('degrades deployment inspection and actions when the runtime is unavailable', function (): void {
    $deployment = StorefrontDeployment::factory()->create([
        'status' => StorefrontDeploymentStatus::Ready,
        'slug' => 'unavailable-runtime',
    ]);
    bindFakeDockerEngine(fn ($request, bool $stream): StreamResponse|Response => $stream
        ? dockerStreamResponse('', 500)
        : dockerResponse(['message' => 'The fake runtime is configured as unreachable.'], 500));

    actAsOperationalConsoleUser();

    new RecordStorefrontRuntimeSnapshotJob($deployment->id)->handle(resolve(RecordStorefrontRuntimeSnapshotAction::class));

    livewire(ViewStorefrontDeployment::class, ['record' => $deployment->id])
        ->assertOk();

    livewire(StorefrontRuntimeObservation::class, ['record' => $deployment])
        ->assertOk()
        ->assertSee('The fake runtime is configured as unreachable.');

    Queue::fake();

    livewire(ListStorefrontDeployments::class)
        ->callAction(TestAction::make('reconcileDeployment')->table($deployment))
        ->assertNotified();

    Queue::assertPushed(ReconcileStorefrontJob::class);
});

it('shows the runtime and network health the storefront worker recorded', function (): void {
    fakeExistingStorefront();
    resolve(RecordStorefrontRuntimeHealthAction::class)->execute();

    actAsOperationalConsoleUser();

    livewire(ContainerRuntimeHealth::class)
        ->assertOk()
        ->assertSee('Docker')
        ->assertSee('traefik-public')
        ->assertSee(__('vendra-console::messages.network_available', ['driver' => 'bridge']));
});

it('never contacts the runtime from the dashboard', function (): void {
    $runtime = fakeExistingStorefront();
    resolve(RecordStorefrontRuntimeHealthAction::class)->execute();
    $requestsBeforeRender = count($runtime->transport->requests);

    actAsOperationalConsoleUser();

    livewire(ContainerRuntimeHealth::class)->assertOk();

    expect($runtime->transport->requests)->toHaveCount($requestsBeforeRender);
});

it('warns when the storefront worker has not recorded runtime health', function (): void {
    actAsOperationalConsoleUser();

    livewire(ContainerRuntimeHealth::class)
        ->assertOk()
        ->assertSee(__('vendra-console::messages.runtime_not_checked'));
});

it('warns when the recorded runtime health is stale', function (): void {
    fakeExistingStorefront();
    resolve(RecordStorefrontRuntimeHealthAction::class)->execute();

    $this->travel(StorefrontRuntimeHealthReport::STALE_AFTER_SECONDS + 60)->seconds();

    actAsOperationalConsoleUser();

    livewire(ContainerRuntimeHealth::class)
        ->assertOk()
        ->assertSee(__('vendra-console::messages.runtime_report_stale', ['time' => '6 minutes ago']));
});

it('links operational dashboard stats to resource filters', function (): void {
    actAsOperationalConsoleUser();

    $failedDeploymentsUrl = StorefrontDeploymentResource::getUrl('index', [
        'filters' => [
            'status' => ['value' => StorefrontDeploymentStatus::Failed->value],
        ],
    ]);
    $failedStoresUrl = StoreResource::getUrl('index', [
        'filters' => [
            'status' => ['values' => array_map(
                fn (StoreStatus $status): string => $status->value,
                StoreStatusCounts::NEEDING_ATTENTION,
            )],
        ],
    ]);

    Store::factory()->provisioningFailed()->active()->create();
    StorefrontDeployment::factory()->for(Store::factory()->active())->create(['status' => StorefrontDeploymentStatus::Failed]);

    livewire(NeedsAttention::class)
        ->assertOk()
        ->assertSeeHtml('href="'.e($failedDeploymentsUrl).'"')
        ->assertSeeHtml('href="'.e($failedStoresUrl).'"');
});

describe('store row storefront operations', function (): void {
    it('offers a retry on the store row only while its storefront has failed', function (): void {
        Queue::fake();
        $failedStore = Store::factory()->active()->create();
        $failed = StorefrontDeployment::factory()->for($failedStore)->create([
            'status' => StorefrontDeploymentStatus::Failed,
        ]);
        $readyStore = Store::factory()->active()->create();
        StorefrontDeployment::factory()->for($readyStore)->create([
            'status' => StorefrontDeploymentStatus::Ready,
        ]);

        actAsOperationalConsoleUser();

        livewire(ListStores::class)
            ->call('loadTable')
            ->assertActionHidden(TestAction::make('retryStorefront')->table($readyStore))
            ->assertActionVisible(TestAction::make('retryStorefront')->table($failedStore))
            ->callAction(TestAction::make('retryStorefront')->table($failedStore))
            ->assertNotified();

        Queue::assertPushed(
            ProvisionStorefrontJob::class,
            fn (ProvisionStorefrontJob $job): bool => $job->deploymentId === $failed->id,
        );
    });

    it('keeps independent storefront capability settings across forced replacements', function (): void {
        Queue::fake();
        $deployment = StorefrontDeployment::factory()->for(Store::factory()->active())->create([
            'status' => StorefrontDeploymentStatus::Ready,
            'slug' => 'acme-flowers',
            'domain' => 'acme.test',
        ]);
        $other = StorefrontDeployment::factory()->for(Store::factory()->active())->create();
        $otherConfiguration = $other->configuration;
        $runtime = fakeExistingStorefront();
        actAsOperationalConsoleUser();

        $action = TestAction::make('redeployStorefront')->table($deployment->store()->firstOrFail());
        $component = livewire(ListStores::class)->call('loadTable');
        $component->mountAction($action)
            ->assertSchemaStateSet(['storefront_journal_enabled' => false])
            ->fillForm(['storefront_journal_enabled' => true, 'storefront_ordering_enabled' => true, 'storefront_wishlist_enabled' => true])
            ->callMountedAction()
            ->assertNotified();

        $runDeployment = function () use ($deployment): void {
            $job = Queue::pushed(ProvisionStorefrontJob::class)->last();
            expect($job->deploymentId)->toBe($deployment->id)
                ->and($job->force)->toBeTrue();
            $job->handle(resolve(DeployStoreStorefrontAction::class));
            new UniqueLock(Cache::driver())->release($job);
        };
        $runDeployment();

        $component->mountAction($action)
            ->assertSchemaStateSet(['storefront_journal_enabled' => true, 'storefront_ordering_enabled' => true, 'storefront_order_history_enabled' => false, 'storefront_wishlist_enabled' => true])
            ->callMountedAction()
            ->assertNotified();
        $runDeployment();

        $component->mountAction($action)
            ->fillForm(['storefront_journal_enabled' => false, 'storefront_ordering_enabled' => false, 'storefront_order_history_enabled' => true])
            ->callMountedAction()
            ->assertNotified();
        Queue::assertPushed(ProvisionStorefrontJob::class, 3);
        $runDeployment();

        $journalEnvironment = collect($runtime->transport->requests)
            ->filter(fn (Request $request): bool => str_ends_with($request->path, '/containers/create'))
            ->map(fn (Request $request): string => collect(Arr::get($request->body, 'Env', []))
                ->first(fn (string $entry): bool => str_starts_with($entry, 'VF_JOURNAL_ENABLED=')))
            ->values()
            ->all();

        expect($journalEnvironment)->toBe(['VF_JOURNAL_ENABLED=1', 'VF_JOURNAL_ENABLED=1', 'VF_JOURNAL_ENABLED=0'])
            ->and($deployment->refresh()->configuration['journalEnabled'])->toBeFalse()
            ->and($deployment->configuration)->toMatchArray(['orderingEnabled' => false, 'orderHistoryEnabled' => true, 'wishlistEnabled' => true])
            ->and($other->refresh()->configuration)->toBe($otherConfiguration);
    });

    it('queues restart and reconcile of a store storefront on the storefront worker', function (): void {
        Queue::fake();
        $store = Store::factory()->active()->create();
        $deployment = StorefrontDeployment::factory()->for($store)->create([
            'status' => StorefrontDeploymentStatus::Ready,
            'slug' => 'store-row-operated',
        ]);
        $runtime = fakeExistingStorefront();

        actAsOperationalConsoleUser();

        livewire(ListStores::class)
            ->call('loadTable')
            ->callAction(TestAction::make('restartStorefront')->table($store))
            ->assertNotified()
            ->callAction(TestAction::make('reconcileStorefront')->table($store))
            ->assertNotified();

        Queue::assertPushed(RestartStorefrontJob::class, fn (RestartStorefrontJob $job): bool => $job->deploymentId === $deployment->id);
        Queue::assertPushed(ReconcileStorefrontJob::class, fn (ReconcileStorefrontJob $job): bool => $job->deploymentId === $deployment->id);
        expect($runtime->calls)->not->toContain('restart');
    });

    it('hides storefront run operations for a suspended store', function (): void {
        $store = Store::factory()->active()->suspended()->create();
        StorefrontDeployment::factory()->for($store)->create([
            'status' => StorefrontDeploymentStatus::Failed,
            'desired_state' => StorefrontDesiredState::Stopped,
        ]);

        actAsOperationalConsoleUser();

        livewire(ListStores::class)
            ->call('loadTable')
            ->assertActionHidden(TestAction::make('startStorefront')->table($store))
            ->assertActionHidden(TestAction::make('restartStorefront')->table($store))
            ->assertActionHidden(TestAction::make('redeployStorefront')->table($store))
            ->assertActionHidden(TestAction::make('retryStorefront')->table($store));
    });

    it('reads storefront logs from the store row', function (): void {
        $store = Store::factory()->active()->create();
        $deployment = StorefrontDeployment::factory()->for($store)->create([
            'status' => StorefrontDeploymentStatus::Ready,
            'slug' => 'store-row-logs',
        ]);
        fakeExistingStorefront(logs: "booted\n<script>alert(1)</script>\nserving");

        actAsOperationalConsoleUser();

        new RecordStorefrontRuntimeSnapshotJob($deployment->id, logs: true)->handle(resolve(RecordStorefrontRuntimeSnapshotAction::class));

        livewire(ListStores::class)
            ->call('loadTable')
            ->mountAction(TestAction::make('viewStorefrontLogs')->table($store))
            ->call('forceRender')
            ->assertSee('booted')
            ->assertSee('serving')
            ->assertSee('<script>alert(1)</script>')
            ->assertDontSee('<script>alert(1)</script>', escape: false);
    });

    it('links the store row to its latest deployment record', function (): void {
        $store = Store::factory()->active()->create();
        $deployment = StorefrontDeployment::factory()->for($store)->create(['status' => StorefrontDeploymentStatus::Ready]);

        actAsOperationalConsoleUser();

        livewire(ListStores::class)
            ->call('loadTable')
            ->assertActionHasUrl(
                TestAction::make('viewDeployment')->table($store),
                StorefrontDeploymentResource::getUrl('view', ['record' => $deployment]),
            );
    });
});
