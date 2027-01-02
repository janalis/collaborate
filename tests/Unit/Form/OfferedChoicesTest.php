<?php

declare(strict_types=1);

namespace Janalis\Collaborate\Tests\Unit\Form;

use Janalis\Collaborate\Draft\FieldNames;
use Janalis\Collaborate\Form\OfferedChoices;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\ChoiceList\Loader\CallbackChoiceLoader;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** The choices of a page's form its grant names, for every way Symfony lists them. */
#[CoversClass(OfferedChoices::class)]
#[UsesClass(FieldNames::class)]
final class OfferedChoicesTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, list<string>, 2?: string}> */
    public static function choices(): iterable
    {
        $plain = ['choices' => ['Draft' => 'draft', 'Published' => 'published']];
        yield 'a select' => [$plain, ['', 'draft', 'published']];
        yield 'radios' => [['expanded' => true] + $plain, ['', 'draft', 'published']];
        yield 'radios with a placeholder' => [
            ['expanded' => true, 'required' => false, 'placeholder' => 'None'] + $plain,
            ['', 'draft', 'published'],
        ];
        yield 'a placeholder' => [['placeholder' => 'Choose'] + $plain, ['', 'draft', 'published']];
        yield 'a multiple select' => [['multiple' => true] + $plain, ['draft', 'published'], 'Record[status][]'];
        yield 'checkboxes' => [
            ['multiple' => true, 'expanded' => true] + $plain,
            ['draft', 'published'],
            'Record[status][]',
        ];
        yield 'groups' => [
            ['choices' => ['Open' => ['Draft' => 'draft'], 'Closed' => ['Published' => 'published']]],
            ['', 'draft', 'published'],
        ];
        yield 'choices listed first, and not again' => [
            ['preferred_choices' => ['published'], 'duplicate_preferred_choices' => false] + $plain,
            ['', 'published', 'draft'],
        ];
        yield 'choices listed first, and again' => [
            ['preferred_choices' => ['draft'], 'duplicate_preferred_choices' => true] + $plain,
            ['', 'draft', 'published'],
        ];
        yield 'values of their own' => [
            ['choice_value' => static fn(?string $choice): string => 'v-' . (string) $choice] + $plain,
            ['', 'v-draft', 'v-published'],
        ];
        yield 'booleans' => [['choices' => ['Yes' => true, 'No' => false, 'Unknown' => null]], ['', '0', '1', '2']];
        yield 'two booleans' => [['choices' => ['Yes' => true, 'No' => false]], ['', '1', '0']];
        yield 'numbers' => [['choices' => ['One' => 1, 'Two' => 2]], ['', '1', '2']];
        yield 'choices filtered out' => [
            ['choice_filter' => static fn(?string $choice): bool => 'published' !== $choice] + $plain,
            ['', 'draft'],
        ];
        yield 'none' => [['choices' => []], ['']];
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string>         $offered
     */
    #[DataProvider('choices')]
    public function testAFieldNamesTheValuesItsControlSubmits(
        array $options,
        array $offered,
        string $name = 'Record[status]',
    ): void {
        $form = self::builder()->add('status', ChoiceType::class, $options)->getForm();
        self::assertSame([$name => $offered], self::signed($form, [$name]));
    }

    public function testAnEnumNamesItsCases(): void
    {
        $form = self::builder()->add('status', EnumType::class, ['class' => OfferedStatus::class])->getForm();
        self::assertSame(['Record[status]' => ['', 'draft', 'published']], self::signed($form, ['Record[status]']));
    }

    public function testFieldsWithinFieldsNameTheirs(): void
    {
        $form = self::builder()
            ->add('day', DateType::class, ['widget' => 'choice', 'years' => [2026, 2027]])
            ->add(self::builder('details')->add('status', ChoiceType::class, ['choices' => ['A' => 'a']]))
            ->add('name', TextType::class)
            ->getForm();
        $signed = self::signed($form, ['Record[day][year]', 'Record[details][status]', 'Record[name]']);
        self::assertSame(
            ['Record[day][year]' => ['', '2026', '2027'], 'Record[details][status]' => ['', 'a']],
            $signed,
        );
    }

    /** An entry a page adds is the prototype's, under whatever placeholder the form has. */
    public function testACollectionsEntriesAndItsPrototypeNameTheirs(): void
    {
        $form = self::builder(data: ['tags' => ['p0' => 'a']])
            ->add('tags', CollectionType::class, [
                'entry_type' => ChoiceType::class,
                'entry_options' => ['choices' => ['A' => 'a', 'B' => 'b']],
                'allow_add' => true,
                'prototype_name' => '__tag__',
            ])
            ->add('rows', CollectionType::class, [
                'entry_type' => OfferedRowType::class,
                'allow_add' => true,
            ])
            ->getForm();
        $row = FieldNames::entryPrototype('Record[rows]');
        $names = [
            'Record[tags][p0]',
            FieldNames::entryPrototype('Record[tags]'),
            $row . '[status]',
            FieldNames::entryPrototype($row . '[inner]'),
        ];
        self::assertSame(array_fill_keys($names, ['', 'a', 'b']), self::signed($form, $names));
    }

    /** A type may take its prototype out of the page, or have variables of these names that are not Symfony's. */
    public function testVariablesOfTheSameNamesAreNotChoices(): void
    {
        $choices = ['choices' => ['A' => 'a']];
        $entry = ['entry_type' => ChoiceType::class, 'entry_options' => $choices, 'allow_add' => true];
        $form = self::builder()
            ->add(self::builder('group')->add('status', ChoiceType::class, $choices))
            ->add('tags', CollectionType::class, $entry)
            ->add('status', ChoiceType::class, $choices)
            ->getForm();
        $view = $form->createView();
        $view->children['group']->vars['choices'] = [];
        $view->children['group']->vars['prototype'] = $view->children['status'];
        unset($view->children['tags']->vars['prototype']);
        $view->children['status']->vars['choices'] = null;
        $names = [
            'Record[group][status]',
            FieldNames::entryPrototype('Record[group]'),
            FieldNames::entryPrototype('Record[tags]'),
            'Record[status]',
        ];
        $fields = array_fill_keys($names, ['type' => 'value', 'initial' => '']);
        $signed = OfferedChoices::sign($fields, $form, $view, 1000);
        self::assertSame(
            ['Record[group][status]'],
            array_keys(array_filter($signed, static fn(array $field): bool => isset($field['options']))),
        );
    }

    /** A translated field's key is not its control's name. */
    public function testAFieldIsFoundByTheNameItsControlPostsUnder(): void
    {
        $form = self::builder()
            ->add('status', ChoiceType::class, ['choices' => ['A' => 'a']])
            ->getForm();
        $fields = ['fr:status' => ['type' => 'value', 'initial' => '', 'formName' => 'Record[status]']];
        self::assertSame(
            ['', 'a'],
            OfferedChoices::sign($fields, $form, $form->createView(), 1000)['fr:status']['options'] ?? null,
        );
    }

    public function testAnEntityAutocompleteOfSymfonyUxNamesNone(): void
    {
        $builder = self::builder();
        $builder->add('tag', ChoiceType::class, ['choices' => ['A' => 'a']]);
        $builder->get('tag')->setAttribute('autocomplete_url', '/autocomplete');
        self::assertSame([], self::signed($builder->getForm(), ['Record[tag]']));
    }

    /** @return iterable<string, array{array<string, mixed>, 1?: class-string<AbstractType>}> */
    public static function open(): iterable
    {
        yield 'the form says so' => [[OfferedChoices::OPEN => true]];
        yield 'choices asked of the server' => [['autocomplete_url' => '/autocomplete']];
        yield 'an EasyAdmin autocomplete' => [[], OfferedAutocompleteType::class];
    }

    /**
     * @param array<string, mixed>       $options
     * @param class-string<AbstractType> $around
     */
    #[DataProvider('open')]
    public function testAFieldWhosePageHoldsSomeOfItsChoicesNamesNone(
        array $options,
        string $around = FormType::class,
    ): void {
        $form = self::builder()
            ->add(self::builder('tag', $around)->add(
                'autocomplete',
                ChoiceType::class,
                $options
                + [
                    'choices' => ['A' => 'a'],
                ],
            ))
            ->getForm();
        self::assertSame([], self::signed($form, ['Record[tag][autocomplete]']));
    }

    public function testChoicesThePageDoesNotLoadAreNotLoaded(): void
    {
        $loads = new \ArrayObject();
        $loader = new CallbackChoiceLoader(static function () use ($loads): array {
            $loads->append(true);

            return ['A' => 'a'];
        });
        $fields = ['Record[status]' => ['type' => 'value', 'initial' => '']];
        foreach ([[true, null], [false, ['', 'a']]] as [$lazy, $offered]) {
            $form = self::builder()->add('status', ChoiceType::class, [
                'choice_loader' => $loader,
                'choice_lazy' => $lazy,
            ])->getForm();
            $view = $form->createView();
            $loads->exchangeArray([]);
            $signed = OfferedChoices::sign($fields, $form, $view, 1000);
            self::assertSame($offered, $signed['Record[status]']['options'] ?? null);
            self::assertCount(0, $loads);
        }
    }

    public function testTheShortestListsAreNamedFirstAsFarAsTheGrantGoes(): void
    {
        $form = self::builder()
            ->add('long', ChoiceType::class, ['choices' => ['Long' => str_repeat('x', 100)]])
            ->add('short', ChoiceType::class, ['choices' => ['A' => 'a']])
            ->add('other', ChoiceType::class, ['choices' => ['Other' => 'bb']])
            ->getForm();
        $names = ['Record[long]', 'Record[short]', 'Record[other]'];
        // ["","a"] and ["","bb"], with what separates each from its field.
        self::assertSame([], self::signed($form, $names, 19));
        self::assertSame(['Record[short]'], array_keys(self::signed($form, $names, 20)));
        self::assertSame(['Record[short]'], array_keys(self::signed($form, $names, 40)));
        self::assertSame(['Record[short]', 'Record[other]'], array_keys(self::signed($form, $names, 41)));
        self::assertSame($names, array_keys(self::signed($form, $names, 1000)));
    }

    /** @param class-string<AbstractType> $type */
    private static function builder(
        string $name = 'Record',
        string $type = FormType::class,
        mixed $data = null,
    ): FormBuilderInterface {
        return Forms::createFormFactoryBuilder()
            ->addTypeExtension(new OfferedExtension())
            ->getFormFactory()
            ->createNamedBuilder($name, $type, $data);
    }

    /**
     * @param list<string> $names
     *
     * @return array<string, list<string>> the options of each field that names some
     */
    private static function signed(FormInterface $form, array $names, int $room = 100_000): array
    {
        $fields = array_fill_keys($names, ['type' => 'value', 'initial' => '']);
        $signed = OfferedChoices::sign($fields, $form, $form->createView(), $room);
        self::assertSame($names, array_keys($signed));

        return array_filter(array_map(static fn(array $field): ?array => $field['options'] ?? null, $signed));
    }
}

enum OfferedStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
}

final class OfferedRowType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $choices = ['choices' => ['A' => 'a', 'B' => 'b']];
        $builder->add('status', ChoiceType::class, $choices);
        $builder->add('inner', CollectionType::class, [
            'entry_type' => ChoiceType::class,
            'entry_options' => $choices,
            'allow_add' => true,
        ]);
    }
}

/** As EasyAdmin's, around the field that lists what is chosen. */
final class OfferedAutocompleteType extends AbstractType
{
    public function getBlockPrefix(): string
    {
        return 'ea_autocomplete';
    }
}

/** The options collaborate and Symfony UX add to fields. */
final class OfferedExtension extends AbstractTypeExtension
{
    public static function getExtendedTypes(): iterable
    {
        return [FormType::class];
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([OfferedChoices::OPEN => false, 'autocomplete_url' => null]);
    }
}
