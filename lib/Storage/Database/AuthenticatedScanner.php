<?php
/**
 * SPDX-FileCopyrightText: 2026 Claus-Justus Heine
 * SPDX-License-Identifier: AGPL-3.0-or-later
 *
 * @author Claus-Justus Heine <himself@claus-justus-heine.de>
 * @license AGPL-3.0-or-later
 */

namespace OCA\CAFeVDBMembers\Storage\Database;

use OC\Files\Cache\Scanner;
use OC\Files\Storage\Wrapper\Wrapper;
use OCP\Files\Cache\IScanner;
use OCP\Files\IMimeTypeLoader;
use OCP\Files\Storage\IStorage;
use OCP\IDBConnection;
use OCP\Server;
use RuntimeException;
use Throwable;

/** Reconcile only the authenticated database storage with the Files cache. */
class AuthenticatedScanner
{
  /** @param IDBConnection $connection */
  public function __construct(private IDBConnection $connection)
  {
  }

  /**
   * Reconcile the mount, committing each visible source subtree separately.
   *
   * @param IStorage $storage
   *
   * @return void
   */
  public function scan(IStorage $storage): void
  {
    if ($this->connection->inTransaction()) {
      throw new RuntimeException('Cannot scan database storage inside an existing transaction.');
    }
    $databaseStorage = $storage instanceof Wrapper ? $storage->getInstanceOfStorage(Storage::class) : $storage;
    if (!$databaseStorage instanceof Storage) {
      throw new RuntimeException('Cannot scan a storage without database-storage source roots.');
    }
    $scanner = new class($storage, $databaseStorage->getScanRoots()) extends Scanner {
      /** @var array<string, bool> */
      private array $scanRoots;

      /**
       * @param IStorage $storage
       * @param array $scanRoots
       */
      public function __construct(IStorage $storage, array $scanRoots)
      {
        parent::__construct($storage);
        $this->scanRoots = array_fill_keys($scanRoots, true);
      }

      /** {@inheritdoc} */
      public function scanFile($file, $reuseExisting = 0, $parentId = -1, $cacheData = null, $lock = true, $data = null)
      {
        try {
          return parent::scanFile($file, $reuseExisting, $parentId, $cacheData, $lock, $data);
        } catch (\Doctrine\DBAL\Exception $e) {
          throw new RuntimeException('Unable to update the database-storage file cache.', 0, $e);
        }
      }

      /** {@inheritdoc} */
      protected function scanChildren(string $path, $recursive, int $reuse, int $folderId, bool $lock, int|float $oldSize, &$etagChanged = false)
      {
        if (!$this->useTransactions || !isset($this->scanRoots[$path])) {
          return parent::scanChildren($path, $recursive, $reuse, $folderId, $lock, $oldSize, $etagChanged);
        }
        $this->connection->beginTransaction();
        $this->setUseTransactions(false);
        try {
          $size = parent::scanChildren($path, $recursive, $reuse, $folderId, $lock, $oldSize, $etagChanged);
          if ($size === -1) {
            throw new RuntimeException('The database-storage subtree scan did not complete: ' . $path);
          }
          $this->connection->commit();
          return $size;
        } finally {
          $this->setUseTransactions(true);
        }
      }
    };
    $scanner->setUseTransactions(true);
    try {
      $result = $scanner->scan('', IScanner::SCAN_RECURSIVE);
      if ($result === null || ($result['size'] ?? -1) === -1) {
        throw new RuntimeException('The database-storage scan did not complete.');
      }
    } catch (Throwable $e) {
      try {
        if ($this->connection->inTransaction()) {
          $this->connection->rollBack();
        }
      } finally {
        Server::get(IMimeTypeLoader::class)->reset();
      }
      throw $e;
    }
  }
}
