<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Form;

use Janalis\Collaborate\CollaborateBundle;
use Janalis\Collaborate\Doctrine\RecordIdentifier;
use Janalis\Collaborate\Draft\DraftJournal;
use Janalis\Collaborate\Draft\FieldKeyResolver;
use Janalis\Collaborate\Draft\FieldKeyResolverInterface;
use Janalis\Collaborate\Draft\FieldNames;
use Janalis\Collaborate\Draft\RecordId;
use Janalis\Collaborate\Draft\RecordIdentifierInterface;
use Symfony\Component\AssetMapper\ImportMap\ImportMapConfigReader;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Form\DataMapperInterface;
use Symfony\Component\Form\DataTransformerInterface;
use Symfony\Component\Form\Form;
use Symfony\Component\Form\FormConfigBuilder;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Util\InheritDataAwareIterator;

/**
 * Describes the editable fields of a shared root form: the field schema its draft is scoped by and the grant
 * signs, each field with its key, kind and the value its control shows. {@see CollaborateFormExtension}
 * builds it from its own arguments.
 *
 * @phpstan-import-type SchemaField from DraftJournal
 * @phpstan-import-type Options from CollaborateFormExtension
 *
 * @internal
 */
final class FormSchemaDescriber
{
    /** Block prefixes of the controls whose value never enters a draft. */
    private const array UNEDITABLE = ['password', 'hidden', 'file', 'button', 'submit', 'reset'];

    /** Block prefixes of the controls a draft edits as plain text. */
    private const array TEXT = ['text', 'textarea', 'email', 'url', 'tel', 'search'];

    /** @var list<string> */
    private array $richText;

    private ?string $schemaOption;

    private ?string $editorVersion;

    private string $positionField;

    /** @var list<string> */
    private array $sensitive;

    /**
     * @param \WeakMap<FormInterface, string> $lists the collections the extension rekeyed by stable keys the record
     *   does not store, shared with it: their entries are read from their children
     * @param Options $options the `collaborate.drafts` configuration
     */
    public function __construct(
        private readonly \WeakMap $lists,
        private readonly RecordIdentifierInterface $identifier = new RecordIdentifier(),
        private readonly FieldKeyResolverInterface $keys = new FieldKeyResolver(),
        private readonly ?ImportMapConfigReader $importMap = null,
        array $options = [],
    ) {
        $this->richText = $options['rich_text']['block_prefixes'] ?? [];
        $this->schemaOption = $options['rich_text']['schema_option'] ?? null;
        $this->editorVersion = $options['rich_text']['ckeditor_version'] ?? null;
        $this->positionField = $options['position_field'] ?? CollaborateFormExtension::POSITION_FIELD;
        $this->sensitive = array_map(static fn(string $name): string => strtolower(str_replace(
            ['_', '-'],
            '',
            $name,
        )), $options['sensitive_fields'] ?? CollaborateBundle::SENSITIVE_FIELDS);
    }

    /** @return array<string, SchemaField> */
    public function fields(FormInterface $form, bool $new, string $prefix = '', bool $fresh = false): array
    {
        $fields = [];
        $name = '' === $prefix ? $form->getName() : $prefix;
        $values = $fresh ? $this->freshValues($form) : [];
        foreach ($form as $child) {
            if ($this->excluded($child)) {
                continue;
            }
            $config = $child->getConfig();
            $types = $this->types($child);
            $path = $name . '[' . $child->getName() . ']';
            if (\in_array('collection', $types, true)) {
                $prototype = self::formOrNull($config->getAttribute('prototype'));
                // Entries store their order in a position child; without one, the record reloads in
                // database order whatever order was submitted.
                $ordered =
                    $prototype instanceof FormInterface && $prototype->has($this->positionField)
                    || array_any($child->all(), fn(FormInterface $entry): bool => $entry->has($this->positionField));
                $unordered = $ordered ? [] : ['unordered' => true];
                $keys = [];
                foreach ($child as $key => $entry) {
                    $keys[] = $key;
                    $fields[FieldNames::member($path, $key)] =
                        [
                            'type' => 'member',
                            'initial' => [
                                'alive' => true,
                                'order' => \count($keys),
                                'recordId' => $this->recordId($entry->getData()),
                            ],
                        ] + $unordered;
                }
                $fields[FieldNames::collection($path)] = ['type' => 'collection', 'initial' => $keys] + $unordered;
                if ($prototype instanceof FormInterface) {
                    $fields[FieldNames::prototype($path)] =
                        [
                            'type' => 'member',
                            'initial' => ['alive' => false, 'order' => 0, 'recordId' => null],
                        ] + $unordered;
                    $fields += $prototype->getConfig()->getCompound()
                        ? $this->fields($prototype, $new, FieldNames::entryPrototype($path))
                        : $this->describe(
                            $prototype,
                            FieldNames::entryPrototype($path),
                            $new,
                            null,
                            $prototype->getViewData(),
                        );
                }
            }
            if ($config->getCompound() && !\in_array('choice', $types, true)) {
                $fields += $this->fields($child, $new, $path, $fresh);
                continue;
            }
            $fields += $this->describe(
                $child,
                $path,
                $new,
                $form,
                \array_key_exists($child->getName(), $values) ? $values[$child->getName()] : $child->getViewData(),
            );
        }

        return $fields;
    }

    /** @return array<string, SchemaField> */
    private function describe(FormInterface $child, string $path, bool $new, ?FormInterface $form, mixed $value): array
    {
        $config = $child->getConfig();
        $types = $this->types($child);
        if ($this->uneditable($types)) {
            return [];
        }
        if ($config->getOption('multiple', false)) {
            $path .= '[]';
        }

        return $this->describeValue($child, $path, $new, $form, $types, $value);
    }

    /**
     * @param list<string> $types
     *
     * @return array<string, SchemaField>
     */
    private function describeValue(
        FormInterface $child,
        string $path,
        bool $new,
        ?FormInterface $form,
        array $types,
        mixed $value,
    ): array {
        if (!\is_scalar($value) && null !== $value && !\is_array($value)) {
            return [];
        }
        $config = $child->getConfig();
        $fields = [];
        $text = [] !== array_intersect($types, self::TEXT);
        $key = $path;
        $ownerClass = self::ownerClass($form?->getData(), $form);
        if (null !== $ownerClass && class_exists($ownerClass)) {
            $key = $this->keys->key($ownerClass, $child->getName(), $path, $new);
        }
        $kind = $text ? 'text' : 'value';
        if ([] !== array_intersect($types, $this->richText)) {
            $kind = 'rich';
        }
        $fields[$key] = [
            'type' => $kind,
            // After a save, the property the record holds, translated ones included: what the server
            // saved, which can differ from what was submitted (a slug it derives, say).
            'initial' => self::initial($text, $value),
            'formName' => $path,
        ];
        if (\in_array($kind, ['text', 'rich'], true)) {
            $reduced = null !== $this->schemaOption && true === $config->getOption($this->schemaOption, false);
            $fields[$key]['schema'] = $this->editor() . ':collaborate-2:' . $kind . ':' . ($reduced ? 'basic' : 'full');
        }
        if ('rich' === $kind) {
            $fields[FieldNames::mode($key)] = [
                'type' => 'value',
                'initial' => 'wysiwyg',
                'formName' => FieldNames::mode($path),
            ];
        }

        return $fields;
    }

    /**
     * The value the control of each child of `$form` shows for what its owner holds now: the submitted form keeps
     * the submitted one. Stand-ins of the children take it as Symfony gives it to a page that opens the record: from
     * the form's data mapper, hence through a child's `getter`, and as the string a control without transformers shows.
     *
     * @return array<array-key, mixed>
     */
    private function freshValues(FormInterface $form): array
    {
        // SUBMIT stored a collection's entries under the record's own keys; the stable keys name the children only,
        // which hold the entries it was built from.
        /** @var array<array-key, mixed>|object|null $owner */
        $owner = isset($this->lists[$form])
            ? array_map(static fn(FormInterface $entry): mixed => $entry->getData(), $form->all())
            : $form->getData();
        $source = self::mapping($form);
        $config = $source->getConfig();
        /** @var array<array-key, mixed>|object|null $shown Compound children address the parent's transformed view data. */
        $shown = array_reduce(
            [...$config->getModelTransformers(), ...$config->getViewTransformers()],
            static fn(mixed $value, DataTransformerInterface $transformer): mixed => $transformer->transform($value),
            $owner,
        );
        // A mapper may read any field of its form, those of its groups included.
        $mapped = new \RecursiveIteratorIterator(new InheritDataAwareIterator(new \ArrayIterator($source->all())));
        $own = array_filter(
            $form->all(),
            static fn(FormInterface $child): bool => !$child->getConfig()->getInheritData(),
        );
        $probes = array_map($this->probe(...), $own + iterator_to_array($mapped));
        /** @var DataMapperInterface $mapper a form with children has one */
        $mapper = $config->getDataMapper();
        $mapper->mapDataToForms($shown, new \ArrayIterator($probes));

        return array_map(static fn(FormInterface $probe): mixed => $probe->getViewData(), $probes);
    }

    /** The form whose mapper reads the children of `$form`: a group that inherits its parent's data has none of its own. */
    private static function mapping(FormInterface $form): FormInterface
    {
        $parent = $form->getParent();

        return null !== $parent && $form->getConfig()->getInheritData() ? self::mapping($parent) : $form;
    }

    /** A stand-in of a child that takes its data and transforms it, without children, events or a parent. */
    private function probe(FormInterface $child): FormInterface
    {
        $config = $child->getConfig();
        $builder = new FormConfigBuilder($child->getName(), null, new EventDispatcher(), $config->getOptions());
        $builder->setPropertyPath($child->getPropertyPath());
        $builder->setMapped($config->getMapped());
        // The value of a child left out of the schema is not read, and may not be one its transformers take.
        if (!$this->excluded($child)) {
            foreach ($config->getModelTransformers() as $transformer) {
                // Appended: a model transformer goes first by default.
                $builder->addModelTransformer($transformer, true);
            }
            foreach ($config->getViewTransformers() as $transformer) {
                $builder->addViewTransformer($transformer);
            }
        }

        return new Form($builder);
    }

    /** @return string|null The class of a form's data, or the class it declares. */
    private static function ownerClass(mixed $owner, ?FormInterface $form): ?string
    {
        return \is_object($owner) ? $owner::class : $form?->getConfig()->getDataClass();
    }

    /** A field's initial value, as its control shows it. */
    private static function initial(bool $text, mixed $value): mixed
    {
        // A text control shows as a string the number its transformers may give.
        if ($text && (\is_int($value) || \is_float($value))) {
            return (string) $value;
        }
        if ($text && \is_string($value)) {
            // A text control's value reads LF; the draft models what the control shows.
            return str_replace(["\r\n", "\r"], "\n", $value);
        }

        return $value ?? '';
    }

    /** Operations recorded by one CKEditor release do not replay into another: the pinned version is part of the schema. */
    private function editor(): string
    {
        $version = $this->editorVersion ?? $this->importMap?->findRootImportMapEntry('ckeditor5')?->version;
        if (null === $version) {
            throw new \LogicException(
                'Set collaborate.drafts.rich_text.ckeditor_version, or pin a ckeditor5 version in importmap.php.',
            );
        }

        return 'ckeditor5-' . $version;
    }

    /** A form whose value, and its children's, never enters a draft. */
    public function excluded(FormInterface $form): bool
    {
        $config = $form->getConfig();

        return (
            !$config->getMapped()
            || $config->getDisabled()
            || $this->sensitive($form->getName())
            || $this->uneditable($this->types($form))
        );
    }

    private function sensitive(string $name): bool
    {
        return \in_array(strtolower(str_replace(['_', '-'], '', $name)), $this->sensitive, true);
    }

    /** @return list<string> The block prefixes of the form's type and its parents. */
    public function types(FormInterface $form): array
    {
        $types = [];
        $type = $form->getConfig()->getType();
        do {
            $types[] = $type->getBlockPrefix();
        } while (null !== ($type = $type->getParent()));

        return $types;
    }

    /** @param list<string> $types */
    private function uneditable(array $types): bool
    {
        return [] !== array_intersect($types, self::UNEDITABLE);
    }

    /** A collection entry's record: its Doctrine identifier, or the public `id` of an unmapped object. */
    public function recordId(mixed $item): ?string
    {
        if (!\is_object($item)) {
            return null;
        }

        return RecordId::string($this->identifier->value($item) ?? get_object_vars($item)['id'] ?? null);
    }

    private static function formOrNull(mixed $value): ?FormInterface
    {
        return $value instanceof FormInterface ? $value : null;
    }
}
