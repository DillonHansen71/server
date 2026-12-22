<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\ObjectStore;

use OC\Files\ObjectStore\SwiftFactory;
use OCP\Files\StorageAuthException;
use OCP\Files\StorageNotAvailableException;
use OCP\ICache;
use Psr\Log\NullLogger;
use Test\TestCase;

class SwiftFactoryTest extends TestCase {
	private static string $dir;
	/** @var resource|null */
	private static $server = null;
	private static int $port;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::$dir = sys_get_temp_dir() . '/swiftfactorytest-' . getmypid();
		mkdir(self::$dir);
		file_put_contents(self::$dir . '/router.php', <<<'PHP'
			<?php
			file_put_contents(__DIR__ . '/request.json', file_get_contents('php://input'));
			http_response_code(401);
			echo '{}';
			PHP);
		self::$port = 20000 + random_int(0, 20000);
		self::$server = proc_open(
			[PHP_BINARY, '-S', '127.0.0.1:' . self::$port, self::$dir . '/router.php'],
			[['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
			$pipes,
		);
		for ($i = 0; $i < 50 && @file_get_contents('http://127.0.0.1:' . self::$port . '/') === false; $i++) {
			usleep(100000);
		}
	}

	public static function tearDownAfterClass(): void {
		if (is_resource(self::$server)) {
			proc_terminate(self::$server);
			proc_close(self::$server);
		}
		foreach (glob(self::$dir . '/*') as $file) {
			unlink($file);
		}
		rmdir(self::$dir);
		parent::tearDownAfterClass();
	}

	public static function keystoneV3ConfigProvider(): array {
		return [
			'only tenantName' => [['tenantName' => 'project1'], 'project1'],
			'only tenant' => [['tenant' => 'project1'], 'project1'],
			'tenantName and tenant' => [['tenantName' => 'project1', 'tenant' => 'project2'], 'project1'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('keystoneV3ConfigProvider')]
	public function testKeystoneV3ScopeUsesConfiguredProject(array $tenantConfig, string $expectedProject): void {
		@unlink(self::$dir . '/request.json');
		$factory = new SwiftFactory(
			$this->createMock(ICache::class),
			$tenantConfig + [
				'user' => ['name' => 'user1', 'password' => 'secret', 'domain' => ['name' => 'default']],
				'password' => 'secret',
				'domain' => 'default',
				'region' => 'RegionOne',
				'url' => 'http://127.0.0.1:' . self::$port . '/v3',
				'bucket' => 'nextcloud',
			],
			new NullLogger(),
		);

		try {
			$factory->getContainer();
			$this->fail('Expected authentication to fail');
		} catch (StorageAuthException|StorageNotAvailableException) {
		}

		$request = json_decode((string)file_get_contents(self::$dir . '/request.json'), true);
		$this->assertSame($expectedProject, $request['auth']['scope']['project']['name']);
		$this->assertSame('default', $request['auth']['scope']['project']['domain']['name']);
	}
}
