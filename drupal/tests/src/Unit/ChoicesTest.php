<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Unit;

use Drupal\collaborate\Bridge\Choices;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/** The options a grant signs, and the room it has for them. */
#[CoversClass(Choices::class)]
final class ChoicesTest extends UnitTestCase
{
    /** An item whose select were left out alone would be saved with another choice. */
    public function testAListWhoseOptionsHaveNoRoomIsLeftOutWhole(): void
    {
        $long = str_repeat('x', 200_000);
        $select = static fn(string $option): array => [
            'type' => 'value',
            'initial' => null,
            'options' => [$option],
        ];
        $fields = [
            'small' => $select('x'),
            'list[p0][choice]' => $select($long),
            'basic:list[p0][text]' => ['type' => 'text', 'initial' => '', 'formName' => 'list[p0][text]'],
            'list[@p0]' => ['type' => 'member', 'initial' => null],
            'list[__collection__]' => ['type' => 'collection', 'initial' => ['p0']],
            'list[__name__][choice]' => $select($long),
            'list[__name__][tags][__collection__]' => ['type' => 'collection', 'initial' => []],
            'large' => $select($long),
            'larger' => $select($long),
        ];

        self::assertSame(['small', 'large'], array_keys(Choices::bounded($fields)));
    }

    /** Nothing to choose, and nothing chosen, is a choice no one misses. */
    public function testAControlOffersWhatItStartsWith(): void
    {
        $offered = static fn(
            string $type,
            mixed $value,
            array $options,
            bool $multiple = false,
        ): bool => Choices::offered([
            '#type' => $type,
            '#default_value' => $value,
            '#options' => $options,
            '#multiple' => $multiple,
        ]);
        foreach (['radios', 'select'] as $type) {
            self::assertTrue($offered($type, 'a', ['a' => 'A']));
            self::assertTrue($offered($type, null, ['a' => 'A']));
            self::assertTrue($offered($type, null, []));
            self::assertFalse($offered($type, 'b', ['a' => 'A']));
            self::assertFalse($offered($type, 'b', []));
        }
        self::assertTrue($offered('select', [], [], true));
        self::assertFalse($offered('select', ['a', 'b'], ['a' => 'A'], true));
        self::assertTrue($offered('checkboxes', ['a'], ['a' => 'A']));
        // None is checked.
        self::assertTrue($offered('checkboxes', ['a' => 0], ['a' => 'A']));
        self::assertFalse($offered('checkboxes', ['a', 'b'], ['a' => 'A']));
        self::assertTrue($offered('language_select', 'en', ['en' => 'English']));
        self::assertFalse($offered('language_select', 'fr', ['en' => 'English']));
        // Without the Language module, core neither fills this control in nor shows it.
        self::assertTrue(Choices::offered(['#type' => 'language_select', '#default_value' => 'en']));
        self::assertTrue($offered('textfield', 'b', []));
    }
}
