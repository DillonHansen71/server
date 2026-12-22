<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\OpenMetrics\Exporters;

use OC\OpenMetrics\Exporters\FilesByType;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\IMimeTypeLoader;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\OpenMetrics\IMetricFamily;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

#[Group('DB')]
class FilesByTypeTest extends ExporterTestCase {
	private IDBConnection $connection;
	private ICacheFactory $cacheFactory;
	private IMimeTypeLoader $mimeTypeLoader;

	#[\Override]
	protected function setUp(): void {
		$this->connection = Server::get(IDBConnection::class);
		$this->cacheFactory = Server::get(ICacheFactory::class);
		$this->mimeTypeLoader = Server::get(IMimeTypeLoader::class);
		$this->connection->executeStatement('DELETE FROM `*PREFIX*filecache`');
		parent::setUp();
	}

	#[\Override]
	protected function tearDown(): void {
		$this->connection->executeStatement('DELETE FROM `*PREFIX*filecache`');
		$this->cacheFactory->createDistributed('openmetrics')->clear();
		parent::tearDown();
	}

	#[\Override]
	protected function getExporter():IMetricFamily {
		$this->cacheFactory->createDistributed('openmetrics')->clear();
		return new FilesByType(
			$this->cacheFactory,
			$this->connection,
			$this->mimeTypeLoader,
		);
	}

	private function addFile(string $path, string $mimetype): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('filecache')
			->values([
				'storage' => $qb->createNamedParameter(1, IQueryBuilder::PARAM_INT),
				'path' => $qb->createNamedParameter($path),
				'path_hash' => $qb->createNamedParameter(md5($path)),
				'name' => $qb->createNamedParameter(basename($path)),
				'mimetype' => $qb->createNamedParameter($this->mimeTypeLoader->getId($mimetype), IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
	}

	private function countsByMimetype(): array {
		$this->cacheFactory->createDistributed('openmetrics')->clear();
		$counts = [];
		foreach ($this->getExporter()->metrics() as $metric) {
			$counts[$metric->label('mimetype')] = (int)$metric->value;
		}
		ksort($counts);
		return $counts;
	}

	public function testNoFiles(): void {
		$this->addFile('appdata/cached.txt', 'text/plain');

		$metrics = iterator_to_array($this->getExporter()->metrics());

		$this->assertCount(1, $metrics);
		$this->assertSame(0, $metrics[0]->value);
		$this->assertSame([], $metrics[0]->labels);
	}

	public function testFilesByMimetype(): void {
		$this->addFile('files/a.txt', 'text/plain');
		$this->addFile('files/b.txt', 'text/plain');
		$this->addFile('files/c.png', 'image/png');
		$this->addFile('appdata/cached.txt', 'application/json');

		$this->assertSame([
			'image/png' => 1,
			'text/plain' => 2,
		], $this->countsByMimetype());
	}
}
