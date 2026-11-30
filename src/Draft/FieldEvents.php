<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Draft;

/**
 * What an accepted event does to its field's state, by the field's type: the journal checks the draft, the batch
 * identity and the versions first, then stores the payload this returns.
 *
 * @phpstan-import-type Field from DraftJournal
 *
 * @internal the journal's own
 */
final readonly class FieldEvents
{
    /**
     * The operations a source field's stored index may fall behind its history by: an append catches it up from the
     * batches after it, and stores it again past this many, or after reading and rendering the whole history.
     */
    public const int INDEX_EVERY = 4;

    public function __construct(
        private EventValidator $validator,
        private DraftText $text,
        private DraftSource $source = new DraftSource(),
    ) {}

    /**
     * @param Field $state the field, updated in place
     * @param array<string, mixed> $event
     * @param int $version the field's model version the event follows on from
     * @param int|null $maxTextBytes the largest text a `text` or `source` field may hold
     * @param SourceHistory $history a source field's stored operations and index, read only when needed
     * @param array{operations: int, text: string, index: array<string, mixed>}|null $index set to the source index
     *     the journal stores with the event's batch, or null when the stored one stays
     *
     * @return array<string, mixed> the payload the journal stores and replays
     */
    public function apply(
        array &$state,
        array $event,
        int $version,
        int $userId,
        ?int $maxTextBytes,
        SourceHistory $history,
        ?array &$index = null,
    ): array {
        $index = null;
        $kind = \is_string($event['kind'] ?? null) ? $event['kind'] : '';
        if ('operations' === $kind && FieldType::SOURCE === $state['type']) {
            return $this->source($state, $event, $version, $userId, $maxTextBytes, $history, $index);
        }
        if ('operations' === $kind && \in_array($state['type'], [FieldType::TEXT, FieldType::RICH], true)) {
            return $this->text($state, $event, $version, $maxTextBytes);
        }
        if (
            'value' === $kind
            && \array_key_exists('value', $event)
            && \in_array($state['type'], [FieldType::VALUE, FieldType::MEMBER], true)
        ) {
            return $this->value($state, $event, $version);
        }

        throw new InvalidDraftEventException('Unknown Collaborate event kind.');
    }

    /**
     * @param Field $state
     * @param array<string, mixed> $event
     * @param array{operations: int, text: string, index: array<string, mixed>}|null $store
     *
     * @return array<string, mixed>
     */
    private function source(
        array &$state,
        array $event,
        int $version,
        int $userId,
        ?int $maxTextBytes,
        SourceHistory $history,
        ?array &$store,
    ): array {
        $operations = $this->validator->operations($event['operations'] ?? null, $version);
        // A source field's version counts its operations: the stored index and the batches after it make up the
        // history only when they count as many, and the field's own batches outlive no Discard or compaction.
        // Only transactions that follow on from the latest clock are placed into the index: an undo, or a concurrent
        // edit of an older clock, reads the history whole, and no index first.
        // @infection-ignore-all: a row without the clock has no index yet, or one written by 0.7.1, whose next transaction
        // has a clock past 1: a default from -1 to 1 reads the index alike, or reads none where there is none.
        $latest = $state['sourceClock'] ?? 0;
        $placed = [] === array_filter(
            $operations,
            static fn(array $operation): bool => (
                'SourceTransaction' !== ($operation['__className'] ?? null)
                || !\is_int($operation['clock'] ?? null)
                || $operation['clock'] <= $latest
            ),
        );
        $stored = $placed ? $history->index() : null;
        $index = null === $stored ? null : DraftSource::unpack($stored['index']);
        $since = [];
        if (null !== $stored && null !== $index) {
            $since = $history->since($stored['revision']);
            if (($stored['operations'] + \count($since)) !== $version) {
                $index = null;
            }
        }
        $result = $this->source->extend(
            (string) $state['initial'],
            $history->all(...),
            $operations,
            $userId,
            $index,
            $stored['text'] ?? null,
            $since,
        );
        if (\strlen($result['text']) > min($maxTextBytes ?? DraftSource::MAX_BYTES, DraftSource::MAX_BYTES)) {
            throw new DraftTooLargeException('Collaborate source exceeds its source limit.');
        }
        $state['value'] = $result['text'];
        // The field's batches hold its operations: a row written before they did loses its copy.
        unset($state['sourceEvents']);
        // An id of digits alone comes back from the index's keys as an integer.
        $state['sourceHead'] = (string) array_key_last($result['index']['ids']);
        $state['sourceClock'] = $result['index']['clock'];
        $state['version'] = $version + \count($operations);
        // The index of a whole new reading is stored at once: until then, every append would read the history again.
        // @infection-ignore-all: without a stored index the history is read whole, so its count of 0 is never compared.
        if ($result['rebuilt'] || ($result['index']['count'] - ($stored['operations'] ?? 0)) >= self::INDEX_EVERY) {
            $store = [
                'operations' => $result['index']['count'],
                'text' => $result['text'],
                'index' => DraftSource::pack($result['index']),
            ];
        }

        return ['operations' => $result['operations']];
    }

    /**
     * @param Field $state
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    private function text(array &$state, array $event, int $version, ?int $maxTextBytes): array
    {
        $operations = $this->validator->operations($event['operations'] ?? null, $version);
        // The server renders plain text, for size limits and conflicts; CKEditor's model is the browser's to render.
        if (FieldType::TEXT === $state['type']) {
            $result = $this->text->apply((string) $state['value'], $state['graveyardLength'] ?? 0, $operations);
            if (null !== $maxTextBytes && \strlen($result['text']) > $maxTextBytes) {
                throw new DraftTooLargeException('Collaborate text exceeds its source limit.');
            }
            $state['value'] = $result['text'];
            $state['graveyardLength'] = $result['graveyard'];
        }
        $state['version'] = $version + \count($operations);

        return ['operations' => $operations];
    }

    /**
     * @param Field $state
     * @param array<string, mixed> $event
     *
     * @return array<string, mixed>
     */
    private function value(array &$state, array $event, int $version): array
    {
        $payload = $this->validator->value($event, $state['type']);
        if (FieldType::MEMBER === $state['type']) {
            // A removed entry is a tombstone; a concurrent reorder cannot resurrect it.
            if (
                \is_array($state['value'])
                && false === ($state['value']['alive'] ?? null)
                && null !== $state['version']
            ) {
                $payload['value'] = $state['value'];
            }
        }
        $state['value'] = $payload['value'];
        $state['version'] = $version + 1;

        return $payload;
    }
}
