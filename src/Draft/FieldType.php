<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Draft;

/**
 * The kinds of field state a draft journals, as a schema field's `type` names them: the browser's adapters and the
 * stored rows use the same strings.
 */
final class FieldType
{
    /** Plain text edited by text operations. */
    public const string TEXT = 'text';

    /** CKEditor 5's model: the journal keeps the operations, the browser renders them. */
    public const string RICH = 'rich';

    /** A whole value replaced at once: a choice, a checkbox, a number. */
    public const string VALUE = 'value';

    /** A headless source, edited by run-provenance transactions ({@see DraftSource}). */
    public const string SOURCE = 'source';

    /** A collection's entries, in their saved order. */
    public const string COLLECTION = 'collection';

    /** One collection entry: whether it is alive, its position and its record. */
    public const string MEMBER = 'member';
}
