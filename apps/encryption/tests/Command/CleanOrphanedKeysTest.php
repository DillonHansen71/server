<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Encryption\Tests\Command;

use OC\Encryption\Util;
use OCA\Encryption\Command\CleanOrphanedKeys;
use OCA\Encryption\KeyManager;
use OCP\Files\IRootFolder;
use OCP\Files\ISetupManager;
use OCP\IConfig;
use OCP\ITempManager;
use OCP\IUserManager;
use OCP\Server;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Tester\CommandTester;
use Test\TestCase;
use Test\Traits\EncryptionTrait;
use Test\Traits\MountProviderTrait;
use Test\Traits\UserTrait;

#[\PHPUnit\Framework\Attributes\Group(name: 'DB')]
class CleanOrphanedKeysTest extends TestCase {
	use MountProviderTrait;
	use EncryptionTrait;
	use UserTrait;

	private string $userId;
	private Util $util;
	private IRootFolder $rootFolder;
	private string $originalKeyStorageRoot;
	private CommandTester $commandTester;

	public function setUp(): void {
		parent::setUp();

		Server::get(IConfig::class)->setAppValue('encryption', 'useMasterKey', '1');
		Server::get(KeyManager::class)->validateMasterKey();
		Server::get(KeyManager::class)->validateShareKey();

		$this->userId = $this->getUniqueId('user_');
		$this->createUser($this->userId, 'foo12345678');
		$tmpFolder = Server::get(ITempManager::class)->getTemporaryFolder();
		$this->registerMount($this->userId, '\\OC\\Files\\Storage\\Local', '/' . $this->userId, ['datadir' => $tmpFolder]);
		$this->setupForUser($this->userId, 'foo12345678');
		$this->loginWithEncryption($this->userId);

		$this->util = Server::get(Util::class);
		$this->rootFolder = Server::get(IRootFolder::class);
		$this->originalKeyStorageRoot = $this->util->getKeyStorageRoot();
		$this->util->setKeyStorageRoot('');

		$this->commandTester = new CommandTester(new CleanOrphanedKeys(
			Server::get(IConfig::class),
			new QuestionHelper(),
			Server::get(IUserManager::class),
			$this->util,
			Server::get(ISetupManager::class),
			$this->rootFolder,
			Server::get(LoggerInterface::class),
		));
	}

	public function tearDown(): void {
		$this->util->setKeyStorageRoot($this->originalKeyStorageRoot);

		parent::tearDown();
	}

	public static function keyStorageRootProvider(): array {
		return [
			'default root' => [''],
			'custom root' => ['keys'],
			'nested custom root' => ['keystore/deep'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider(methodName: 'keyStorageRootProvider')]
	public function testOnlyKeysOfMissingFilesAreOrphaned(string $keyStorageRoot): void {
		$userFolder = $this->rootFolder->getUserFolder($this->userId);
		$userFolder->newFile('test.bin', 'content');
		$userFolder->newFolder('folder')->newFile('nested.txt', 'content');
		$userFolder->newFolder('files_encryption')->newFolder('keys')->newFile('report.txt', 'content');
		// Keep the key of test.bin after the file is deleted
		$defaultKeysDir = '/' . $this->userId . '/files_encryption/keys/files';
		$this->rootFolder->get($defaultKeysDir . '/test.bin')->copy($defaultKeysDir . '/test.bin.bak');
		$userFolder->get('test.bin')->delete();
		$this->rootFolder->get($defaultKeysDir . '/test.bin.bak')->move($defaultKeysDir . '/test.bin');

		$this->moveKeyStorageRoot($keyStorageRoot);

		// Key folder of a file that never existed
		$keysDir = $keyStorageRoot . '/' . $this->userId . '/files_encryption/keys/files';
		$this->rootFolder->get($keysDir . '/folder/nested.txt')->copy($keysDir . '/folder/gone.txt');

		$this->commandTester->execute(['user' => $this->userId]);
		$output = $this->commandTester->getDisplay();

		$this->assertStringContainsString('Orphaned key found: ' . $keysDir . '/test.bin', $output);
		$this->assertStringContainsString('Orphaned key found: ' . $keysDir . '/folder/gone.txt', $output);
		$this->assertStringNotContainsString('keys/files/folder/nested.txt', $output);
		$this->assertStringNotContainsString('keys/files/files_encryption', $output);
		$this->assertSame(2, substr_count($output, 'Orphaned key found:'));
	}

	private function moveKeyStorageRoot(string $newRoot): void {
		$oldRoot = $this->util->getKeyStorageRoot();
		if ($newRoot === $oldRoot) {
			return;
		}
		$view = new \OC\Files\View('/');
		if (!$view->is_dir($newRoot)) {
			$view->mkdir($newRoot);
		}
		$view->rename($oldRoot . '/' . $this->userId . '/files_encryption', $newRoot . '/' . $this->userId . '/files_encryption');
		$this->util->setKeyStorageRoot($newRoot);
	}
}
