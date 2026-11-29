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
     *
     * @return array<string, mixed> the payload the journal stores and replays
     */
    public function apply(array &$state, array $event, int $version, int $userId, ?int $maxTextBytes): array
    {
        $kind = \is_string($event['kind'] ?? null) ? $event['kind'] : '';
        if ('operations' === $kind && FieldType::SOURCE === $state['type']) {
            return $this->source($state, $event, $version, $userId, $maxTextBytes);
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
     *
     * @return array<string, mixed>
     */
    private function source(array &$state, array $event, int $version, int $userId, ?int $maxTextBytes): array
    {
        $operations = $this->validator->operations($event['operations'] ?? null, $version);
        // @infection-ignore-all: without the stored text DraftSource rebuilds, which renders the same text (DraftSourceTest pins the indexed path).
        $rendered = \is_string($state['value']) ? $state['value'] : null;
        $result = $this->source->apply(
            (string) $state['initial'],
            $state['sourceEvents'] ?? [],
            $operations,
            $userId,
            $state['sourceIndex'] ?? null,
            $rendered,
        );
        if (\strlen($result['text']) > min($maxTextBytes ?? DraftSource::MAX_BYTES, DraftSource::MAX_BYTES)) {
            throw new DraftTooLargeException('Collaborate source exceeds its source limit.');
        }
        $state['value'] = $result['text'];
        $state['sourceEvents'] = $result['events'];
        $state['sourceIndex'] = $result['index'];
        $state['version'] = $version + \count($operations);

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
