<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_Versions\Tests\Sabre;

use OCA\Files_Versions\Sabre\RestoreFolder;
use OCA\Files_Versions\Sabre\VersionFile;
use OCP\Lock\ManuallyLockedException;
use Sabre\DAV\Exception\Locked;
use Sabre\DAV\INode;
use Test\TestCase;

class RestoreFolderTest extends TestCase {
	public function testMoveIntoRestoresVersion(): void {
		$versionFile = $this->createMock(VersionFile::class);
		$versionFile->expects($this->once())
			->method('rollBack');

		$this->assertTrue((new RestoreFolder())->moveInto('target', 'versions/test/versions/42/1', $versionFile));
	}

	public function testMoveIntoIgnoresOtherNodes(): void {
		$this->assertFalse((new RestoreFolder())->moveInto('target', 'other', $this->createMock(INode::class)));
	}

	public function testMoveIntoReportsLockedFile(): void {
		$versionFile = $this->createMock(VersionFile::class);
		$versionFile->method('rollBack')
			->willThrowException(new ManuallyLockedException('files/test.docx', null, null, 'onlyoffice'));

		$this->expectException(Locked::class);
		(new RestoreFolder())->moveInto('target', 'versions/test/versions/42/1', $versionFile);
	}
}
