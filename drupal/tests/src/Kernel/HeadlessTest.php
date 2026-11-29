<?php

declare(strict_types=1);

namespace Drupal\Tests\collaborate\Kernel;

use Drupal\collaborate\Security\DrupalUser;
use Drupal\collaborate\Storage\Schema;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Janalis\Collaborate\Draft\HeadlessDraft;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** A headless source session on a Drupal record: its grant checks the account's update access to that record. */
#[RunTestsInSeparateProcesses]
final class HeadlessTest extends KernelTestBase
{
    protected static $modules = ['system', 'user', 'collaborate'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->setSetting('collaborate_mercure', [
            'url' => 'http://127.0.0.1:9/.well-known/mercure',
            'jwt_secret' => str_repeat('k', 32),
        ]);
        $this->installEntitySchema('user');
        $this->installSchema('user', ['users_data']);
        Schema::default()->install();
        Role::create(['id' => 'editor', 'label' => 'Editor'])->grantPermission('use collaborate')->save();
        // User 1 bypasses access: the session's accounts are ordinary ones.
        User::create(['name' => 'root'])->save();
    }

    public function testAnAccountSharesTheSourceOfARecordItMayUpdate(): void
    {
        $alice = User::create(['name' => 'alice', 'status' => 1, 'roles' => ['editor']]);
        $alice->save();
        $bob = User::create(['name' => 'bob', 'status' => 1, 'roles' => ['editor']]);
        $bob->save();
        $headless = $this->container->get(HeadlessDraft::class);
        self::assertInstanceOf(HeadlessDraft::class, $headless);
        $editor = new DrupalUser($alice);
        // An account may update its own user record.
        $opened = $headless->open($editor, 'user:user', (string) $alice->id(), 'ab');
        self::assertSame('ab', $opened['state']['fields'][HeadlessDraft::FIELD]['value'] ?? null);
        $id = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
        $headless->append($opened['grant'], $editor, [
            'id' => 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb',
            'generation' => $opened['state']['generation'],
            'seen' => $opened['state']['revision'],
            'field' => HeadlessDraft::FIELD,
            'kind' => 'operations',
            'version' => 0,
            'operations' => [[
                '__className' => 'SourceTransaction',
                'id' => $id,
                'clock' => 1,
                'baseVersion' => 0,
                'inserts' => [['id' => $id . ':0', 'after' => ['run' => 'initial', 'offset' => 0], 'text' => 'X']],
                'deletes' => [],
            ]],
        ]);
        $state = $headless->replay($opened['grant'], $editor, 0);
        self::assertSame('aXb', $state['fields'][HeadlessDraft::FIELD]['value'] ?? null);
        self::assertCount(1, $state['fields'][HeadlessDraft::FIELD]['sourceEvents'] ?? []);

        // Another account's record: open() checks the grant it issues, and refuses it.
        $this->expectException(AccessDeniedHttpException::class);
        $headless->open($editor, 'user:user', (string) $bob->id(), 'cd');
    }
}
