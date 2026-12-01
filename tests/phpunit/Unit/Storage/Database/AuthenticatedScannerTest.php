<?php
/**
 * SPDX-FileCopyrightText: 2026 Claus-Justus Heine
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * @author Claus-Justus Heine <himself@claus-justus-heine.de>
 * @license AGPL-3.0-or-later
 */

namespace OCA\CAFeVDBMembers\Tests\Unit\Storage\Database;

use ArrayIterator;
use OC\Files\Cache\CacheEntry;
use OC\Files\Storage\Wrapper\Wrapper;
use OC\Server;
use OCP\Files\Cache\ICache;
use OCP\Files\IMimeTypeLoader;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

use OCA\CAFeVDBMembers\Storage\Database\AuthenticatedScanner;
use OCA\CAFeVDBMembers\Storage\Database\Storage;

/** Exercise project transaction boundaries using Nextcloud's real scanner. */
#[CoversClass(AuthenticatedScanner::class)]
class AuthenticatedScannerTest extends TestCase
{
  private Server $previousServer;
  private array $previousHooks;
  private array $previousHookExceptions;
  private IDBConnection&MockObject $connection;
  private Storage $storage;
  private IMimeTypeLoader&MockObject $mimeTypes;
  private array $entries = [];
  private array $snapshot = [];
  private array $committedFiles = [];
  private array $writes = [];
  private array $removedPaths = [];
  private bool $inTransaction = false;
  private int $transaction = 0;
  private ?string $failedPath = null;

  /** {@inheritdoc} */
  protected function setUp(): void
  {
    parent::setUp();
    $this->previousServer = \OC::$server;
    $this->previousHooks = \OC_Hook::getHooks();
    $this->previousHookExceptions = \OC_Hook::$thrownExceptions;
    \OC_Hook::clear();
    $this->connection = $this->createMock(IDBConnection::class);
    $this->connection->method('inTransaction')->willReturnCallback(fn(): bool => $this->inTransaction);
    $this->connection->method('beginTransaction')->willReturnCallback(function(): void {
      self::assertFalse($this->inTransaction, 'Project transactions must not nest.');
      $this->inTransaction = true;
      $this->snapshot = $this->entries;
      ++$this->transaction;
    });
    $this->connection->method('commit')->willReturnCallback(function(): void {
      self::assertTrue($this->inTransaction);
      $this->committedFiles[] = array_keys($this->entries);
      $this->inTransaction = false;
    });
    $this->connection->method('rollBack')->willReturnCallback(function(): void {
      self::assertTrue($this->inTransaction);
      $this->entries = $this->snapshot;
      $this->inTransaction = false;
    });
    $this->mimeTypes = $this->createMock(IMimeTypeLoader::class);
    $config = $this->createStub(IConfig::class);
    $config->method('getSystemValueBool')->willReturnArgument(1);
    $services = [
      IConfig::class => $config,
      IDBConnection::class => $this->connection,
      ILockingProvider::class => $this->createStub(ILockingProvider::class),
      IMimeTypeLoader::class => $this->mimeTypes,
    ];
    $server = $this->createStub(Server::class);
    $server->method('get')->willReturnCallback(static fn(string $id): object => $services[$id]);
    \OC::$server = $server;
    $this->storage = $this->createStub(Storage::class);
    $this->storage->method('getId')->willReturn('project-scan-test');
    $this->storage->method('getCache')->willReturn($this->cache());
    $this->storage->method('getScanRoots')->willReturn(['2051/First', '2051/Second', 'Permanent']);
    $this->storage->method('getMetaData')->willReturn($this->metadata('', true));
    $this->storage->method('getDirectoryContent')->willReturnCallback(function(string $path): ArrayIterator {
      if ($path === $this->failedPath) {
        throw new RuntimeException('Failed project: ' . $path);
      }
      $children = match ($path) {
        '' => [$this->metadata('2051', true), $this->metadata('Permanent', true)],
        '2051' => [$this->metadata('First', true), $this->metadata('Second', true)],
        '2051/First' => [$this->metadata('nested', true), $this->metadata('notes.pdf')],
        '2051/Second' => [$this->metadata('document.pdf'), $this->metadata('nested', true)],
        '2051/First/nested', 'Permanent' => [$this->metadata('document.pdf')],
        '2051/Second/nested' => [],
      };
      return new ArrayIterator($children);
    });
  }

  /** {@inheritdoc} */
  protected function tearDown(): void
  {
    \OC::$server = $this->previousServer;
    (new ReflectionProperty(\OC_Hook::class, 'registered'))->setValue(null, $this->previousHooks);
    \OC_Hook::$thrownExceptions = $this->previousHookExceptions;
    parent::tearDown();
  }

  /**
   * @param string $name
   * @param boolean $directory
   *
   * @return array<string, int|string>
   */
  private function metadata(string $name, bool $directory = false): array
  {
    return [
      'name' => $name,
      'mimetype' => $directory ? 'httpd/unix-directory' : 'application/pdf',
      'size' => $directory ? -1 : 7,
      'mtime' => 1,
      'storage_mtime' => 1,
      'etag' => 'etag-' . $name,
      'permissions' => 1,
    ];
  }

  /** @return ICache In-memory cache with transactional snapshots. */
  private function cache(): ICache
  {
    $cache = $this->createStub(ICache::class);
    $cache->method('getParentId')->willReturn(-1);
    $cache->method('get')->willReturn(false);
    $cache->method('getFolderContentsById')->willReturnCallback(function(int $id): array {
      $children = array_values(array_map(
        static fn(array $entry): CacheEntry => new CacheEntry($entry),
        array_filter($this->entries, static fn(array $entry): bool => ($entry['parent'] ?? -1) === $id),
      ));
      if ($id === $this->entries['']['fileid']) {
        $children[] = new CacheEntry(['name' => 'Removed', 'fileid' => 999]);
      }
      return $children;
    });
    $cache->method('remove')->willReturnCallback(function(string $path): void {
      $this->removedPaths[] = $path;
    });
    $cache->method('insert')->willReturnCallback(function(string $path, array $data): int {
      $this->writes[$path] = $this->inTransaction ? $this->transaction : 0;
      $data['fileid'] = count($this->entries) + 1;
      $this->entries[$path] = $data;
      return $data['fileid'];
    });
    $cache->method('update')->willReturnCallback(function(int $id, array $data): void {
      foreach ($this->entries as &$entry) {
        if ($entry['fileid'] === $id) {
          $entry = array_merge($entry, $data);
        }
      }
    });
    return $cache;
  }

  /**
   * Subfolders share their project's transaction, never another project's.
   *
   * @return void
   */
  public function testProjectTransactionsAndParentSizes(): void
  {
    $this->mimeTypes->expects($this->never())->method('reset');
    $this->connection->expects($this->never())->method('rollBack');
    (new AuthenticatedScanner($this->connection))->scan(new Wrapper(['storage' => $this->storage]));

    self::assertNotSame($this->writes['2051/First/notes.pdf'], $this->writes['2051/Second/document.pdf']);
    self::assertNotSame($this->writes['2051/Second/document.pdf'], $this->writes['Permanent/document.pdf']);
    self::assertSame($this->writes['2051/First/notes.pdf'], $this->writes['2051/First/nested/document.pdf']);
    self::assertGreaterThan(0, $this->writes['2051/First/notes.pdf']);
    self::assertNotContains('2051/Second/document.pdf', $this->committedFiles[$this->writes['2051/First/notes.pdf'] - 1]);
    self::assertSame(14, $this->entries['2051/First']['size']);
    self::assertSame(21, $this->entries['2051']['size']);
    self::assertSame(28, $this->entries['']['size']);
    self::assertSame(['Removed'], $this->removedPaths);
    self::assertFalse($this->inTransaction);
  }

  /**
   * A failed folder rolls back only the current project.
   *
   * @return void
   */
  public function testFailedProjectPreservesPriorCommits(): void
  {
    $this->failedPath = '2051/Second/nested';
    $this->mimeTypes->expects($this->once())->method('reset');
    $this->connection->expects($this->once())->method('rollBack');

    try {
      (new AuthenticatedScanner($this->connection))->scan($this->storage);
      self::fail('An incomplete scan must fail.');
    } catch (RuntimeException $exception) {
      self::assertSame('Failed project: 2051/Second/nested', $exception->getMessage());
    }

    self::assertArrayHasKey('2051/First/nested/document.pdf', $this->entries);
    self::assertArrayNotHasKey('2051/Second/document.pdf', $this->entries);
    self::assertArrayNotHasKey('Permanent/document.pdf', $this->entries);
    self::assertFalse($this->inTransaction);
  }

  /**
   * Do not commit or roll back a transaction owned by the caller.
   *
   * @return void
   */
  public function testExistingTransactionIsRejected(): void
  {
    $this->inTransaction = true;
    $this->mimeTypes->expects($this->never())->method('reset');
    $this->connection->expects($this->never())->method('beginTransaction');
    $this->connection->expects($this->never())->method('rollBack');
    $this->expectException(RuntimeException::class);
    $this->expectExceptionMessage('inside an existing transaction');
    (new AuthenticatedScanner($this->connection))->scan($this->storage);
  }
}
