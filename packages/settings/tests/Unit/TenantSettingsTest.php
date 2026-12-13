<?php

use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use PHPinnacle\Settings\Services\SettingsStorage;
use PHPinnacle\Settings\SettingsServiceProvider;
use Tests\TestCase;

uses(TestCase::class);

class TenantSettingsUser extends Model {}

class TenantSettingsTenant extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';
}

class TenantSettingsSection
{
    public ?string $name = null;
}

function tenant_settings_tenant(string $id): TenantSettingsTenant
{
    $tenant = new TenantSettingsTenant;
    $tenant->id = $id;

    return $tenant;
}

beforeEach(function () {
    config()->set('phpinnacle-settings.user.model', TenantSettingsUser::class);
    config()->set('phpinnacle-settings.definitions', [TenantSettingsSection::class]);
    Schema::create('tenant_settings_users', function (Blueprint $table) {
        $table->id();
    });
    (require __DIR__ . '/../../database/migrations/create_settings_table.php')->up();
    new SettingsServiceProvider(app())->packageRegistered();
});

it('fills a definition for the tenant that is current when it is resolved', function () {
    $first = tenant_settings_tenant('01a22ba0-0000-7000-8000-000000000001');
    $second = tenant_settings_tenant('01a22ba0-0000-7000-8000-000000000002');
    $storage = app(SettingsStorage::class);

    Filament::setTenant($first, isQuiet: true);
    $storage->save(TenantSettingsSection::class, ['name' => 'first']);
    Filament::setTenant($second, isQuiet: true);
    $storage->save(TenantSettingsSection::class, ['name' => 'second']);

    Filament::setTenant($first, isQuiet: true);
    $resolvedForFirst = app(TenantSettingsSection::class)->name;
    Filament::setTenant($second, isQuiet: true);
    $resolvedForSecond = app(TenantSettingsSection::class)->name;

    expect($resolvedForFirst)
        ->toBe('first')
        ->and($resolvedForSecond)
        ->toBe('second');
});

it('reads values saved by another process in a new scope', function () {
    app(SettingsStorage::class)->save(TenantSettingsSection::class, ['name' => 'stale']);
    new SettingsStorage()->save(TenantSettingsSection::class, ['name' => 'fresh']);

    app()->forgetScopedInstances();

    expect(app(TenantSettingsSection::class)->name)->toBe('fresh');
});
