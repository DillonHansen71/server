<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Tests\Core\Command\FilesMetadata;

use OC\Core\Command\FilesMetadata\Get;
use OC\FilesMetadata\Model\FilesMetadata;
use OCP\Files\IRootFolder;
use OCP\Files\IUserFolder;
use OCP\Files\Node;
use OCP\Files\NotFoundException;
use OCP\FilesMetadata\Exceptions\FilesMetadataNotFoundException;
use OCP\FilesMetadata\IFilesMetadataManager;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Test\TestCase;

class GetTest extends TestCase {
	private const int FILE_ID = 42;

	private IRootFolder&MockObject $rootFolder;
	private IFilesMetadataManager&MockObject $filesMetadataManager;
	private CommandTester $commandTester;
	private FilesMetadata $metadata;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->rootFolder = $this->createMock(IRootFolder::class);
		$this->filesMetadataManager = $this->createMock(IFilesMetadataManager::class);
		$this->commandTester = new CommandTester(new Get($this->rootFolder, $this->filesMetadataManager));

		$this->metadata = new FilesMetadata(self::FILE_ID);
		$this->metadata->setString('blurhash', 'abc');
	}

	private function expectUserFolderNode(?Node $node): void {
		$userFolder = $this->createMock(IUserFolder::class);
		$userFolder->expects($this->once())
			->method('getFirstNodeById')
			->with(self::FILE_ID)
			->willReturn($node);
		$this->rootFolder->expects($this->once())
			->method('getUserFolder')
			->with('alice')
			->willReturn($userFolder);
	}

	public function testGetWithoutUserId(): void {
		$this->rootFolder->expects($this->never())->method('getUserFolder');
		$this->filesMetadataManager->expects($this->once())
			->method('getMetadataForFiles')
			->with([self::FILE_ID])
			->willReturn([self::FILE_ID => $this->metadata]);

		$status = $this->commandTester->execute(['fileId' => (string)self::FILE_ID]);

		$this->assertSame(Command::SUCCESS, $status);
		$this->assertSame(json_encode($this->metadata, JSON_PRETTY_PRINT), trim($this->commandTester->getDisplay()));
	}

	public function testGetWithoutUserIdAsArray(): void {
		$this->filesMetadataManager->method('getMetadataForFiles')
			->willReturn([self::FILE_ID => $this->metadata]);

		$status = $this->commandTester->execute(['fileId' => (string)self::FILE_ID, '--as-array' => true]);

		$this->assertSame(Command::SUCCESS, $status);
		$this->assertSame(json_encode($this->metadata->asArray(), JSON_PRETTY_PRINT), trim($this->commandTester->getDisplay()));
	}

	public function testGetWithoutUserIdNoMetadata(): void {
		$this->filesMetadataManager->method('getMetadataForFiles')->willReturn([]);

		$this->expectException(FilesMetadataNotFoundException::class);
		$this->commandTester->execute(['fileId' => (string)self::FILE_ID]);
	}

	public function testGetWithUserId(): void {
		$node = $this->createMock(Node::class);
		$this->expectUserFolderNode($node);
		$this->filesMetadataManager->expects($this->once())
			->method('getMetadataForNode')
			->with($node)
			->willReturn($this->metadata);

		$status = $this->commandTester->execute(['fileId' => (string)self::FILE_ID, 'userId' => 'alice']);

		$this->assertSame(Command::SUCCESS, $status);
		$this->assertSame(json_encode($this->metadata, JSON_PRETTY_PRINT), trim($this->commandTester->getDisplay()));
	}

	public function testGetWithUserIdNodeNotFound(): void {
		$this->expectUserFolderNode(null);
		$this->filesMetadataManager->expects($this->never())->method('getMetadataForNode');

		$this->expectException(NotFoundException::class);
		$this->commandTester->execute(['fileId' => (string)self::FILE_ID, 'userId' => 'alice']);
	}

	public function testRefreshWithUserId(): void {
		$node = $this->createMock(Node::class);
		$this->expectUserFolderNode($node);
		$this->filesMetadataManager->expects($this->once())
			->method('refreshMetadata')
			->with($node, IFilesMetadataManager::PROCESS_LIVE | IFilesMetadataManager::PROCESS_BACKGROUND)
			->willReturn($this->metadata);

		$status = $this->commandTester->execute(['fileId' => (string)self::FILE_ID, 'userId' => 'alice', '--refresh' => true]);

		$this->assertSame(Command::SUCCESS, $status);
	}

	public function testRefreshWithoutUserId(): void {
		$this->rootFolder->expects($this->never())->method('getUserFolder');
		$this->filesMetadataManager->expects($this->never())->method('deleteMetadata');
		$this->filesMetadataManager->expects($this->never())->method('refreshMetadata');

		$status = $this->commandTester->execute(['fileId' => (string)self::FILE_ID, '--refresh' => true, '--reset' => true]);

		$this->assertSame(Command::INVALID, $status);
		$this->assertStringContainsString('userId', $this->commandTester->getDisplay());
	}

	public function testResetWithoutUserId(): void {
		$this->filesMetadataManager->expects($this->once())
			->method('deleteMetadata')
			->with(self::FILE_ID);

		$status = $this->commandTester->execute(['fileId' => (string)self::FILE_ID, '--reset' => true]);

		$this->assertSame(Command::SUCCESS, $status);
	}
}
