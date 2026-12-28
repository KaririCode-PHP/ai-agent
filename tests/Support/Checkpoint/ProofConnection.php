<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support\Checkpoint;

use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\ValueObject\ConnectionParams;
use PDO;

/** Fresh, isolated Database connections per proof operation. */
final readonly class ProofConnection
{
    private function __construct(
        private ConnectionParams $params,
        private ?string $file,
    ) {}

    public static function sqlite(): self
    {
        $file = tempnam(sys_get_temp_dir(), 'kc-agent-cas-');
        if ($file === false) {
            throw new \RuntimeException('Could not create the SQLite proof database.');
        }

        return new self(
            params: new ConnectionParams(driver: 'pdo_sqlite', database: $file, driverOptions: [PDO::ATTR_TIMEOUT => 15]),
            file: $file,
        );
    }

    public static function postgres(): self
    {
        $host = getenv('PGHOST');
        $user = getenv('USER');
        if (getenv('KC_AGENT_PROOF_PG') !== '1' || $host === false || !str_starts_with($host, '/') || !is_dir($host) || $user === false || $user === '') {
            throw new \RuntimeException('An isolated PostgreSQL proof server and user are required.');
        }

        return new self(
            params: new ConnectionParams(driver: 'pdo_pgsql', host: $host, port: 5432, database: 'agent_checkpoint_proof', username: $user),
            file: null,
        );
    }

    public static function mariaDb(): self
    {
        $password = getenv('MARIADB_PASSWORD');
        if (getenv('KC_AGENT_PROOF_MARIA') !== '1' || $password === false || $password === '') {
            throw new \RuntimeException('An isolated MariaDB proof server is required.');
        }

        return new self(
            params: new ConnectionParams(driver: 'pdo_mysql', host: '127.0.0.1', port: 13306, database: 'agent_checkpoint_proof', username: 'agent', password: $password),
            file: null,
        );
    }

    public function open(): Connection
    {
        $connection = (new ConnectionFactory())->createConnection($this->params);
        $connection->executeStatement(match ($this->params->driver) {
            'pdo_mysql' => 'SET SESSION innodb_lock_wait_timeout = 15',
            'pdo_pgsql' => "SET lock_timeout = '15s'",
            default => 'PRAGMA busy_timeout = 15000',
        });
        if ($this->file !== null) {
            $connection->executeStatement('PRAGMA foreign_keys = ON');
        }

        return $connection;
    }

    public function provision(): void
    {
        ProofSchema::install($this->open());
    }

    public function remove(): void
    {
        if ($this->file !== null) {
            unlink($this->file);
        }
    }
}
