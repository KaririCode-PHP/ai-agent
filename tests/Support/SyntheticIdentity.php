<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support;

use KaririCode\Contract\Security\Identity;

/** Synthetic context fixture; never an authenticator implementation. */
final readonly class SyntheticIdentity implements Identity
{
    /** @var list<string> */
    public array $roles;
    /** @var list<string> */
    public array $scopes;
    /** @var array<string, mixed> */
    public array $claims;

    public function __construct(
        public string $subject,
        mixed $tenant,
        private bool $anonymous = false,
    ) {
        $this->roles = [];
        $this->scopes = [];
        $this->claims = ['tenant_id' => $tenant];
    }

    #[\Override]
    public function hasRole(string $role): bool
    {
        return false;
    }

    #[\Override]
    public function hasScope(string $scope): bool
    {
        return false;
    }

    #[\Override]
    public function hasAnyRole(string ...$roles): bool
    {
        return false;
    }

    #[\Override]
    public function hasAllScopes(string ...$scopes): bool
    {
        return $scopes === [];
    }

    #[\Override]
    public function claim(string $key, mixed $default = null): mixed
    {
        return \array_key_exists($key, $this->claims) ? $this->claims[$key] : $default;
    }

    #[\Override]
    public function isAnonymous(): bool
    {
        return $this->anonymous;
    }
}
