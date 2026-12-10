<?php

namespace Drupal\maintenance\Drush\Commands;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Finds and deletes permanent files which are not used anywhere.
 *
 * Deleting a media item keeps its file, so the file list fills up with files
 * nobody uses. Drupal's own cleanup ("make_unused_managed_files_temporary")
 * relies on the file usage count only. This command is more careful: it also
 * searches the database for the file's path, because files can be embedded by
 * path (e.g. in text fields or configuration) without a usage record.
 */
final class OrphanFilesCommands extends DrushCommands {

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
   * Number of file paths searched with one query.
   */
  const CHUNK_SIZE = 50;

  public function __construct(
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ConfigFactoryInterface $configFactory,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('database'),
      $container->get('entity_type.manager'),
      $container->get('config.factory'),
    );
  }

  /**
   * Lists (or deletes) permanent files without any usage.
   *
   * A file is only deleted if it has no file usage record, its path is not
   * found anywhere in the database and it is not one of the media type icons.
   * Deleting uses Drupal's API, so image style derivatives and crops are
   * removed as well.
   */
  #[CLI\Command(name: 'maintenance:orphan-files', aliases: ['orphan-files'])]
  #[CLI\Option(name: 'delete', description: 'Delete the files which are safe to delete (asks for confirmation, use -y to skip).')]
  #[CLI\Usage(name: 'maintenance:orphan-files', description: 'List unused files and whether they can be deleted.')]
  #[CLI\Usage(name: 'maintenance:orphan-files --delete', description: 'Delete unused files which are not referenced by path anywhere.')]
  public function orphanFiles(array $options = ['delete' => FALSE]) {
    $files = $this->database->query(
      "SELECT f.fid, f.uri, f.filesize, f.created
       FROM {file_managed} f
       LEFT JOIN {file_usage} u ON u.fid = f.fid
       WHERE u.fid IS NULL AND f.status = 1
       ORDER BY f.fid"
    )->fetchAllAssoc('fid');
    if (!$files) {
      $this->io()->success('No unused files found.');
      return;
    }

    // Media type icons (no-thumbnail.png etc.) have no usage, but media items
    // fall back to them. They are only copied when the media module is
    // installed, so they must never be deleted.
    $iconBaseUri = rtrim((string) $this->configFactory->get('media.settings')->get('icon_base_uri'), '/') . '/';

    $needles = [];
    $reasons = [];
    foreach ($files as $fid => $file) {
      if ($iconBaseUri !== '/' && str_starts_with($file->uri, $iconBaseUri)) {
        $reasons[$fid] = 'media type icon';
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
      $reasons[$fid] = 'path found in ' . implode(', ', array_slice($where, 0, 3)) . (count($where) > 3 ? ', …' : '');
    }

    $rows = [];
    $deletable = [];
    $size = 0;
    foreach ($files as $fid => $file) {
      $exists = file_exists($file->uri);
      if (!isset($reasons[$fid])) {
        $deletable[] = $fid;
        $size += $exists ? (int) $file->filesize : 0;
      }
      $rows[] = [
        $fid,
        $file->uri,
        $exists ? $this->formatSize((int) $file->filesize) : 'missing',
        date('Y-m-d', (int) $file->created),
        $reasons[$fid] ?? 'can be deleted',
      ];
    }
    $this->io()->table(['fid', 'URI', 'size', 'created', 'result'], $rows);
    $this->io()->writeln(sprintf(
      'Unused files: %d, can be deleted: %d (%s on disk), kept: %d.',
      count($files),
      count($deletable),
      $this->formatSize($size),
      count($files) - count($deletable),
    ));

    if (!$options['delete'] || !$deletable) {
      return;
    }
    if (!$this->io()->confirm(sprintf('Delete %d files?', count($deletable)), FALSE)) {
      $this->io()->writeln('Nothing deleted.');
      return;
    }
    $storage = $this->entityTypeManager->getStorage('file');
    foreach (array_chunk($deletable, self::CHUNK_SIZE) as $chunk) {
      $storage->delete($storage->loadMultiple($chunk));
      $storage->resetCache($chunk);
    }
    $this->io()->success(sprintf('Deleted %d files.', count($deletable)));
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
      $table = substr($column->TABLE_NAME, strlen($prefix));
      if ($prefix !== '' && !str_starts_with($column->TABLE_NAME, $prefix)) {
        continue;
      }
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
            $conditions[] = "`{$column->COLUMN_NAME}` LIKE :n$i";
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

  /**
   * Formats a size in bytes for humans.
   */
  protected function formatSize(int $bytes): string {
    return $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : round($bytes / 1024) . ' KB';
  }

}
