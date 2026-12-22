<?php

declare(strict_types=1);
/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files\Tests\Listener;

use OC\Files\View;
use OCA\Files\Listener\SyncLivePhotosListener;
use OCA\Files\Service\LivePhotosService;
use OCP\Exceptions\AbortedEventException;
use OCP\Files\Cache\CacheEntriesRemovedEvent;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\Cache\ICacheEvent;
use OCP\Files\Events\Node\BeforeNodeDeletedEvent;
use OCP\Files\Events\Node\BeforeNodeRenamedEvent;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\FilesMetadata\IFilesMetadataManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

final class SyncLivePhotosListenerTest extends TestCase {
	private Folder&MockObject $userFolder;
	private LivePhotosService&MockObject $livePhotosService;
	private SyncLivePhotosListener $listener;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->userFolder = $this->createMock(Folder::class);
		$this->livePhotosService = $this->createMock(LivePhotosService::class);

		$this->listener = new SyncLivePhotosListener(
			$this->userFolder,
			$this->createMock(IFilesMetadataManager::class),
			$this->livePhotosService,
			$this->createMock(IRootFolder::class),
			$this->createMock(View::class),
		);
	}

	private function createCacheEvent(int $fileId, int $storageId, string $path): ICacheEvent {
		$entry = $this->createMock(ICacheEvent::class);
		$entry->method('getFileId')->willReturn($fileId);
		$entry->method('getStorageId')->willReturn($storageId);
		$entry->method('getPath')->willReturn($path);
		return $entry;
	}

	private function createPeer(int $storageId, string $internalPath): File&MockObject {
		$cacheEntry = $this->createMock(ICacheEntry::class);
		$cacheEntry->method('getStorageId')->willReturn($storageId);

		$peer = $this->createMock(File::class);
		$peer->method('getData')->willReturn($cacheEntry);
		$peer->method('getInternalPath')->willReturn($internalPath);
		return $peer;
	}

	public static function dataEventsOutsideTheUserFolder(): array {
		return [
			'restore from the trash bin' => [true],
			'permanent deletion from the trash bin' => [false],
		];
	}

	#[DataProvider('dataEventsOutsideTheUserFolder')]
	public function testIgnoresNodesOutsideTheUserFolder(bool $rename): void {
		$this->userFolder->method('getRelativePath')->willReturnCallback(
			fn (string $path) => str_starts_with($path, '/user/files/') ? substr($path, strlen('/user/files')) : null,
		);
		$source = $this->createMock(File::class);
		$source->method('getPath')->willReturn('/user/files_trashbin/files/IMG.jpg.d1000');
		$target = $this->createMock(File::class);
		$target->method('getPath')->willReturn('/user/files/IMG.jpg');

		$this->livePhotosService->expects($this->never())->method('getLivePhotoPeerId');

		$this->listener->handle($rename ? new BeforeNodeRenamedEvent($source, $target) : new BeforeNodeDeletedEvent($source));
	}

	public function testCacheEntriesRemovedDeletesPeersAfterMissingOne(): void {
		$entries = [
			$this->createCacheEvent(1, 10, 'files/IMG_1.jpg'),
			$this->createCacheEvent(2, 10, 'files/IMG_2.jpg'),
		];

		$this->livePhotosService->method('getLivePhotoPeerIds')
			->with([1, 2])
			->willReturn([1 => 11, 2 => 12]);

		$peer = $this->createPeer(10, 'files/IMG_2.mov');
		$peer->expects($this->once())->method('delete');

		$this->userFolder->method('getFirstNodeById')
			->willReturnMap([
				[11, null],
				[12, $peer],
			]);

		$this->listener->handle(new CacheEntriesRemovedEvent($entries));
	}

	public static function dataCacheEntriesRemovedKeepsPeer(): array {
		return [
			'other folder' => [10, 'files/videos/IMG.mov'],
			'other folder with the same name' => [10, 'files/other/photos/IMG.mov'],
			'other storage' => [20, 'files/photos/IMG.mov'],
		];
	}

	#[DataProvider('dataCacheEntriesRemovedKeepsPeer')]
	public function testCacheEntriesRemovedKeepsPeer(int $peerStorageId, string $peerPath): void {
		$this->livePhotosService->method('getLivePhotoPeerIds')
			->willReturn([1 => 11]);

		$peer = $this->createPeer($peerStorageId, $peerPath);
		$peer->expects($this->never())->method('delete');
		$this->userFolder->method('getFirstNodeById')->willReturn($peer);

		$this->listener->handle(new CacheEntriesRemovedEvent([
			$this->createCacheEvent(1, 10, 'files/photos/IMG.jpg'),
		]));
	}

	public function testCacheEntriesRemovedKeepsPeerThatIsBeingMoved(): void {
		$this->livePhotosService->method('getLivePhotoPeerIds')
			->willReturn([1 => 11]);
		$this->userFolder->expects($this->never())->method('getFirstNodeById');

		self::invokePrivate($this->listener, 'pendingRenames', [[11]]);
		$this->listener->handle(new CacheEntriesRemovedEvent([
			$this->createCacheEvent(1, 10, 'files/IMG.jpg'),
		]));
	}

	/**
	 * @return array{0: File&MockObject, 1: File&MockObject}
	 */
	private function createLivePhotoPair(string $base, Folder&MockObject $parent): array {
		$jpg = $this->createMock(File::class);
		$jpg->method('getId')->willReturn(1);
		$jpg->method('getName')->willReturn($base . '.jpg');
		$jpg->method('getPath')->willReturn('/user/files/' . $base . '.jpg');
		$jpg->method('getExtension')->willReturn('jpg');
		$jpg->method('getMimetype')->willReturn('image/jpeg');
		$jpg->method('getParent')->willReturn($parent);

		$mov = $this->createMock(File::class);
		$mov->method('getId')->willReturn(2);
		$mov->method('getName')->willReturn($base . '.mov');
		$mov->method('getPath')->willReturn('/user/files/' . $base . '.mov');
		$mov->method('getExtension')->willReturn('mov');
		$mov->method('getMimetype')->willReturn('video/quicktime');
		$mov->method('getParent')->willReturn($parent);

		$parent->method('getDirectoryListing')->willReturn([$jpg, $mov]);
		$this->userFolder->method('getRelativePath')->willReturnArgument(0);
		$this->livePhotosService->method('getLivePhotoPeerId')
			->willReturnMap([
				[$jpg, 2],
				[$mov, 1],
			]);

		return [$jpg, $mov];
	}

	private function renameTarget(string $name, Folder&MockObject $parent): File&MockObject {
		$target = $this->createMock(File::class);
		$target->method('getName')->willReturn($name);
		$target->method('getParent')->willReturn($parent);
		return $target;
	}

	public function testFailedPeerDeletionDoesNotAllowLaterVideoDeletion(): void {
		$parent = $this->createMock(Folder::class);
		[$jpg, $mov] = $this->createLivePhotoPair('IMG', $parent);
		$mov->expects($this->once())->method('delete')->willThrowException(new \RuntimeException('locked'));

		try {
			$this->listener->handle(new BeforeNodeDeletedEvent($jpg));
			$this->fail('Expected the deletion to be aborted');
		} catch (AbortedEventException) {
		}

		$this->expectException(AbortedEventException::class);
		$this->expectExceptionMessage('Cannot delete the video part of a live photo');
		$this->listener->handle(new BeforeNodeDeletedEvent($mov));
	}

	public function testFailedPeerRenameDoesNotSkipLaterPeerRename(): void {
		$parent = $this->createMock(Folder::class);
		[$jpg, $mov] = $this->createLivePhotoPair('IMG', $parent);
		$parent->method('getPath')->willReturn('/user/files');
		$parent->method('get')->willThrowException(new NotFoundException());

		$mov->expects($this->once())->method('move')->with('/user/files/IMG2.mov')
			->willThrowException(new \RuntimeException('locked'));
		$jpg->expects($this->once())->method('move')->with('/user/files/NEW.jpg')->willReturn($jpg);

		try {
			$this->listener->handle(new BeforeNodeRenamedEvent($jpg, $this->renameTarget('IMG2.jpg', $parent)));
			$this->fail('Expected the rename to be aborted');
		} catch (AbortedEventException) {
		}

		$this->listener->handle(new BeforeNodeRenamedEvent($mov, $this->renameTarget('NEW.mov', $parent)));
	}

	public function testVideoDeletionDuringPhotoDeletionIsAllowed(): void {
		$parent = $this->createMock(Folder::class);
		[$jpg, $mov] = $this->createLivePhotoPair('IMG', $parent);
		$mov->expects($this->once())->method('delete')
			->willReturnCallback(function () use ($mov): bool {
				$this->listener->handle(new BeforeNodeDeletedEvent($mov));
				return true;
			});

		$this->listener->handle(new BeforeNodeDeletedEvent($jpg));
	}

	public function testPeerRenameDuringRenameIsNotPropagatedAgain(): void {
		$parent = $this->createMock(Folder::class);
		[$jpg, $mov] = $this->createLivePhotoPair('IMG', $parent);
		$parent->method('getPath')->willReturn('/user/files');
		$parent->method('get')->willThrowException(new NotFoundException());

		$mov->expects($this->once())->method('move')->with('/user/files/NEW.mov')
			->willReturnCallback(function () use ($mov, $parent): File {
				$this->listener->handle(new BeforeNodeRenamedEvent($mov, $this->renameTarget('NEW.mov', $parent)));
				return $mov;
			});
		$jpg->expects($this->never())->method('move');

		$this->listener->handle(new BeforeNodeRenamedEvent($jpg, $this->renameTarget('NEW.jpg', $parent)));
	}
}
