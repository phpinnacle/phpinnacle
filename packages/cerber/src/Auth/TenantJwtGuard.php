<?php

namespace PHPinnacle\Cerber\Auth;

use Illuminate\Support\Arr;
use PHPinnacle\Cerber\Cerberus;
use PHPOpenSourceSaver\JWTAuth\Exceptions\TokenInvalidException;
use PHPOpenSourceSaver\JWTAuth\JWTGuard;
use PHPOpenSourceSaver\JWTAuth\Payload;

class TenantJwtGuard extends JWTGuard
{
    private const array REFRESHED_CLAIMS = ['tenant_id', 'social_account_context'];

    public function refresh(mixed $forceForever = false, mixed $resetClaims = false): string
    {
        $manager = $this->requireToken()->manager();
        $manager->setRefreshFlow();

        try {
            $payload = $this->jwt->payload();
        } finally {
            $manager->setRefreshFlow(false);
        }

        if (!$this->matchesTenant($payload)) {
            throw new TokenInvalidException('Token tenant mismatch.');
        }

        $claims = $this->jwt->getCustomClaims();
        $this->claims([...Arr::only($payload->toArray(), self::REFRESHED_CLAIMS), ...$claims]);

        try {
            return parent::refresh((bool) $forceForever, (bool) $resetClaims);
        } finally {
            $this->claims($claims);
        }
    }

    protected function validateSubject(): bool
    {
        return parent::validateSubject() && $this->matchesTenant($this->jwt->payload());
    }

    private function matchesTenant(Payload $payload): bool
    {
        return !Cerberus::tenancy() || $payload->get('tenant_id') === Cerberus::tenant();
    }
}
