<?php

use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;
use PHPinnacle\Cerber\CerberPlugin;
use PHPinnacle\Cerber\Cerberus;
use PHPinnacle\Cerber\Enums\TenantStatus;
use PHPinnacle\Cerber\Models\Tenant;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');
    $this->artisan('migrate')->assertSuccessful();

    config(['app.url' => 'http://example.test']);
    $this->scopedModels = Cerberus::$scoped;

    app(PanelRegistry::class)->register(
        Panel::make()
            ->id('admin')
            ->default()
            ->plugin(CerberPlugin::make()->withoutResources()->tenancy()),
    );

    Route::get('/tenant-probe', Cerberus::tenant(...));
    Route::middleware('api')->get('/api/tenant-probe', Cerberus::tenant(...));
});

afterEach(function () {
    Model::clearBootedModels();
    Cerberus::$scoped = $this->scopedModels;
});

function reset_process_state(): void
{
    app()->forgetScopedInstances();
    Facade::clearResolvedInstances();
}

it('uses the tenant of the requested subdomain', function () {
    $tenant = Tenant::locate('pet-shop');

    $this->get('http://pet-shop.example.test/tenant-probe')->assertOk()->assertContent($tenant->id);
});

it('keeps the default tenant outside tenant subdomains', function () {
    $this->get('http://example.test/tenant-probe')->assertOk()->assertContent(Tenant::DEFAULT);
});

it('uses the tenant of the requested subdomain on api routes', function () {
    $tenant = Tenant::locate('pet-shop');

    $this->get('http://pet-shop.example.test/api/tenant-probe')->assertOk()->assertContent($tenant->id);
    reset_process_state();
    $this->get('http://example.test/api/tenant-probe')->assertOk()->assertContent(Tenant::DEFAULT);
    reset_process_state();
    $this->get('http://missing.example.test/api/tenant-probe')->assertNotFound();
});

it('rejects unknown subdomains', function () {
    $this->get('http://missing.example.test/tenant-probe')->assertNotFound();
});

it('serves consecutive requests of different tenants without carrying the tenant over', function () {
    $first = Tenant::locate('pet-shop');
    $second = Tenant::locate('vet-clinic');
    $requests = [
        ['http://pet-shop.example.test/tenant-probe', $first->id],
        ['http://vet-clinic.example.test/tenant-probe', $second->id],
        ['http://example.test/tenant-probe', Tenant::DEFAULT],
        ['http://pet-shop.example.test/tenant-probe', $first->id],
    ];

    foreach ($requests as [$url, $expected]) {
        reset_process_state();

        $this->get($url)->assertOk()->assertContent($expected);
    }
});

it('does not keep the tenant after a rejected request', function () {
    $tenant = Tenant::locate('pet-shop');

    $this->get('http://pet-shop.example.test/tenant-probe')->assertOk()->assertContent($tenant->id);
    reset_process_state();
    $this->get('http://missing.example.test/tenant-probe')->assertNotFound();
    reset_process_state();

    $this->get('http://example.test/tenant-probe')->assertOk()->assertContent(Tenant::DEFAULT);
});

it('rejects blocked tenants', function () {
    Tenant::locate('closed')->update(['status' => TenantStatus::Blocked]);

    $this->get('http://closed.example.test/tenant-probe')->assertNotFound();
});
