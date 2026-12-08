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

use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use OCA\FilesExternalS3\Storage\AmazonS3;
use Test\TestCase;

/**
 * touch() gegen einen nachgebildeten Bucket, der die Kopierquelle wie S3
 * dekodiert, und Angaben der Einhängung, die nichts verzögern dürfen.
 */
class TouchAndMountOptionsTest extends TestCase {
	private const BUCKET = 'touch-test';

	/** @var array<string, string> Schlüssel => Inhalt */
	private array $objects = [];
	/** @var array<string, array> Schlüssel => Metadaten */
	private array $metadata = [];

	private function storage(array $params = []): AmazonS3 {
		$storage = new AmazonS3($params + [
			'key' => 'test-key',
			'secret' => 'test-secret',
			'bucket' => self::BUCKET,
			'hostname' => 's3.touch-test.invalid',
			'use_ssl' => true,
		]);
		$client = new S3Client([
			'version' => '2006-03-01',
			'region' => 'eu-west-1',
			'credentials' => ['key' => 'test-key', 'secret' => 'test-secret'],
			'handler' => fn (CommandInterface $command) => $this->handle($command),
		]);
		(new \ReflectionProperty(AmazonS3::class, 'connection'))->setValue($storage, $client);
		return $storage;
	}

	public function specialNameProvider(): array {
		return [
			// S3 dekodiert die Quelle: unmaskiert wurde die Nachbardatei kopiert
			'Prozentzeichen' => ['Rechnung%20Mai.pdf', 'Rechnung Mai.pdf'],
			// unmaskiert beginnt mit „?“ die Versionsangabe der Quelle
			'Fragezeichen' => ['Was?.txt', 'Was'],
			'Leerzeichen' => ['Mein Bericht.txt', null],
			'Umlaute im Ordner' => ['Ablage/Übersicht Größe.txt', null],
		];
	}

	/**
	 * touch() kopiert die Datei auf sich selbst, um die Änderungszeit zu
	 * setzen. Die Quelle muss maskiert sein wie in copy(), sonst kopiert S3
	 * eine andere Datei darüber oder lehnt die Quelle ab.
	 *
	 * @dataProvider specialNameProvider
	 */
	public function testTouchKeepsContentOfFilesWithSpecialCharacters(string $name, ?string $neighbour): void {
		$this->objects[$name] = 'Inhalt der Datei';
		if ($neighbour !== null) {
			$this->objects[$neighbour] = 'Inhalt der Nachbardatei';
		}
		$mtime = \gmmktime(12, 0, 0, 5, 1, 2026);

		self::assertTrue($this->storage()->touch($name, $mtime));
		self::assertSame('Inhalt der Datei', $this->objects[$name]);
		if ($neighbour !== null) {
			self::assertSame('Inhalt der Nachbardatei', $this->objects[$neighbour]);
		}
		self::assertSame(\gmdate(\DateTimeInterface::RFC1123, $mtime), $this->metadata[$name]['lastmodified']);
	}

	/**
	 * „test“ und „timeout“ aus den Angaben der Einhängung lassen keine
	 * Operation mehr schlafen. Bisher wartete jede Schreiboperation die
	 * angegebene Zeit (hier wären es je 2 s).
	 */
	public function testTestAndTimeoutOptionsDoNotDelayOperations(): void {
		$storage = $this->storage(['test' => '1', 'timeout' => '2']);
		$this->objects['quelle.txt'] = 'Inhalt';

		$start = \microtime(true);
		self::assertTrue($storage->mkdir('neu'));
		self::assertTrue($storage->touch('quelle.txt'));
		self::assertTrue($storage->copy('quelle.txt', 'neu/kopie.txt'));
		self::assertTrue($storage->unlink('neu/kopie.txt'));
		$dauer = \microtime(true) - $start;

		self::assertLessThan(1.5, $dauer, 'Operationen schlafen wegen der Angaben der Einhängung');
		self::assertArrayHasKey('neu/', $this->objects);
		self::assertArrayNotHasKey('neu/kopie.txt', $this->objects);
	}

	/**
	 * Nachgebildeter Bucket: nur die Aufrufe, die diese Abläufe brauchen.
	 */
	private function handle(CommandInterface $command): PromiseInterface {
		$args = $command->toArray();
		switch ($command->getName()) {
			case 'HeadObject':
				return isset($this->objects[$args['Key']])
					? Create::promiseFor(new Result(['ContentLength' => \strlen($this->objects[$args['Key']])]))
					: Create::rejectionFor($this->error($command, 'NotFound', 404));
			case 'PutObject':
				$this->objects[$args['Key']] = (string)($args['Body'] ?? '');
				$this->metadata[$args['Key']] = $args['Metadata'] ?? [];
				return Create::promiseFor(new Result([]));
			case 'CopyObject':
				// Wie S3: Die Quelle muss URL-kodiert sein. Ein „?“ trennt die
				// Versionsangabe ab, Leerzeichen und Umlaute sind ungültig, der
				// Rest wird dekodiert.
				$copySource = \explode('?', $args['CopySource'], 2)[0];
				if (\preg_match('~[^A-Za-z0-9\-._\~/%!$&\'()*+,;=:@]~', $copySource)) {
					return Create::rejectionFor($this->error($command, 'InvalidArgument', 400));
				}
				$source = \substr(\rawurldecode($copySource), \strlen(self::BUCKET) + 1);
				if (!isset($this->objects[$source])) {
					return Create::rejectionFor($this->error($command, 'NoSuchKey', 404));
				}
				$this->objects[$args['Key']] = $this->objects[$source];
				$this->metadata[$args['Key']] = $args['Metadata'] ?? [];
				return Create::promiseFor(new Result([]));
			case 'DeleteObject':
				unset($this->objects[$args['Key']]);
				return Create::promiseFor(new Result([]));
		}
		return Create::rejectionFor($this->error($command, 'NotImplemented', 501));
	}

	private function error(CommandInterface $command, string $code, int $status): S3Exception {
		return new S3Exception($code, $command, ['code' => $code, 'response' => new Response($status)]);
	}
}
