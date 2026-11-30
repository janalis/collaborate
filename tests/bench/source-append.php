<?php

declare(strict_types=1);

/*
 * Append bench of a headless source field (not run in CI): `--appends` one-character typing transactions, each
 * through DraftJournal::append(), on the database COLLABORATE_DATABASE_URL names. Reports the median append time
 * in each bucket of `--bucket` appends, so a cost that grows with the source history shows as rising medians.
 * `--pure` times DraftSource::apply() alone, without the database.
 *
 *   COLLABORATE_DATABASE_URL=mysql://user@localhost:3306/collaborate_test php tests/bench/source-append.php --appends=5000
 */

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Janalis\Collaborate\Draft\DraftJournal;
use Janalis\Collaborate\Draft\DraftSource;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$options = getopt('', ['appends::', 'bucket::', 'pure']);
$options = false === $options ? [] : $options;
$appends = (int) ($options['appends'] ?? 5000);
$bucket = max(1, (int) ($options['bucket'] ?? 1000));
$pure = array_key_exists('pure', $options);

/** @return array{__className: string, id: string, clock: int, baseVersion: int, inserts: list<array<string, mixed>>, deletes: list<never>} */
function typing(int $n, ?string $previous): array
{
    $id = sprintf('%08x-0000-4000-8000-%012x', $n, $n);

    return [
        '__className' => 'SourceTransaction',
        'id' => $id,
        'clock' => $n + 1,
        'baseVersion' => $n,
        'inserts' => [[
            'id' => $id . ':0',
            'text' => 'a',
            'after' => null === $previous ? ['run' => 'initial', 'offset' => 0] : ['run' => $previous, 'offset' => 0],
        ]],
        'deletes' => [],
    ];
}

$times = [];
if ($pure) {
    $source = new DraftSource();
    $result = ['events' => [], 'index' => null, 'text' => null];
    $previous = null;
    for ($n = 0; $n < $appends; ++$n) {
        $operation = typing($n, $previous);
        $start = hrtime(true);
        $result = $source->apply('x', $result['events'], [$operation], 1, $result['index'] ?? null, $result['text']);
        $times[] = (hrtime(true) - $start) / 1e6;
        $previous = $operation['id'] . ':0';
    }
} else {
    $url = getenv('COLLABORATE_DATABASE_URL');
    if (!is_string($url) || '' === $url) {
        fwrite(STDERR, "Set COLLABORATE_DATABASE_URL.\n");
        exit(1);
    }
    $db = DriverManager::getConnection(new DsnParser([
        'mysql' => 'pdo_mysql',
        'mariadb' => 'pdo_mysql',
        'postgresql' => 'pdo_pgsql',
    ])->parse($url));
    $journal = new DraftJournal($db, firstGeneration: 1);
    $id = 'bench-source-' . bin2hex(random_bytes(4));
    $fields = ['source' => ['type' => 'source', 'initial' => 'x']];
    try {
        $journal->join($id, $fields);
        $previous = null;
        for ($n = 0; $n < $appends; ++$n) {
            $operation = typing($n, $previous);
            $event = [
                'id' => sprintf('%08x-bench-%016x', $n, random_int(0, PHP_INT_MAX)),
                'generation' => 1,
                'seen' => 0,
                'field' => 'source',
                'kind' => 'operations',
                'version' => $n,
                'operations' => [$operation],
            ];
            $start = hrtime(true);
            $journal->append($id, $fields, $event, 1, 'Bench');
            $times[] = (hrtime(true) - $start) / 1e6;
            $previous = $operation['id'] . ':0';
        }
    } finally {
        foreach ([
            'collaborate_draft_event' => 'draft_id',
            'collaborate_draft_field' => 'draft_id',
            'collaborate_draft_source_index' => 'draft_id',
            'collaborate_draft' => 'id',
        ] as $table => $column) {
            $db->delete($table, [$column => $id]);
        }
    }
}

foreach (array_chunk($times, $bucket) as $index => $chunk) {
    sort($chunk);
    printf(
        "%s appends %5d-%5d median=%.3f ms mean=%.3f ms p95=%.3f ms\n",
        $pure ? 'pure' : 'db  ',
        $index * $bucket,
        ($index * $bucket) + count($chunk) - 1,
        $chunk[intdiv(count($chunk), 2)],
        array_sum($chunk) / count($chunk),
        $chunk[(int) floor(count($chunk) * 0.95)],
    );
}
