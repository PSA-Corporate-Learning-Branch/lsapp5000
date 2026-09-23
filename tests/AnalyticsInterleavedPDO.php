<?php

namespace App\Tests;

use Closure;
use PDO;
use PDOStatement;

/** Two real connections, with deterministic scheduling at a persistence boundary. */
class AnalyticsInterleavedPDO extends PDO
{
    public ?Closure $beforeHitPrepare = null;
    public ?Closure $afterCommit = null;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->beforeHitPrepare !== null && str_contains($query, 'INSERT INTO hits')) {
            $callback = $this->beforeHitPrepare;
            $this->beforeHitPrepare = null;
            $callback();
        }
        return parent::prepare($query, $options);
    }

    public function commit(): bool
    {
        $ok = parent::commit();
        if ($this->afterCommit !== null) {
            $callback = $this->afterCommit;
            $this->afterCommit = null;
            $callback();
        }
        return $ok;
    }
}
