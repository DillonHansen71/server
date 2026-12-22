<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Preview\Storage;

use OC\Preview\Storage\LocalPreviewStorage;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
class LocalPreviewStorageDbTest extends TestCase {
	private const int OTHER_STORAGE = 987654;

	private IDBConnection $db;
	private IRootFolder $rootFolder;
	private LocalPreviewStorage $storage;
	private string $dataDir;
	private string $previewRoot;
	private int $rootStorageId;
	/** @var int[] */
	private array $fileIds = [];
	private bool $previousMovedDone;

	#[Override]
	protected function setUp(): void {
		parent::setUp();

		$this->db = Server::get(IDBConnection::class);
		$this->rootFolder = Server::get(IRootFolder::class);
		$this->storage = Server::get(LocalPreviewStorage::class);
		$this->dataDir = Server::get(IConfig::class)->getSystemValueString('datadirectory');
		$this->previewRoot = $this->rootFolder->getAppDataDirectoryName() . '/preview';
		$this->rootStorageId = $this->rootFolder->getMountPoint()->getNumericStorageId();

		$appConfig = Server::get(IAppConfig::class);
		$this->previousMovedDone = $appConfig->getValueBool('core', 'previewMovedDone');
		$appConfig->setValueBool('core', 'previewMovedDone', false);
	}

	#[Override]
	protected function tearDown(): void {
		foreach ($this->fileIds as $fileId) {
			$qb = $this->db->getQueryBuilder();
			$qb->delete('filecache')
				->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId)))
				->executeStatement();
			$qb = $this->db->getQueryBuilder();
			$qb->delete('previews')
				->where($qb->expr()->eq('file_id', $qb->createNamedParameter($fileId)))
				->executeStatement();
		}
		$qb = $this->db->getQueryBuilder();
		$qb->delete('filecache')
			->where($qb->expr()->eq('storage', $qb->createNamedParameter(self::OTHER_STORAGE)))
			->executeStatement();
		$this->removeDir($this->dataDir . '/' . $this->previewRoot);
		Server::get(IAppConfig::class)->setValueBool('core', 'previewMovedDone', $this->previousMovedDone);

		parent::tearDown();
	}

	private function removeDir(string $path): void {
		if (!is_dir($path)) {
			return;
		}
		foreach (scandir($path) as $entry) {
			if ($entry === '.' || $entry === '..') {
				continue;
			}
			$full = $path . '/' . $entry;
			is_dir($full) ? $this->removeDir($full) : unlink($full);
		}
		rmdir($path);
	}

	private function insertFilecacheRow(int $storage, string $path, int $parent): int {
		$qb = $this->db->getQueryBuilder();
		$qb->insert('filecache')
			->values([
				'storage' => $qb->createNamedParameter($storage),
				'path' => $qb->createNamedParameter($path),
				'path_hash' => $qb->createNamedParameter(md5($path)),
				'parent' => $qb->createNamedParameter($parent),
				'name' => $qb->createNamedParameter(basename($path)),
				'mimetype' => $qb->createNamedParameter(1),
				'size' => $qb->createNamedParameter(12),
				'mtime' => $qb->createNamedParameter(1000),
				'storage_mtime' => $qb->createNamedParameter(1000),
				'etag' => $qb->createNamedParameter('abcdef'),
			])->executeStatement();
		$fileId = (int)$qb->getLastInsertId();
		$this->fileIds[] = $fileId;
		return $fileId;
	}

	private function filecacheRowExists(int $fileId): bool {
		$qb = $this->db->getQueryBuilder();
		$qb->select('fileid')
			->from('filecache')
			->where($qb->expr()->eq('fileid', $qb->createNamedParameter($fileId)));
		$result = $qb->executeQuery();
		$exists = $result->fetchOne() !== false;
		$result->closeCursor();
		return $exists;
	}

	private function createLegacyPreview(int $fileId, string $name): void {
		$dir = $this->dataDir . '/' . $this->previewRoot . '/' . $fileId;
		if (!is_dir($dir)) {
			mkdir($dir, 0777, true);
		}
		file_put_contents($dir . '/' . $name, 'preview data');
	}

	/**
	 * @return array{source: int, legacy: int, other: int}
	 */
	private function setUpLegacyPreviewWithCollision(): array {
		$sourceId = $this->insertFilecacheRow($this->rootStorageId, 'files-test/photo-' . uniqid() . '.jpg', 0);
		$this->createLegacyPreview($sourceId, '64-64.jpg');

		$legacyPath = $this->previewRoot . '/' . $sourceId . '/64-64.jpg';
		$folderId = $this->insertFilecacheRow($this->rootStorageId, $this->previewRoot . '/' . $sourceId, 0);
		$legacyId = $this->insertFilecacheRow($this->rootStorageId, $legacyPath, $folderId);
		// Inserted after the legacy row, so it is returned last by a lookup on path_hash alone.
		$otherId = $this->insertFilecacheRow(self::OTHER_STORAGE, $legacyPath, 0);

		return ['source' => $sourceId, 'legacy' => $legacyId, 'other' => $otherId];
	}

	public function testScanRemovesLegacyFilecacheRowOfTheRootStorage(): void {
		$ids = $this->setUpLegacyPreviewWithCollision();

		$this->storage->scan();

		$this->assertFalse($this->filecacheRowExists($ids['legacy']), 'legacy preview filecache row of the root storage should be removed');
	}

	public function testScanKeepsFilecacheRowOfAnotherStorageWithTheSamePathHash(): void {
		$ids = $this->setUpLegacyPreviewWithCollision();

		$this->storage->scan();

		$this->assertTrue($this->filecacheRowExists($ids['other']), 'filecache row of another storage with the same path_hash must not be removed');
	}
}
