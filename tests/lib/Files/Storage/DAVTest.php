<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\Files\Storage;

use OC\Files\Storage\DAV;
use OCP\Files\StorageNotAvailableException;
use OCP\Http\Client\IClient;
use OCP\Http\Client\IClientService;
use OCP\Http\Client\IResponse;
use OCP\IConfig;
use OCP\ITempManager;
use OCP\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Test\TestCase;

class DAVTest extends TestCase {
	private IClient&MockObject $client;

	protected function setUp(): void {
		parent::setUp();

		$this->client = $this->createMock(IClient::class);
		$clientService = $this->createMock(IClientService::class);
		$clientService->method('newClient')->willReturn($this->client);
		$this->overwriteService(IClientService::class, $clientService);
	}

	protected function tearDown(): void {
		Server::get(IConfig::class)->deleteSystemValue('davstorage_allow_local_address');
		$this->restoreService(IClientService::class);
		parent::tearDown();
	}

	private function createStorage(): TestDAVStorage {
		return new TestDAVStorage([
			'host' => 'nas.local',
			'user' => 'user',
			'password' => 'password',
			'root' => '/',
			'secure' => false,
		]);
	}

	public static function allowLocalAddressProvider(): array {
		return [
			'not configured' => [null, false],
			'disabled' => [false, false],
			'enabled' => [true, true],
		];
	}

	#[DataProvider(methodName: 'allowLocalAddressProvider')]
	public function testFopenReadPassesAllowLocalAddress(?bool $configValue, bool $expected): void {
		if ($configValue !== null) {
			Server::get(IConfig::class)->setSystemValue('davstorage_allow_local_address', $configValue);
		}

		$response = $this->createMock(IResponse::class);
		$response->method('getStatusCode')->willReturn(200);
		$response->method('getBody')->willReturn(fopen('php://memory', 'r'));

		$this->client->expects($this->once())
			->method('get')
			->with(
				'http://nas.local/file.txt',
				$this->callback(fn (array $options): bool => $options['nextcloud']['allow_local_address'] === $expected),
			)
			->willReturn($response);

		$this->assertIsResource($this->createStorage()->fopen('file.txt', 'r'));
	}

	#[DataProvider(methodName: 'allowLocalAddressProvider')]
	public function testUploadFilePassesAllowLocalAddress(?bool $configValue, bool $expected): void {
		if ($configValue !== null) {
			Server::get(IConfig::class)->setSystemValue('davstorage_allow_local_address', $configValue);
		}

		$this->client->expects($this->once())
			->method('put')
			->with(
				'http://nas.local/file.txt',
				$this->callback(fn (array $options): bool => $options['nextcloud']['allow_local_address'] === $expected),
			);

		$source = Server::get(ITempManager::class)->getTemporaryFile();
		$this->createStorage()->callUploadFile($source, 'file.txt');
	}

	private function createStorageWithClient(\Sabre\DAV\Client&MockObject $davClient): TestDAVStorage {
		$storage = $this->createStorage();
		$storage->setClient($davClient);
		return $storage;
	}

	public static function unparsablePropfindResponseProvider(): array {
		return [
			'empty body' => [new \Sabre\Xml\ParseException('The input element to parse is empty. Do not attempt to parse')],
			'malformed XML' => [new \Sabre\Xml\ParseException('Start tag expected')],
			'not a multistatus' => [new \Sabre\Xml\ParseException('Expected {DAV:}multistatus but received {}html as the root element')],
		];
	}

	#[DataProvider(methodName: 'unparsablePropfindResponseProvider')]
	public function testGetDirectoryContentThrowsWhenPropfindResponseIsUnparsable(\Exception $parseError): void {
		$davClient = $this->createMock(\Sabre\DAV\Client::class);
		$davClient->method('propFind')->willThrowException($parseError);

		$this->expectException(StorageNotAvailableException::class);
		iterator_to_array($this->createStorageWithClient($davClient)->getDirectoryContent(''));
	}

	#[DataProvider(methodName: 'unparsablePropfindResponseProvider')]
	public function testFileExistsThrowsWhenPropfindResponseIsUnparsable(\Exception $parseError): void {
		$davClient = $this->createMock(\Sabre\DAV\Client::class);
		$davClient->method('propFind')->willThrowException($parseError);

		$this->expectException(StorageNotAvailableException::class);
		$this->createStorageWithClient($davClient)->file_exists('a.txt');
	}

	public function testGetDirectoryContentListsChildren(): void {
		$davClient = $this->createMock(\Sabre\DAV\Client::class);
		$davClient->method('propFind')->willReturn([
			'/dav/' => ['{DAV:}resourcetype' => null],
			'/dav/a.txt' => ['{DAV:}getcontentlength' => '7'],
			'/dav/b.txt' => ['{DAV:}getcontentlength' => '7'],
		]);

		$entries = iterator_to_array($this->createStorageWithClient($davClient)->getDirectoryContent(''));
		$this->assertSame(['a.txt', 'b.txt'], array_column($entries, 'name'));
	}

	public function testGetDirectoryContentOfEmptyFolderIsEmpty(): void {
		$davClient = $this->createMock(\Sabre\DAV\Client::class);
		$davClient->method('propFind')->willReturn([
			'/dav/' => ['{DAV:}resourcetype' => null],
		]);

		$this->assertSame([], iterator_to_array($this->createStorageWithClient($davClient)->getDirectoryContent('')));
	}
}

class TestDAVStorage extends DAV {
	public function callUploadFile(string $path, string $target): void {
		$this->uploadFile($path, $target);
	}

	public function setClient(\Sabre\DAV\Client $client): void {
		$this->client = $client;
		$this->ready = true;
	}

	#[\Override]
	protected function removeCachedFile(string $path): void {
	}
}
