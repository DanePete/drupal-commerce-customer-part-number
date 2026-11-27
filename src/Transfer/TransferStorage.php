<?php

declare(strict_types=1);

namespace Drupal\commerce_customer_part_number\Transfer;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\Core\TempStore\PrivateTempStore;
use Drupal\Core\TempStore\PrivateTempStoreFactory;

/**
 * Where import uploads, export files and import reports are kept.
 *
 * Files go to the private file system when one is configured, because it is
 * shared by every web server (a batch's requests can land on different
 * ones) and is never served without an access check. Otherwise they go to
 * the temporary directory. Either way the file names are random, the
 * download goes through a route that checks the requesting user's private
 * tempstore, and cron deletes anything older than a day. Each site of a
 * multisite keeps its files in its own subdirectory, since sites often share
 * one temporary directory.
 */
class TransferStorage {

  /**
   * The private tempstore collection.
   */
  public const COLLECTION = 'commerce_customer_part_number';

  /**
   * Files older than this many seconds are removed on cron.
   */
  public const MAX_FILE_AGE = 86400;

  /**
   * Constructs TransferStorage.
   *
   * @param \Drupal\Core\File\FileSystemInterface $fileSystem
   *   The file system.
   * @param \Drupal\Core\StreamWrapper\StreamWrapperManagerInterface $streamWrapperManager
   *   The stream wrapper manager.
   * @param \Drupal\Core\TempStore\PrivateTempStoreFactory $tempStoreFactory
   *   The private tempstore factory.
   * @param \Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface $keyValueExpirable
   *   The expirable key-value factory, for uninstall.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   */
  public function __construct(
    protected FileSystemInterface $fileSystem,
    protected StreamWrapperManagerInterface $streamWrapperManager,
    protected PrivateTempStoreFactory $tempStoreFactory,
    protected KeyValueExpirableFactoryInterface $keyValueExpirable,
    protected TimeInterface $time,
  ) {}

  /**
   * Gets the directory for transfer files, creating it if needed.
   *
   * @return string
   *   The directory URI.
   */
  public function getDirectory(): string {
    $scheme = $this->streamWrapperManager->isValidScheme('private') ? 'private' : 'temporary';
    $directory = $this->siteDirectory($scheme);
    if (!$this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
      throw new \RuntimeException('The customer part number transfer directory cannot be created.');
    }
    return $directory;
  }

  /**
   * Builds a new, unguessable file URI.
   *
   * @param string $prefix
   *   The file name prefix: "import" or "export".
   *
   * @return string
   *   The URI.
   */
  public function newFileUri(string $prefix): string {
    return $this->getDirectory() . '/' . $prefix . '-' . $this->newToken() . '.csv';
  }

  /**
   * Generates a URL-safe random token.
   *
   * @return string
   *   32 characters from [A-Za-z0-9_-].
   */
  public function newToken(): string {
    return substr(Crypt::randomBytesBase64(24), 0, 32);
  }

  /**
   * Checks whether a URI is one of this module's transfer files.
   *
   * @param string $uri
   *   The URI.
   *
   * @return bool
   *   TRUE when the URI is inside a transfer directory.
   */
  public function isTransferFile(string $uri): bool {
    foreach (['private', 'temporary'] as $scheme) {
      $prefix = $this->siteDirectory($scheme) . '/';
      if (str_starts_with($uri, $prefix) && preg_match('#^(import|export)-[A-Za-z0-9_-]{32}\.csv$#', substr($uri, strlen($prefix)))) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Builds this site's transfer directory for a scheme.
   *
   * @param string $scheme
   *   The scheme: "private" or "temporary".
   *
   * @return string
   *   The directory URI.
   */
  protected function siteDirectory(string $scheme): string {
    // The hash salt differs per site, and the name reveals nothing of it.
    return $scheme . '://commerce_customer_part_number/' . substr(Crypt::hmacBase64('transfer directory', Settings::getHashSalt()), 0, 16);
  }

  /**
   * Deletes a transfer file, ignoring anything else.
   *
   * @param string $uri
   *   The URI.
   */
  public function deleteFile(string $uri): void {
    if ($this->isTransferFile($uri) && file_exists($uri)) {
      $this->fileSystem->delete($uri);
    }
  }

  /**
   * Deletes transfer files older than the maximum age.
   *
   * @param int|null $max_age
   *   The age in seconds; NULL for MAX_FILE_AGE, 0 for every file.
   *
   * @return int
   *   How many files were deleted.
   */
  public function deleteOldFiles(?int $max_age = NULL): int {
    $max_age ??= static::MAX_FILE_AGE;
    $deleted = 0;
    foreach (['private', 'temporary'] as $scheme) {
      if (!$this->streamWrapperManager->isValidScheme($scheme)) {
        continue;
      }
      $directory = $this->siteDirectory($scheme);
      if (!is_dir($directory)) {
        continue;
      }
      foreach ($this->fileSystem->scanDirectory($directory, '/^(import|export)-.*\.csv$/', ['recurse' => FALSE]) as $file) {
        $mtime = filemtime($file->uri);
        if ($max_age === 0 || ($mtime !== FALSE && $mtime < $this->time->getRequestTime() - $max_age)) {
          $this->fileSystem->delete($file->uri);
          $deleted++;
        }
      }
      if ($max_age === 0) {
        $this->fileSystem->deleteRecursive($directory);
        // The parent is shared with other sites; remove it once empty.
        $parent = $scheme . '://commerce_customer_part_number';
        if (is_dir($parent) && !array_diff(scandir($parent) ?: [], ['.', '..'])) {
          $this->fileSystem->rmdir($parent);
        }
      }
    }
    return $deleted;
  }

  /**
   * Gets the current user's private tempstore.
   *
   * @return \Drupal\Core\TempStore\PrivateTempStore
   *   The tempstore.
   */
  public function getTempStore(): PrivateTempStore {
    return $this->tempStoreFactory->get(static::COLLECTION);
  }

  /**
   * Removes every stored report and export token, for uninstall.
   */
  public function deleteAllRecords(): void {
    $this->keyValueExpirable->get('tempstore.private.' . static::COLLECTION)->deleteAll();
  }

}
