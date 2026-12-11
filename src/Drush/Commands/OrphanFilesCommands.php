<?php

namespace Drupal\maintenance\Drush\Commands;

use Drupal\maintenance\OrphanFiles;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Drush command to list and delete unused files, see OrphanFiles.
 */
final class OrphanFilesCommands extends DrushCommands {

  public function __construct(
    protected OrphanFiles $orphanFiles,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('maintenance.orphan_files'),
    );
  }

  /**
   * Lists (or deletes) permanent files without any usage.
   *
   * A file is only deleted if it has no file usage record (records of deleted
   * entities do not count), its path is not found anywhere in the database
   * and it is not one of the media type icons.
   * Deleting uses Drupal's API, so image style derivatives and crops are
   * removed as well. Each deleted file is logged. Cron does the same once a
   * day with --min-age=1.
   */
  #[CLI\Command(name: 'maintenance:orphan-files', aliases: ['orphan-files'])]
  #[CLI\Option(name: 'delete', description: 'Delete the files which are safe to delete (asks for confirmation, use -y to skip).')]
  #[CLI\Option(name: 'min-age', description: 'Keep files changed less than this many days ago.')]
  #[CLI\Usage(name: 'maintenance:orphan-files', description: 'List unused files and whether they can be deleted.')]
  #[CLI\Usage(name: 'maintenance:orphan-files --delete', description: 'Delete unused files which are not referenced by path anywhere.')]
  public function orphanFiles(array $options = ['delete' => FALSE, 'min-age' => 0]) {
    $files = $this->orphanFiles->find((int) $options['min-age']);
    if (!$files) {
      $this->io()->success('No unused files found.');
      return;
    }

    $rows = [];
    $deletable = [];
    $size = 0;
    foreach ($files as $fid => $file) {
      if ($file->reason === NULL) {
        $deletable[] = $fid;
        $size += $file->exists ? (int) $file->filesize : 0;
      }
      $rows[] = [
        $fid,
        $file->uri,
        $file->exists ? $this->formatSize((int) $file->filesize) : 'missing',
        date('Y-m-d', (int) $file->changed),
        ($file->reason ?? 'can be deleted') . ($file->stale_usage ? ' (usage of deleted ' . implode(', ', array_slice($file->stale_usage, 0, 3)) . (count($file->stale_usage) > 3 ? ', …' : '') . ')' : ''),
      ];
    }
    $this->io()->table(['fid', 'URI', 'size', 'changed', 'result'], $rows);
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
    $this->io()->success(sprintf('Deleted %d files.', $this->orphanFiles->delete($deletable)));
  }

  /**
   * Formats a size in bytes for humans.
   */
  protected function formatSize(int $bytes): string {
    return $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : round($bytes / 1024) . ' KB';
  }

}
