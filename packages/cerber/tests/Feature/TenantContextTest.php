<?php

use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Resources\Resource;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Context;
use PHPinnacle\Cerber\CerberPlugin;
use PHPinnacle\Cerber\Cerberus;
use PHPinnacle\Cerber\Enums\TenantStatus;
use PHPinnacle\Cerber\Models\Tenant;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');
    $this->artisan('migrate')->assertSuccessful();

    $this->scopedModels = Cerberus::$scoped;
    $this->resourcesScopedToTenant = Resource::isScopedToTenant();
    TenantContextJob::$seen = [];
});

afterEach(function () {
    Filament::setTenant(null, isQuiet: true);
    Context::flush();
    Model::clearBootedModels();
    Cerberus::$scoped = $this->scopedModels;
    Resource::scopeToTenant($this->resourcesScopedToTenant);
});

it('runs the callback once without a tenant when tenancy is disabled', function () {
    Tenant::locate('first');
    $seen = [];

    Cerberus::forEachTenant(function (?Tenant $tenant) use (&$seen) {
        $seen[] = [$tenant, Cerberus::tenant()];
    });

    expect($seen)->toBe([[null, Tenant::DEFAULT]]);
});

it('runs the callback for every active tenant with the tenant context set', function () {
    CerberPlugin::make()->withoutResources()->tenancy()->register(Panel::make()->id('admin'));
    $first = Tenant::locate('first');
    $second = Tenant::locate('second');
    Tenant::locate('closed')->update(['status' => TenantStatus::Blocked]);
    $seen = [];

    Cerberus::forEachTenant(function (Tenant $tenant) use (&$seen) {
        $seen[$tenant->domain] = [Cerberus::tenant(), Filament::getTenant()?->getKey()];
    });

    expect($seen)
        ->toBe([
            'first' => [$first->id, $first->id],
            'second' => [$second->id, $second->id],
        ])
        ->and(Cerberus::tenant())
        ->toBe(Tenant::DEFAULT)
        ->and(Filament::getTenant())
        ->toBeNull();
});

it('leaves no tenant behind when the callback fails', function () {
    CerberPlugin::make()->withoutResources()->tenancy()->register(Panel::make()->id('admin'));
    Tenant::locate('first');

    expect(fn () => Cerberus::forEachTenant(fn () => throw new RuntimeException('failed')))
        ->toThrow(RuntimeException::class)
        ->and(Cerberus::tenant())
        ->toBe(Tenant::DEFAULT)
        ->and(Filament::getTenant())
        ->toBeNull();
});

it('carries the tenant to queued jobs', function () {
    $tenant = Tenant::locate('first');

    Cerberus::withTenant($tenant, function () {
        dispatch(new TenantContextJob)->onConnection('sync');
    });

    expect(TenantContextJob::$seen)->toBe([[$tenant->id, $tenant->id]]);
});

it('restores the panel tenant from the context when a job starts', function () {
    $tenant = Tenant::locate('first');
    Context::addHidden(Cerberus::TENANT_CONTEXT, $tenant->id);

    Cerberus::restoreTenant();

    expect(Filament::getTenant()?->getKey())->toBe($tenant->id);
});

it('refuses to run jobs of a blocked tenant', function () {
    $tenant = Tenant::locate('closed');
    $tenant->update(['status' => TenantStatus::Blocked]);
    Context::addHidden(Cerberus::TENANT_CONTEXT, $tenant->id);

    expect(Cerberus::restoreTenant(...))->toThrow(ModelNotFoundException::class);
});

it('runs console commands in the requested tenant', function () {
    CerberPlugin::make()->withoutResources()->tenancy()->register(Panel::make()->id('admin'));
    $tenant = Tenant::locate('first');

    Cerberus::useConsoleTenant('first');

    expect(Cerberus::tenant())
        ->toBe($tenant->id)
        ->and(Filament::getTenant()?->getKey())
        ->toBe($tenant->id);
});

it('keeps the active tenant for commands called inside it', function () {
    CerberPlugin::make()->withoutResources()->tenancy()->register(Panel::make()->id('admin'));
    Tenant::locate('first');
    $second = Tenant::locate('second');

    $seen = Cerberus::withTenant($second, function () {
        Cerberus::useConsoleTenant('first');

        return Cerberus::tenant();
    });

    expect($seen)->toBe($second->id);
});

it('refuses to run console commands in a blocked or unknown tenant', function (string $domain) {
    CerberPlugin::make()->withoutResources()->tenancy()->register(Panel::make()->id('admin'));
    Tenant::locate('closed')->update(['status' => TenantStatus::Blocked]);

    expect(fn () => Cerberus::useConsoleTenant($domain))->toThrow(ModelNotFoundException::class);
})->with(['closed', 'missing']);

it('keeps the default tenant for console commands without a requested tenant', function () {
    CerberPlugin::make()->withoutResources()->tenancy()->register(Panel::make()->id('admin'));
    Tenant::locate('first');

    Cerberus::useConsoleTenant(null);

    expect(Cerberus::tenant())->toBe(Tenant::DEFAULT);
});

class TenantContextJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    /** @var list<array{string, string|null}> */
    public static array $seen = [];

    public function handle(): void
    {
        self::$seen[] = [Cerberus::tenant(), Filament::getTenant()?->getKey()];
    }
}
