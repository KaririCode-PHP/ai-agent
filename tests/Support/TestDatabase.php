<?php

declare(strict_types=1);

namespace KaririCode\AI\Agent\Tests\Support;

use KaririCode\Database\Contract\Connection;
use KaririCode\Database\Core\Connection\ConnectionFactory;
use KaririCode\Database\DsnParser;
use KaririCode\Database\ValueObject\ConnectionParams;
use Psr\EventDispatcher\EventDispatcherInterface;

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
    public function open(?EventDispatcherInterface $listener = null): Connection
    {
        $connection = (new ConnectionFactory(eventDispatcher: $listener))->createConnection($this->params);
        if ($connection->nativeConnection() instanceof \PDO && $this->file !== null) {
            // Not through the connection, whose listener counts the statements of the library. A commit waits for the
            // disk only against a loss of power, and the processes of the tests just die.
            $connection->nativeConnection()->exec('PRAGMA foreign_keys = ON; PRAGMA synchronous = OFF');
        }

        return $connection;
    }

    /** A session that gives up at once where a database lets one session write at a time, as SQLite does. */
    public function impatient(): Connection
    {
        $connection = $this->open();
        if ($this->file !== null) {
            $connection->executeStatement('PRAGMA busy_timeout = 0');
        }

        return $connection;
    }

    /** The statement after which a session commits nothing by itself. Only MySQL and MariaDB have one without a BEGIN. */
    public static function transactionWithoutABegin(Connection $session): string
    {
        $version = $session->platform->version;

        return $version->isMySQL() || $version->isMariaDb() ? 'SET autocommit = 0' : 'BEGIN';
    }

    /** Also removes the two files beside a SQLite database: a process that died could not do it. */
    public function remove(): void
    {
        if ($this->file !== null) {
            array_map(unlink(...), array_filter([$this->file, "{$this->file}-wal", "{$this->file}-shm"], file_exists(...)));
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
