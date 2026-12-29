<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Conformance;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[Group('fail-closed')]
final class DevKitProvenanceTest extends TestCase
{
    #[Test]
    public function theWorkflowVerifiesTheDevKitBeforeItRunsAGate(): void
    {
        $root = dirname(__DIR__, 2);
        $workflow = (string) file_get_contents($root . '/.github/workflows/ci.yml');
        $installer = (string) file_get_contents($root . '/tools/ci/install-admitted-devkit.sh');

        foreach (['GH_CLI_SHA256', 'KCODE_SHA256', 'KCODE_BUNDLE_SHA256'] as $digest) {
            self::assertMatchesRegularExpression("/^  $digest: '[a-f0-9]{64}'$/m", $workflow);
        }
        foreach (['KCODE_TAG_OBJECT', 'KCODE_SOURCE_COMMIT'] as $revision) {
            self::assertMatchesRegularExpression("/^  $revision: '[a-f0-9]{40}'$/m", $workflow);
        }
        self::assertMatchesRegularExpression("/^  GH_CLI_VERSION: '[0-9]+\\.[0-9]+\\.[0-9]+'$/m", $workflow);
        self::assertMatchesRegularExpression("/^  KCODE_VERSION: '[0-9]+\\.[0-9]+\\.[0-9]+'$/m", $workflow);
        $installs = \preg_match_all('/run: bash tools\/ci\/install-admitted-devkit\.sh\n\s+- name: .+\n\s+run: \|\n\s+kcode --no-docker init\n/', $workflow);
        self::assertGreaterThan(0, $installs);
        self::assertSame($installs, substr_count($workflow, 'kcode --no-docker init'), 'Each job installs the verified kcode just before it uses it.');
        foreach ([
            'set -euo pipefail',
            '.verification.verified == true',
            '.verification.reason == "valid"',
            'sha256sum -c kcode.phar.sha256',
            'sha256sum -c -',
            'https://github.com/cli/cli/releases/download/',
            '"$verifier" --version',
            '"$verifier" attestation verify kcode.phar',
            '--signer-workflow',
            '--source-ref refs/heads/main',
            '--source-digest "$KCODE_SOURCE_COMMIT"',
            '--deny-self-hosted-runners --format json',
            'verified-attestation.json',
            'type == "array" and length > 0',
        ] as $control) {
            self::assertStringContainsString($control, $installer);
        }
    }
}
