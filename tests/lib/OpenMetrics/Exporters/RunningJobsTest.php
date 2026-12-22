<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\OpenMetrics\Exporters;

use OC\OpenMetrics\Exporters\RunningJobs;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\OpenMetrics\IMetricFamily;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;

#[Group('DB')]
class RunningJobsTest extends ExporterTestCase {
	private IDBConnection $connection;

	#[\Override]
	protected function setUp(): void {
		$this->connection = Server::get(IDBConnection::class);
		$this->connection->executeStatement('DELETE FROM `*PREFIX*jobs`');
		parent::setUp();
	}

	#[\Override]
	protected function tearDown(): void {
		$this->connection->executeStatement('DELETE FROM `*PREFIX*jobs`');
		parent::tearDown();
	}

	#[\Override]
	protected function getExporter():IMetricFamily {
		return new RunningJobs($this->connection);
	}

	private function addJob(string $class, int $reservedAt): void {
		$qb = $this->connection->getQueryBuilder();
		$qb->insert('jobs')
			->values([
				'id' => $qb->createNamedParameter(random_int(1, PHP_INT_MAX), IQueryBuilder::PARAM_INT),
				'class' => $qb->createNamedParameter($class),
				'reserved_at' => $qb->createNamedParameter($reservedAt, IQueryBuilder::PARAM_INT),
			])
			->executeStatement();
	}

	public function testNoRunningJobs(): void {
		$this->addJob('OCA\Test\IdleJob', 0);

		$metrics = iterator_to_array($this->exporter->metrics());

		$this->assertCount(1, $metrics);
		$this->assertSame(0, $metrics[0]->value);
		$this->assertSame([], $metrics[0]->labels);
	}

	public function testRunningJobsByClass(): void {
		$this->addJob('OCA\Test\RunningJob', time());
		$this->addJob('OCA\Test\RunningJob', time());
		$this->addJob('OCA\Test\OtherJob', time());
		$this->addJob('OCA\Test\IdleJob', 0);

		$counts = [];
		foreach ($this->exporter->metrics() as $metric) {
			$counts[$metric->label('class')] = (int)$metric->value;
		}
		ksort($counts);

		$this->assertSame([
			'OCA\Test\OtherJob' => 1,
			'OCA\Test\RunningJob' => 2,
		], $counts);
	}
}
