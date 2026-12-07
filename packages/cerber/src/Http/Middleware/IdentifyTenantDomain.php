<?php

namespace PHPinnacle\Cerber\Http\Middleware;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use PHPinnacle\Cerber\Cerberus;
use PHPinnacle\Cerber\Models\Tenant;
use Symfony\Component\HttpFoundation\Response;

class IdentifyTenantDomain
{
    public function handle(Request $request, Closure $next): Response
    {
        if (($tenant = Tenant::resolve(Filament::getCurrentOrDefaultPanel())) !== null) {
            Cerberus::useTenant($tenant);
        }

        return $next($request);
    }
}
