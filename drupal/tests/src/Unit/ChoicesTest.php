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

    /** A form may start a multiple select from '' for no choice, which the browser posts nothing for. */
    public function testAMultipleSelectStartsFromNoneWhenItsDefaultIsNoOption(): void
    {
        $initial = static fn(mixed $value, array $options): mixed => Choices::select(
            ['#options' => $options, '#multiple' => true],
            'choices',
            $value,
        )['choices[]']['initial'];

        self::assertSame([], $initial('', ['a' => 'A']));
        self::assertSame([], $initial([''], ['a' => 'A']));
        self::assertSame([''], $initial('', ['' => 'Any', 'a' => 'A']));
        self::assertSame(['c'], $initial(['c'], ['a' => 'A']));
    }
}
