<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Tests\Unit\Draft;

use Janalis\Collaborate\Draft\DraftSource;
use Janalis\Collaborate\Draft\DraftTooLargeException;
use Janalis\Collaborate\Draft\InvalidDraftEventException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DraftSource::class)]
#[UsesClass(InvalidDraftEventException::class)]
#[UsesClass(DraftTooLargeException::class)]
final class DraftSourceTest extends TestCase
{
    private const string A = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
    private const string B = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';
    private const string C = 'cccccccc-cccc-cccc-cccc-cccccccccccc';

    /** @param array{run: string, offset: int}|null $after
     * @return array<string, mixed>
     */
    private function insert(string $id, string $text, ?array $after, int $clock = 1): array
    {
        return [
            '__className' => 'SourceTransaction',
            'id' => $id,
            'clock' => $clock,
            'inserts' => [['id' => $id . ':0', 'after' => $after, 'text' => $text]],
            'deletes' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function toggle(string $id, string $target, bool $active, int $clock): array
    {
        return [
            '__className' => 'SourceToggle',
            'id' => $id,
            'target' => $target,
            'active' => $active,
            'clock' => $clock,
        ];
    }

    public function testUndoRetainsPeerInsertionAnchoredInsideTheHiddenRun(): void
    {
        $subject = new DraftSource();
        $first = $subject->apply('ab', [], [$this->insert(self::A, 'XYZ', ['run' => 'initial', 'offset' => 0])], 1);
        $second = $subject->apply(
            'ab',
            $first['events'],
            [$this->insert(self::B, '😀', ['run' => self::A . ':0', 'offset' => 0], 2)],
            2,
        );
        self::assertSame('aX😀YZb', $second['text']);
        $undo = $subject->apply('ab', $second['events'], [$this->toggle(self::C, self::A, false, 3)], 1);
        self::assertSame('a😀b', $undo['text']);
        self::assertSame(1, $undo['operations'][0]['actor']);
        $redo = $subject->apply(
            'ab',
            $undo['events'],
            [$this->toggle('dddddddd-dddd-dddd-dddd-dddddddddddd', self::A, true, 4)],
            1,
        );
        self::assertSame('aX😀YZb', $redo['text']);
    }

    public function testOverlappingDeletesRetainTheOtherAuthorsMaskAfterUndo(): void
    {
        $subject = new DraftSource();
        $a = [
            '__className' => 'SourceTransaction',
            'id' => self::A,
            'clock' => 1,
            'inserts' => [],
            'deletes' => [['run' => 'initial', 'start' => 1, 'end' => 3]],
        ];
        $b = [
            '__className' => 'SourceTransaction',
            'id' => self::B,
            'clock' => 1,
            'inserts' => [],
            'deletes' => [['run' => 'initial', 'start' => 2, 'end' => 3]],
        ];
        $state = $subject->apply('abcd', [], [$a], 1);
        $state = $subject->apply('abcd', $state['events'], [$b], 2);
        self::assertSame('ad', $state['text']);
        $state = $subject->apply('abcd', $state['events'], [$this->toggle(self::C, self::A, false, 2)], 1);
        self::assertSame('abd', $state['text']);
    }

    public function testConcurrentSiblingOrderDoesNotDependOnArrivalOrder(): void
    {
        $subject = new DraftSource();
        $a = $this->insert(self::A, 'A', null) + ['actor' => 1];
        $b = $this->insert(self::B, 'B', null) + ['actor' => 2];
        self::assertSame('ABx', $subject->apply('x', [$a, $b], [], 1)['text']);
        self::assertSame('ABx', $subject->apply('x', [$b, $a], [], 1)['text']);
        $b['clock'] = 2;
        self::assertSame('BAx', $subject->apply('x', [$a, $b], [], 1)['text']);
    }

    public function testAToggleCannotImpersonateAnotherAuthor(): void
    {
        $subject = new DraftSource();
        $state = $subject->apply('ab', [], [$this->insert(self::A, 'X', null)], 1);
        $this->expectException(InvalidDraftEventException::class);
        $subject->apply('ab', $state['events'], [$this->toggle(self::B, self::A, false, 2) + ['actor' => 1]], 2);
    }

    public function testStaleToggleCannotOverrideANewerToggle(): void
    {
        $subject = new DraftSource();
        $state = $subject->apply('x', [], [$this->insert(self::A, 'A', null)], 1);
        $state = $subject->apply(
            'x',
            $state['events'],
            [$this->toggle(self::B, self::A, false, 2), $this->toggle(self::C, self::A, true, 1)],
            1,
        );
        self::assertSame('x', $state['text']);
    }

    public function testRejectsInvalidAnchorsAndRunNames(): void
    {
        $subject = new DraftSource();
        $this->expectException(InvalidDraftEventException::class);
        $subject->apply('a', [], [$this->insert(self::A, 'x', ['run' => 'initial', 'offset' => 1])], 1);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function malformedOperations(): iterable
    {
        $valid = [
            '__className' => 'SourceTransaction',
            'id' => self::A,
            'clock' => 1,
            'inserts' => [],
            'deletes' => [],
        ];
        foreach ([null, '1', 0, -1, 2] as $clock) {
            yield 'invalid initial clock ' . json_encode($clock, \JSON_THROW_ON_ERROR) => [
                ['clock' => $clock, 'deletes' => [['run' => 'initial', 'start' => 0, 'end' => 1]]] + $valid,
            ];
        }
        foreach (['!' . self::A, self::A . '!', self::A . "\n"] as $id) {
            yield 'anchored id ' . json_encode($id, \JSON_THROW_ON_ERROR) => [
                ['id' => $id, 'deletes' => [['run' => 'initial', 'start' => 0, 'end' => 1]]] + $valid,
            ];
        }
        $insert = ['id' => self::A . ':0', 'text' => 'x', 'after' => null];
        yield 'associative inserts' => [['inserts' => [1 => $insert]] + $valid];
        yield 'associative deletes' => [['deletes' => [1 => ['run' => 'initial', 'start' => 0, 'end' => 1]]] + $valid];
        foreach ([0, '', "\xFF"] as $text) {
            yield 'invalid inserted text ' . bin2hex((string) $text) => [
                ['inserts' => [['text' => $text] + $insert]] + $valid,
            ];
        }
        $withoutAnchor = $insert;
        unset($withoutAnchor['after']);
        yield 'missing anchor' => [['inserts' => [$withoutAnchor]] + $valid];
        foreach ([
            ['run' => 'missing', 'offset' => 0],
            ['run' => 'initial', 'offset' => '0'],
            ['run' => 'initial', 'offset' => -1],
        ] as $anchor) {
            yield 'invalid anchor ' . json_encode($anchor, \JSON_THROW_ON_ERROR) => [
                ['inserts' => [['after' => $anchor] + $insert]] + $valid,
            ];
        }
        foreach ([
            ['run' => 'missing', 'start' => 0, 'end' => 1],
            ['run' => 'initial', 'start' => '0', 'end' => 1],
            ['run' => 'initial', 'start' => 0, 'end' => '1'],
            ['run' => 'initial', 'start' => -1, 'end' => 1],
            ['run' => 'initial', 'start' => 0, 'end' => 0],
        ] as $deletion) {
            yield 'invalid interval ' . json_encode($deletion, \JSON_THROW_ON_ERROR) => [
                ['deletes' => [$deletion]] + $valid,
            ];
        }
        yield 'invalid id' => [['id' => 'bad'] + $valid];
        yield 'empty transaction' => [$valid];
        yield 'missing inserts' => [['inserts' => null] + $valid];
        yield 'scalar insert' => [['inserts' => [1]] + $valid];
        yield 'scalar anchor' => [['inserts' => [['id' => self::A . ':0', 'text' => 'x', 'after' => 1]]] + $valid];
        yield 'scalar deletion' => [['deletes' => [1]] + $valid];
        yield 'bad insertion' => [['inserts' => [['id' => 'bad', 'text' => 'x', 'after' => null]]] + $valid];
        yield 'bad deletion' => [['deletes' => [['run' => 'initial', 'start' => 0, 'end' => 2]]] + $valid];
        yield 'unknown operation' => [['__className' => 'Unknown'] + $valid];
    }

    /** @param array<string, mixed> $operation */
    #[DataProvider('malformedOperations')]
    public function testMalformedOperationsAreRejected(array $operation): void
    {
        $this->expectException(InvalidDraftEventException::class);
        new DraftSource()->apply('a', [], [$operation], 1);
    }

    public function testSequentialCharacterInsertionsDoNotHaveARecursiveDepthLimit(): void
    {
        $inserts = [];
        for ($i = 0; $i < 512; ++$i) {
            $inserts[] = [
                'id' => self::A . ':' . $i,
                'text' => 'x',
                'after' => ['run' => 0 === $i ? 'initial' : self::A . ':' . ($i - 1), 'offset' => 0],
            ];
        }
        $result = new DraftSource()->apply(
            'a',
            [],
            [[
                '__className' => 'SourceTransaction',
                'id' => self::A,
                'clock' => 1,
                'inserts' => $inserts,
                'deletes' => [],
            ]],
            1,
        );
        self::assertSame('a' . str_repeat('x', 512), $result['text']);
    }

    public function testLargeDeletionDescriptorsAreAcceptedWithinTheJournalByteLimit(): void
    {
        $deletes = array_fill(0, 2050, ['run' => 'initial', 'start' => 0, 'end' => 1]);
        $result = new DraftSource()->apply(
            'abc',
            [],
            [[
                '__className' => 'SourceTransaction',
                'id' => self::A,
                'clock' => 1,
                'inserts' => [],
                'deletes' => $deletes,
            ]],
            1,
        );
        self::assertSame('bc', $result['text']);
        self::assertSame($deletes, $result['operations'][0]['deletes']);
    }

    public function testNewOperationsCannotJumpTheObservedLogicalClock(): void
    {
        $this->expectException(InvalidDraftEventException::class);
        new DraftSource()->apply('a', [], [$this->insert(self::A, 'x', null, 9_007_199_254_740_991)], 1);
    }

    public function testStoredHistoryClocksRemainReplayableAndNewOperationsCanAdvanceOneStep(): void
    {
        $history = [$this->insert(self::A, 'x', null, 100) + ['actor' => 1]];
        $result = new DraftSource()->apply('a', $history, [$this->insert(self::B, 'y', null, 101)], 1);
        self::assertSame('yxa', $result['text']);
    }

    public function testDuplicateOperationIdsCannotOverwriteProvenance(): void
    {
        $operation = $this->insert(self::A, 'x', null);
        $this->expectException(InvalidDraftEventException::class);
        new DraftSource()->apply('a', [], [$operation, $operation], 1);
    }

    public function testUnicodeIntervalsUseCodepointsAndRetainSeparatedVisiblePieces(): void
    {
        $operation = [
            '__className' => 'SourceTransaction',
            'id' => self::A,
            'clock' => 1,
            'inserts' => [],
            'deletes' => [
                ['run' => 'initial', 'start' => 6, 'end' => 8],
                ['run' => 'initial', 'start' => 1, 'end' => 3],
                ['run' => 'initial', 'start' => 2, 'end' => 4],
            ],
        ];
        self::assertSame('😀dehij', new DraftSource()->apply('😀abcdefghij', [], [$operation], 1)['text']);
        $this->expectException(InvalidDraftEventException::class);
        new DraftSource()->apply('😀', [], [$this->insert(self::A, 'x', ['run' => 'initial', 'offset' => 1])], 1);
    }

    public function testContainedAndDisjointDeletionMasksPreserveTheOuterMask(): void
    {
        $operation = [
            '__className' => 'SourceTransaction',
            'id' => self::A,
            'clock' => 1,
            'inserts' => [],
            'deletes' => [
                ['run' => 'initial', 'start' => 7, 'end' => 8],
                ['run' => 'initial', 'start' => 1, 'end' => 5],
                ['run' => 'initial', 'start' => 2, 'end' => 3],
            ],
        ];
        self::assertSame('afgij', new DraftSource()->apply('abcdefghij', [], [$operation], 1)['text']);
    }

    public function testInsertedUnicodeRunsRejectByteOffsetsAndAllowFullCodepointDeletion(): void
    {
        $subject = new DraftSource();
        $state = $subject->apply('', [], [$this->insert(self::A, '😀', null)], 1);
        $delete = [
            '__className' => 'SourceTransaction',
            'id' => self::B,
            'clock' => 2,
            'inserts' => [],
            'deletes' => [['run' => self::A . ':0', 'start' => 0, 'end' => 1]],
        ];
        self::assertSame('', $subject->apply('', $state['events'], [$delete], 1)['text']);
        $this->expectException(InvalidDraftEventException::class);
        $subject->apply(
            '',
            $state['events'],
            [$this->insert(self::B, 'x', ['run' => self::A . ':0', 'offset' => 1], 2)],
            1,
        );
    }

    public function testToggleTieUsesIdAndRejectsNonBooleanState(): void
    {
        $subject = new DraftSource();
        $state = $subject->apply('a', [], [$this->insert(self::A, 'x', null)], 1);
        $high = $this->toggle(self::C, self::A, false, 2);
        $low = $this->toggle(self::B, self::A, true, 2);
        self::assertSame('a', $subject->apply('a', $state['events'], [$high, $low], 1)['text']);
        self::assertSame('a', $subject->apply('a', $state['events'], [$low, $high], 1)['text']);
        $this->expectException(InvalidDraftEventException::class);
        $subject->apply('a', $state['events'], [['active' => 1] + $high], 1);
    }

    public function testStoredSafeIntegerBoundaryRemainsReplayable(): void
    {
        $operation = $this->insert(self::A, 'x', null, 9_007_199_254_740_991) + ['actor' => 1];
        self::assertSame('xa', new DraftSource()->apply('a', [$operation], [], 1)['text']);
        $operation['clock'] = 9_007_199_254_740_992;
        $this->expectException(InvalidDraftEventException::class);
        new DraftSource()->apply('a', [$operation], [], 1);
    }

    public function testRunLimitIncludesTheImplicitInitialRun(): void
    {
        $id = self::A;
        $inserts = [];
        for ($i = 0; $i < DraftSource::MAX_RUNS; ++$i) {
            $inserts[] = ['id' => $id . ':' . $i, 'text' => 'x', 'after' => null];
        }
        $operation = [
            '__className' => 'SourceTransaction',
            'id' => $id,
            'clock' => 1,
            'inserts' => $inserts,
            'deletes' => [],
        ];
        $this->expectException(DraftTooLargeException::class);
        new DraftSource()->apply('', [], [$operation], 1);
    }

    public function testRunCountIsBounded(): void
    {
        $events = [];
        for ($transaction = 0; $transaction < 5; ++$transaction) {
            $id = 'transaction-id-000000-' . $transaction;
            $inserts = [];
            for ($i = 0; $i < 2048; ++$i) {
                $inserts[] = ['id' => $id . ':' . $i, 'text' => 'x', 'after' => null];
            }
            $events[] = [
                '__className' => 'SourceTransaction',
                'id' => $id,
                'clock' => 1,
                'inserts' => $inserts,
                'deletes' => [],
            ];
        }
        $this->expectException(DraftTooLargeException::class);
        new DraftSource()->apply('a', [], $events, 1);
    }

    /** @return iterable<string, array{int}> */
    public static function seeds(): iterable
    {
        foreach ([1, 2, 3, 5, 8, 13, 21, 34] as $seed) {
            yield "seed {$seed}" => [$seed];
        }
    }

    /** Appending through the stored index renders what a rebuild of the whole history renders. */
    #[DataProvider('seeds')]
    public function testIndexedAppendsMatchAFullRebuild(int $seed): void
    {
        mt_srand($seed);
        $source = new DraftSource();
        $initial = 'héllo';
        $lengths = ['initial' => 5];
        $transactions = [];
        $clock = 0;
        $chained = $source->apply($initial, [], [], 1);
        for ($n = 0; $n < 300; ++$n) {
            $id = sprintf('op-%04d-%011d', $n, $seed);
            $clock = 0 === mt_rand(0, 4) && $clock > 0 ? mt_rand(1, $clock) : $clock + 1;
            if ([] !== $transactions && 0 === mt_rand(0, 6)) {
                $operation = [
                    '__className' => 'SourceToggle',
                    'id' => $id,
                    'target' => $transactions[mt_rand(0, \count($transactions) - 1)],
                    'active' => 0 === mt_rand(0, 1),
                    'clock' => $clock,
                ];
            } else {
                $inserts = [];
                $anchors = [];
                for ($i = mt_rand(0, 2); $i > 0; --$i) {
                    $runs = array_keys(array_filter($lengths));
                    $after = 0 === mt_rand(0, 9)
                        ? null
                        : (static function () use ($runs, $lengths): array {
                            $run = $runs[mt_rand(0, \count($runs) - 1)];

                            return ['run' => $run, 'offset' => mt_rand(0, $lengths[$run] - 1)];
                        })();
                    $anchors[] = $after;
                    $inserts[] = [
                        'id' => $id . ':' . \count($inserts),
                        'text' => ['a', 'bc', 'é', '😀d'][mt_rand(0, 3)],
                        'after' => $after,
                    ];
                }
                $deletes = [];
                for ($i = [] === $inserts ? 1 : mt_rand(0, 1); $i > 0; --$i) {
                    $runs = array_keys(array_filter($lengths));
                    $run = $runs[mt_rand(0, \count($runs) - 1)];
                    $start = mt_rand(0, $lengths[$run] - 1);
                    $deletes[] = ['run' => $run, 'start' => $start, 'end' => mt_rand($start + 1, $lengths[$run])];
                }
                $operation = [
                    '__className' => 'SourceTransaction',
                    'id' => $id,
                    'clock' => $clock,
                    'inserts' => $inserts,
                    'deletes' => $deletes,
                ];
                foreach ($inserts as $insert) {
                    $lengths[$insert['id']] = mb_strlen($insert['text']);
                }
                $transactions[] = $id;
            }
            $expected = $source->apply($initial, $chained['events'], [$operation], 1);
            $chained = $source->apply(
                $initial,
                $chained['events'],
                [$operation],
                1,
                $chained['index'],
                $chained['text'],
            );
            self::assertSame($expected['text'], $chained['text'], "operation {$n}");
            self::assertSame(
                self::canonical($expected['index']['pieces']),
                self::canonical($chained['index']['pieces']),
                "operation {$n}",
            );
            self::assertSame($expected['index']['count'], $chained['index']['count']);
            self::assertSame($expected['index']['clock'], $chained['index']['clock']);
            self::assertEqualsCanonicalizing(
                array_keys($expected['index']['ids']),
                array_keys($chained['index']['ids']),
            );
            self::assertSame($expected['index']['lengths'], $chained['index']['lengths']);
            $clock = $chained['index']['clock'];
        }
        self::assertSame($chained['text'], $source->apply($initial, $chained['events'], [], 1)['text']);
    }

    public function testIndexedAppendPlacesTheNewestRunFirstAmongItsSiblings(): void
    {
        $source = new DraftSource();
        $first = $source->apply('ab', [], [$this->insert(self::A, 'X', ['run' => 'initial', 'offset' => 0])], 1);
        $second = $source->apply(
            'ab',
            $first['events'],
            [$this->insert(self::B, 'Y', ['run' => 'initial', 'offset' => 0], 2)],
            1,
            $first['index'],
            $first['text'],
        );
        self::assertSame('aYXb', $second['text']);
        self::assertSame(
            [
                ['initial', 0, 1, true],
                [self::B . ':0', 0, 1, true],
                [self::A . ':0', 0, 1, true],
                ['initial', 1, 2, true],
            ],
            $second['index']['pieces'],
        );
    }

    public function testIndexedAppendIgnoresAnIndexOfAnotherHistory(): void
    {
        $source = new DraftSource();
        $first = $source->apply('ab', [], [$this->insert(self::A, 'X', null)], 1);
        $stale = $source->apply('ab', [], [$this->insert(self::B, 'Y', null)], 1, $first['index'], 'stale');
        self::assertSame('Yab', $stale['text']);
        $version = $source->apply(
            'ab',
            $first['events'],
            [$this->insert(self::B, 'Y', null, 2)],
            1,
            ['v' => 0] + $first['index'],
            'stale',
        );
        self::assertSame('YXab', $version['text']);
    }

    /** @return iterable<string, array{string, list<array<string, mixed>>, string}> */
    public static function sharedHistories(): iterable
    {
        /** @var list<array{name: string, initial: string, events: list<array<string, mixed>>, text: string}> $cases */
        $cases = json_decode(
            (string) file_get_contents(\dirname(__DIR__, 2) . '/Fixtures/wire/source-histories.json'),
            true,
            flags: \JSON_THROW_ON_ERROR,
        );
        foreach ($cases as $case) {
            yield $case['name'] => [$case['initial'], $case['events'], $case['text']];
        }
    }

    /** The browser's SourceAdapter renders these same histories (tests/vitest/draft/source-wire.test.js).
     * @param list<array<string, mixed>> $events
     */
    #[DataProvider('sharedHistories')]
    public function testSharedHistoriesRenderAsTheBrowserRendersThem(string $initial, array $events, string $text): void
    {
        $source = new DraftSource();
        self::assertSame($text, $source->apply($initial, $events, [], 0)['text']);
        $appended = ['events' => [], 'index' => null, 'text' => null];
        foreach ($events as $event) {
            $actor = \is_int($event['actor'] ?? null) ? $event['actor'] : 0;
            unset($event['actor']);
            $appended = $source->apply(
                $initial,
                $appended['events'],
                [$event],
                $actor,
                $appended['index'],
                $appended['text'],
            );
        }
        self::assertSame($text, $appended['text']);
    }

    /** A page-rendered text of the right length that no rebuild renders: only the indexed path carries it forward. */
    private const string SENTINEL = 'qrs';

    /** @return array{text: string, events: list<array<string, mixed>>, operations: list<array<string, mixed>>, index: array<string, mixed>, rebuilt: bool} */
    private function indexed(): array
    {
        return new DraftSource()->apply('ab', [], [$this->insert(self::A, 'X', [
            'run' => 'initial',
            'offset' => 0,
        ])], 1);
    }

    public function testExtendReadsTheHistoryOnlyToRebuild(): void
    {
        $base = $this->indexed();
        $reads = new \ArrayObject();
        $history = static function () use ($reads, $base): array {
            $reads->append(true);

            return $base['events'];
        };
        $placed = new DraftSource()->extend(
            'ab',
            $history,
            [$this->insert(self::B, 'Y', null, 2)],
            1,
            $base['index'],
            $base['text'],
        );
        self::assertCount(0, $reads);
        self::assertSame('YaXb', $placed['text']);
        self::assertArrayNotHasKey('events', $placed);
        self::assertFalse($placed['rebuilt']);
        $rebuilt = new DraftSource()->extend(
            'ab',
            $history,
            [$this->toggle(self::B, self::A, false, 2)],
            1,
            $base['index'],
            $base['text'],
        );
        self::assertCount(1, $reads);
        self::assertSame('ab', $rebuilt['text']);
        self::assertSame(2, $rebuilt['index']['count']);
        self::assertTrue($rebuilt['rebuilt']);
    }

    public function testAPackedIndexKeepsItsOrderInListsAndUnpacksAsItWas(): void
    {
        $base = $this->indexed();
        $result = new DraftSource()->apply(
            'ab',
            $base['events'],
            [
                $this->insert('1234567890123456', 'Y', ['run' => self::A . ':0', 'offset' => 0], 2),
                [
                    '__className' => 'SourceTransaction',
                    'id' => self::C,
                    'clock' => 3,
                    'inserts' => [],
                    'deletes' => [['run' => 'initial', 'start' => 0, 'end' => 1]],
                ],
            ],
            1,
        );
        $packed = DraftSource::pack($result['index']);
        self::assertSame(['initial', self::A . ':0', '1234567890123456:0'], $packed['runs']);
        self::assertSame([2, 1, 1], $packed['lengths']);
        self::assertSame([self::A, '1234567890123456', self::C], $packed['ids']);
        self::assertSame([0, 0, 1, 0, 1, 0, 1, 1, 2, 0, 1, 1, 0, 1, 2, 1], $packed['pieces']);
        self::assertSame($result['index'], DraftSource::unpack($packed));
        // A JSON column keeps lists as they are.
        /** @var array<string, mixed> $stored */
        $stored = json_decode(json_encode($packed, \JSON_THROW_ON_ERROR), true, flags: \JSON_THROW_ON_ERROR);
        self::assertSame($result['index'], DraftSource::unpack($stored));
        self::assertNull(DraftSource::unpack(['v' => 1] + $packed));
        self::assertNull(DraftSource::unpack([]));
        // An index whose lists do not match is rebuilt as one of another version is.
        foreach ([
            'runs' => ['runs' => null],
            'lengths' => ['lengths' => null],
            'lengths of other runs' => ['lengths' => [2, 1]],
            'ids' => ['ids' => null],
            'pieces' => ['pieces' => null],
            'a partial piece' => ['pieces' => [0, 0, 1]],
        ] as $case => $change) {
            self::assertNull(DraftSource::unpack($change + $packed), $case);
        }
    }

    public function testExtendCatchesAnIndexUpWithTheStoredEventsAfterIt(): void
    {
        $base = $this->indexed();
        $stored = ['actor' => 2] + $this->insert(self::B, 'Y', ['run' => self::A . ':0', 'offset' => 0], 2);
        $result = new DraftSource()->extend(
            'ab',
            static fn(): array => throw new \LogicException('The index places them.'),
            [$this->insert(self::C, 'Z', ['run' => 'initial', 'offset' => 1], 3)],
            1,
            $base['index'],
            self::SENTINEL,
            [$stored],
        );
        self::assertSame('qrYsZ', $result['text']);
        self::assertSame([self::C], array_column($result['operations'], 'id'));
        self::assertSame([3, 3], [$result['index']['count'], $result['index']['clock']]);
        self::assertFalse($result['rebuilt']);
    }

    public function testIndexedAppendCarriesTheStoredTextForward(): void
    {
        $base = $this->indexed();
        self::assertSame('aXb', $base['text']);
        $result = new DraftSource()->apply(
            'ab',
            $base['events'],
            [
                $this->insert(self::B, 'Y', ['run' => self::A . ':0', 'offset' => 0], 2),
                $this->insert(self::C, 'Z', ['run' => 'initial', 'offset' => 1], 3),
            ],
            1,
            $base['index'],
            self::SENTINEL,
        );
        self::assertSame('qrYsZ', $result['text']);
        self::assertCount(3, $result['events']);
        self::assertSame(3, $result['index']['count']);
        self::assertSame(3, $result['index']['clock']);
        self::assertSame([self::A, self::B, self::C], array_keys($result['index']['ids']));
    }

    public function testIndexedAppendLeavesOlderClocksTogglesAndSharedAnchorsToARebuild(): void
    {
        $base = $this->indexed();
        $older = new DraftSource()->apply(
            'ab',
            $base['events'],
            [$this->insert(self::B, 'Y', null, 1)],
            1,
            $base['index'],
            self::SENTINEL,
        );
        self::assertSame('YaXb', $older['text']);
        $toggle = new DraftSource()->apply(
            'ab',
            $base['events'],
            [$this->toggle(self::B, self::A, false, 2)],
            1,
            $base['index'],
            self::SENTINEL,
        );
        self::assertSame('ab', $toggle['text']);
        $shared = [
            '__className' => 'SourceTransaction',
            'id' => self::B,
            'clock' => 2,
            'inserts' => [
                ['id' => self::B . ':0', 'after' => ['run' => 'initial', 'offset' => 1], 'text' => 'Y'],
                ['id' => self::B . ':1', 'after' => ['run' => 'initial', 'offset' => 1], 'text' => 'Z'],
            ],
            'deletes' => [],
        ];
        self::assertSame(
            'aXbYZ',
            new DraftSource()->apply('ab', $base['events'], [$shared], 1, $base['index'], self::SENTINEL)['text'],
        );
    }

    public function testIndexedAppendTellsAnchorsApartByRunAndByOffset(): void
    {
        $base = $this->indexed();
        $operation = [
            '__className' => 'SourceTransaction',
            'id' => self::B,
            'clock' => 2,
            'inserts' => [
                ['id' => self::B . ':0', 'after' => ['run' => 'initial', 'offset' => 0], 'text' => '1'],
                ['id' => self::B . ':1', 'after' => ['run' => self::A . ':0', 'offset' => 0], 'text' => '2'],
                ['id' => self::B . ':2', 'after' => ['run' => 'initial', 'offset' => 1], 'text' => '3'],
                ['id' => self::B . ':3', 'after' => null, 'text' => '4'],
            ],
            'deletes' => [],
        ];
        $result = new DraftSource()->apply('ab', $base['events'], [$operation], 1, $base['index'], self::SENTINEL);
        self::assertSame('4q1r2s3', $result['text']);
    }

    public function testAnIndexWithoutItsTextRebuilds(): void
    {
        $base = $this->indexed();
        $result = new DraftSource()->apply(
            'ab',
            $base['events'],
            [$this->insert(self::B, 'Y', null, 2)],
            1,
            $base['index'],
        );
        self::assertSame('YaXb', $result['text']);
    }

    public function testIndexedAppendLeavesTwoRunsAtTheStartToARebuild(): void
    {
        $base = $this->indexed();
        $operation = [
            '__className' => 'SourceTransaction',
            'id' => self::B,
            'clock' => 2,
            'inserts' => [
                ['id' => self::B . ':0', 'after' => null, 'text' => '1'],
                ['id' => self::B . ':1', 'after' => null, 'text' => '2'],
            ],
            'deletes' => [],
        ];
        self::assertSame(
            '12aXb',
            new DraftSource()->apply('ab', $base['events'], [$operation], 1, $base['index'], self::SENTINEL)['text'],
        );
    }

    public function testIndexedAppendStillBoundsTheClock(): void
    {
        $base = $this->indexed();
        $this->expectException(InvalidDraftEventException::class);
        new DraftSource()->apply(
            'ab',
            $base['events'],
            [$this->insert(self::B, 'Y', null, 3)],
            1,
            $base['index'],
            self::SENTINEL,
        );
    }

    public function testIndexedDeletionsRemoveTheirVisibleTextOnly(): void
    {
        $base = new DraftSource()->apply(
            'abcdef',
            [],
            [[
                '__className' => 'SourceTransaction',
                'id' => self::A,
                'clock' => 1,
                'inserts' => [['id' => self::A . ':0', 'after' => ['run' => 'initial', 'offset' => 2], 'text' => 'XY']],
                'deletes' => [['run' => 'initial', 'start' => 1, 'end' => 2]],
            ]],
            1,
        );
        self::assertSame('acXYdef', $base['text']);
        // The deletion crosses the hidden "b", the inserted run between "c" and "d", and ends inside "e".
        $delete = [
            '__className' => 'SourceTransaction',
            'id' => self::B,
            'clock' => 2,
            'inserts' => [],
            'deletes' => [['run' => 'initial', 'start' => 0, 'end' => 5]],
        ];
        $result = new DraftSource()->apply('abcdef', $base['events'], [$delete], 1, $base['index'], 'ACXYDEF');
        self::assertSame('XYF', $result['text']);
        self::assertSame(
            [
                ['initial', 0, 1, false],
                ['initial', 1, 2, false],
                ['initial', 2, 3, false],
                [self::A . ':0', 0, 2, true],
                ['initial', 3, 5, false],
                ['initial', 5, 6, true],
            ],
            $result['index']['pieces'],
        );
    }

    public function testARebuildRecordsNoEmptyPiece(): void
    {
        $result = new DraftSource()->apply('', [], [$this->insert(self::A, 'X', null)], 1);
        self::assertSame([[self::A . ':0', 0, 1, true]], $result['index']['pieces']);
        self::assertSame(DraftSource::INDEX_VERSION, $result['index']['v']);
    }

    /** Adjacent pieces of one run with one visibility are one piece.
     * @param list<array{0: string, 1: int, 2: int, 3: bool}> $pieces
     * @return list<array{0: string, 1: int, 2: int, 3: bool}>
     */
    private static function canonical(array $pieces): array
    {
        $merged = [];
        foreach ($pieces as $piece) {
            $last = array_key_last($merged);
            if (
                null !== $last
                && $merged[$last][0] === $piece[0]
                && $merged[$last][2] === $piece[1]
                && $merged[$last][3] === $piece[3]
            ) {
                $merged[$last][2] = $piece[2];
            } else {
                $merged[] = $piece;
            }
        }

        return $merged;
    }
}
