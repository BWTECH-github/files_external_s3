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

/**
 * Nachgebildeter Bucket, der auf Wunsch ablehnt, ausfällt oder die Verbindung verliert.
 */
class FakeBucket {
	public const NAME = 'probe';
	/** Verbindung bricht ab, bevor S3 die Anfrage hat */
	public const NO_ANSWER = 0;
	/** S3 führt die Anfrage aus, nur die Antwort kommt nicht an */
	public const ANSWER_LOST = -1;

	/** @var array<string, string> Schlüssel => Inhalt */
	public array $objects = [];
	/** @var array<string, string> Schlüssel => Typ */
	public array $types = [];
	/** @var string[] ausgeführte und abgelehnte Anfragen, z. B. „PutObject ordner/a.txt“ */
	public array $requests = [];
	/** @var array<string, array<int, string>> angefangene Übertragungen in Teilen */
	public array $uploads = [];
	/** @var \Closure|null wird nach jeder Kopie aufgerufen */
	public ?\Closure $afterCopy = null;
	/** @var array<int, array{0: string, 1: int, 2: string}> Muster, Status, Fehlercode */
	private array $failures = [];

	/** @param string $pattern regulärer Ausdruck auf „Befehl Schlüssel“ */
	public function fail(string $pattern, int $status, string $code = 'Fehler'): void {
		$this->failures[] = [$pattern, $status, $code];
	}

	public function recover(): void {
		$this->failures = [];
	}

	public function put(string ...$keys): void {
		foreach ($keys as $key) {
			$this->objects[$key] = \str_ends_with($key, '/') ? '' : "Inhalt $key";
		}
	}

	/** @return string[] */
	public function keys(): array {
		$keys = \array_keys($this->objects);
		\sort($keys, SORT_STRING);
		return $keys;
	}

	public function count(string $command): int {
		return \count(\preg_grep("/^$command /", $this->requests));
	}

	/**
	 * @template T of AmazonS3
	 * @param class-string<T> $class
	 * @return T
	 */
	public function storage(string $class = AmazonS3::class): AmazonS3 {
		$storage = new $class([
			'key' => 'test-key',
			'secret' => 'test-secret',
			'bucket' => self::NAME,
			'hostname' => 's3.probe.invalid',
			'use_ssl' => true,
		]);
		$client = new S3Client([
			'version' => '2006-03-01',
			'region' => 'eu-west-1',
			'credentials' => ['key' => 'test-key', 'secret' => 'test-secret'],
			'retries' => 0,
			'handler' => fn (CommandInterface $command) => $this->handle($command),
		]);
		(new \ReflectionProperty(AmazonS3::class, 'connection'))->setValue($storage, $client);
		return $storage;
	}

	private function handle(CommandInterface $command): PromiseInterface {
		$request = $command->getName() . ' ' . ($command['Key'] ?? $command['Prefix'] ?? '');
		$this->requests[] = $request;
		foreach ($this->failures as list($pattern, $status, $code)) {
			if (\preg_match($pattern, $request)) {
				if ($status === self::ANSWER_LOST) {
					$this->execute($command);
				}
				return Create::rejectionFor($this->error($command, $code, $status));
			}
		}
		$result = $this->execute($command);
		return $result instanceof S3Exception ? Create::rejectionFor($result) : Create::promiseFor(new Result($result));
	}

	private function error(CommandInterface $command, string $code, int $status): S3Exception {
		return $status > 0
			? new S3Exception($code, $command, ['code' => $code, 'response' => new Response($status)])
			: new S3Exception('Verbindung abgebrochen', $command, ['connection_error' => true]);
	}

	/** @return array|S3Exception */
	private function execute(CommandInterface $command) {
		$key = $command['Key'] ?? '';
		switch ($command->getName()) {
			case 'HeadBucket':
				return [];
			case 'HeadObject':
			case 'GetObject':
				if (!isset($this->objects[$key])) {
					return $this->error($command, 'NoSuchKey', 404);
				}
				if ($command->getName() === 'GetObject') {
					\file_put_contents($command['@http']['sink'], $this->objects[$key]);
				}
				return [
					'ContentLength' => \strlen($this->objects[$key]),
					'ContentType' => $this->types[$key] ?? 'binary/octet-stream',
					'LastModified' => '2026-12-27T10:00:00+00:00',
				];
			case 'PutObject':
				return $this->store($key, (string)$command['Body'], $command['ContentType']);
			case 'CopyObject':
				$source = $this->source($command);
				if (!isset($this->objects[$source])) {
					return $this->error($command, 'NoSuchKey', 404);
				}
				$type = $command['MetadataDirective'] === 'REPLACE' ? $command['ContentType'] : ($this->types[$source] ?? null);
				$this->store($key, $this->objects[$source], $type);
				if ($this->afterCopy !== null) {
					($this->afterCopy)($key);
				}
				return [];
			case 'DeleteObject':
				unset($this->objects[$key]);
				return [];
			case 'DeleteObjects':
				return $this->deleteObjects($command['Delete']['Objects']);
			case 'ListObjects':
				return $this->listObjects($command);
			case 'CreateMultipartUpload':
				$this->uploads[$key] = [];
				$this->types[$key] = $command['ContentType'];
				return ['UploadId' => 'u1'];
			case 'UploadPart':
				$this->uploads[$key][$command['PartNumber']] = (string)$command['Body'];
				return ['ETag' => 'e' . $command['PartNumber']];
			case 'UploadPartCopy':
				list($from, $to) = \explode('-', \substr($command['CopySourceRange'], 6));
				$this->uploads[$key][$command['PartNumber']] = \substr($this->objects[$this->source($command)], (int)$from, $to - $from + 1);
				return ['CopyPartResult' => ['ETag' => 'e' . $command['PartNumber']]];
			case 'CompleteMultipartUpload':
				\ksort($this->uploads[$key]);
				$this->objects[$key] = \implode('', $this->uploads[$key]);
				unset($this->uploads[$key]);
				return [];
			case 'AbortMultipartUpload':
				unset($this->uploads[$key]);
				return [];
		}
		return $this->error($command, 'NotImplemented', 501);
	}

	private function source(CommandInterface $command): string {
		return \substr(\rawurldecode(\ltrim($command['CopySource'], '/')), \strlen(self::NAME) + 1);
	}

	private function store(string $key, string $content, ?string $type): array {
		$this->objects[$key] = $content;
		$this->types[$key] = $type ?? 'binary/octet-stream';
		return [];
	}

	private function deleteObjects(array $objects): array {
		$errors = [];
		foreach (\array_column($objects, 'Key') as $key) {
			foreach ($this->failures as list($pattern, $status, $code)) {
				if (\preg_match($pattern, "DeleteObject $key")) {
					$errors[] = ['Key' => $key, 'Code' => $code];
					continue 2;
				}
			}
			unset($this->objects[$key]);
		}
		// Wie S3: einzelne Fehler kommen in einer erfolgreichen Antwort
		return $errors === [] ? [] : ['Errors' => $errors];
	}

	private function listObjects(CommandInterface $command): array {
		$prefix = $command['Prefix'] ?? '';
		$contents = $folders = [];
		foreach ($this->keys() as $key) {
			if (!\str_starts_with($key, $prefix)) {
				continue;
			}
			$end = isset($command['Delimiter']) ? \strpos($key, $command['Delimiter'], \strlen($prefix)) : false;
			if ($end === false) {
				$contents[] = ['Key' => $key, 'Size' => \strlen($this->objects[$key])];
			} else {
				$folders[\substr($key, 0, $end + 1)] = ['Prefix' => \substr($key, 0, $end + 1)];
			}
		}
		return ['IsTruncated' => false, 'Contents' => $contents, 'CommonPrefixes' => \array_values($folders)];
	}
}
