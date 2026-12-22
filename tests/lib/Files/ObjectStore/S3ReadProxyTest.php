<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\ObjectStore;

use Aws\S3\S3Client;
use OC\Files\ObjectStore\S3;
use PHPUnit\Framework\Attributes\DataProvider;
use Test\TestCase;

class S3ReadProxyTest extends TestCase {
	private const string CONTENT = 'hello s3 proxy test';

	/** @var resource|null */
	private $server = null;
	private string $dir;
	private int $port;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->dir = sys_get_temp_dir() . '/s3-read-proxy-' . bin2hex(random_bytes(6));
		mkdir($this->dir);
		file_put_contents($this->dir . '/router.php', <<<'PHP'
			<?php
			file_put_contents(__DIR__ . '/requests.log', $_SERVER['REQUEST_URI'] . "\n", FILE_APPEND);
			$body = 'hello s3 proxy test';
			$start = 0;
			$end = strlen($body) - 1;
			if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d+)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
				$start = (int)$m[1];
				if ($m[2] !== '') {
					$end = (int)$m[2];
				}
			}
			http_response_code(206);
			header('Content-Range: bytes ' . $start . '-' . $end . '/' . strlen($body));
			echo substr($body, $start, $end - $start + 1);
			PHP);

		$socket = stream_socket_server('tcp://127.0.0.1:0');
		$this->port = (int)explode(':', stream_socket_get_name($socket, false))[1];
		fclose($socket);

		$this->server = proc_open(
			[PHP_BINARY, '-S', '127.0.0.1:' . $this->port, $this->dir . '/router.php'],
			[1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
			$pipes,
		);
		for ($i = 0; $i < 50; $i++) {
			$conn = @fsockopen('127.0.0.1', $this->port);
			if ($conn !== false) {
				fclose($conn);
				break;
			}
			usleep(100000);
		}
	}

	#[\Override]
	protected function tearDown(): void {
		if (is_resource($this->server)) {
			proc_terminate($this->server);
			proc_close($this->server);
		}
		foreach (glob($this->dir . '/*') as $file) {
			unlink($file);
		}
		rmdir($this->dir);
		parent::tearDown();
	}

	private function requests(): array {
		$file = $this->dir . '/requests.log';
		return file_exists($file) ? file($file, FILE_IGNORE_NEW_LINES) : [];
	}

	private function read(string|false $proxy): string {
		$params = [
			'bucket' => 'bucket',
			'hostname' => '127.0.0.1',
			'port' => $this->port,
			'use_ssl' => false,
			'use_path_style' => true,
			'key' => 'key',
			'secret' => 'secret',
			'region' => 'us-east-1',
		];
		if ($proxy !== false) {
			$params['proxy'] = $proxy;
		}
		$client = new S3Client([
			'version' => 'latest',
			'region' => 'us-east-1',
			'endpoint' => 'http://127.0.0.1:' . $this->port,
			'use_path_style_endpoint' => true,
			'credentials' => ['key' => 'key', 'secret' => 'secret'],
		]);
		$s3 = new class($params, $client) extends S3 {
			public function __construct(
				array $parameters,
				private S3Client $client,
			) {
				parent::__construct($parameters);
			}

			#[\Override]
			public function getConnection() {
				return $this->client;
			}
		};
		return stream_get_contents($s3->readObject('object'));
	}

	public static function proxyProvider(): array {
		return [
			'no proxy' => [false, false],
			'without scheme' => ['127.0.0.1:%d', true],
			'http scheme' => ['http://127.0.0.1:%d', true],
			'uppercase http scheme' => ['HTTP://127.0.0.1:%d', true],
			'tcp scheme' => ['tcp://127.0.0.1:%d', true],
		];
	}

	#[DataProvider('proxyProvider')]
	public function testReadObjectThroughProxy(string|false $proxy, bool $proxied): void {
		if (is_string($proxy)) {
			$proxy = sprintf($proxy, $this->port);
		}

		$this->assertSame(self::CONTENT, $this->read($proxy));

		$requests = $this->requests();
		$this->assertNotEmpty($requests);
		foreach ($requests as $uri) {
			if ($proxied) {
				$this->assertStringStartsWith('http://127.0.0.1:' . $this->port . '/bucket/object', $uri);
			} else {
				$this->assertStringStartsWith('/bucket/object', $uri);
			}
		}
	}
}
