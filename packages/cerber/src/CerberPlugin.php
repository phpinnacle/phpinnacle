<?php

namespace PHPinnacle\Cerber;

use Closure;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Email\EmailAuthentication;
use Filament\Auth\Pages\Login as LoginPage;
use Filament\Contracts\Plugin;
use Filament\Facades\Filament;
use Filament\Panel;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Concerns\EvaluatesClosures;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use Lab404\Impersonate\Services\ImpersonateManager;
use Livewire\Component;
use PHPinnacle\Cerber\Contracts\SocialAccountContext;
use PHPinnacle\Cerber\Models\Provider;
use PHPinnacle\Cerber\Models\Tenant;
use PHPinnacle\Cerber\Services\DeveloperLogin;
use PHPinnacle\Cerber\Services\ProviderRegistry;
use PHPinnacle\Cerber\Services\SocialAccountContextRepository;

class CerberPlugin implements Plugin
{
    use EvaluatesClosures;

    public const string ID = 'phpinnacle/cerber';

    private bool $tenancy = false;

    private ?string $socialAccountContext = null;

    /**
     * @var array<string, string>
     */
    private array $developers = [];

    /**
     * @var list<class-string<Resource>>
     */
    private array $disabled = [];

    private ?Closure $modifyProfileForm = null;

    public static function make(): static
    {
        return app(static::class);
    }

    public static function get(): static
    {
        /** @var static */
        return filament(app(static::class)->getId());
    }

    public function getId(): string
    {
        return self::ID;
    }

    public function socialAccountContext(string $name): static
    {
        $this->socialAccountContext = $name;

        return $this;
    }

    public function getSocialAccountContext(): ?SocialAccountContext
    {
        return $this->socialAccountContext === null
            ? null
            : app(SocialAccountContextRepository::class)->get($this->socialAccountContext);
    }

    public function tenancy(bool $value = true): static
    {
        $this->tenancy = $value;

        return $this;
    }

    /**
     * @param array<array-key, string> $developers
     */
    public function developers(array $developers): static
    {
        $this->developers = array_is_list($developers) ? array_combine($developers, $developers) : $developers;

        return $this;
    }

    /**
     * @return array<string, string>
     */
    public function getDevelopers(): array
    {
        return $this->developers;
    }

    public function withoutProviders(): static
    {
        $this->disabled[] = Resources\Providers\ProviderResource::class;

        return $this;
    }

    public function withoutRoles(): static
    {
        $this->disabled[] = Resources\Roles\RoleResource::class;

        return $this;
    }

    public function withoutUsers(): static
    {
        $this->disabled[] = Resources\Users\UserResource::class;

        return $this;
    }

    public function withoutResources(): static
    {
        $this->disabled = [
            Resources\Providers\ProviderResource::class,
            Resources\Roles\RoleResource::class,
            Resources\Users\UserResource::class,
        ];

        return $this;
    }

    public function modifyProfileForm(Closure $callback): static
    {
        $this->modifyProfileForm = $callback;

        return $this;
    }

    public function scopes(string ...$models): static
    {
        Cerberus::registerToScope(...$models);

        return $this;
    }

    /**
     * @param array<string, array<string, string>|string> $permissions
     */
    public function guards(string $group, array $permissions): static
    {
        foreach ($permissions as $section => $items) {
            Cerberus::guard($group, $section, (array) $items);
        }

        return $this;
    }

    public function auth(string $credentials, Panel $panel, ?Model $tenant): bool
    {
        return app(DeveloperLogin::class)->attempt($credentials, $panel, $tenant, $this->developers);
    }

    public function doModifyProfileForm(Schema $schema, Pages\EditProfile $page): Schema
    {
        return (
            $this->modifyProfileForm !== null
                ? $this->evaluate(
                    $this->modifyProfileForm,
                    [
                        'schema' => $schema,
                        'page' => $page,
                    ],
                    [
                        Schema::class => $schema,
                        Pages\EditProfile::class => $page,
                    ],
                )
                : $schema->components([
                    $page->getProfileContentComponent(),
                    $page->getPasswordContentComponent(),
                ])
        );
    }

    public function register(Panel $panel): void
    {
        /** @var array<class-string> $resources */
        $resources = array_diff(
            [
                Resources\Providers\ProviderResource::class,
                Resources\Roles\RoleResource::class,
                Resources\Users\UserResource::class,
            ],
            $this->disabled,
        );

        $panel
            ->login()
            ->passwordReset()
            ->resources($resources)
            ->pages([
                Pages\EditProfile::class,
            ])
            ->userMenuItems([
                'profile' => fn () => Action::make('profile')
                    ->label(__('phpinnacle-cerber::actions.profile.label'))
                    ->icon('phosphor-user-circle')
                    ->url(Pages\EditProfile::getUrl()),
                'logout' => fn (ImpersonateManager $manager) => Action::make('logout')
                    ->label(__('phpinnacle-cerber::actions.logout.label'))
                    ->icon($manager->isImpersonating() ? 'phosphor-user-switch' : 'phosphor-sign-out')
                    ->action(
                        $manager->isImpersonating()
                            ? function (Component $livewire) use ($manager, $panel) {
                                app(\PHPinnacle\Cerber\Services\ImpersonationSession::class)->leave($manager);

                                $livewire->redirect(session()->pull('impersonate.back_to', $panel->getUrl()));
                            } : null,
                    )
                    ->url(!$manager->isImpersonating() ? $panel->getLogoutUrl() : null)
                    ->postToUrl(),
            ])
            ->multiFactorAuthentication([
                AppAuthentication::make()->recoverable(),
                EmailAuthentication::make(),
            ]);

        $this->registerDeveloperLogin($panel);
        $this->registerSocialLogin($panel);
        $panel->routes(
            fn () => Route::get('/logins/{login}/verify', Http\Controllers\VerifyLoginController::class)
                ->middleware(['signed', 'throttle:6,1'])->name('cerber.logins.verify'),
        );

        if ($this->tenancy) {
            Resource::scopeToTenant(false);

            $panel
                ->tenant(Tenant::class, slugAttribute: 'domain')
                ->tenantDomain(sprintf('{tenant:domain}.%s', parse_url(config('app.url'), PHP_URL_HOST)));
        }
    }

    public function boot(Panel $panel): void
    {
        if ($this->tenancy) {
            Cerberus::registerScoped();
        }
    }

    protected function providersHook(Panel $panel, ProviderRegistry $registry): string
    {
        $tenant = null;

        if ($this->tenancy) {
            $activeTenant = Filament::getTenant();
            $tenant = $activeTenant instanceof Tenant ? $activeTenant : Tenant::resolve($panel);
        }

        $providers = Provider::valid($this->getSocialAccountContext(), $tenant)->map(function (Provider $provider) use (
            $panel,
            $registry,
        ) {
            $type = $registry->get($provider->type);
            $redirectUrl = $panel->route('auth.redirect', ['provider' => $provider->getKey()]);

            return (
                $type !== null
                    ? (object) [
                        'label' => $provider->getLabel(),
                        'color' => $type->getColor(),
                        'icon' => $type->getIcon(),
                        'url' => $redirectUrl,
                    ]
                    : null
            );
        })->filter();

        return $providers->isNotEmpty()
            ? view('phpinnacle-cerber::login.oauth', ['providers' => $providers])->render()
            : '';
    }

    private function registerDeveloperLogin(Panel $panel): void
    {
        if ($this->developers === [] || app()->isProduction()) {
            return;
        }

        $panel->renderHook(
            PanelsRenderHook::AUTH_LOGIN_FORM_AFTER,
            fn () => $this->developersHook($panel),
            scopes: LoginPage::class,
        );
        $panel->routes(fn () => [
            Route::post('/developer-auth', Http\Controllers\LoginController::class)
                ->name('cerber-developer-auth'),
        ]);
    }

    private function registerSocialLogin(Panel $panel): void
    {
        if ($this->socialAccountContext === null) {
            return;
        }

        $panel->authGuard($this->getSocialAccountContext()->guard());
        $panel->renderHook(
            PanelsRenderHook::AUTH_LOGIN_FORM_AFTER,
            fn (ProviderRegistry $registry) => $this->providersHook($panel, $registry),
        );
        $panel->routes(fn () => [
            Route::get('/auth/{provider}/redirect', Http\Controllers\OAuth\RedirectController::class)
                ->name('auth.redirect'),
            Route::get('/auth/{provider}/callback', Http\Controllers\OAuth\CallbackController::class)
                ->name('auth.callback'),
            Route::get('/auth/{provider}/test', Http\Controllers\OAuth\TestController::class)
                ->name('auth.test'),
        ]);
        $panel->authenticatedRoutes(fn () => [
            Route::get('/auth/{provider}/link', Http\Controllers\OAuth\LinkController::class)
                ->name('auth.link'),
        ]);
    }

    private function developersHook(Panel $panel): View
    {
        return view('phpinnacle-cerber::login.developers', [
            'users' => $this->developers,
            'panel' => $panel->getId(),
            'route' => $panel->route('cerber-developer-auth'),
        ]);
    }
}
