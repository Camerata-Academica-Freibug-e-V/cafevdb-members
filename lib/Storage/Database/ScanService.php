<?php
/**
 * SPDX-FileCopyrightText: 2026 Claus-Justus Heine
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\CAFeVDBMembers\Storage\Database;

use OC\Files\Cache\Storage as StorageCache;
use OC\Lock\NoopLockingProvider;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\ISetupManager;
use OCP\Files\Mount\IMountManager;
use OCP\Files\Storage\IStorage;
use OCP\IConfig;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use RuntimeException;

use OCA\CAFeVDBMembers\AppInfo\Application;

/** Run a throttled scan for the current user's own database storage. */
class ScanService
{
  public const SCANNED = 'scanned';
  public const THROTTLED = 'throttled';
  public const BUSY = 'busy';
  public const NO_MOUNT = 'no-mount';
  public const UNAVAILABLE = 'unavailable';

  private const INTERVAL = 600;
  private const LAST_SCAN_KEY = 'databaseStorageLastScan';

  public function __construct(
    private IUserSession $session,
    private ISetupManager $setupManager,
    private IMountManager $mountManager,
    private ILockingProvider $locking,
    private IConfig $config,
    private ITimeFactory $timeFactory,
    private AuthenticatedScanner $scanner,
  ) {
  }

  /** @return self::SCANNED|self::THROTTLED|self::BUSY|self::NO_MOUNT|self::UNAVAILABLE */
  public function scan(): string
  {
    $user = $this->session->getUser();
    if (!$this->session->isLoggedIn() || $user === null) {
      throw new RuntimeException('An authenticated user is required to scan database storage.');
    }
    if ($this->locking instanceof NoopLockingProvider) {
      throw new RuntimeException('File locking must be enabled to scan database storage.');
    }
    $uid = $user->getUID();
    $lock = hash('sha256', 'cafevdbmembers:database-storage-scan:' . $uid);
    try {
      $this->locking->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
    } catch (LockedException $e) {
      return self::BUSY;
    }
    try {
      $this->setupManager->setupForUser($user);
      $matches = [];
      foreach ($this->mountManager->findIn('/' . $uid . '/files/') as $mount) {
        if ($mount->getMountProvider() === MountProvider::class
            && $mount->getMountType() === MountProvider::MOUNT_TYPE
            && $mount->getStorageId() === StorageCache::adjustStorageId(Storage::idForUser($uid))) {
          $matches[] = $mount;
        }
      }
      if (count($matches) > 1) {
        throw new RuntimeException('Multiple database-storage mounts found for the user.');
      }
      if ($matches === []) {
        return self::NO_MOUNT;
      }
      if ($matches[0] instanceof UnavailableMount) {
        return self::UNAVAILABLE;
      }
      $storage = $matches[0]->getStorage();
      if (!$storage instanceof IStorage || !$storage->instanceOfStorage(Storage::class)) {
        throw new RuntimeException('The database-storage mount is unavailable or has an invalid storage.');
      }
      $lastScan = (int)$this->config->getUserValue($uid, Application::getAppName(), self::LAST_SCAN_KEY, '0');
      if ($lastScan > 0 && $this->timeFactory->getTime() - $lastScan < self::INTERVAL) {
        return self::THROTTLED;
      }
      $this->scanner->scan($storage);
      $this->config->setUserValue(
        $uid,
        Application::getAppName(),
        self::LAST_SCAN_KEY,
        (string)$this->timeFactory->getTime(),
      );
      return self::SCANNED;
    } finally {
      $this->locking->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
    }
  }
}
