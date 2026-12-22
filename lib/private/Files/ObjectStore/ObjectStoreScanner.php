<?php

/**
 * SPDX-FileCopyrightText: 2023 Nextcloud GmbH and Nextcloud contributors
 * SPDX-FileCopyrightText: 2016 ownCloud, Inc.
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace OC\Files\ObjectStore;

use OC\Files\Cache\Scanner;
use OC\Files\Storage\Wrapper\Wrapper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Cache\ICacheEntry;
use OCP\Files\FileInfo;
use OCP\Files\ObjectStore\IObjectStoreMetaData;

class ObjectStoreScanner extends Scanner {
	#[\Override]
	public function scanFile($file, $reuseExisting = 0, $parentId = -1, $cacheData = null, $lock = true, $data = null) {
		return null;
	}

	#[\Override]
	public function scan($path, $recursive = self::SCAN_RECURSIVE, $reuse = -1, $lock = true) {
		return null;
	}

	#[\Override]
	protected function scanChildren(string $path, $recursive, int $reuse, int $folderId, bool $lock, int|float $oldSize, &$etagChanged = false) {
		return 0;
	}

	#[\Override]
	public function backgroundScan() {
		$lastPath = null;
		// find any path marked as unscanned and run the scanner until no more paths are unscanned
		// we sort by path DESC to ensure that contents of a folder are handled before the parent folder
		// entries that could not be fixed stay at -1, so continue with the paths sorted before them
		while (($path = $this->getIncomplete($lastPath)) !== false) {
			$this->runBackgroundScanJob(function () use ($path): void {
				$item = $this->cache->get($path);
				if ($item && $item->getMimeType() !== FileInfo::MIMETYPE_FOLDER) {
					$size = $this->getFileSize($path, $item);
					if ($size !== null) {
						$this->cache->update($item->getId(), ['size' => $size]);
					}
				}
			}, $path);
			$lastPath = $path;
		}
	}

	/**
	 * @return int|float|null the size of the file, or null if it could not be determined
	 */
	private function getFileSize(string $path, ICacheEntry $item): int|float|null {
		$storage = $this->storage;
		while ($storage instanceof Wrapper) {
			$storage = $storage->getWrapperStorage();
		}
		if ($storage instanceof ObjectStoreStorage) {
			$objectStore = $storage->getObjectStore();
			if ($objectStore instanceof IObjectStoreMetaData) {
				try {
					$metaData = $objectStore->getObjectMetaData($storage->getURN($item->getId()));
					if (isset($metaData['size'])) {
						return $metaData['size'];
					}
				} catch (\Exception) {
					return null;
				}
			}
		}

		$fh = $this->storage->fopen($path, 'r');
		if (!is_resource($fh)) {
			return null;
		}
		try {
			$stat = fstat($fh);
			if (isset($stat['size'])) {
				return $stat['size'];
			}
			$size = 0;
			while (!feof($fh)) {
				$chunk = fread($fh, 8192);
				if ($chunk === false) {
					return null;
				}
				$size += strlen($chunk);
			}
			return $size;
		} finally {
			fclose($fh);
		}
	}

	/**
	 * Unlike the default Cache::getIncomplete this one sorts by path.
	 *
	 * This is needed since self::backgroundScan doesn't fix child entries when running on a parent folder.
	 * By sorting by path we ensure that we encounter the child entries first.
	 *
	 * @param string|null $before only return paths sorted before this one
	 * @return false|string
	 * @throws \OCP\DB\Exception
	 */
	private function getIncomplete(?string $before = null) {
		$query = $this->connection->getQueryBuilder();
		$query->select('path')
			->from('filecache')
			->where($query->expr()->eq('storage', $query->createNamedParameter($this->cache->getNumericStorageId(), IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('size', $query->createNamedParameter(-1, IQueryBuilder::PARAM_INT)))
			->orderBy('path', 'DESC')
			->setMaxResults(1);
		if ($before !== null) {
			$query->andWhere($query->expr()->lt('path', $query->createNamedParameter($before)));
		}

		$result = $query->executeQuery();
		$path = $result->fetchOne();
		$result->closeCursor();

		if ($path === false) {
			return false;
		}

		// Make sure Oracle does not continue with null for empty strings
		return (string)$path;
	}
}
