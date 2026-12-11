<?php

namespace Drupal\maintenance;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;

/**
 * Finds and deletes permanent files which are not used anywhere.
 *
 * Deleting a media item or replacing the file of a media item keeps the old
 * file, so the file list fills up with files nobody uses. Drupal's own cleanup
 * ("make_unused_managed_files_temporary") relies on the file usage count only.
 * This is more careful: it also searches the database for the file's path,
 * because files can be embedded by path (e.g. in text fields or configuration)
 * without a usage record. Media type icons are never deleted.
 *
 * Usage records of entities which no longer exist (e.g. nodes deleted by an
 * import that bypassed the entity API) do not count: such files are unused
 * too.
 *
 * Used by "drush maintenance:orphan-files" and by maintenance_cron().
 */
class OrphanFiles {

  /**
   * Tables which never reference a file by path, or only reference the file
   * itself (crop, file_*). Matched as prefixes.
   */
  const SKIP_TABLE_PREFIXES = [
    'batch',
    'cache',
    'crop',
    'entity_usage',
    'file_managed',
    'file_usage',
    'flood',
    'history',
    'key_value_expire',
    'locales_',
    'queue',
    'router',
    'search_',
    'semaphore',
    'sequences',
    'sessions',
    'watchdog',
    'webform_submission_log',
  ];

  /**
   * Number of files handled with one query or one delete call.
   */
  const CHUNK_SIZE = 50;

  public function __construct(
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
    protected LoggerChannelFactoryInterface $loggerFactory,
    protected TimeInterface $time,
  ) {}

  /**
   * Returns all permanent files without file usage.
   *
   * @param int $minAgeDays
   *   Only files not changed for at least this many days can be deleted.
   *
   * @return array
   *   Objects with fid, uri, filesize, created, changed, exists, stale_usage
   *   and reason, keyed by file ID. "stale_usage" lists the deleted entities
   *   which still have a usage record (e.g. "node 164"), or is empty. "reason"
   *   is NULL if the file can be deleted, otherwise why it is kept.
   */
  public function find(int $minAgeDays = 0): array {
    $files = $this->database->query(
      "SELECT f.fid, f.uri, f.filesize, f.created, f.changed
       FROM {file_managed} f
       LEFT JOIN {file_usage} u ON u.fid = f.fid
       WHERE u.fid IS NULL AND f.status = 1
       ORDER BY f.fid"
    )->fetchAllAssoc('fid');
    foreach ($files as $file) {
      $file->stale_usage = [];
    }
    $staleUsage = $this->findStaleUsage();
    foreach (array_chunk(array_keys($staleUsage), self::CHUNK_SIZE) as $chunk) {
      $staleFiles = $this->database->query(
        "SELECT fid, uri, filesize, created, changed FROM {file_managed}
         WHERE fid IN (:fids[]) AND status = 1",
        [':fids[]' => $chunk]
      )->fetchAllAssoc('fid');
      foreach ($staleFiles as $fid => $file) {
        $file->stale_usage = $staleUsage[$fid];
        $files[$fid] = $file;
      }
    }
    ksort($files);

    // Media type icons (no-thumbnail.png etc.) have no usage, but media items
    // fall back to them. They are only copied when the media module is
    // installed, so they must never be deleted.
    $iconBaseUri = rtrim((string) $this->configFactory->get('media.settings')->get('icon_base_uri'), '/') . '/';
    $maxChanged = $this->time->getRequestTime() - $minAgeDays * 86400;

    $needles = [];
    foreach ($files as $fid => $file) {
      $file->exists = file_exists($file->uri);
      $file->reason = NULL;
      if ($iconBaseUri !== '/' && str_starts_with($file->uri, $iconBaseUri)) {
        $file->reason = 'media type icon';
        continue;
      }
      if ($minAgeDays > 0 && $file->changed > $maxChanged) {
        $file->reason = "changed less than $minAgeDays day(s) ago";
        continue;
      }
      // Search the path below the stream wrapper, e.g. "2024-05/photo.jpg".
      // It is part of every way to embed the file: the URI, the URL and the
      // image style URLs.
      $path = preg_replace('#^[a-z0-9]+://#', '', $file->uri);
      $needles[$fid][] = $path;
      $encoded = implode('/', array_map('rawurlencode', explode('/', $path)));
      if ($encoded !== $path) {
        $needles[$fid][] = $encoded;
      }
    }

    foreach ($this->findReferences($needles) as $fid => $where) {
      $files[$fid]->reason = 'path found in ' . implode(', ', array_slice($where, 0, 3)) . (count($where) > 3 ? ', …' : '');
    }
    return $files;
  }

  /**
   * Deletes the given files and logs each of them.
   *
   * Uses Drupal's API, so image style derivatives and crops are removed too.
   *
   * @param int[] $fids
   *   File IDs, usually those find() returned without a reason.
   *
   * @return int
   *   Number of deleted files.
   */
  public function delete(array $fids): int {
    $storage = $this->entityTypeManager->getStorage('file');
    $logger = $this->loggerFactory->get('maintenance');
    $count = 0;
    foreach (array_chunk($fids, self::CHUNK_SIZE) as $chunk) {
      $files = $storage->loadMultiple($chunk);
      foreach ($files as $file) {
        $logger->info('Deleted unused file %uri (fid @fid).', ['%uri' => $file->getFileUri(), '@fid' => $file->id()]);
      }
      $storage->delete($files);
      $storage->resetCache($chunk);
      $count += count($files);
    }
    return $count;
  }

  /**
   * Deletes all unused files which are safe to delete.
   *
   * @return int
   *   Number of deleted files.
   */
  public function deleteUnused(int $minAgeDays): int {
    $fids = array_keys(array_filter($this->find($minAgeDays), fn($file) => $file->reason === NULL));
    return $fids ? $this->delete($fids) : 0;
  }

  /**
   * Finds files whose usage records all belong to deleted entities.
   *
   * Usage records of other types than content entities (or of unknown types)
   * always count as a real usage.
   *
   * @return array
   *   Lists of "entity_type id" of the deleted entities, keyed by file ID.
   */
  protected function findStaleUsage(): array {
    $usage = $this->database->query("SELECT fid, type, id FROM {file_usage} WHERE count > 0")->fetchAll();
    $idsByType = [];
    foreach ($usage as $row) {
      $idsByType[$row->type][$row->id] = $row->id;
    }
    $missing = [];
    foreach ($idsByType as $type => $ids) {
      $definition = $this->entityTypeManager->getDefinition($type, FALSE);
      if (!$definition || !$definition->entityClassImplements('\Drupal\Core\Entity\ContentEntityInterface') || !$definition->getBaseTable() || !$definition->getKey('id')) {
        continue;
      }
      $existing = [];
      foreach (array_chunk($ids, 500) as $chunk) {
        $existing += array_flip($this->database->select($definition->getBaseTable(), 'e')
          ->fields('e', [$definition->getKey('id')])
          ->condition($definition->getKey('id'), $chunk, 'IN')
          ->execute()
          ->fetchCol());
      }
      foreach ($ids as $id) {
        if (!isset($existing[$id])) {
          $missing[$type][$id] = TRUE;
        }
      }
    }
    $stale = [];
    $used = [];
    foreach ($usage as $row) {
      if (isset($missing[$row->type][$row->id])) {
        $stale[$row->fid][] = "{$row->type} {$row->id}";
      }
      else {
        $used[$row->fid] = TRUE;
      }
    }
    return array_map('array_unique', array_diff_key($stale, $used));
  }

  /**
   * Searches all text columns of the database for the given paths.
   *
   * @param array $needles
   *   Lists of search strings, keyed by file ID.
   *
   * @return array
   *   Lists of "table.column" which contain one of the strings, keyed by file
   *   ID.
   */
  protected function findReferences(array $needles): array {
    $found = [];
    if (!$needles) {
      return $found;
    }
    $prefix = $this->database->getPrefix();
    $columns = $this->database->query(
      "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
       WHERE TABLE_SCHEMA = DATABASE()
       AND DATA_TYPE IN ('char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'blob', 'mediumblob', 'longblob')"
    )->fetchAll();
    foreach ($columns as $column) {
      if ($prefix !== '' && !str_starts_with($column->TABLE_NAME, $prefix)) {
        continue;
      }
      $table = substr($column->TABLE_NAME, strlen($prefix));
      foreach (self::SKIP_TABLE_PREFIXES as $skip) {
        if (str_starts_with($table, $skip)) {
          continue 2;
        }
      }
      foreach (array_chunk($needles, self::CHUNK_SIZE, TRUE) as $chunk) {
        $conditions = [];
        $args = [];
        $i = 0;
        foreach ($chunk as $strings) {
          foreach ($strings as $string) {
            // CONVERT: ascii columns (machine names) can not be compared with a
            // utf8mb4 string on MySQL ("Illegal mix of collations").
            $conditions[] = "CONVERT(`{$column->COLUMN_NAME}` USING utf8mb4) LIKE :n$i";
            $args[":n$i"] = '%' . $this->database->escapeLike($string) . '%';
            $i++;
          }
        }
        $values = $this->database->query(
          "SELECT DISTINCT `{$column->COLUMN_NAME}` FROM {{$table}} WHERE " . implode(' OR ', $conditions),
          $args
        )->fetchCol();
        foreach ($values as $value) {
          foreach ($chunk as $fid => $strings) {
            foreach ($strings as $string) {
              // Case-insensitive like the LIKE above, so a match is never lost.
              if (stripos((string) $value, $string) !== FALSE) {
                $found[$fid]["$table.{$column->COLUMN_NAME}"] = "$table.{$column->COLUMN_NAME}";
              }
            }
          }
        }
      }
    }
    return array_map('array_values', $found);
  }

}
