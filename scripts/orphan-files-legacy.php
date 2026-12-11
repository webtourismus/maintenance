<?php

/**
 * @file
 * Lists or deletes unused files, for old projects without webtourismus/maintenance.
 *
 * Same rules as "drush maintenance:orphan-files" (maintenance >= 1.3.30), but a
 * single file that runs with Drupal 9 and PHP 7.4:
 *
 *   drush php:script /path/to/orphan-files-legacy.php                  list only
 *   drush php:script /path/to/orphan-files-legacy.php -- --min-age=1   list, keep files changed < 1 day ago
 *   drush php:script /path/to/orphan-files-legacy.php -- --delete      delete the files listed as "can be deleted"
 *
 * Copy this file outside of the project (e.g. the home directory) and run it
 * there. "--delete" does not ask for confirmation: always list first.
 *
 * A permanent file is deleted only if it has no file usage record (records of
 * deleted entities, e.g. nodes removed by an import, do not count), it is not
 * a media type icon (media-icons/) and its path is not found anywhere in the
 * database (also URL encoded, e.g. embedded by URL in text or config).
 * Deleting uses Drupal's API, so image style derivatives and crops are
 * removed as well. Each deleted file is logged (channel "maintenance").
 */

$options = ['delete' => FALSE, 'min-age' => 0];
foreach ($extra ?? [] as $arg) {
  if ($arg === '--delete') {
    $options['delete'] = TRUE;
  }
  elseif (preg_match('/^--min-age=(\d+)$/', $arg, $m)) {
    $options['min-age'] = (int) $m[1];
  }
  else {
    echo "Unknown argument: $arg\n";
    return;
  }
}

$db = \Drupal::database();
$skipTablePrefixes = [
  'batch', 'cache', 'crop', 'entity_usage', 'file_managed', 'file_usage',
  'flood', 'history', 'key_value_expire', 'locales_', 'queue', 'router',
  'search_', 'semaphore', 'sequences', 'sessions', 'watchdog',
  'webform_submission_log',
];
$chunkSize = 50;
$startsWith = function ($haystack, $needle) {
  return $needle !== '' && strncmp($haystack, $needle, strlen($needle)) === 0;
};
$formatSize = function ($bytes) {
  return $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : round($bytes / 1024) . ' KB';
};

$files = $db->query(
  "SELECT f.fid, f.uri, f.filesize, f.created, f.changed
   FROM {file_managed} f
   LEFT JOIN {file_usage} u ON u.fid = f.fid
   WHERE u.fid IS NULL AND f.status = 1
   ORDER BY f.fid"
)->fetchAllAssoc('fid');
foreach ($files as $file) {
  $file->stale_usage = [];
}

// Usage records of deleted content entities do not count. Records of other
// (or unknown) types always count as a real usage.
$entityTypeManager = \Drupal::entityTypeManager();
$usage = $db->query("SELECT fid, type, id FROM {file_usage} WHERE count > 0")->fetchAll();
$idsByType = [];
foreach ($usage as $row) {
  $idsByType[$row->type][$row->id] = $row->id;
}
$missing = [];
foreach ($idsByType as $type => $ids) {
  $definition = $entityTypeManager->getDefinition($type, FALSE);
  if (!$definition || !$definition->entityClassImplements('\\Drupal\\Core\\Entity\\ContentEntityInterface') || !$definition->getBaseTable() || !$definition->getKey('id')) {
    continue;
  }
  $existing = [];
  foreach (array_chunk($ids, 500) as $chunk) {
    $existing += array_flip($db->select($definition->getBaseTable(), 'e')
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
    $stale[$row->fid][] = $row->type . ' ' . $row->id;
  }
  else {
    $used[$row->fid] = TRUE;
  }
}
$stale = array_diff_key($stale, $used);
foreach (array_chunk(array_keys($stale), $chunkSize) as $chunk) {
  $staleFiles = $db->query(
    "SELECT fid, uri, filesize, created, changed FROM {file_managed}
     WHERE fid IN (:fids[]) AND status = 1",
    [':fids[]' => $chunk]
  )->fetchAllAssoc('fid');
  foreach ($staleFiles as $fid => $file) {
    $file->stale_usage = array_values(array_unique($stale[$fid]));
    $files[$fid] = $file;
  }
}
ksort($files);
if (!$files) {
  echo "No unused files found.\n";
  return;
}

// Media type icons (no-thumbnail.png etc.) are copied once when the media
// module is installed and media items fall back to them: never delete them.
$iconBaseUri = (string) \Drupal::config('media.settings')->get('icon_base_uri');
$iconBaseUri = $iconBaseUri === '' ? '' : rtrim($iconBaseUri, '/') . '/';
$maxChanged = \Drupal::time()->getRequestTime() - $options['min-age'] * 86400;

$needles = [];
foreach ($files as $fid => $file) {
  $file->exists = file_exists($file->uri);
  $file->reason = NULL;
  if ($iconBaseUri !== '' && $startsWith($file->uri, $iconBaseUri)) {
    $file->reason = 'media type icon';
    continue;
  }
  if ($options['min-age'] > 0 && $file->changed > $maxChanged) {
    $file->reason = 'changed less than ' . $options['min-age'] . ' day(s) ago';
    continue;
  }
  // The path below the stream wrapper, e.g. "2024-05/event.pdf", is part of
  // the URI, the URL and the image style URLs.
  $path = preg_replace('#^[a-z0-9]+://#', '', $file->uri);
  $needles[$fid][] = $path;
  $encoded = implode('/', array_map('rawurlencode', explode('/', $path)));
  if ($encoded !== $path) {
    $needles[$fid][] = $encoded;
  }
}

// Search all text columns of the database for the paths.
$connectionOptions = $db->getConnectionOptions();
$prefix = $connectionOptions['prefix'] ?? '';
if (is_array($prefix)) {
  $prefix = $prefix['default'] ?? '';
}
$columns = $db->query(
  "SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE()
   AND DATA_TYPE IN ('char', 'varchar', 'tinytext', 'text', 'mediumtext', 'longtext', 'blob', 'mediumblob', 'longblob')"
)->fetchAll();
$found = [];
foreach ($needles ? $columns : [] as $column) {
  if ($prefix !== '' && !$startsWith($column->TABLE_NAME, $prefix)) {
    continue;
  }
  $table = substr($column->TABLE_NAME, strlen($prefix));
  foreach ($skipTablePrefixes as $skip) {
    if ($startsWith($table, $skip)) {
      continue 2;
    }
  }
  foreach (array_chunk($needles, $chunkSize, TRUE) as $chunk) {
    $conditions = [];
    $args = [];
    $i = 0;
    foreach ($chunk as $strings) {
      foreach ($strings as $string) {
        // CONVERT: ascii columns (machine names) can not be compared with a
        // utf8mb4 string on MySQL ("Illegal mix of collations").
        $conditions[] = "CONVERT(`{$column->COLUMN_NAME}` USING utf8mb4) LIKE :n$i";
        $args[":n$i"] = '%' . $db->escapeLike($string) . '%';
        $i++;
      }
    }
    $values = $db->query(
      "SELECT DISTINCT `{$column->COLUMN_NAME}` FROM {{$table}} WHERE " . implode(' OR ', $conditions),
      $args
    )->fetchCol();
    foreach ($values as $value) {
      foreach ($chunk as $fid => $strings) {
        foreach ($strings as $string) {
          // Case-insensitive like LIKE, so a match is never lost.
          if (stripos((string) $value, $string) !== FALSE) {
            $found[$fid]["$table.{$column->COLUMN_NAME}"] = "$table.{$column->COLUMN_NAME}";
          }
        }
      }
    }
  }
}
foreach ($found as $fid => $where) {
  $where = array_values($where);
  $files[$fid]->reason = 'path found in ' . implode(', ', array_slice($where, 0, 3)) . (count($where) > 3 ? ', ...' : '');
}

$deletable = [];
$size = 0;
foreach ($files as $fid => $file) {
  if ($file->reason === NULL) {
    $deletable[] = $fid;
    $size += $file->exists ? (int) $file->filesize : 0;
  }
  printf("%6d  %-70s %9s  %s  %s\n",
    $fid,
    $file->uri,
    $file->exists ? $formatSize((int) $file->filesize) : 'missing',
    date('Y-m-d', (int) $file->changed),
    ($file->reason ?? 'can be deleted') . ($file->stale_usage ? ' (usage of deleted ' . implode(', ', array_slice($file->stale_usage, 0, 3)) . (count($file->stale_usage) > 3 ? ', ...' : '') . ')' : '')
  );
}
printf("Unused files: %d, can be deleted: %d (%s on disk), kept: %d.\n",
  count($files), count($deletable), $formatSize($size), count($files) - count($deletable));

if (!$options['delete'] || !$deletable) {
  return;
}
$storage = \Drupal::entityTypeManager()->getStorage('file');
$logger = \Drupal::logger('maintenance');
$count = 0;
foreach (array_chunk($deletable, $chunkSize) as $chunk) {
  $entities = $storage->loadMultiple($chunk);
  foreach ($entities as $entity) {
    $logger->info('Deleted unused file %uri (fid @fid).', ['%uri' => $entity->getFileUri(), '@fid' => $entity->id()]);
  }
  $storage->delete($entities);
  $storage->resetCache($chunk);
  $count += count($entities);
}
echo "Deleted $count files.\n";
