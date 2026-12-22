<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test;

use OC\DateTimeZone;
use OCP\IConfig;
use OCP\ISession;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;

class DateTimeZoneTest extends TestCase {
	private function createDateTimeZone(array $sessionData, array $userTimeZones): DateTimeZone {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValue')->willReturnCallback(
			static fn (?string $uid, string $app, string $key, string $default): string => $userTimeZones[$uid] ?? $default
		);
		$config->method('getSystemValueString')->willReturn('UTC');

		$session = $this->createMock(ISession::class);
		$session->method('get')->willReturnCallback(static fn (string $key) => $sessionData[$key] ?? null);
		$session->method('exists')->willReturnCallback(static fn (string $key): bool => isset($sessionData[$key]));

		return new DateTimeZone($config, $session, $this->createMock(LoggerInterface::class));
	}

	public static function sessionFallbackProvider(): array {
		$session = ['user_id' => 'alice', 'timezone' => -7];
		return [
			'current user without user id' => [$session, null, 'Etc/GMT+7'],
			'current user with own user id' => [$session, 'alice', 'Etc/GMT+7'],
			'other user' => [$session, 'bob', 'UTC'],
			'no session timezone' => [['user_id' => 'alice'], null, 'UTC'],
			'no logged in user' => [['timezone' => -7], null, 'Etc/GMT+7'],
			'explicit user without logged in user' => [['timezone' => -7], 'bob', 'UTC'],
		];
	}

	#[DataProvider('sessionFallbackProvider')]
	public function testSessionFallbackOnlyForSessionUser(array $sessionData, ?string $userId, string $expected): void {
		$dtz = $this->createDateTimeZone($sessionData, []);
		$this->assertSame($expected, $dtz->getTimeZone(false, $userId)->getName());
	}

	public function testConfiguredTimeZoneOfOtherUserIsUsed(): void {
		$dtz = $this->createDateTimeZone(['user_id' => 'alice', 'timezone' => -7], ['bob' => 'Asia/Tokyo']);
		$this->assertSame('Asia/Tokyo', $dtz->getTimeZone(false, 'bob')->getName());
	}

	public function testConfiguredTimeZoneOfCurrentUserIsUsed(): void {
		$dtz = $this->createDateTimeZone(['user_id' => 'alice', 'timezone' => -7], ['alice' => 'Europe/Berlin']);
		$this->assertSame('Europe/Berlin', $dtz->getTimeZone()->getName());
	}
}
