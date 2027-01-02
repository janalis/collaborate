<?php

declare(strict_types=1);

namespace Drupal\collaborate\Bridge;

/** The controls of a record's form, by name: which values of its entity they hold, and those out of the draft. */
final class LoadedControls
{
    /** Where a widget that edits the referenced entity in place puts its form. */
    private const array SUBFORMS = ['subform', 'inline_entity_form'];

    /** @var array<string, string|array<array-key, mixed>> what the controls out of the draft start from, by name */
    public array $left = [];

    /** @var array<string, array<int, string>> the keys of a keyed widget's items, by its name and their delta */
    private array $keys = [];

    /** @var array<string, array<string, true>> the names a control's goes on with, by each name it starts with */
    private array $parts = [];

    /** @var array<string, true> the fields a control holds whole: a select's, radios', checkboxes' */
    private array $whole = [];

    public function add(string $name, bool $checkbox): void
    {
        $segments = ItemKeys::segments($name);
        $this->whole[ItemKeys::name($segments)] = true;
        if ($checkbox && 2 === \count($segments)) {
            $this->whole[$segments[0]] = true;
        }
        foreach (array_keys($segments) as $index) {
            $path = ItemKeys::name(\array_slice($segments, 0, $index + 1));
            $this->parts[$path] ??= [];
            foreach (\array_slice($segments, $index + 1) as $part) {
                // What follows is the referenced entity's.
                if (\in_array($part, self::SUBFORMS, true)) {
                    break;
                }
                $this->parts[$path][$part] = true;
            }
        }
    }

    /** An item's hidden delta, which its name gives the key of. */
    public function key(string $name, int $delta): void
    {
        $row = \array_slice(ItemKeys::segments($name), 0, -1);
        $key = array_pop($row) ?? '';
        $this->keys[ItemKeys::name($row)][$delta] = $key;
    }

    public function has(string $path): bool
    {
        return isset($this->parts[$path]);
    }

    /** Whether a control of the field holds a property of its items. */
    public function holds(string $path, string $property, bool $main): bool
    {
        return isset($this->parts[$path][$property]) || $main && isset($this->whole[$path]);
    }

    /** The name of the form a field's item edits its entity in, or null. */
    public function subform(string $path, int $delta): ?string
    {
        foreach (self::SUBFORMS as $subform) {
            $name = $path . '[' . ($this->keys[$path][$delta] ?? $delta) . '][' . $subform . ']';
            if ($this->has($name)) {
                return $name;
            }
        }

        return null;
    }
}
