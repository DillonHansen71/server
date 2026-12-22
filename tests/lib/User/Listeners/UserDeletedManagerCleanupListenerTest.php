<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\User\Listeners;

use OCP\IUser;
use OCP\IUserManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\Group;
use Test\TestCase;

#[Group('DB')]
class UserDeletedManagerCleanupListenerTest extends TestCase {
	private IUserManager $userManager;
	/** @var IUser[] */
	private array $users = [];

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->userManager = Server::get(IUserManager::class);
	}

	#[\Override]
	protected function tearDown(): void {
		foreach ($this->users as $user) {
			$user->delete();
		}
		parent::tearDown();
	}

	private function createUser(string $prefix): IUser {
		$user = $this->userManager->createUser($this->getUniqueID($prefix), 'password');
		$this->assertInstanceOf(IUser::class, $user);
		$this->users[] = $user;
		return $user;
	}

	public function testDeletedManagerIsRemovedFromOtherAccounts(): void {
		$manager = $this->createUser('mgr');
		$otherManager = $this->createUser('mgr');
		$report = $this->createUser('report');
		$reportWithTwoManagers = $this->createUser('report');
		$unrelated = $this->createUser('report');

		$report->setManagerUids([$manager->getUID()]);
		$reportWithTwoManagers->setManagerUids([$otherManager->getUID(), $manager->getUID()]);
		$unrelated->setManagerUids([$otherManager->getUID()]);

		$managerUid = $manager->getUID();
		$this->assertTrue($manager->delete());

		$this->assertSame([], $report->getManagerUids());
		$this->assertSame([$otherManager->getUID()], $reportWithTwoManagers->getManagerUids());
		$this->assertSame([$otherManager->getUID()], $unrelated->getManagerUids());

		$recreated = $this->userManager->createUser($managerUid, 'password');
		$this->assertInstanceOf(IUser::class, $recreated);
		$this->users[] = $recreated;
		$this->assertSame([], $report->getManagerUids());
	}

	public function testDeletingAccountKeepsManagersWithSimilarUids(): void {
		$manager = $this->createUser('mgr');
		$similarManager = $this->createUser($manager->getUID());
		$report = $this->createUser('report');
		$report->setManagerUids([$similarManager->getUID()]);

		$this->assertTrue($manager->delete());

		$this->assertSame([$similarManager->getUID()], $report->getManagerUids());
	}
}
