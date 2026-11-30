<?php
/**
 * Member's data base connector for CAFEVDB orchetra management app.
 *
 * @author Claus-Justus Heine <himself@claus-justus-heine.de>
 * @copyright Copyright (c) 2026 Claus-Justus Heine
 * @license AGPL-3.0-or-later
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

namespace OCA\CAFeVDBMembers\Storage\Database;

use OC\Files\Mount\MountPoint as CloudMountPoint;
use OC\Files\Cache\Storage as StorageCache;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Config\IMountProvider;
use OCP\Files\Config\IMountProviderCollection;
use OCP\Files\Config\IUserMountCache;
use OCP\Files\Storage\IStorageFactory;
use OCP\Files\StorageNotAvailableException;
use OCP\IConfig;
use OCP\IDBConnection;
use OCP\IUser;
use OCP\IUserSession;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;
use Throwable;

use OCA\CAFeVDBMembers\AppInfo\Application;
use OCA\CAFeVDBMembers\Exceptions\RowAccessTokenMissingException;
use OCA\CAFeVDBMembers\Settings\ConfigConstants;

/** Mount authorized database files in the logged-in user's Files tree. */
class MountProvider implements IMountProvider
{
  use \OCA\CAFeVDBMembers\Wrapped\OCA\RotDrop\Toolkit\Traits\LoggerTrait;

  public const MOUNT_TYPE = 'cafevdb-database';
  public const MOUNT_PATH_CONFIG_KEY = 'databaseStorageMountPath';

  /**
   * @param EntityManagerFactory $entityManagerFactory
   * @param IConfig $config
   * @param IUserSession $userSession
   * @param LoggerInterface $logger
   * @param IFactory $l10nFactory
   * @param IUserMountCache $mountCache
   * @param IDBConnection $connection
   * @param IMountProviderCollection $mountProviders
   */
  public function __construct(
    private EntityManagerFactory $entityManagerFactory,
    private IConfig $config,
    private IDBConnection $connection,
    private IFactory $l10nFactory,
    private IMountProviderCollection $mountProviders,
    private IUserMountCache $mountCache,
    private IUserSession $userSession,
    protected LoggerInterface $logger,
  ) {
  }

  /** {@inheritdoc} */
  public function getMountsForUser(IUser $user, IStorageFactory $loader)
  {
    if (!$this->userSession->isLoggedIn()
        || $this->userSession->getUser()?->getUID() !== $user->getUID()) {
      return $this->unavailableMounts($user, $loader);
    }

    try {
      $entityManager = $this->entityManagerFactory->create($user->getUID());
      if (!$entityManager->connected()) {
        throw new StorageNotAvailableException('The authorized database connection is unavailable.');
      }

      $l10n = $this->l10nFactory->get(
        Application::getAppName(),
        $this->config->getAppValue(
          Application::getOrchestraAppName(),
          ConfigConstants::ORCHESTRA_LOCALE_KEY,
          Application::DEFAULT_LOCALE,
        ),
      );
      $storage = new Storage([
        'entityManager' => $entityManager,
        'userId' => $user->getUID(),
        'l10n' => $l10n,
      ]);

      $relativePath = $this->config->getUserValue(
        $user->getUID(),
        Application::getAppName(),
        self::MOUNT_PATH_CONFIG_KEY,
      );
      if ($relativePath !== '' && !self::validRelativePath($relativePath)) {
        $this->logWarn('Ignoring invalid database-storage mount path.', [
          'userId' => $user->getUID(),
        ]);
        $relativePath = '';
      }
      if ($relativePath === '') {
        $orchestra = self::kebabCase($this->config->getAppValue(
          Application::getOrchestraAppName(),
          ConfigConstants::ORCHESTRA_NAME_KEY,
        ));
        if ($orchestra === '') {
          $orchestra = 'orchestra';
        }
        $relativePath = self::kebabCase($l10n->t('%s-documents', [$orchestra]));
        if ($relativePath === '') {
          throw new StorageNotAvailableException('The localized database-storage mount name is invalid.');
        }
        $relativePath = $this->availableMountName($user, $relativePath);
        $this->config->setUserValue(
          $user->getUID(),
          Application::getAppName(),
          self::MOUNT_PATH_CONFIG_KEY,
          $relativePath,
        );
      }
      $mountPath = '/' . $user->getUID() . '/files/' . trim($relativePath, '/') . '/';

      return [
        new class(
          $storage,
          $mountPath,
          null,
          $loader,
          [
            'filesystem_check_changes' => 1,
            'readonly' => true,
            'previews' => true,
            'enable_sharing' => false,
            'authenticated' => true,
          ],
          null,
          self::class,
          $user,
          $this->config,
        ) extends CloudMountPoint implements \OCP\Files\Mount\IMovableMount
        {
          /**
           * @param Storage $storage
           * @param string $mountpoint
           * @param array|null $arguments
           * @param IStorageFactory $loader
           * @param array|null $mountOptions
           * @param integer|null $mountId
           * @param string|null $mountProvider
           * @param IUser $user
           * @param IConfig $config
           */
          public function __construct(
            Storage $storage,
            string $mountpoint,
            ?array $arguments,
            IStorageFactory $loader,
            ?array $mountOptions,
            ?int $mountId,
            ?string $mountProvider,
            private IUser $user,
            private IConfig $config,
          ) {
            parent::__construct($storage, $mountpoint, $arguments, $loader, $mountOptions, $mountId, $mountProvider);
          }

          /**
           * @param string $target
           *
           * @return boolean
           */
          public function moveMount(string $target): bool
          {
            $prefix = '/' . $this->user->getUID() . '/files/';
            $target = \OC\Files\Filesystem::normalizePath($target);
            if (!str_starts_with($target, $prefix)) {
              return false;
            }

            $relativePath = trim(substr($target, strlen($prefix)), '/');
            $parts = explode('/', $relativePath);
            if ($relativePath === ''
                || in_array('', $parts, true)
                || in_array('.', $parts, true)
                || in_array('..', $parts, true)) {
              return false;
            }

            $this->config->setUserValue(
              $this->user->getUID(),
              Application::getAppName(),
              MountProvider::MOUNT_PATH_CONFIG_KEY,
              $relativePath,
            );
            $this->setMountPoint($prefix . $relativePath . '/');

            return true;
          }

          /** @return boolean */
          public function removeMount(): bool
          {
            return false;
          }

          /** @return string */
          public function getMountType()
          {
            return MountProvider::MOUNT_TYPE;
          }
        },
      ];
    } catch (RowAccessTokenMissingException $e) {
      $this->logWarn('Database-storage authorization has been removed or has not been provisioned.', [
        'exception' => $e,
        'userId' => $user->getUID(),
      ]);
      return [];
    } catch (Throwable $t) {
      $this->logError('Unable to mount authorized database storage.', [
        'exception' => $t,
        'userId' => $user->getUID(),
      ]);
      return $this->unavailableMounts($user, $loader);
    }
  }

  /**
   * Choose a top-level name not used by home storage or cached mounts.
   *
   * @param IUser $user
   * @param string $name
   *
   * @return string
   */
  private function availableMountName(IUser $user, string $name): string
  {
    // Resolving the user folder here would recursively invoke mount providers.
    $home = $this->mountProviders->getHomeMountForUser($user);
    $storage = $home->getStorage();
    if ($storage === null) {
      throw new StorageNotAvailableException('The user home storage is unavailable.');
    }

    $prefix = '/' . $user->getUID() . '/files/';
    $occupied = [];
    foreach ($this->mountCache->getMountsForUser($user) as $mount) {
      $path = $mount->getMountPoint();
      if (str_starts_with($path, $prefix)) {
        $occupied[explode('/', substr($path, strlen($prefix)), 2)[0]] = true;
      }
    }

    $candidate = $name;
    $number = 2;
    while (isset($occupied[$candidate]) || $storage->file_exists($home->getInternalPath($prefix . $candidate))) {
      $candidate = $name . '-' . $number++;
    }
    return $candidate;
  }

  /**
   * @param string $name
   *
   * @return string
   */
  private static function kebabCase(string $name): string
  {
    return trim(preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '-', mb_strtolower($name, 'UTF-8')) ?? '', '-');
  }

  /**
   * @param string $path
   *
   * @return boolean
   */
  private static function validRelativePath(string $path): bool
  {
    $parts = explode('/', trim($path, '/'));
    return !in_array('', $parts, true)
      && !in_array('.', $parts, true)
      && !in_array('..', $parts, true);
  }

  /**
   * Retain only this provider's existing, user-scoped mount during outages.
   *
   * @param IUser $user
   * @param IStorageFactory $loader
   *
   * @return list<UnavailableMount>
   */
  private function unavailableMounts(IUser $user, IStorageFactory $loader): array
  {
    $mounts = [];
    $storageId = Storage::idForUser($user->getUID());
    foreach ($this->mountCache->getMountsForUser($user) as $cachedMount) {
      if ($cachedMount->getMountProvider() !== self::class) {
        continue;
      }

      $prefix = '/' . $user->getUID() . '/files/';
      $mountPath = $cachedMount->getMountPoint();
      $parts = explode('/', trim(substr($mountPath, strlen($prefix)), '/'));
      if ($cachedMount->getUser()->getUID() !== $user->getUID()
          || !str_starts_with($mountPath, $prefix)
          || in_array('', $parts, true)
          || in_array('.', $parts, true)
          || in_array('..', $parts, true)
          || $cachedMount->getRootInternalPath() !== ''
          || $cachedMount->getStorageId() <= 0
          || $cachedMount->getRootId() <= 0) {
        throw new StorageNotAvailableException('Invalid cached database-storage mount.');
      }

      $query = $this->connection->getQueryBuilder();
      $query->select('s.id')
        ->from('storages', 's')
        ->innerJoin('s', 'filecache', 'f', $query->expr()->eq('f.storage', 's.numeric_id'))
        ->where($query->expr()->eq('s.numeric_id', $query->createNamedParameter($cachedMount->getStorageId(), IQueryBuilder::PARAM_INT)))
        ->andWhere($query->expr()->eq('f.fileid', $query->createNamedParameter($cachedMount->getRootId(), IQueryBuilder::PARAM_INT)))
        ->andWhere($query->expr()->eq('f.path', $query->createNamedParameter('')));
      $result = $query->executeQuery();
      $cachedStorageId = $result->fetchOne();
      $result->closeCursor();
      if ($cachedStorageId !== StorageCache::adjustStorageId($storageId)) {
        throw new StorageNotAvailableException('Cached database-storage identity does not match the user.');
      }

      $mounts[] = new UnavailableMount($storageId, $cachedMount, $loader);
    }

    return $mounts;
  }
}
