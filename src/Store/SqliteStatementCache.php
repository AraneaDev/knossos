<?php

declare(strict_types=1);

namespace Knossos\Store;

use Closure;
use PDO;
use PDOStatement;

/**
 * One connection and the statements prepared against it.
 *
 * A scan replays the same handful of inserts thousands of times, so each is
 * prepared once. One instance is shared by every store class built for a
 * repository, which keeps reuse exactly as it was when they were one class.
 *
 * A scan's commit is one long transaction of these statements, so the tick it
 * may be given runs before each: that is what keeps a scan's progress
 * heartbeat going while the graph is written.
 */
final class SqliteStatementCache
{
    /** @var array<string, PDOStatement> */
    private array $statements = [];

    /** @param ?Closure(): void $tick run before every statement is handed out; null runs nothing */
    public function __construct(private readonly PDO $pdo, private readonly ?Closure $tick = null) {}

    /** A cached prepared statement, since a scan replays the same inserts repeatedly. */
    public function prepare(string $sql): PDOStatement
    {
        if ($this->tick !== null) {
            ($this->tick)();
        }

        return $this->statements[$sql] ??= $this->pdo->prepare($sql);
    }

    /** The connection, for the statements that are prepared once and deliberately not cached. */
    public function pdo(): PDO
    {
        return $this->pdo;
    }
}
