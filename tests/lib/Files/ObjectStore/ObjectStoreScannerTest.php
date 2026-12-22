<?php

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\ObjectStore;

use OC\Files\Cache\Scanner;
use OC\Files\ObjectStore\ObjectStoreScanner;
use OC\Files\ObjectStore\StorageObjectStore;
use OC\Files\Storage\Temporary;
use OCP\Files\Cache\ICache;
use OCP\Files\ObjectStore\IObjectStore;
use OCP\Files\ObjectStore\IObjectStoreMetaData;
use OCP\Files\Storage\IStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

class ObjectStoreScannerTest extends TestCase {
	private IStorage $storage;
	private ICache $cache;
	private Temporary $objectStoreBackend;
	private ObjectStoreScanner $scanner;
	private Scanner $realScanner;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		$this->storage = new Temporary([]);
		$this->cache = $this->storage->getCache();
		$this->scanner = new ObjectStoreScanner($this->storage);
		$this->realScanner = new Scanner($this->storage);
	}

	public function testFile(): void {
		$data = "dummy file data\n";
		$this->storage->file_put_contents('foo.txt', $data);

		$this->assertNull($this->scanner->scanFile('foo.txt'),
			'Asserting that no error occurred while scanFile()'
		);
	}

	private function fillTestFolders() {
		$textData = "dummy file data\n";
		$imgData = file_get_contents(\OC::$SERVERROOT . '/core/img/logo/logo.png');
		$this->storage->mkdir('folder');
		$this->storage->file_put_contents('foo.txt', $textData);
		$this->storage->file_put_contents('foo.png', $imgData);
		$this->storage->file_put_contents('folder/bar.txt', $textData);
	}

	public function testFolder(): void {
		$this->fillTestFolders();

		$this->assertNull(
			$this->scanner->scan(''),
			'Asserting that no error occurred while scan()'
		);
	}

	#[Group('DB')]
	public function testBackgroundScan(): void {
		$this->fillTestFolders();
		$this->storage->mkdir('folder2');
		$this->storage->file_put_contents('folder2/bar.txt', 'foobar');

		$this->realScanner->scan('');

		$this->assertEquals(6, $this->cache->get('folder2')->getSize());

		$this->cache->put('folder2', ['size' => -1]);

		$this->assertEquals(-1, $this->cache->get('folder2')->getSize());

		$this->scanner->backgroundScan();

		$this->assertEquals(6, $this->cache->get('folder2')->getSize());
	}

	private function setSize(string $path, int $size): void {
		$this->cache->update($this->cache->get($path)->getId(), ['size' => $size]);
	}

	private function getSize(string $path): int|float {
		return $this->cache->get($path)->getSize();
	}

	#[Group('DB')]
	public function testBackgroundScanRepairsZeroByteFile(): void {
		$this->fillTestFolders();
		$this->storage->file_put_contents('empty.txt', '');
		$this->realScanner->scan('');

		$this->setSize('empty.txt', -1);
		$this->scanner->backgroundScan();

		$this->assertEquals(0, $this->getSize('empty.txt'));
	}

	private function useObjectStore(bool $withMetaData): void {
		$this->objectStoreBackend = new Temporary([]);
		$objectStore = new StorageObjectStore($this->objectStoreBackend);
		if ($withMetaData) {
			$objectStore = new class($this->objectStoreBackend, $objectStore) implements IObjectStore, IObjectStoreMetaData {
				public function __construct(
					private Temporary $backend,
					private StorageObjectStore $inner,
				) {
				}

				#[\Override]
				public function getStorageId(): string {
					return $this->inner->getStorageId();
				}

				#[\Override]
				public function readObject($urn) {
					return $this->inner->readObject($urn);
				}

				#[\Override]
				public function writeObject($urn, $stream, ?string $mimetype = null) {
					$this->inner->writeObject($urn, $stream, $mimetype);
				}

				#[\Override]
				public function deleteObject($urn) {
					$this->inner->deleteObject($urn);
				}

				#[\Override]
				public function objectExists($urn) {
					return $this->inner->objectExists($urn);
				}

				#[\Override]
				public function copyObject($from, $to) {
					$this->inner->copyObject($from, $to);
				}

				#[\Override]
				public function preSignedUrl(string $urn, \DateTimeInterface $expiration, ?string $filename = null): ?string {
					return null;
				}

				#[\Override]
				public function getObjectMetaData(string $urn): array {
					if (!$this->backend->file_exists($urn)) {
						throw new \Exception('not found');
					}
					return ['size' => $this->backend->filesize($urn)];
				}

				#[\Override]
				public function listObjects(string $prefix = ''): \Iterator {
					return new \EmptyIterator();
				}

				#[\Override]
				public function writeObjectWithMetaData(string $urn, $stream, array $metaData): void {
					$this->inner->writeObject($urn, $stream);
				}
			};
		}
		$this->storage = new ObjectStoreStorageOverwrite(['objectstore' => $objectStore]);
		$this->cache = $this->storage->getCache();
		$this->scanner = new ObjectStoreScanner($this->storage);
		$this->realScanner = new Scanner($this->storage);
	}

	public static function objectStoreProvider(): array {
		return [
			'without metadata' => [false],
			'with metadata' => [true],
		];
	}

	#[Group('DB')]
	#[DataProvider('objectStoreProvider')]
	public function testBackgroundScanOnObjectStore(bool $withMetaData): void {
		$this->useObjectStore($withMetaData);
		$this->storage->mkdir('folder');
		$this->storage->file_put_contents('folder/bar.txt', 'foobar');
		$this->storage->file_put_contents('folder/empty.txt', '');
		$this->storage->file_put_contents('foo.txt', 'dummy file data');
		$this->realScanner->scan('');

		foreach (['folder/bar.txt', 'folder/empty.txt', 'folder', 'foo.txt'] as $path) {
			$this->setSize($path, -1);
		}
		$this->scanner->backgroundScan();

		$this->assertEquals(6, $this->getSize('folder/bar.txt'));
		$this->assertEquals(0, $this->getSize('folder/empty.txt'));
		$this->assertEquals(6, $this->getSize('folder'));
		$this->assertEquals(15, $this->getSize('foo.txt'));
	}

	#[Group('DB')]
	#[DataProvider('objectStoreProvider')]
	public function testBackgroundScanOnObjectStoreContinuesPastMissingObject(bool $withMetaData): void {
		$this->useObjectStore($withMetaData);
		$this->storage->mkdir('folder');
		$this->storage->file_put_contents('folder/bar.txt', 'foobar');
		$this->storage->file_put_contents('zz-missing.txt', 'gone');
		$this->realScanner->scan('');

		$missingId = $this->cache->get('zz-missing.txt')->getId();
		$this->objectStoreBackend->unlink('urn:oid:' . $missingId);
		foreach (['zz-missing.txt', 'folder/bar.txt', 'folder'] as $path) {
			$this->setSize($path, -1);
		}
		$this->scanner->backgroundScan();

		$this->assertEquals(-1, $this->getSize('zz-missing.txt'));
		$this->assertEquals(6, $this->getSize('folder/bar.txt'));
		$this->assertEquals(6, $this->getSize('folder'));
	}
}
