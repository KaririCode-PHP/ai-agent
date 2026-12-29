<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support;

use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\DsnParser;
use KaririCode\Database\ValueObject\ConnectionParams;

/**
 * The database of the integration tests, with the empty tables of the library.
 *
 * AGENT_DATABASE names a server and a database that belongs to the tests alone,
 * such as postgresql://postgres@127.0.0.1:5432/agent: the tables are dropped and
 * made again for each test. Without it the tests use SQLite, in a file of their own.
 */
final readonly class TestDatabase
{
    private const string SCHEMA = __DIR__ . '/../../resources/database/agent.sql';

    private function __construct(private ConnectionParams $params, private ?string $file) {}

    public static function create(): self
    {
        $server = getenv('AGENT_DATABASE');
        $database = \is_string($server) && $server !== ''
            ? new self((new DsnParser())->parse($server), null)
            : self::sqlite();
        $database->install();

        return $database;
    }

    /** A session of its own, as each process of the application has one. */
    public function open(): Connection
    {
        $connection = (new ConnectionFactory())->createConnection($this->params);
        if ($this->file !== null) {
            $connection->executeStatement('PRAGMA foreign_keys = ON');
        }

        return $connection;
    }

    public function remove(): void
    {
        if ($this->file !== null) {
            unlink($this->file);
        }
    }

    private static function sqlite(): self
    {
        $file = tempnam(sys_get_temp_dir(), 'kc-ai-agent-');
        if ($file === false) {
            throw new \RuntimeException('Could not create the file of the SQLite database.');
        }

        return new self(new ConnectionParams(driver: 'pdo_sqlite', database: $file), $file);
    }

    private function install(): void
    {
        $schema = file_get_contents(self::SCHEMA);
        if ($schema === false || preg_match_all('/^CREATE TABLE (\w+)/m', $schema, $tables) < 1) {
            throw new \RuntimeException('Could not read the tables of the library.');
        }

        $connection = $this->open();
        foreach (array_reverse($tables[1]) as $table) {   // a table that refers to another one goes first
            $connection->executeStatement('DROP TABLE IF EXISTS ' . $table);
        }
        foreach (explode(';', $schema) as $statement) {
            if (trim($statement) !== '') {
                $connection->executeStatement($statement);
            }
        }
    }
}
