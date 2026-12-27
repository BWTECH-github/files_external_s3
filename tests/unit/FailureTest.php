<?php
/**
 * @author BW-Tech GmbH
 * @copyright Copyright (c) 2026, BW-Tech GmbH
 * @license AGPL-3.0
 *
 * This code is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License, version 3,
 * as published by the Free Software Foundation.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License, version 3,
 * along with this program.  If not, see <http://www.gnu.org/licenses/>
 *
 */

namespace OCA\FilesExternalS3\Tests\Unit;

use OCA\FilesExternalS3\Storage\AmazonS3;
use OCP\Files\EntityTooLargeException;
use OCP\Files\ForbiddenException;
use OCP\Files\StorageNotAvailableException;
use Test\TestCase;

require_once __DIR__ . '/FakeBucket.php';

/**
 * Was passiert, wenn S3 ablehnt, ausfällt oder die Verbindung mittendrin verliert: Es darf keine Datei verloren
 * gehen, keine als gespeichert gelten, die nicht angekommen ist, und keine als gelöscht, die nur gerade nicht
 * erreichbar ist.
 */
class FailureTest extends TestCase {
	private FakeBucket $bucket;

	protected function setUp(): void {
		parent::setUp();
		$this->bucket = new FakeBucket();
		$this->bucket->put('ordner/', 'ordner/a.txt', 'ordner/b.txt', 'ordner/unter/', 'ordner/unter/c.txt', 'datei.txt');
	}

	private function write(AmazonS3 $storage, string $path, string $content, string $mode = 'w'): void {
		$stream = $storage->fopen($path, $mode);
		self::assertIsResource($stream);
		\fwrite($stream, $content);
		\fclose($stream);
	}

	private function thrownBy(callable $operation): ?\Throwable {
		try {
			$operation();
		} catch (\Throwable $e) {
			return $e;
		}
		return null;
	}

	public function outages(): array {
		return [
			'keine Antwort' => [FakeBucket::NO_ANSWER, ''],
			'interner Fehler' => [500, 'InternalError'],
			'überlastet' => [503, 'SlowDown'],
			'zu viele Anfragen' => [429, 'TooManyRequests'],
			'Bucket verschwunden' => [404, 'NoSuchBucket'],
		];
	}

	/**
	 * @dataProvider outages
	 */
	public function testAnOutageIsNoStatementAboutTheFiles(int $status, string $code): void {
		$storage = $this->bucket->storage();
		// Bei HEAD gibt es keinen Fehlercode, ein verschwundener Bucket fällt erst bei den übrigen Befehlen auf
		$this->bucket->fail($status === 404 ? '/^(?!Head)/' : '/./', $status, $code);
		$before = $this->bucket->objects;

		$operations = [
			'opendir' => fn () => $storage->opendir('ordner'),
			'fopen' => fn () => $storage->fopen('datei.txt', 'r'),
			'unlink' => fn () => $storage->unlink('datei.txt'),
			'rmdir' => fn () => $storage->rmdir('ordner'),
			'mkdir' => fn () => $storage->mkdir('neu'),
			'touch' => fn () => $storage->touch('datei.txt', 1000),
			'copy' => fn () => $storage->copy('datei.txt', 'kopie.txt'),
			'rename' => fn () => $storage->rename('ordner', 'neu'),
		] + ($status === 404 ? [] : [
			'file_exists' => fn () => $storage->file_exists('datei.txt'),
			'stat' => fn () => $storage->stat('datei.txt'),
			'test' => fn () => $storage->test(),
		]);
		foreach ($operations as $name => $operation) {
			$e = $this->thrownBy($operation);
			self::assertInstanceOf(StorageNotAvailableException::class, $e, $name);
			// Fehlt dieser Satz, hält der Desktop-Client die Antwort für den Wartungsmodus
			self::assertStringContainsString('Storage is temporarily not available', $e->getMessage(), $name);
		}
		self::assertSame($before, $this->bucket->objects);
	}

	public function testMissingAndForbiddenFiles(): void {
		$storage = $this->bucket->storage();
		$this->bucket->fail('/^(Head|Get)Object datei.txt/', 403);
		$this->bucket->fail('/^ListObjects ordner/', 403, 'AccessDenied');

		self::assertFalse($storage->file_exists('gibt es nicht.txt'));
		self::assertFalse($storage->stat('gibt es nicht.txt'));
		self::assertFalse($storage->file_exists('datei.txt'));
		self::assertFalse($storage->fopen('datei.txt', 'r'));
		self::assertFalse($storage->opendir('ordner'));
		// Eine Datei, die nur nicht lesbar ist, darf touch() nicht durch eine leere ersetzen
		self::assertFalse($storage->touch('datei.txt', 1000));
		self::assertSame('Inhalt datei.txt', $this->bucket->objects['datei.txt']);
	}

	public function testARevokedKeyMakesTheStorageUnavailable(): void {
		$storage = $this->bucket->storage();
		$this->bucket->fail('/./', 403, 'InvalidAccessKeyId');

		$this->expectException(StorageNotAvailableException::class);
		$storage->file_exists('datei.txt');
	}

	public function testAvailabilityCheckNeedsNoRightsOnTheAccessList(): void {
		$this->bucket->fail('/BucketAcl|ListBuckets/', 403, 'AccessDenied');

		self::assertTrue($this->bucket->storage()->test());
	}

	public function refusedWrites(): array {
		return [
			'keine Antwort' => [FakeBucket::NO_ANSWER, '', StorageNotAvailableException::class],
			'überlastet' => [503, 'SlowDown', StorageNotAvailableException::class],
			'keine Schreibrechte' => [403, 'AccessDenied', ForbiddenException::class],
			'zu groß' => [400, 'EntityTooLarge', EntityTooLargeException::class],
			// voll heißt nicht ausgefallen: Lesen muss weiter gehen
			'Kontingent erschöpft' => [403, 'QuotaExceeded', \RuntimeException::class],
			'Speicher voll' => [507, 'XMinioStorageFull', \RuntimeException::class],
		];
	}

	/**
	 * @dataProvider refusedWrites
	 */
	public function testAWriteThatS3RefusesIsAnError(int $status, string $code, string $expected): void {
		$storage = $this->bucket->storage();
		$this->bucket->fail('/^PutObject/', $status, $code);

		foreach (['datei.txt', 'neu.txt'] as $path) {
			$e = $this->thrownBy(fn () => $this->write($storage, $path, 'neuer Inhalt'));
			self::assertSame($expected, $e === null ? null : \get_class($e), $path);
		}
		self::assertSame('Inhalt datei.txt', $this->bucket->objects['datei.txt']);
		self::assertArrayNotHasKey('neu.txt', $this->bucket->objects);
		self::assertTrue($storage->file_exists('datei.txt'));
	}

	/**
	 * owncloud.online bis 11.1.4 fragt nach einem gescheiterten Upload, ob am Ziel etwas liegt, und löscht es.
	 */
	public function testOlderCoreFindsNothingToCleanUp(): void {
		$storage = $this->bucket->storage(StorageOnOlderCore::class);
		$this->bucket->fail('/^PutObject/', 403, 'AccessDenied');
		self::assertNotNull($this->thrownBy(fn () => $this->write($storage, 'datei.txt', 'neuer Inhalt')));

		if ($storage->file_exists('datei.txt')) {
			$storage->unlink('datei.txt');
		}
		self::assertSame('Inhalt datei.txt', $this->bucket->objects['datei.txt']);

		$this->bucket->recover();
		$this->write($storage, 'datei.txt', 'dritter Inhalt');
		self::assertTrue($storage->file_exists('datei.txt'));
		self::assertSame('dritter Inhalt', $this->bucket->objects['datei.txt']);
	}

	public function testOverwritingDoesNotLoadTheOldContent(): void {
		$this->write($this->bucket->storage(), 'datei.txt', 'neu');

		self::assertSame('neu', $this->bucket->objects['datei.txt']);
		self::assertSame(0, $this->bucket->count('GetObject'));
	}

	public function testAppendingKeepsTheOldContent(): void {
		$storage = $this->bucket->storage();
		$this->write($storage, 'datei.txt', ' und mehr', 'a');
		self::assertSame('Inhalt datei.txt und mehr', $this->bucket->objects['datei.txt']);

		// Lässt sich der alte Inhalt nicht laden, ersetzte das Angehängte die ganze Datei
		$this->bucket->fail('/^GetObject/', 403, 'InvalidObjectState');
		self::assertFalse($storage->fopen('datei.txt', 'a'));
		self::assertSame('Inhalt datei.txt und mehr', $this->bucket->objects['datei.txt']);
	}

	public function testReadingLeavesNoTemporaryFile(): void {
		$stream = $this->bucket->storage()->fopen('datei.txt', 'r');

		self::assertFileDoesNotExist(\stream_get_meta_data($stream)['uri']);
		self::assertSame('Inhalt datei.txt', \stream_get_contents($stream));
	}

	public function testAFolderIsCopiedCompletelyOrNotAtAll(): void {
		$storage = $this->bucket->storage();
		$this->bucket->put('ziel/', 'ziel/a.txt', 'ziel/alt.txt');
		$before = $this->bucket->keys();
		$this->bucket->fail('~^CopyObject ziel/unter/c.txt~', 403, 'InvalidObjectState');

		self::assertFalse($storage->copy('ordner', 'ziel'));
		self::assertSame($before, $this->bucket->keys());

		$this->bucket->recover();
		self::assertTrue($storage->copy('ordner', 'ziel'));
		self::assertSame(
			['datei.txt', 'ordner/', 'ordner/a.txt', 'ordner/b.txt', 'ordner/unter/', 'ordner/unter/c.txt',
				'ziel/', 'ziel/a.txt', 'ziel/b.txt', 'ziel/unter/', 'ziel/unter/c.txt'],
			$this->bucket->keys()
		);
	}

	public function testAFolderStaysIfOneFileCannotBeCopied(): void {
		$before = $this->bucket->objects;
		$this->bucket->fail('~^CopyObject neu/b.txt~', 403, 'InvalidObjectState');

		self::assertFalse($this->bucket->storage()->rename('ordner', 'neu'));
		self::assertSame($before, $this->bucket->objects);
	}

	public function testTheCopyStaysIfTheOriginalCannotBeDeletedCompletely(): void {
		$this->bucket->fail('~^DeleteObject ordner/b.txt~', 403, 'AccessDenied');

		self::assertFalse($this->bucket->storage()->rename('ordner', 'neu'));
		self::assertSame(
			['datei.txt', 'neu/', 'neu/a.txt', 'neu/b.txt', 'neu/unter/', 'neu/unter/c.txt', 'ordner/b.txt'],
			$this->bucket->keys()
		);
	}

	public function testTheFileSurvivesALostAnswerWhileRenaming(): void {
		// S3 hat das Original schon gelöscht, die Antwort kommt nicht mehr an
		$this->bucket->fail('/^DeleteObject datei.txt/', FakeBucket::ANSWER_LOST);

		$this->thrownBy(fn () => $this->bucket->storage()->rename('datei.txt', 'neu.txt'));
		self::assertSame('Inhalt datei.txt', $this->bucket->objects['neu.txt'] ?? null);
	}

	public function testAFileAddedWhileMovingAFolderIsNotDeleted(): void {
		$this->bucket->afterCopy = function (string $key) {
			$this->bucket->objects['ordner/spaeter.txt'] = 'von jemand anderem';
		};

		self::assertTrue($this->bucket->storage()->rename('ordner', 'neu'));
		self::assertSame(
			['datei.txt', 'neu/', 'neu/a.txt', 'neu/b.txt', 'neu/unter/', 'neu/unter/c.txt', 'ordner/spaeter.txt'],
			$this->bucket->keys()
		);
	}

	public function testAFolderCannotBeMovedIntoItself(): void {
		$before = $this->bucket->objects;
		$storage = $this->bucket->storage();

		foreach (['ordner', 'ordner/unter', 'ordner/unter/tief'] as $target) {
			self::assertFalse($storage->copy('ordner', $target), $target);
			self::assertFalse($storage->rename('ordner', $target), $target);
		}
		self::assertSame($before, $this->bucket->objects);
	}

	public function testTouchKeepsTheContentType(): void {
		$storage = $this->bucket->storage();
		$this->write($storage, 'seite.html', '<html><body>Hallo</body></html>');
		$type = $this->bucket->types['seite.html'];

		self::assertTrue($storage->touch('seite.html', 1000));
		self::assertStringStartsWith('text/', $type);
		self::assertSame($type, $this->bucket->types['seite.html']);
		self::assertFalse($storage->touch('', 1000));
		self::assertArrayNotHasKey('/', $this->bucket->objects);
	}

	/**
	 * S3 nimmt höchstens 5 GB in einer Anfrage an. Die Grenze liegt hier niedriger, damit der Test nicht 5 GB bewegt.
	 */
	public function testLargeFilesAreTransferredInParts(): void {
		$storage = $this->bucket->storage(StorageWithLowLimit::class);
		$content = \str_repeat('0123456789abcdef', 720000);

		$this->write($storage, 'groß.bin', $content);
		self::assertTrue($storage->touch('groß.bin', 1000));
		self::assertTrue($storage->copy('groß.bin', 'Kopie von 50% & mehr?.bin'));
		self::assertTrue($storage->rename('groß.bin', 'neu.bin'));

		self::assertSame(0, $this->bucket->count('PutObject') + $this->bucket->count('CopyObject'));
		self::assertArrayNotHasKey('groß.bin', $this->bucket->objects);
		foreach (['neu.bin', 'Kopie von 50% & mehr?.bin'] as $key) {
			self::assertTrue($this->bucket->objects[$key] === $content, $key);
		}
		self::assertSame([], $this->bucket->uploads);
	}

	public function testAFailedTransferLeavesNoPartsBehind(): void {
		$storage = $this->bucket->storage(StorageWithLowLimit::class);
		$this->bucket->fail('/^(UploadPart|UploadPartCopy|CompleteMultipartUpload) (datei|neu)/', 400, 'EntityTooLarge');
		$this->bucket->objects['gross.bin'] = $content = \str_repeat('0123456789abcdef', 720000);

		self::assertInstanceOf(\RuntimeException::class, $this->thrownBy(fn () => $this->write($storage, 'datei.txt', $content)));
		self::assertFalse($storage->rename('gross.bin', 'neu.bin'));

		self::assertSame(2, $this->bucket->count('AbortMultipartUpload'));
		self::assertSame([], $this->bucket->uploads);
		self::assertSame('Inhalt datei.txt', $this->bucket->objects['datei.txt']);
		self::assertArrayHasKey('gross.bin', $this->bucket->objects);
		self::assertArrayNotHasKey('neu.bin', $this->bucket->objects);
	}
}

class StorageWithLowLimit extends AmazonS3 {
	protected const MAX_REQUEST_SIZE = 6 * 1024 * 1024;
	protected const PART_SIZE = 5 * 1024 * 1024;
}

class StorageOnOlderCore extends AmazonS3 {
	#[\Override]
	protected function coreKeepsFileAfterFailedWrite(): bool {
		return false;
	}
}
