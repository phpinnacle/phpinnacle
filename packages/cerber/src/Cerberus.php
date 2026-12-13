<?php

namespace PHPinnacle\Cerber;

use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Resources\Resource;
use Filament\Widgets\WidgetConfiguration;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use InvalidArgumentException;
use PHPinnacle\Cerber\Contracts\HasCustomPermissions;
use PHPinnacle\Cerber\Enums\TenantStatus;
use PHPinnacle\Cerber\Models\Invitation;
use PHPinnacle\Cerber\Models\Provider;
use PHPinnacle\Cerber\Models\Role;
use PHPinnacle\Cerber\Models\Tenant;

class Cerberus
{
    public const string TENANT_SCOPE = 'cerber_tenant';

    public const string TENANT_CONTEXT = 'cerber_tenant';

    private const array PREFIXES = [
        'create',
        'update',
        'view',
        'view_any',
        'delete',
        'delete_any',
    ];

    /**
     * @var array<class-string<Model>, class-string<Model>>
     */
    public static array $scoped = [
        Role::class => Role::class,
        Invitation::class => Invitation::class,
        Provider::class => Provider::class,
    ];

    /**
     * @var array<string, array<string, array<string, string>>>
     */
    public static array $permissions = [];

    public static function tenant(): string
    {
        return Context::getHidden(self::TENANT_CONTEXT) ?? Filament::getTenant()?->getKey() ?? Tenant::DEFAULT;
    }

    public static function tenancy(): bool
    {
        return Role::hasGlobalScope(self::TENANT_SCOPE);
    }

    public static function url(string $url): string
    {
        if (!str_contains($url, '{tenant:domain}')) {
            return $url;
        }

        $id = self::tenant();
        $tenant = Filament::getTenant();
        $domain =
            $tenant instanceof Tenant && $tenant->getKey() === $id
                ? $tenant->domain
                : Tenant::query()->findOrFail($id)->domain;

        return str_replace('{tenant:domain}', $domain, $url);
    }

    public static function useTenant(Tenant $tenant): void
    {
        Context::addHidden(self::TENANT_CONTEXT, $tenant->getKey());
        Filament::setTenant($tenant, isQuiet: true);
    }

    public static function restoreTenant(): void
    {
        $tenant = Context::getHidden(self::TENANT_CONTEXT);

        if ($tenant !== null) {
            Filament::setTenant(
                Tenant::query()->where('status', TenantStatus::Active)->findOrFail($tenant),
                isQuiet: true,
            );
        }
    }

    public static function useConsoleTenant(?string $domain): void
    {
        if ($domain !== null && self::tenancy() && !Context::hasHidden(self::TENANT_CONTEXT)) {
            self::useTenant(Tenant::active($domain));
        }
    }

    /**
     * @template TReturn
     * @param callable(): TReturn $callback
     * @return TReturn
     */
    public static function withTenant(Tenant $tenant, callable $callback): mixed
    {
        $previous = Filament::getTenant();

        Filament::setTenant($tenant, isQuiet: true);

        try {
            return Context::scope($callback, hidden: [self::TENANT_CONTEXT => $tenant->getKey()]);
        } finally {
            Filament::setTenant($previous, isQuiet: true);
        }
    }

    /**
     * @param callable(?Tenant): mixed $callback
     */
    public static function forEachTenant(callable $callback): void
    {
        if (!self::tenancy()) {
            $callback(null);

            return;
        }

        Tenant::query()
            ->where('status', TenantStatus::Active)
            ->each(fn (Tenant $tenant) => self::withTenant($tenant, fn () => $callback($tenant)));
    }

    /**
     * @param array<string, string> $permissions
     */
    public static function guard(string $group, string $section, array $permissions): void
    {
        self::$permissions[$group][$section] = $permissions;
    }

    public static function registerToScope(string ...$models): void
    {
        foreach ($models as $model) {
            if (!is_a($model, Model::class, true)) {
                throw new InvalidArgumentException(sprintf('Model %s must be an instance of %s', $model, Model::class));
            }

            self::$scoped[$model] = $model;
        }
    }

    public static function registerScoped(): void
    {
        $listener = [self::class, 'assignTenant'];

        /** @var class-string<Model> $model */
        foreach (self::$scoped as $model) {
            $listeners = Event::getRawListeners()['eloquent.creating: ' . $model] ?? [];

            if (!in_array($listener, $listeners, true)) {
                $model::creating($listener);
            }

            if (!$model::hasGlobalScope(self::TENANT_SCOPE)) {
                $model::addGlobalScope(
                    self::TENANT_SCOPE,
                    fn (Builder $query) => $query->where($query->qualifyColumn('tenant_id'), self::tenant()),
                );
            }

            $model::resolveRelationUsing('tenant', fn (Model $record) => $record->belongsTo(
                Tenant::class,
                'tenant_id',
            ));
        }
    }

    public static function assignTenant(Model $record): void
    {
        if ($record->getAttribute('tenant_id') === null) {
            $record->setAttribute('tenant_id', self::tenant());
        }
    }

    /**
     * @return array<int, string>
     */
    public static function getGuards(): array
    {
        $result = [];

        foreach (self::$permissions as $sections) {
            foreach ($sections as $permissions) {
                $result = [
                    ...$result,
                    ...array_keys($permissions),
                ];
            }
        }

        return array_unique($result);
    }

    /**
     * @return array<int, class-string<\Filament\Pages\Page>>
     */
    public static function getPages(?Panel $panel = null): array
    {
        $panel ??= Filament::getCurrentPanel();

        return array_diff($panel?->getPages() ?? [], config('phpinnacle-cerber.exclude.pages', []));
    }

    /**
     * @return array<int, class-string<\Filament\Widgets\Widget>>
     */
    public static function getWidgets(?Panel $panel = null): array
    {
        $panel ??= Filament::getCurrentPanel();

        $widgets = array_map(
            fn (string|WidgetConfiguration $v) => $v instanceof WidgetConfiguration ? $v->widget : $v,
            $panel?->getWidgets() ?? [],
        );

        return array_diff($widgets, config('phpinnacle-cerber.exclude.widgets', []));
    }

    /**
     * @return ($flatten is true ? list<string> : array<class-string<Resource>, array<array-key, string>>)
     */
    public static function getPermissions(?Panel $panel = null, bool $flatten = false): array
    {
        $panel ??= Filament::getCurrentPanel();
        /** @var array<class-string<Resource>> $resources */
        $resources = array_diff($panel?->getResources() ?? [], config('phpinnacle-cerber.exclude.resources', []));
        $resources = array_filter($resources, fn (string $r) => !$r::shouldSkipAuthorization());
        $permissions = [];

        usort($resources, fn ($a, $b) => $a::getNavigationSort() <=> $b::getNavigationSort());

        foreach ($resources as $resource) {
            $permissions[$resource] = self::getResourcePermissions($resource);
        }

        return $flatten ? Arr::flatten($permissions) : $permissions;
    }

    /**
     * @param class-string<Resource> $resource
     * @return array<array-key, string>
     */
    private static function getResourcePermissions(string $resource): array
    {
        $config = config('phpinnacle-cerber.permissions');
        $prefix = str($resource::getModel())->afterLast('\\')->snake();
        $permissions = is_a($resource, HasCustomPermissions::class, true)
            ? $resource::getPermissions()
            : $config[$resource] ?? self::PREFIXES;

        return array_map(fn (string $p) => sprintf('%s_%s', $p, $prefix), $permissions);
    }
}
