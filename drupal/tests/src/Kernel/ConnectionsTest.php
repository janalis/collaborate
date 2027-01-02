<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Kernel;

use Drupal\collaborate\Storage\Connections;
use Drupal\Core\Database\Database;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** The module's own connection to Drupal's database. */
#[RunTestsInSeparateProcesses]
final class ConnectionsTest extends KernelTestBase
{
    protected static $modules = ['system', 'user', 'collaborate'];

    /** A managed database's TLS is asked for there: a connection without it is refused, or not encrypted. */
    public function testItOpensWithTheOptionsSettingsGiveDrupals(): void
    {
        $info = Database::getConnectionInfo()['default'];
        self::assertNotSame(\PDO::CASE_UPPER, self::native()->getAttribute(\PDO::ATTR_CASE));

        Database::removeConnection('default');
        Database::addConnectionInfo('default', 'default', ['pdo' => [\PDO::ATTR_CASE => \PDO::CASE_UPPER]] + $info);
        try {
            self::assertSame(\PDO::CASE_UPPER, self::native()->getAttribute(\PDO::ATTR_CASE));
        } finally {
            // Drupal's own connection reads its columns in lower case.
            Database::removeConnection('default');
            Database::addConnectionInfo('default', 'default', $info);
        }
    }

    /** Drupal adds its own to those: its numbers as text, its count of the rows an update matched. */
    public function testItLeavesTheOptionsDrupalAddsForItsStatements(): void
    {
        self::assertArrayHasKey(\PDO::ATTR_STRINGIFY_FETCHES, Database::getConnectionInfo()['default']['pdo'] ?? []);

        self::assertSame(1, Connections::dbal()->fetchOne('SELECT 1'));
    }

    private static function native(): \PDO
    {
        $native = Connections::dbal()->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $native);

        return $native;
    }
}
