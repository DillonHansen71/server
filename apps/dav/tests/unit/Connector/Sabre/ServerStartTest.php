<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Tests\unit\Connector\Sabre;

use Test\TestCase;

class ServerStartTest extends TestCase {
	private const WORKER = <<<'PHP'
		require $argv[1] . '/lib/base.php';
		$mode = $argv[2];
		$server = new \OCA\DAV\Connector\Sabre\Server(new \Sabre\DAV\SimpleCollection('root'));
		$server->httpRequest->setMethod('GET');
		$server->httpRequest->setUrl('/');
		if ($mode === 'stream-error') {
			$server->on('method:GET', static function ($request, $response) {
				$response->setStatus(200);
				$response->setBody(static function () {
					echo str_repeat('a', 1000);
					throw new \RuntimeException('read failed');
				});
				return false;
			});
		} elseif ($mode === 'not-found') {
			$server->on('method:GET', static function () {
				throw new \Sabre\DAV\Exception\NotFound('missing');
			});
		}
		$server->start();
		PHP;

	private function runWorker(string $mode): array {
		$root = dirname(__DIR__, 6);
		$script = tempnam(sys_get_temp_dir(), 'davstart');
		file_put_contents($script, '<' . '?php ' . self::WORKER);
		$process = proc_open(
			[PHP_BINARY, '-d', 'output_buffering=0', $script, $root, $mode],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
		);
		$output = stream_get_contents($pipes[1]);
		$stderr = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$exitCode = proc_close($process);
		unlink($script);
		return [$output, $exitCode, $stderr];
	}

	public function testErrorAfterOutputStartedIsNotAppended(): void {
		[$output, $exitCode, $stderr] = $this->runWorker('stream-error');

		$this->assertSame(str_repeat('a', 1000), $output, $stderr);
		$this->assertNotSame(0, $exitCode);
	}

	public function testErrorBeforeOutputKeepsXmlBody(): void {
		[$output, $exitCode, $stderr] = $this->runWorker('not-found');

		$this->assertStringContainsString('<d:error', $output, $stderr);
		$this->assertStringContainsString('missing', $output);
		$this->assertSame(0, $exitCode);
	}
}
