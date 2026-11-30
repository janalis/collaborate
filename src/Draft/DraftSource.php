<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Draft;

/**
 * Run-based source provenance. Hidden runs retain anchors for another author's visible insertions.
 *
 * Besides the rendered text, apply() returns an index of the history: the pieces of every run in document order,
 * hidden ones included. The journal keeps it, with the text, as a checkpoint of the history, so a later transaction
 * that follows on from the latest clock is placed into it, without validating and rendering the whole history
 * again. Undo toggles and concurrent transactions (an older clock, whose sibling order the tree decides) rebuild it.
 *
 * @phpstan-type Anchor array{run: string, offset: int}
 * @phpstan-type Run array{text: string, transaction: string|null, clock: int, after: Anchor|null}
 * @phpstan-type Delete array{run: string, start: int, end: int}
 * @phpstan-type Toggle array{clock: int, id: string, active: bool}
 * @phpstan-type Insert array{id: string, text: string, after: Anchor|null, length: int}
 * @phpstan-type Piece array{0: string, 1: int, 2: int, 3: bool}
 * @phpstan-type Index array{v: int, count: int, clock: int, ids: array<string, string>, lengths: array<string, int>, pieces: list<Piece>}
 * @phpstan-type PackedIndex array{v: int, count: int, clock: int, ids: list<string>, runs: list<string>, lengths: list<int>, pieces: list<int>}
 */
final class DraftSource
{
    public const int MAX_BYTES = 2_097_152;

    public const int MAX_RUNS = 10_000;

    /** The shape of the index: a stored index of another version is rebuilt. */
    public const int INDEX_VERSION = 2;

    /**
     * The index as the journal stores it, half its size and faster to read: lists, whose order a JSON column keeps,
     * and each piece as four integers, its run by its position among the runs.
     *
     * @param Index $index
     * @return PackedIndex
     */
    public static function pack(array $index): array
    {
        $runs = array_keys($index['lengths']);
        $positions = array_flip($runs);
        $pieces = [];
        foreach ($index['pieces'] as [$run, $start, $end, $visible]) {
            array_push($pieces, $positions[$run], $start, $end, (int) $visible);
        }

        return [
            'v' => $index['v'],
            'count' => $index['count'],
            'clock' => $index['clock'],
            'ids' => array_values($index['ids']),
            'runs' => $runs,
            'lengths' => array_values($index['lengths']),
            'pieces' => $pieces,
        ];
    }

    /**
     * @param array<string, mixed> $packed an index {@see pack()} returned
     * @return Index|null null for an index of another version, or one whose lists do not match, which the next
     *     append rebuilds
     */
    public static function unpack(array $packed): ?array
    {
        if (
            self::INDEX_VERSION !== ($packed['v'] ?? null)
            || !\is_array($packed['runs'] ?? null)
            || !\is_array($packed['lengths'] ?? null)
            || \count($packed['runs']) !== \count($packed['lengths'])
            || !\is_array($packed['ids'] ?? null)
            || !\is_array($packed['pieces'] ?? null)
            || 0 !== (\count($packed['pieces']) % 4)
        ) {
            return null;
        }
        /** @var PackedIndex $index the journal's own */
        $index = $packed;
        $runs = $index['runs'];
        $flat = $index['pieces'];
        $pieces = [];
        for ($at = 0, $end = \count($flat); $at < $end; $at += 4) {
            $pieces[] = [$runs[$flat[$at]], $flat[$at + 1], $flat[$at + 2], 1 === $flat[$at + 3]];
        }

        return [
            'v' => $index['v'],
            'count' => $index['count'],
            'clock' => $index['clock'],
            'ids' => array_combine($index['ids'], $index['ids']),
            'lengths' => array_combine($runs, $index['lengths']),
            'pieces' => $pieces,
        ];
    }

    /**
     * @param list<array<string, mixed>> $events trusted stored events, including their server-assigned actor
     * @param list<array<string, mixed>> $operations untrusted new operations
     * @param array<string, mixed>|null $index the index the last apply() returned for `$events`
     * @param string|null $text the text the last apply() returned for `$events`
     * @return array{text: string, events: list<array<string, mixed>>, operations: list<array<string, mixed>>, index: Index, rebuilt: bool}
     */
    public function apply(
        string $initial,
        array $events,
        array $operations,
        int $actor,
        ?array $index = null,
        ?string $text = null,
    ): array {
        $result = $this->extend(
            $initial,
            static fn(): array => $events,
            $operations,
            $actor,
            \count($events) === ($index['count'] ?? null) ? $index : null,
            $text,
        );

        return ['events' => [...$events, ...$result['operations']]] + $result;
    }

    /**
     * {@see apply()} on a history read only when the index cannot place the operations: the journal keeps the
     * operations in its batches, and a checkpoint of the index at an earlier point of them.
     *
     * @param \Closure(): list<array<string, mixed>> $history trusted stored events, including their actor
     * @param list<array<string, mixed>> $operations untrusted new operations
     * @param array<string, mixed>|null $index the index an earlier call returned for a prefix of that history
     * @param string|null $text the text that call returned with it
     * @param list<array<string, mixed>> $since the trusted stored events of the history after that prefix
     * @return array{text: string, operations: list<array<string, mixed>>, index: Index, rebuilt: bool} rebuilt
     *     when the history was read and rendered whole
     */
    public function extend(
        string $initial,
        \Closure $history,
        array $operations,
        int $actor,
        ?array $index = null,
        ?string $text = null,
        array $since = [],
    ): array {
        $normalized = array_map(static fn(array $operation): array => ['actor' => $actor] + $operation, $operations);
        if (null !== $index && null !== $text && self::INDEX_VERSION === ($index['v'] ?? null)) {
            /** @var Index $index */
            $appended = $this->append($index, $text, [...$since, ...$normalized]);
            if (null !== $appended) {
                return [
                    'text' => $appended[1],
                    'operations' => $normalized,
                    'index' => $appended[0],
                    'rebuilt' => false,
                ];
            }
        }
        return $this->rebuild($initial, $history(), $normalized);
    }

    /**
     * Places transactions that each follow on from the latest clock: a run with the newest clock comes first among
     * its siblings, right after its anchor. Null when an operation needs the tree (a toggle, an older clock, two runs
     * of one transaction on one anchor); an invalid operation throws as {@see rebuild()} would.
     *
     * @param Index $index
     * @param list<array<string, mixed>> $operations
     * @return array{Index, string}|null
     */
    private function append(array $index, string $text, array $operations): ?array
    {
        foreach ($operations as $event) {
            // identity() bounds a new clock to one past the latest: only an older clock is left to the tree.
            [$id, $clock] = self::identity($event, $index['ids'], $index['clock'], true);
            if ('SourceTransaction' !== ($event['__className'] ?? null) || $clock <= $index['clock']) {
                return null;
            }
            [$inserts, $deletes, $index['lengths']] = self::transaction($event, $id, $index['lengths']);
            /** @var array<string, array<int|string, string>> $anchors */
            $anchors = [];
            foreach ($inserts as $insert) {
                // No run is named '': the empty key stands for the start of the source.
                [$run, $offset] = [$insert['after']['run'] ?? '', $insert['after']['offset'] ?? ''];
                if (isset($anchors[$run][$offset])) {
                    return null;
                }
                $anchors[$run][$offset] = $insert['id'];
            }
            $index['ids'][$id] = $id;
            $index['clock'] = $clock;
            ++$index['count'];
            foreach ($inserts as $insert) {
                [$index['pieces'], $text] = self::place($index['pieces'], $text, $insert);
            }
            foreach ($deletes as $delete) {
                [$index['pieces'], $text] = self::mask($index['pieces'], $text, $delete);
            }
        }

        return [$index, $text];
    }

    /**
     * @param list<Piece> $pieces
     * @param Insert $insert
     * @return array{list<Piece>, string}
     */
    private static function place(array $pieces, string $text, array $insert): array
    {
        $run = [$insert['id'], 0, $insert['length'], true];
        $after = $insert['after'];
        if (null === $after) {
            return [[$run, ...$pieces], $insert['text'] . $text];
        }
        $offset = 0;
        $position = null;
        foreach ($pieces as $index => [$id, $start, $end, $visible]) {
            if ($id === $after['run'] && $start <= $after['offset'] && $after['offset'] < $end) {
                $position = $index;
                break;
            }
            $offset += $visible ? $end - $start : 0;
        }
        // The pieces cover every validated run's whole length.
        \assert(null !== $position);
        [$id, $start, $end, $visible] = $pieces[$position];
        $cut = $after['offset'] + 1;
        $offset += $visible ? $cut - $start : 0;
        $replacement = [[$id, $start, $cut, $visible], $run];
        if ($cut < $end) {
            $replacement[] = [$id, $cut, $end, $visible];
        }
        array_splice($pieces, $position, 1, $replacement);

        return [
            $pieces,
            mb_substr($text, 0, $offset, 'UTF-8') . $insert['text'] . mb_substr($text, $offset, null, 'UTF-8'),
        ];
    }

    /**
     * Hides a new, active transaction's deletion.
     *
     * @param list<Piece> $pieces
     * @param Delete $delete
     * @return array{list<Piece>, string}
     */
    private static function mask(array $pieces, string $text, array $delete): array
    {
        $masked = [];
        $offset = 0;
        foreach ($pieces as [$id, $start, $end, $visible]) {
            if ($id !== $delete['run'] || $end <= $delete['start'] || $start >= $delete['end']) {
                $masked[] = [$id, $start, $end, $visible];
                $offset += $visible ? $end - $start : 0;
                continue;
            }
            $from = max($start, $delete['start']);
            $to = min($end, $delete['end']);
            if ($start < $from) {
                $masked[] = [$id, $start, $from, $visible];
                $offset += $visible ? $from - $start : 0;
            }
            $masked[] = [$id, $from, $to, false];
            if ($visible) {
                // The offset already counts this deletion's earlier removals.
                $text = mb_substr($text, 0, $offset, 'UTF-8') . mb_substr($text, $offset + $to - $from, null, 'UTF-8');
            }
            // A deletion ends inside the piece it leaves a tail of: no later piece needs the offset.
            if ($to < $end) {
                $masked[] = [$id, $to, $end, $visible];
            }
        }

        return [$masked, $text];
    }

    /**
     * @param list<array<string, mixed>> $events
     * @param list<array<string, mixed>> $normalized
     * @return array{text: string, operations: list<array<string, mixed>>, index: Index, rebuilt: true}
     */
    private function rebuild(string $initial, array $events, array $normalized): array
    {
        $maxClock = 0;
        /** @var array<string, Run> $runs */
        $runs = ['initial' => ['text' => $initial, 'transaction' => null, 'clock' => $maxClock, 'after' => null]];
        $lengths = ['initial' => mb_strlen($initial, 'UTF-8')];
        /** @var array<string, array{actor: int, deletes: list<Delete>}> $transactions */
        $transactions = [];
        /** @var array<string, Toggle> $toggles */
        $toggles = [];
        /** @var array<string, string> $ids */
        $ids = [];
        $historyCount = \count($events);
        foreach ([...$events, ...$normalized] as $index => $event) {
            [$id, $clock] = self::identity($event, $ids, $maxClock, $index >= $historyCount);
            $maxClock = max($maxClock, $clock);
            $ids[$id] = $id;
            if ('SourceTransaction' === ($event['__className'] ?? null)) {
                [$inserts, $deletes, $lengths] = self::transaction($event, $id, $lengths);
                foreach ($inserts as $insert) {
                    $runs[$insert['id']] = [
                        'text' => $insert['text'],
                        'after' => $insert['after'],
                        'transaction' => $id,
                        'clock' => $clock,
                    ];
                }
                /** @var int $actor identity() checked it */
                $actor = $event['actor'];
                $transactions[$id] = ['actor' => $actor, 'deletes' => $deletes];
            } elseif ('SourceToggle' === ($event['__className'] ?? null)) {
                $target = \is_string($event['target'] ?? null) ? $event['target'] : '';
                if (
                    !isset($transactions[$target])
                    || !\is_bool($event['active'] ?? null)
                    || $transactions[$target]['actor'] !== $event['actor']
                ) {
                    throw new InvalidDraftEventException('Source undo must name the author’s transaction.');
                }
                // IDs are unique, so the tie-break comparison cannot equal zero (> and >= agree).
                $previous = $toggles[$target] ?? null;
                if (
                    null === $previous
                    || $clock > $previous['clock']
                    || $clock === $previous['clock'] && strcmp($id, $previous['id']) > 0
                ) {
                    $toggles[$target] = ['clock' => $clock, 'id' => $id, 'active' => $event['active']];
                }
            } else {
                throw new InvalidDraftEventException('Unknown source operation.');
            }
        }
        /** @var array<string, array<int, list<string>>> $children */
        $children = [];
        foreach ($runs as $id => $run) {
            if ('initial' === $id) {
                continue;
            }
            $after = $run['after'];
            $parent = null === $after ? '' : $after['run'];
            $position = null === $after ? 0 : $after['offset'] + 1;
            $children[$parent][$position][] = $id;
        }
        foreach ($children as &$positions) {
            foreach ($positions as &$siblings) {
                usort($siblings, static fn(string $a, string $b): int => $runs[$b]['clock'] !== $runs[$a]['clock']
                    ? $runs[$b]['clock'] <=> $runs[$a]['clock']
                    : strcmp($a, $b));
            }
            unset($siblings);
        }
        unset($positions);
        /** @var array<string, list<array{int, int}>> $masks */
        $masks = [];
        foreach ($transactions as $id => $transaction) {
            if (false === ($toggles[$id]['active'] ?? true)) {
                continue;
            }
            foreach ($transaction['deletes'] as $delete) {
                $masks[$delete['run']][] = [$delete['start'], $delete['end']];
            }
        }
        foreach ($masks as &$intervals) {
            usort($intervals, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
            $merged = [];
            foreach ($intervals as [$start, $end]) {
                $last = array_key_last($merged);
                // Merging overlaps/adjacency saves work; retaining sorted intervals renders the same union.
                if (null !== $last && $start <= $merged[$last][1]) {
                    $merged[$last][1] = max($end, $merged[$last][1]);
                } else {
                    $merged[] = [$start, $end];
                }
            }
            $intervals = $merged;
        }
        unset($intervals);
        /** @var list<array{run: string}|array{piece: Piece, text: string}> $tasks */
        $tasks = [['run' => 'initial']];
        foreach (array_reverse($children[''][0] ?? []) as $id) {
            $tasks[] = ['run' => $id];
        }
        $text = '';
        /** @var list<Piece> $pieces */
        $pieces = [];
        while ([] !== $tasks) {
            $task = array_pop($tasks);
            if (isset($task['piece'])) {
                $pieces[] = $task['piece'];
                $text .= $task['text'];
                continue;
            }
            $id = $task['run'];
            $run = $runs[$id];
            $units = mb_convert_encoding($run['text'], 'UTF-32LE', 'UTF-8');
            \assert(\is_string($units));
            $length = $lengths[$id];
            /** @var array<int, int> $points */
            $points = [$length => $length];
            $nested = $children[$id] ?? [];
            foreach (array_keys($nested) as $position) {
                $points[$position] = $position;
            }
            foreach ($masks[$id] ?? [] as [$start, $end]) {
                $points[$start] = $start;
                $points[$end] = $end;
            }
            ksort($points);
            $visible = null === $run['transaction'] || ($toggles[$run['transaction']]['active'] ?? true);
            $from = 0;
            $maskIndex = 0;
            $intervals = $masks[$id] ?? [];
            $next = [];
            foreach ($points as $to) {
                $hidden = !$visible;
                while (isset($intervals[$maskIndex]) && $intervals[$maskIndex][1] <= $from) {
                    ++$maskIndex;
                }
                if (isset($intervals[$maskIndex]) && $intervals[$maskIndex][0] <= $from) {
                    $hidden = true;
                }
                if ($to > $from) {
                    $piece = '';
                    if (!$hidden) {
                        $piece = mb_convert_encoding(substr($units, $from * 4, ($to - $from) * 4), 'UTF-8', 'UTF-32LE');
                        \assert(\is_string($piece));
                    }
                    $next[] = ['piece' => [$id, $from, $to, !$hidden], 'text' => $piece];
                }
                foreach ($nested[$to] ?? [] as $child) {
                    $next[] = ['run' => $child];
                }
                $from = $to;
            }
            array_push($tasks, ...array_reverse($next));
        }

        return [
            'text' => $text,
            'operations' => $normalized,
            'index' => [
                'v' => self::INDEX_VERSION,
                'count' => \count($events) + \count($normalized),
                'clock' => $maxClock,
                'ids' => $ids,
                'lengths' => $lengths,
                'pieces' => $pieces,
            ],
            'rebuilt' => true,
        ];
    }

    /**
     * @param array<string, mixed> $event
     * @param array<string, string> $ids
     * @return array{string, int}
     */
    private static function identity(array $event, array $ids, int $maxClock, bool $new): array
    {
        $id = \is_string($event['id'] ?? null) ? $event['id'] : '';
        $clock = \is_int($event['clock'] ?? null) ? $event['clock'] : null;
        if (
            1 !== preg_match('/^[a-zA-Z0-9-]{16,64}$/D', $id)
            || isset($ids[$id])
            || !\is_int($clock)
            || $clock < 1
            || $clock > 9_007_199_254_740_991
            || $new && $clock > ($maxClock + 1)
            || !\is_int($event['actor'] ?? null)
        ) {
            throw new InvalidDraftEventException('Invalid source operation identity.');
        }

        return [$id, $clock];
    }

    /**
     * Validates a transaction against the runs before it, its own earlier insertions included.
     *
     * @param array<string, mixed> $event
     * @param array<string, int> $lengths
     * @return array{list<Insert>, list<Delete>, array<string, int>}
     */
    private static function transaction(array $event, string $id, array $lengths): array
    {
        if (!\is_array($event['inserts'] ?? null) || !\is_array($event['deletes'] ?? null)) {
            throw new InvalidDraftEventException('Invalid source transaction.');
        }
        $inserts = $event['inserts'];
        $deletes = $event['deletes'];
        if (!array_is_list($inserts) || !array_is_list($deletes) || [] === $inserts && [] === $deletes) {
            throw new InvalidDraftEventException('Invalid source transaction.');
        }
        $validated = [];
        foreach (array_keys($inserts) as $index) {
            if (!\is_array($inserts[$index])) {
                // @infection-ignore-all: the next validation rejects scalar offsets with the same exception too.
                throw new InvalidDraftEventException('Invalid source insertion.');
            }
            $insert = $inserts[$index];
            if (
                ($insert['id'] ?? null) !== $id . ':' . $index
                || !\is_string($insert['text'] ?? null)
                || '' === $insert['text']
                || !mb_check_encoding($insert['text'], 'UTF-8')
                || !array_key_exists('after', $insert)
            ) {
                throw new InvalidDraftEventException('Invalid source insertion.');
            }
            // Combining these first two type guards with AND still rejects the same anchors:
            // scalar anchors have no string run; missing/non-string runs fail membership below.
            if (null !== $insert['after']) {
                if (
                    !\is_array($insert['after'])
                    || !\is_string($insert['after']['run'] ?? null)
                    || !isset($lengths[$insert['after']['run']])
                    || !\is_int($insert['after']['offset'] ?? null)
                    || $insert['after']['offset'] < 0
                    || $insert['after']['offset'] >= $lengths[$insert['after']['run']]
                ) {
                    throw new InvalidDraftEventException('Invalid source anchor.');
                }
            }
            if (\count($lengths) >= self::MAX_RUNS) {
                throw new DraftTooLargeException('Source run limit reached.');
            }
            /** @var Anchor|null $after */
            $after = \is_array($insert['after'])
                ? ['run' => $insert['after']['run'], 'offset' => $insert['after']['offset']]
                : null;
            $run = $id . ':' . $index;
            $lengths[$run] = mb_strlen($insert['text'], 'UTF-8');
            $validated[] = ['id' => $run, 'text' => $insert['text'], 'after' => $after, 'length' => $lengths[$run]];
        }
        foreach (array_keys($deletes) as $index) {
            if (!\is_array($deletes[$index])) {
                // @infection-ignore-all: the next validation rejects scalar offsets with the same exception too.
                throw new InvalidDraftEventException('Invalid source deletion.');
            }
            $delete = $deletes[$index];
            if (
                !\is_string($delete['run'] ?? null)
                || !isset($lengths[$delete['run']])
                || !\is_int($delete['start'] ?? null)
                || !\is_int($delete['end'] ?? null)
                || $delete['start'] < 0
                || $delete['end'] <= $delete['start']
                || $delete['end'] > $lengths[$delete['run']]
            ) {
                throw new InvalidDraftEventException('Invalid source deletion.');
            }
        }
        /** @var list<Delete> $deletes */

        return [$validated, $deletes, $lengths];
    }
}
