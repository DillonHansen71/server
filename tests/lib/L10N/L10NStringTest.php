<?php

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Test\L10N;

use OC\L10N\Factory;
use OC\L10N\L10N;
use OCP\App\IAppManager;
use OCP\ICacheFactory;
use OCP\IConfig;
use OCP\IRequest;
use OCP\IUserSession;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Test\TestCase;

class L10NStringTest extends TestCase {
	private string $transFile;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();
		$this->transFile = tempnam(sys_get_temp_dir(), 'l10n');
	}

	#[\Override]
	protected function tearDown(): void {
		unlink($this->transFile);
		$this->restoreService(LoggerInterface::class);
		parent::tearDown();
	}

	private function getL10N(array $translations): L10N {
		file_put_contents($this->transFile, json_encode([
			'translations' => $translations,
			'pluralForm' => 'nplurals=2; plural=(n != 1);',
		]));
		$factory = new Factory(
			$this->createMock(IConfig::class),
			$this->createMock(IRequest::class),
			$this->createMock(IUserSession::class),
			$this->createMock(ICacheFactory::class),
			\OC::$SERVERROOT,
			$this->createMock(IAppManager::class),
		);
		return new L10N($factory, 'test', 'de', 'de_DE', [$this->transFile]);
	}

	public static function malformedTranslations(): array {
		return [
			'superfluous placeholder' => [['Return to %s' => 'Zurück zu %s %s'], 'Return to %s', ['Nextcloud'], 'Return to Nextcloud'],
			'missing argument' => [['%2$s of %1$s' => '%2$s von %3$s'], '%2$s of %1$s', ['a', 'b'], 'b of a'],
			'unknown specifier' => [['Return to %s' => 'Zurück zu %q'], 'Return to %s', ['Nextcloud'], 'Return to Nextcloud'],
			'valid translation is kept' => [['Return to %s' => 'Zurück zu %s'], 'Return to %s', ['Nextcloud'], 'Zurück zu Nextcloud'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('malformedTranslations')]
	public function testMalformedTranslationFallsBackToSource(array $translations, string $source, array $parameters, string $expected): void {
		$l = $this->getL10N($translations);
		$this->assertSame($expected, $l->t($source, $parameters));
	}

	public static function malformedPluralTranslations(): array {
		return [
			'positional %n' => [['%1$n Datei', '%1$n Dateien']],
			'superfluous placeholder' => [['%n Datei %s', '%n Dateien %s']],
		];
	}

	/**
	 * @param string[] $plural
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('malformedPluralTranslations')]
	public function testMalformedPluralTranslationFallsBackToSource(array $plural): void {
		$l = $this->getL10N(['_%n file_::_%n files_' => $plural]);
		$this->assertSame('1 file', $l->n('%n file', '%n files', 1));
		$this->assertSame('5 files', $l->n('%n file', '%n files', 5));
	}

	public function testValidPluralTranslationIsKept(): void {
		$l = $this->getL10N(['_%n file_::_%n files_' => ['%n Datei', '%n Dateien']]);
		$this->assertSame('1 Datei', $l->n('%n file', '%n files', 1));
		$this->assertSame('5 Dateien', $l->n('%n file', '%n files', 5));
	}

	public function testMalformedSourceStringStillThrows(): void {
		$l = $this->getL10N([]);
		$this->expectException(\ValueError::class);
		$l->t('Back to %s %s', ['Nextcloud']);
	}

	public function testMalformedTranslationIsLoggedOnce(): void {
		$logger = new class extends AbstractLogger {
			public array $records = [];

			#[\Override]
			public function log($level, string|\Stringable $message, array $context = []): void {
				if (($context['app'] ?? '') === 'l10n') {
					$this->records[] = [$level, (string)$message, $context];
				}
			}
		};
		$this->overwriteService(LoggerInterface::class, $logger);

		$l = $this->getL10N(['Go to %s' => 'Zurück zu %s %s']);
		$this->assertSame('Go to Nextcloud', $l->t('Go to %s', ['Nextcloud']));
		$this->assertSame('Go to Files', $l->t('Go to %s', ['Files']));

		$this->assertCount(1, $logger->records);
		[$level, $message, $context] = $logger->records[0];
		$this->assertSame('warning', $level);
		$this->assertStringContainsString('Malformed translation', $message);
		$this->assertSame('Zurück zu %s %s', $context['translation']);
		$this->assertSame('Go to %s', $context['source']);
		$this->assertSame('de', $context['language']);
	}
}
