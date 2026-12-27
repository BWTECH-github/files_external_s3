<?php
/**
 * @author André Gaul <gaul@web-yard.de>
 * @author Arthur Schiwon <blizzz@arthur-schiwon.de>
 * @author Bart Visscher <bartv@thisnet.nl>
 * @author Christian Berendt <berendt@b1-systems.de>
 * @author Christopher T. Johnson <ctjctj@gmail.com>
 * @author Johan Björk <johanimon@gmail.com>
 * @author Jörn Friedrich Dreyer <jfd@butonic.de>
 * @author Martin Mattel <martin.mattel@diemattels.at>
 * @author Michael Gapczynski <GapczynskiM@gmail.com>
 * @author Morris Jobke <hey@morrisjobke.de>
 * @author Philipp Kapfer <philipp.kapfer@gmx.at>
 * @author Robin Appelman <icewind@owncloud.com>
 * @author Robin McCorkell <robin@mccorkell.me.uk>
 * @author Thomas Müller <thomas.mueller@tmit.eu>
 * @author Vincent Petry <pvince81@owncloud.com>
 *
 * @copyright Copyright (c) 2018, ownCloud GmbH.
 * Modified by BW-Tech GmbH for owncloud.online (PHP 8.4).
 * @license GPL-2.0
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the Free
 * Software Foundation; either version 2 of the License, or (at your option)
 * any later version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE.  See the GNU General Public License for
 * more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program; if not, write to the Free Software Foundation, Inc.,
 * 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
 *
 */

namespace OCA\FilesExternalS3\Storage;

use Aws\Exception\AwsException;
use Aws\Exception\MultipartUploadException;
use Aws\Handler\Guzzle\GuzzleHandler;
use Aws\Multipart\AbstractUploadManager;
use Aws\ResultInterface;
use Aws\S3\Exception\S3Exception;
use Aws\S3\MultipartCopy;
use Aws\S3\MultipartUploader;
use Aws\S3\S3Client;
use DateTimeInterface;
use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Middleware;
use Icewind\Streams\IteratorDirectory;
use OC\Files\Stream\Close;
use OCP\Files\EntityTooLargeException;
use OCP\Files\ForbiddenException;
use OCP\Files\Storage\StorageAdapter;
use OCP\Files\StorageNotAvailableException;
use OCP\ILogger;
use OCP\ITempManager;
use Psr\Http\Message\RequestInterface;

class AmazonS3 extends StorageAdapter {
	/** Mehr nimmt S3 in einer einzelnen Anfrage nicht an, größere Dateien gehen in Teilen hinüber */
	protected const MAX_REQUEST_SIZE = 5 * 1024 * 1024 * 1024;
	protected const PART_SIZE = 64 * 1024 * 1024;

	/**
	 * An diesem Satz erkennt der Desktop-Client, dass nur ein Speicher fehlt. Jede andere 503-Antwort hält
	 * er für den Wartungsmodus und bricht den ganzen Abgleich ab.
	 */
	private const UNAVAILABLE = 'Storage is temporarily not available';

	private ?S3Client $connection = null;
	private string $bucket;
	/** @var array<string, string> */
	private static array $tmpFiles = [];
	/** @var array<string, mixed> */
	private array $params;
	/** @var int in seconds */
	private int $rescanDelay = 10;
	private string $id;
	private ILogger $logger;
	private ITempManager $tempManager;
	/** @var array<string, true> siehe file_exists() */
	private array $failedWrites = [];

	/**
	 * @param string $path
	 * @return string correctly encoded path
	 */
	private function normalizePath($path): string {
		$path = \trim($path, '/');

		if (!$path) {
			$path = '.';
		}

		return $path;
	}

	private function isRoot($path): bool {
		return $path === '.';
	}

	private function cleanKey($path): string {
		if ($this->isRoot($path)) {
			return '/';
		}
		return $path;
	}

	/** Angabe der Einhängung: Besitzer einer eigenen Einhängung, gesetzt von der Speicherart */
	public const OWNER_OPTION = '__s3_owner';

	/**
	 * Speicher-ID aus Bucket und Endpunkt (Host und Port). Der Bucket-Name
	 * allein ist nur an einem Endpunkt eindeutig: Zwei Einhängungen
	 * gleichnamiger Buckets bei verschiedenen Anbietern teilten sich sonst
	 * Dateicache, Datei-IDs und damit Freigaben und Tags.
	 *
	 * Die Region gehört nicht dazu. Verbunden wird immer mit dem eingetragenen
	 * Endpunkt, die Region dient nur der Signatur. Zugangsschlüssel auch
	 * nicht - ein getauschter Schlüssel darf den Dateicache nicht verwerfen.
	 *
	 * Host und Port gelten mit denselben Vorgaben wie beim Verbindungsaufbau.
	 * Jeder Teil ist maskiert, damit kein Bucket-Name wie „Bucket@Host:Port“
	 * einer anderen Einhängung aussehen kann.
	 *
	 * Die eigene Einhängung eines Benutzers trägt dazu seine Kennung: Der Kern
	 * liefert Namen, Größen und Zeiten aus dem Dateicache, ohne den Speicher zu
	 * fragen. Mit einer gemeinsamen ID öffnete sie den Dateicache jeder
	 * Einhängung desselben Buckets - auch mit Schlüsseln, die nicht stimmen.
	 * Einhängungen der Verwaltung teilen sich ihren Dateicache weiter.
	 *
	 * @param array $params Angaben der Einhängung; use_ssl als Wahrheitswert
	 */
	public static function storageId(array $params): string {
		$hostname = empty($params['hostname']) ? 's3.amazonaws.com' : \strtolower(\trim((string)$params['hostname']));
		$port = (string)($params['port'] ?? '');
		if ($port === '') {
			$port = (($params['use_ssl'] ?? null) === false) ? '80' : '443';
		}

		$endpoint = \rawurlencode((string)$params['bucket'])
			. '@' . \rawurlencode($hostname)
			. ':' . \rawurlencode(\trim($port));
		$owner = (string)($params[self::OWNER_OPTION] ?? '');

		return $owner === ''
			? 'amazon::' . $endpoint
			: 'amazon_user::' . \rawurlencode($owner) . '::' . $endpoint;
	}

	/**
	 * Speicher-ID bis 3.0.0: nur der Bucket-Name. Nur noch für die Übernahme
	 * beim Upgrade (Migration\StorageIdRename).
	 */
	public static function legacyStorageId(array $params): string {
		return 'amazon::' . $params['bucket'];
	}

	/**
	 * AmazonS3 constructor.
	 *
	 * @param array $params
	 *
	 * @throws \Exception
	 */
	public function __construct($params) {
		if (empty($params['key']) || empty($params['secret']) || empty($params['bucket'])) {
			throw new \Exception('Access Key, Secret and Bucket have to be configured.');
		}

		$this->id = self::storageId($params);

		$this->bucket = $params['bucket'];
		// Keine Testpausen aus den Angaben der Einhängung: Mit „test“ und
		// „timeout“ schlief bisher jede Schreib- und Verbindungsoperation so
		// lange wie angegeben und hielt PHP-Prozesse des Webservers fest.
		$this->rescanDelay = $params['rescanDelay'] ?? 10;
		$params['region'] = empty($params['region']) ? 'eu-west-1' : $params['region'];
		$params['hostname'] = empty($params['hostname']) ? 's3.amazonaws.com' : $params['hostname'];
		if (!isset($params['port']) || $params['port'] === '') {
			$params['port'] = ($params['use_ssl'] === false) ? 80 : 443;
		}
		$this->params = $params;
		$this->logger = \OC::$server->getLogger();
		$this->tempManager = \OC::$server->getTempManager();
	}

	/**
	 * Unterscheidet „S3 sagt nein“ von „S3 antwortet gerade nicht“. Eine Störung sagt nichts über die Datei.
	 * Als „gibt es nicht“ weitergegeben, verschwand die Datei beim nächsten Durchsuchen aus ownCloud, und mit
	 * ihr Freigaben, Links und Kommentare.
	 *
	 * @param AwsException|MultipartUploadException $e
	 * @return false S3 hat abgelehnt
	 * @throws StorageNotAvailableException
	 */
	private function failed(\RuntimeException $e): bool {
		$this->logger->logException($e, ['app'=>'files_external']);
		if ($this->isUnavailable($e)) {
			throw new StorageNotAvailableException(self::UNAVAILABLE, StorageNotAvailableException::STATUS_ERROR, $e);
		}
		return false;
	}

	private function isUnavailable(\RuntimeException $e): bool {
		$cause = $e instanceof AwsException ? $e : $e->getPrevious();
		if (!$cause instanceof AwsException) {
			// Übertragung in Teilen: Woran die einzelnen Teile gescheitert sind, steht nur im Text
			return !$this->bucketAnswers();
		}
		// Ein gesperrter oder abgelaufener Schlüssel sieht aus wie eine einzelne gesperrte Datei
		return $this->isOutage($cause) || ($cause->getStatusCode() === 403 && !$this->bucketAnswers());
	}

	private function isOutage(AwsException $e): bool {
		$status = $e->getStatusCode();
		if ($status === null || $status === 408 || $status === 429) {
			return true;
		}
		if ($status < 300) {
			// Die Antwort riss mittendrin ab. cURL 23 dagegen heißt: Auf diesem Server ist kein Platz für die Zwischendatei
			return !\str_contains($e->getMessage(), 'cURL error 23');
		}
		// 501: Der Anbieter kennt den Befehl nicht. 507: Der Speicher ist voll, lesen lässt er sich weiterhin
		return ($status >= 500 && $status !== 501 && $status !== 507)
			|| \in_array($e->getAwsErrorCode(), ['RequestTimeout', 'NoSuchBucket'], true);
	}

	private function bucketAnswers(): bool {
		try {
			$this->checkBucket($this->getConnection());
			return true;
		} catch (S3Exception $e) {
			return false;
		}
	}

	/**
	 * Damit beginnt jede Anfrage. Nimmt S3 die Verbindung an und antwortet dann nicht, hinge sie ohne Zeitgrenze für
	 * immer, und bald wäre kein Prozess des Webservers mehr frei.
	 *
	 * @throws S3Exception
	 */
	private function checkBucket(S3Client $connection): void {
		$connection->headBucket(['Bucket' => $this->bucket, '@retries' => 1, '@http' => ['timeout' => 20]]);
	}

	/**
	 * @return ResultInterface|false|null Angaben zum Objekt; null: gibt es nicht; false: vorhanden, aber nicht lesbar
	 * @throws StorageNotAvailableException
	 */
	private function head(string $key) {
		try {
			return $this->getConnection()->headObject([
				'Bucket' => $this->bucket,
				'Key' => $key
			]);
		} catch (S3Exception $e) {
			return $e->getStatusCode() === 404 ? null : $this->failed($e);
		}
	}

	/**
	 * Remove a file or folder
	 *
	 * @param string $path
	 * @return bool
	 * @throws StorageNotAvailableException
	 */
	#[\Override]
	protected function remove($path) {
		// remember fileType to reduce http calls
		$fileType = $this->filetype($path);
		if ($fileType === 'dir') {
			return $this->rmdir($path);
		}

		if ($fileType === 'file') {
			return $this->unlink($path);
		}

		return false;
	}

	#[\Override]
	public function mkdir($path) {
		$path = $this->normalizePath($path);

		if ($this->is_dir($path)) {
			return false;
		}

		try {
			$this->getConnection()->putObject([
				'Bucket' => $this->bucket,
				'Key' => $path . '/',
				'Body' => '',
				'ContentType' => 'httpd/unix-directory'
			]);
		} catch (S3Exception $e) {
			return $this->failed($e);
		}

		return true;
	}

	#[\Override]
	public function file_exists($path) {
		if (isset($this->failedWrites[$this->normalizePath($path)])) {
			// owncloud.online bis 11.1.4 hält nach einem Schreibfehler die Datei am Ziel für halb geschrieben
			// und löscht sie. Tatsächlich steht dort unversehrt die alte Fassung – also gibt es nichts zu löschen.
			return false;
		}
		return $this->filetype($path) !== false;
	}

	#[\Override]
	public function rmdir($path) {
		$path = $this->normalizePath($path);

		if ($this->isRoot($path)) {
			return $this->clearBucket();
		}

		if (!$this->file_exists($path)) {
			return false;
		}

		return $this->batchDelete($path);
	}

	protected function clearBucket() {
		try {
			$this->getConnection()->deleteMatchingObjects($this->bucket);
			return true;
			// clearBucket() is not working with Ceph, so if it fails we try the slower approach
		} catch (\Exception $e) {
			return $this->batchDelete();
		}
	}

	/**
	 * @throws \Exception
	 */
	private function batchDelete($path = null) {
		$params = [
			'Bucket' => $this->bucket
		];
		if ($path !== null) {
			$params['Prefix'] = $path . '/';
		}
		try {
			// S3 kennt keine echten Ordner: alle Objekte mit dem Präfix löschen. Der Paginator
			// liest Seite für Seite (höchstens 1000 Schlüssel) ab dem letzten Schlüssel weiter,
			// ein Löschauftrag nimmt ebenfalls höchstens 1000 Schlüssel.
			foreach ($this->getConnection()->getPaginator('ListObjects', $params) as $page) {
				if (!$this->deleteKeys(\array_column($page['Contents'] ?? [], 'Key'))) {
					return false;
				}
			}
		} catch (S3Exception $e) {
			return $this->failed($e);
		}
		return true;
	}

	/**
	 * @param string[] $keys
	 * @return bool false, wenn auch nur eines übrig blieb
	 */
	private function deleteKeys(array $keys): bool {
		$complete = true;
		foreach (\array_chunk($keys, 1000) as $part) {
			$result = $this->getConnection()->deleteObjects([
				'Bucket' => $this->bucket,
				'Delete' => [
					'Objects' => \array_map(static fn ($key) => ['Key' => $key], $part),
					'Quiet' => true
				]
			]);
			// Einzelne Fehler meldet S3 in einer erfolgreichen Antwort
			if (!empty($result['Errors'])) {
				$this->logger->error(
					'Could not delete ' . \count($result['Errors']) . ' objects in bucket ' . $this->bucket
					. ', first ' . $result['Errors'][0]['Key'] . ': ' . $result['Errors'][0]['Code'],
					['app' => 'files_external']
				);
				$complete = false;
			}
		}
		return $complete;
	}

	#[\Override]
	public function opendir($path) {
		$path = $this->normalizePath($path);

		if ($this->isRoot($path)) {
			$path = '';
		} else {
			$path .= '/';
		}

		try {
			$files = [];
			$result = $this->getConnection()->getPaginator('ListObjects', [
				'Bucket' => $this->bucket,
				'Delimiter' => '/',
				'Prefix' => $path
			]);

			foreach ($result->search('[CommonPrefixes[].Prefix, Contents[].Key][]') as $object) {
				if (\is_string($object)) {
					if ($object === $path) {
						// it's the directory itself, skip
						continue;
					}
					$file = \basename($object);
					$files[] = $file;
				}
			}

			return IteratorDirectory::wrap($files);
		} catch (S3Exception $e) {
			return $this->failed($e);
		}
	}

	#[\Override]
	public function stat($path) {
		$path = $this->normalizePath($path);
		$object = $this->isRoot($path) ? null : $this->head($path);

		if ($object) {
			$stat = ['size' => $object['ContentLength'] ?: 0];
			if (isset($object['Metadata']['lastmodified'])) {
				$stat['mtime'] = \strtotime($object['Metadata']['lastmodified']);
			} else {
				$stat['mtime'] = \strtotime($object['LastModified']);
			}
		} elseif ($this->isRoot($path) || $this->head($path . '/')) {
			//folders don't really exist
			$stat = [
				'size' => -1, //unknown
				'mtime' => \time() - $this->rescanDelay * 1000,
			];
		} else {
			return false;
		}
		$stat['atime'] = \time();

		return $stat;
	}

	#[\Override]
	public function filetype($path) {
		$path = $this->normalizePath($path);

		if ($this->isRoot($path)) {
			return 'dir';
		}
		if ($this->head($path)) {
			return 'file';
		}
		return $this->head($path . '/') ? 'dir' : false;
	}

	/**
	 * @throws StorageNotAvailableException
	 */
	#[\Override]
	public function unlink($path) {
		$path = $this->normalizePath($path);

		if ($this->is_dir($path)) {
			return $this->rmdir($path);
		}

		try {
			$this->getConnection()->deleteObject([
				'Bucket' => $this->bucket,
				'Key' => $path
			]);
		} catch (S3Exception $e) {
			return $this->failed($e);
		}

		return true;
	}

	#[\Override]
	public function fopen($path, $mode) {
		$path = $this->normalizePath($path);

		switch ($mode) {
			case 'r':
			case 'rb':
				$tmpFile = $this->tempManager->getTemporaryFile();

				try {
					$this->getConnection()->getObject([
						'Bucket' => $this->bucket,
						'Key' => $path,
						'SaveAs' => $tmpFile
					]);
					return \fopen($tmpFile, 'rb');
				} catch (S3Exception $e) {
					return $this->failed($e);
				} finally {
					// Lesbar bleibt der Inhalt bis zum Schließen. Ein Hintergrundjob, der viele Dateien liest,
					// füllte sonst bis zu seinem Ende die Platte des Servers
					\unlink($tmpFile);
				}
			case 'w':
			case 'wb':
			case 'a':
			case 'ab':
			case 'r+':
			case 'w+':
			case 'wb+':
			case 'a+':
			case 'x':
			case 'x+':
			case 'c':
			case 'c+':
				if (\strrpos($path, '.') !== false) {
					$ext = \substr($path, \strrpos($path, '.'));
				} else {
					$ext = '';
				}
				$tmpFile = $this->tempManager->getTemporaryFile($ext);
				unset($this->failedWrites[$path]);
				if ($mode[0] !== 'w' && $this->file_exists($path)) {
					$source = $this->fopen($path, 'r');
					if (!\is_resource($source) || \file_put_contents($tmpFile, $source) === false) {
						// Ohne den bisherigen Inhalt ersetzte das Angehängte die ganze Datei
						return false;
					}
				}
				Close::registerCallback($tmpFile, [$this, 'writeBack']);
				self::$tmpFiles[$tmpFile] = $path;

				return \fopen('close://' . $tmpFile, $mode);
		}
		return false;
	}

	#[\Override]
	public function touch($path, $mtime = null) {
		$path = $this->normalizePath($path);

		if ($mtime === null) {
			$mtime = \time();
		}
		$metadata = [
			'lastmodified' => \gmdate(DateTimeInterface::RFC1123, $mtime)
		];

		if ($this->isRoot($path)) {
			return false;
		}
		$object = $this->head($path);
		if ($object === null && $object = $this->head($path . '/')) {
			$path .= '/';
		}
		if ($object === false) {
			// vorhanden, aber nicht lesbar: Neu anlegen hieße, die Datei mit nichts zu überschreiben
			return false;
		}
		try {
			if ($object !== null) {
				$this->copyObject($path, $path, (int)$object['ContentLength'], \array_filter([
					'Metadata' => $metadata,
					'ContentType' => $object['ContentType'],
				]));
			} else {
				$mimeType = \OC::$server->getMimeTypeDetector()->detectPath($path);
				$this->getConnection()->putObject([
					'Bucket' => $this->bucket,
					'Key' => $this->cleanKey($path),
					'Metadata' => $metadata,
					'Body' => '',
					'ContentType' => $mimeType,
					'MetadataDirective' => 'REPLACE',
				]);
			}
		} catch (S3Exception | MultipartUploadException $e) {
			return $this->failed($e);
		}

		return true;
	}

	#[\Override]
	public function copy($path1, $path2) {
		$path1 = $this->normalizePath($path1);
		$path2 = $this->normalizePath($path2);

		$object = $this->isRoot($path1) ? null : $this->head($path1);
		if (!$object) {
			return $this->copyFolder($path1, $path2) !== null;
		}
		try {
			$this->copyObject($path1, $path2, (int)$object['ContentLength']);
		} catch (S3Exception | MultipartUploadException $e) {
			return $this->failed($e);
		}

		return true;
	}

	/**
	 * Kopie innerhalb des Buckets, ohne den Umweg über diesen Server
	 *
	 * @param array $replace Angaben, die statt derer der Quelle gelten sollen
	 * @throws S3Exception
	 * @throws MultipartUploadException
	 */
	private function copyObject(string $source, string $target, int $size, array $replace = []): void {
		if ($size > static::MAX_REQUEST_SIZE) {
			$this->transferInParts(new MultipartCopy(
				$this->getConnection(),
				['source_bucket' => $this->bucket, 'source_key' => $source],
				[
					'bucket' => $this->bucket,
					'key' => $target,
					'part_size' => static::PART_SIZE,
					'metadata_directive' => $replace === [] ? 'COPY' : 'REPLACE',
					'params' => $replace,
				]
			));
			return;
		}
		$this->getConnection()->copyObject([
			'Bucket' => $this->bucket,
			'Key' => $target,
			// maskiert, denn S3 dekodiert die Quelle: aus „Rechnung%20Mai.pdf“ würde sonst „Rechnung Mai.pdf“
			'CopySource' => S3Client::encodeKey($this->bucket . '/' . $source),
		] + ($replace === [] ? [] : $replace + ['MetadataDirective' => 'REPLACE']));
	}

	/**
	 * Räumt nach einem Fehler die schon übertragenen Teile weg: In keiner Liste zu sehen, belegten sie weiter Platz.
	 *
	 * @throws MultipartUploadException
	 */
	private function transferInParts(AbstractUploadManager $transfer): void {
		try {
			$transfer->upload();
		} catch (MultipartUploadException $e) {
			if ($e->getState()->isInitiated()) {
				try {
					$this->getConnection()->abortMultipartUpload($e->getState()->getId());
				} catch (S3Exception $abortError) {
					$this->logger->logException($abortError, ['app'=>'files_external']);
				}
			}
			throw $e;
		}
	}

	/**
	 * Alles unterhalb eines Ordners samt seinem eigenen Platzhalter
	 *
	 * @return array<string, int> Schlüssel und Größe
	 */
	private function objectsIn(string $folder): array {
		$objects = [];
		$pages = $this->getConnection()->getPaginator('ListObjects', [
			'Bucket' => $this->bucket,
			'Prefix' => $folder . '/'
		]);
		foreach ($pages as $page) {
			foreach ($page['Contents'] ?? [] as $object) {
				$objects[$object['Key']] = (int)($object['Size'] ?? 0);
			}
		}
		return $objects;
	}

	/**
	 * Kopiert einen Ordner ganz oder gar nicht.
	 *
	 * @return string[]|null Schlüssel der Quelle, die jetzt auch am Ziel liegen; null, wenn etwas fehlt
	 */
	private function copyFolder(string $source, string $target): ?array {
		if ($this->isRoot($source) || \str_starts_with($target . '/', $source . '/')) {
			// Ein Ordner passt nicht in sich selbst
			return null;
		}
		$copies = [];
		$previous = null;
		try {
			$objects = $this->objectsIn($source);
			if ($objects === []) {
				return null;
			}
			$previous = \array_keys($this->objectsIn($target));
			if ($this->head($target)) {
				$previous[] = $target;
			}
			foreach ($objects as $key => $size) {
				$copy = $target . \substr($key, \strlen($source));
				$this->copyObject($key, $copy, $size);
				$copies[] = $copy;
			}
			// Der kopierte Ordner ersetzt, was vorher am Ziel stand
			$this->deleteKeys(\array_diff($previous, $copies));
			return \array_keys($objects);
		} catch (S3Exception | MultipartUploadException $e) {
			try {
				$this->deleteKeys(\array_diff($copies, $previous ?? []));
			} catch (S3Exception $cleanupError) {
				$this->logger->logException($cleanupError, ['app'=>'files_external']);
			}
			$this->failed($e);
			return null;
		}
	}

	/**
	 * S3 kennt kein Umbenennen, nur kopieren und löschen. Scheitert das Löschen, bleibt die Kopie in jedem Fall
	 * stehen: Riss dabei die Verbindung ab oder ging nur ein Teil, ist sie womöglich das einzige Exemplar.
	 */
	#[\Override]
	public function rename($path1, $path2) {
		$path1 = $this->normalizePath($path1);
		$path2 = $this->normalizePath($path2);

		if ($this->is_file($path1)) {
			return $this->copy($path1, $path2) && $this->unlink($path1);
		}

		$copied = $this->copyFolder($path1, $path2);
		if ($copied === null) {
			return false;
		}
		try {
			// Nur was kopiert ist: Eine Datei, die inzwischen dazukam, gibt es am neuen Ort nicht
			return $this->deleteKeys($copied);
		} catch (S3Exception $e) {
			return $this->failed($e);
		}
	}

	/**
	 * @throws \Exception
	 */
	#[\Override]
	public function test() {
		// Schlüssel und Bucket hat der Verbindungsaufbau geprüft. Bis 3.0.6 fragte die App hier die Zugriffsliste
		// des Buckets ab. Das darf ein Schlüssel nur für Dateien nicht, und der Kern gibt einen Speicher nach
		// einer Störung erst wieder frei, wenn diese Prüfung gelingt: Er blieb dann für immer gesperrt.
		try {
			$this->checkBucket($this->getConnection());
		} catch (S3Exception $e) {
			return $this->failed($e);
		}
		return true;
	}

	#[\Override]
	public function getId() {
		return $this->id;
	}

	/**
	 * Returns the connection
	 *
	 * @return S3Client connected client
	 * @throws StorageNotAvailableException if the bucket is not reachable
	 */
	public function getConnection(): S3Client {
		if ($this->connection !== null) {
			return $this->connection;
		}

		$scheme = ($this->params['use_ssl'] === false) ? 'http' : 'https';
		$base_url = $scheme . '://' . $this->params['hostname'] . ':' . $this->params['port'] . '/';

		$config = [
			'version' => '2006-03-01',
			'region' => $this->params['region'],
//			'signature_version' => 'v4',
			'credentials' => [
				'key' => $this->params['key'],
				'secret' => $this->params['secret'],
			],
			'endpoint' => $base_url,
			'use_path_style_endpoint' => $this->params['use_path_style'],
			// Ohne Grenze wartete jede Anfrage minutenlang auf eine Gegenstelle, die nicht antwortet
			'http' => ['connect_timeout' => 10],
		];
		// Create a handler stack that has all the default middlewares attached
		$handler = \GuzzleHttp\HandlerStack::create(new CurlMultiHandler());
		// Push the handler onto the handler stack
		$handler->push(Middleware::mapRequest(static function (RequestInterface $request) {
			if ($request->getMethod() !== 'PUT') {
				return $request;
			}
			$body = $request->getBody();
			if ($body !== null && $body->getSize() !== 0) {
				return $request;
			}
			if ($request->hasHeader('Content-Length')) {
				return $request;
			}
			// force content length header on empty body
			return $request->withHeader('Content-Length', '0');
		}));
		// Inject the handler into the client
		$client = new \GuzzleHttp\Client(['handler' => $handler]);
		$h = new GuzzleHandler($client);
		$config['http_handler'] = $h;

		$connection = new S3Client($config);

		try {
			try {
				$this->checkBucket($connection);
			} catch (S3Exception $e) {
				if ($this->isOutage($e)) {
					throw $e;
				}
				// Gibt es ihn nicht, wird er angelegt. Stimmt der Schlüssel nicht, nennt erst diese Antwort den Grund
				$connection->createBucket([
					'Bucket' => $this->bucket
				]);
				/* @phan-suppress-next-line PhanUndeclaredFunctionInCallable */
				$connection->waitUntil('BucketExists', [
					'Bucket' => $this->bucket,
					'waiter.interval' => 1,
					'waiter.max_attempts' => 15
				]);
			}
		} catch (S3Exception $e) {
			// Falsche Schlüssel oder Gegenstelle nicht erreichbar: Der Kern zeigt den Speicher
			// als nicht verfügbar an, statt die Anfrage mit einem Serverfehler abzubrechen.
			// Die Verbindung bleibt ungesetzt, damit der nächste Aufruf wieder prüft.
			$this->logger->logException($e, ['app'=>'files_external']);
			throw new StorageNotAvailableException(self::UNAVAILABLE . '. Bucket ' . $this->bucket . ' not available. ' . $e->getMessage(), StorageNotAvailableException::STATUS_ERROR, $e);
		}

		$this->connection = $connection;
		return $this->connection;
	}

	/**
	 * Überträgt eine geschriebene Datei beim Schließen zu S3. Ein Fehler muss hier hinaus: Verschluckt, meldete
	 * ownCloud die Datei als gespeichert und löschte beim Verschieben in den S3-Speicher das Original.
	 *
	 * @throws \Exception
	 */
	public function writeBack($tmpFile) {
		if (!isset(self::$tmpFiles[$tmpFile])) {
			return;
		}
		$path = self::$tmpFiles[$tmpFile];
		unset(self::$tmpFiles[$tmpFile]);

		try {
			$this->upload($tmpFile, $path);
		} catch (S3Exception | MultipartUploadException $e) {
			if (!$this->coreKeepsFileAfterFailedWrite()) {
				$this->failedWrites[$path] = true;
			}
			$this->failed($e);
			$code = $e instanceof AwsException ? $e->getAwsErrorCode() : null;
			if ($code === 'EntityTooLarge') {
				throw new EntityTooLargeException('The file is too large for the S3 storage', 0, $e);
			}
			if ($e instanceof AwsException && $e->getStatusCode() === 403 && $code !== 'QuotaExceeded') {
				throw new ForbiddenException('The S3 storage does not allow to write this file', false, $e);
			}
			throw new \RuntimeException('The S3 storage did not store the file', 0, $e);
		} finally {
			\unlink($tmpFile);
		}
	}

	/** Ab 11.1.5 löscht der Kern nach einem Schreibfehler nur noch seine eigenen Zwischendateien */
	protected function coreKeepsFileAfterFailedWrite(): bool {
		return \method_exists(Close::class, 'discard');
	}

	/**
	 * @throws S3Exception
	 * @throws MultipartUploadException
	 */
	private function upload(string $file, string $key): void {
		$contentType = \OC::$server->getMimeTypeDetector()->detect($file);
		\clearstatcache(true, $file);
		$size = \filesize($file);
		if ($size > static::MAX_REQUEST_SIZE) {
			$this->transferInParts(new MultipartUploader($this->getConnection(), $file, [
				'bucket' => $this->bucket,
				'key' => $key,
				'part_size' => static::PART_SIZE,
				'params' => ['ContentType' => $contentType],
			]));
			return;
		}
		$this->getConnection()->putObject([
			'Bucket' => $this->bucket,
			'Key' => $key,
			'SourceFile' => $file,
			'ContentType' => $contentType,
			'ContentLength' => $size
		]);
	}

	/**
	 * check if curl is installed
	 */
	public static function checkDependencies() {
		return true;
	}

	#[\Override]
	public function usePartFile() {
		return false;
	}
}
