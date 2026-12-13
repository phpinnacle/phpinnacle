<?php

use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Resources\Resource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use PHPinnacle\Cerber\CerberPlugin;
use PHPinnacle\Cerber\Cerberus;
use PHPinnacle\Cerber\Models\Tenant;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function () {
    $this->scopedModels = Cerberus::$scoped;
    $this->resourcesScopedToTenant = Resource::isScopedToTenant();
    Cerberus::$scoped = [];
    Cerberus::registerToScope(TenantScopeRecord::class);

    Schema::create('tenant_scope_records', function (Blueprint $table) {
        $table->id();
        $table->uuid('tenant_id')->nullable();
    });

    Schema::create('tenant_scope_joined_records', function (Blueprint $table) {
        $table->id();
        $table->unsignedBigInteger('record_id');
        $table->uuid('tenant_id')->nullable();
    });

    Schema::create('tenant_scope_unscoped_records', function (Blueprint $table) {
        $table->id();
    });
});

afterEach(function () {
    Filament::setTenant(null, isQuiet: true);
    Context::flush();
    Model::clearBootedModels();
    Cerberus::$scoped = $this->scopedModels;
    Resource::scopeToTenant($this->resourcesScopedToTenant);
});

it('registers one creating listener across repeated panel registrations and preserves other listeners', function () {
    $calls = 0;
    TenantScopeRecord::creating(function () use (&$calls) {
        $calls++;
    });
    $plugin = CerberPlugin::make()->tenancy();
    $plugin->register(Panel::make()->id('first'));
    $event = 'eloquent.creating: ' . TenantScopeRecord::class;
    $listenerCount = count(Event::getRawListeners()[$event]);

    $plugin->register(Panel::make()->id('second'));
    $plugin->register(Panel::make()->id('first'));

    expect(count(Event::getRawListeners()[$event]))
        ->toBe($listenerCount)
        ->and(TenantScopeRecord::hasGlobalScope(Cerberus::TENANT_SCOPE))
        ->toBeTrue();
    TenantScopeRecord::query()->create();
    expect($calls)->toBe(1);
});

it('prefers the tenant context over the panel tenant and restores it after scoped callbacks', function () {
    Cerberus::registerScoped();
    $first = new Tenant;
    $first->id = '00000000-0000-0000-0000-000000000001';
    $second = new Tenant;
    $second->id = '00000000-0000-0000-0000-000000000002';

    $firstRecord = TenantScopeRecord::query()->create(['tenant_id' => $first->id]);
    $secondRecord = TenantScopeRecord::query()->create(['tenant_id' => $second->id]);

    Filament::setTenant($second, isQuiet: true);
    Cerberus::useTenant($first);

    expect(TenantScopeRecord::query()->pluck('id')->all())
        ->toBe([$firstRecord->id])
        ->and(Cerberus::withTenant($second, fn () => TenantScopeRecord::query()->pluck('id')->all()))
        ->toBe([$secondRecord->id])
        ->and(Cerberus::withTenant($second, fn () => TenantScopeRecord::query()->create()->tenant_id))
        ->toBe($second->id)
        ->and(Cerberus::tenant())
        ->toBe($first->id);
});

it('resolves the tenant when creating a record and preserves explicit assignments', function () {
    Cerberus::registerScoped();
    $first = new Tenant;
    $first->id = '00000000-0000-0000-0000-000000000001';
    $second = new Tenant;
    $second->id = '00000000-0000-0000-0000-000000000002';

    Filament::setTenant($first, isQuiet: true);
    expect(TenantScopeRecord::query()->create()->tenant_id)->toBe($first->id);

    Filament::setTenant($second, isQuiet: true);
    Cerberus::registerScoped();
    expect(TenantScopeRecord::query()->create()->tenant_id)
        ->toBe($second->id)
        ->and(TenantScopeRecord::query()->create(['tenant_id' => $first->id])->tenant_id)
        ->toBe($first->id);

    Filament::setTenant(null, isQuiet: true);
    $record = TenantScopeRecord::query()->create();
    expect($record->tenant_id)
        ->toBe(Tenant::DEFAULT)
        ->and($record->tenant()->getRelated())
        ->toBeInstanceOf(Tenant::class);
});

it('registers models added after the first boot', function () {
    Cerberus::registerScoped();
    Cerberus::registerToScope(LateTenantScopeRecord::class);
    Cerberus::registerScoped();

    expect(LateTenantScopeRecord::query()->create()->tenant_id)
        ->toBe(Tenant::DEFAULT)
        ->and(count(Event::getRawListeners()['eloquent.creating: ' . TenantScopeRecord::class]))
        ->toBe(1);
});

it('registers again when model event listeners have been cleared', function () {
    Cerberus::registerScoped();
    TenantScopeRecord::flushEventListeners();
    Cerberus::registerScoped();

    expect(TenantScopeRecord::query()->create()->tenant_id)->toBe(Tenant::DEFAULT);
});

it('filters scoped queries by active tenant and reflects tenant switches', function () {
    Cerberus::registerScoped();
    $first = new Tenant;
    $first->id = '00000000-0000-0000-0000-000000000001';
    $second = new Tenant;
    $second->id = '00000000-0000-0000-0000-000000000002';

    $defaultRecord = TenantScopeRecord::query()->create(['tenant_id' => Tenant::DEFAULT]);
    $firstRecord = TenantScopeRecord::query()->create(['tenant_id' => $first->id]);
    $secondRecord = TenantScopeRecord::query()->create(['tenant_id' => $second->id]);

    expect(TenantScopeRecord::query()->pluck('id')->all())
        ->toBe([$defaultRecord->id])
        ->and(TenantScopeRecord::query()->find($firstRecord->id))
        ->toBeNull();

    Filament::setTenant($first, isQuiet: true);
    expect(TenantScopeRecord::query()->pluck('id')->all())
        ->toBe([$firstRecord->id])
        ->and(TenantScopeRecord::query()->find($secondRecord->id))
        ->toBeNull();

    Filament::setTenant($second, isQuiet: true);
    expect(TenantScopeRecord::query()->pluck('id')->all())
        ->toBe([$secondRecord->id])
        ->and(TenantScopeRecord::query()->withoutGlobalScope(Cerberus::TENANT_SCOPE)->count())
        ->toBe(3);
});

it('qualifies tenant_id column on joined queries', function () {
    Cerberus::registerScoped();
    $first = new Tenant;
    $first->id = '00000000-0000-0000-0000-000000000001';
    $second = new Tenant;
    $second->id = '00000000-0000-0000-0000-000000000002';

    $firstRecord = TenantScopeRecord::query()->create(['tenant_id' => $first->id]);
    $secondRecord = TenantScopeRecord::query()->create(['tenant_id' => $second->id]);

    TenantScopeJoinedRecord::query()->create(['record_id' => $firstRecord->id, 'tenant_id' => $first->id]);
    TenantScopeJoinedRecord::query()->create(['record_id' => $secondRecord->id, 'tenant_id' => $second->id]);

    Filament::setTenant($first, isQuiet: true);
    $ids = TenantScopeRecord::query()
        ->join('tenant_scope_joined_records', 'tenant_scope_joined_records.record_id', '=', 'tenant_scope_records.id')
        ->pluck('tenant_scope_records.id')
        ->all();

    expect($ids)->toBe([$firstRecord->id]);
});

it('disables filament resource tenancy before panel boot so unscoped resources remain unaffected', function () {
    $tenant = new Tenant;
    $tenant->id = '00000000-0000-0000-0000-000000000001';

    $panel = Panel::make()
        ->id('admin')
        ->resources([TenantScopeUnscopedResource::class])
        ->plugin(CerberPlugin::make()->withoutResources()->tenancy());

    $panel->boot();
    $panel->boot();

    Filament::setCurrentPanel($panel);
    Filament::setTenant($tenant, isQuiet: true);

    expect(TenantScopeRecord::hasGlobalScope(Cerberus::TENANT_SCOPE))
        ->toBeTrue()
        ->and(TenantScopeUnscopedRecord::hasGlobalScope($panel->getTenancyScopeName()))
        ->toBeFalse()
        ->and(TenantScopeUnscopedRecord::query()->create()->exists)
        ->toBeTrue()
        ->and(TenantScopeUnscopedRecord::query()->count())
        ->toBe(1);
});

class TenantScopeRecord extends Model
{
    public $timestamps = false;

    protected $table = 'tenant_scope_records';

    protected $guarded = [];
}

class LateTenantScopeRecord extends TenantScopeRecord {}

class TenantScopeJoinedRecord extends Model
{
    public $timestamps = false;

    protected $table = 'tenant_scope_joined_records';

    protected $guarded = [];
}

class TenantScopeUnscopedRecord extends Model
{
    public $timestamps = false;

    protected $table = 'tenant_scope_unscoped_records';

    protected $guarded = [];
}

class TenantScopeUnscopedResource extends Resource
{
    protected static ?string $model = TenantScopeUnscopedRecord::class;
}
