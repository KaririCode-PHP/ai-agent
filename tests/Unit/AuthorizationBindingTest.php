<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Unit;

use DateTimeImmutable;
use KaririCode\AI\Agent\Invocation\AuthorizationBinding;
use KaririCode\AI\Agent\Invocation\InvocationTarget;
use KaririCode\AI\Agent\Tests\Support\SyntheticIdentity;
use KaririCode\Contract\Context\ContextStorage;
use KaririCode\Contract\Security\Identity;
use KaririCode\Serializer\Core\CanonicalJson;
use KaririCode\Serializer\Core\StrictJsonReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AuthorizationBindingTest extends TestCase
{
    private const string ARGUMENT_DIGEST = 'bb3fabc4c555f0601ec17de4a73f086c92a06e2cd97d6e29a2e4fdfa75cce9b1';
    private const string REQUEST_DIGEST = '59d5b81e5557c4c223a65cd86ea05a5628cf57fb378a48be28965c3505262cfa';
    private const string EVALUATION = '2026-12-22T10:15:00Z';
    private const string EXPIRY = '2026-12-22T10:25:00Z';

    #[Test]
    public function canonicalEnvelopeMatchesIndependentFixture(): void
    {
        $arguments = file_get_contents(__DIR__ . '/../fixtures/invocation.arguments.json');
        self::assertNotFalse($arguments);
        self::assertSame(self::ARGUMENT_DIGEST, hash('sha256', CanonicalJson::of(StrictJsonReader::read($arguments))));
        $binding = $this->binding();

        self::assertSame(self::REQUEST_DIGEST, $binding->requestHash);
        self::assertSame('actor_synthetic_001', $binding->actorId);
        self::assertSame('tenant_alpha', $binding->tenantId);
        self::assertSame(self::ARGUMENT_DIGEST, $binding->target->argumentsDigest);
    }

    #[Test]
    public function acceptsExactActorAndTenantCharacterLimits(): void
    {
        $actor = str_repeat('😀', 128);
        $tenant = str_repeat('é', 128);
        $binding = AuthorizationBinding::capture(
            context: $this->context(new SyntheticIdentity($actor, $tenant)),
            target: $this->target(),
            expiresAt: new DateTimeImmutable(self::EXPIRY),
            at: new DateTimeImmutable(self::EVALUATION),
        );
        self::assertNotNull($binding);
        self::assertSame($actor, $binding->actorId);
        self::assertSame($tenant, $binding->tenantId);
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('invalidContexts')]
    public function refusesMissingAnonymousOrInvalidIdentity(?Identity $identity): void
    {
        $binding = AuthorizationBinding::capture(
            context: $this->context($identity),
            target: $this->target(),
            expiresAt: new DateTimeImmutable(self::EXPIRY),
            at: new DateTimeImmutable(self::EVALUATION),
        );

        self::assertNull($binding);
        self::assertFalse($this->binding()->matchesContext(
            context: $this->context($identity),
            target: $this->target(),
            at: new DateTimeImmutable(self::EVALUATION),
        ));
    }

    /** @return iterable<string, array{?Identity}> */
    public static function invalidContexts(): iterable
    {
        yield 'missing identity' => [null];
        yield 'anonymous' => [new SyntheticIdentity(subject: 'actor_synthetic_001', tenant: 'tenant_alpha', anonymous: true)];
        yield 'empty actor' => [new SyntheticIdentity('', 'tenant_alpha')];
        yield 'empty tenant' => [new SyntheticIdentity('actor_synthetic_001', '')];
        yield 'null tenant' => [new SyntheticIdentity('actor_synthetic_001', null)];
        yield 'array tenant' => [new SyntheticIdentity('actor_synthetic_001', ['tenant_alpha'])];
        yield 'numeric tenant' => [new SyntheticIdentity('actor_synthetic_001', 1)];
        yield 'invalid actor encoding' => [new SyntheticIdentity("\xFF", 'tenant_alpha')];
        yield 'invalid tenant encoding' => [new SyntheticIdentity('actor_synthetic_001', "\xFF")];
        yield 'actor with a line break' => [new SyntheticIdentity("actor\nadmin", 'tenant_alpha')];
        yield 'tenant with a NUL' => [new SyntheticIdentity('actor_synthetic_001', "tenant_alpha\0")];
        yield 'oversized actor' => [new SyntheticIdentity(str_repeat('a', 129), 'tenant_alpha')];
        yield 'oversized tenant' => [new SyntheticIdentity('actor_synthetic_001', str_repeat('a', 129))];
    }

    #[Test]
    #[Group('fail-closed')]
    #[DataProvider('changedRequests')]
    public function rejectsAnyChangedBinding(
        string $actor,
        string $tenant,
        string $action,
        string $resource,
        string $tool,
        string $digest,
    ): void {
        $target = InvocationTarget::fromDigest(action: $action, resource: $resource, tool: $tool, argumentsDigest: $digest);
        self::assertNotNull($target);

        $binding = $this->binding();
        $fresh = AuthorizationBinding::capture(
            context: $this->context(new SyntheticIdentity($actor, $tenant)),
            target: $target,
            expiresAt: new DateTimeImmutable(self::EXPIRY),
            at: new DateTimeImmutable(self::EVALUATION),
        );
        self::assertNotNull($fresh);
        self::assertFalse($binding->sameRequest($fresh));
        self::assertNotSame($binding->requestHash, $fresh->requestHash);
        self::assertFalse($binding->matchesContext(
            context: $this->context(new SyntheticIdentity($actor, $tenant)),
            target: $target,
            at: new DateTimeImmutable(self::EVALUATION),
        ));
    }

    /** @return iterable<string, array{string, string, string, string, string, string}> */
    public static function changedRequests(): iterable
    {
        yield 'actor' => ['actor_beta', 'tenant_alpha', 'read', 'invoice_synthetic_001', 'invoice.read', self::ARGUMENT_DIGEST];
        yield 'tenant' => ['actor_synthetic_001', 'tenant_beta', 'read', 'invoice_synthetic_001', 'invoice.read', self::ARGUMENT_DIGEST];
        yield 'action' => ['actor_synthetic_001', 'tenant_alpha', 'write', 'invoice_synthetic_001', 'invoice.read', self::ARGUMENT_DIGEST];
        yield 'resource' => ['actor_synthetic_001', 'tenant_alpha', 'read', 'invoice_synthetic_002', 'invoice.read', self::ARGUMENT_DIGEST];
        yield 'tool' => ['actor_synthetic_001', 'tenant_alpha', 'read', 'invoice_synthetic_001', 'invoice.write', self::ARGUMENT_DIGEST];
        yield 'digest' => ['actor_synthetic_001', 'tenant_alpha', 'read', 'invoice_synthetic_001', 'invoice.read', str_repeat('b', 64)];
    }

    #[Test]
    #[Group('fail-closed')]
    public function expiryIsExclusiveAndNotPartOfSemanticDigest(): void
    {
        $binding = $this->binding();
        $context = $this->context(new SyntheticIdentity('actor_synthetic_001', 'tenant_alpha'));
        self::assertTrue($binding->matchesContext(
            context: $context,
            target: $this->target(),
            at: new DateTimeImmutable('2026-12-22T10:24:59.999999Z'),
        ));
        self::assertFalse($binding->matchesContext(
            context: $context,
            target: $this->target(),
            at: new DateTimeImmutable(self::EXPIRY),
        ));
        self::assertFalse($binding->matchesContext(
            context: $context,
            target: $this->target(),
            at: new DateTimeImmutable('2026-12-22T10:25:01Z'),
        ));
        $renewed = AuthorizationBinding::capture(
            context: $context,
            target: $this->target(),
            expiresAt: new DateTimeImmutable('2026-12-22T10:35:00Z'),
            at: new DateTimeImmutable(self::EXPIRY),
        );
        self::assertNotNull($renewed);
        self::assertTrue($binding->sameRequest($renewed));
        self::assertSame($binding->requestHash, $renewed->requestHash);
        self::assertFalse($binding->matchesContext(context: $context, target: $this->target(), at: new DateTimeImmutable(self::EXPIRY)));
    }

    private function binding(): AuthorizationBinding
    {
        $binding = AuthorizationBinding::capture(
            context: $this->context(new SyntheticIdentity('actor_synthetic_001', 'tenant_alpha')),
            target: $this->target(),
            expiresAt: new DateTimeImmutable(self::EXPIRY),
            at: new DateTimeImmutable(self::EVALUATION),
        );
        self::assertNotNull($binding);

        return $binding;
    }

    private function target(): InvocationTarget
    {
        $target = InvocationTarget::fromDigest(
            action: 'read',
            resource: 'invoice_synthetic_001',
            tool: 'invoice.read',
            argumentsDigest: self::ARGUMENT_DIGEST,
        );
        self::assertNotNull($target);

        return $target;
    }

    private function context(?Identity $identity): ContextStorage
    {
        $context = $this->createMock(ContextStorage::class);
        $context->expects(self::any())->method('find')->with(Identity::class)->willReturn($identity);

        return $context;
    }
}
