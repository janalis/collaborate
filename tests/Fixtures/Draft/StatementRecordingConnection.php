<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Tests\Fixtures\Draft;

use Doctrine\DBAL\Cache\QueryCacheProfile;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;

/** A DBAL wrapper (`wrapperClass`) that records the parameters of every statement it executes, and the SQL and parameters of every query.
 * The rows of a query containing {@see $reversed} come back in reverse, as a server is free to return an unordered query's.
 */
final class StatementRecordingConnection extends Connection
{
    /** @var list<array<array-key, mixed>> */
    public array $parameters = [];

    /** @var list<string> */
    public array $queries = [];

    /** @var list<array<array-key, mixed>> the parameters of each of {@see $queries} */
    public array $queryParameters = [];

    public string $reversed = '';

    public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
    {
        $rows = parent::fetchAllAssociative($query, $params, $types);

        return '' !== $this->reversed && str_contains($query, $this->reversed) ? array_reverse($rows) : $rows;
    }

    public function executeQuery(
        string $sql,
        array $params = [],
        array $types = [],
        ?QueryCacheProfile $qcp = null,
    ): Result {
        $this->queries[] = $sql;
        $this->queryParameters[] = $params;

        return parent::executeQuery($sql, $params, $types, $qcp);
    }

    public function executeStatement(string $sql, array $params = [], array $types = []): int|string
    {
        $this->parameters[] = $params;

        return parent::executeStatement($sql, $params, $types);
    }
}
