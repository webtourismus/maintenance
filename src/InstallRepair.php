<?php

declare(strict_types=1);

namespace Drupal\maintenance;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Config\Entity\ConfigEntityTypeInterface;
use Drupal\Core\Config\FileStorage;
use Drupal\Core\Config\InstallStorage;

/**
 * Completes module installations that Drupal left unfinished.
 *
 * Seen after "drush updb" and "drush deploy" on Drupal 11.5: a module that an
 * update hook or a config import installed was enabled, but Drupal did not
 * record its entity types (status report: "The entity type X needs to be
 * installed") or did not create its default configuration (e.g. the
 * file_mdm.settings of file_mdm, so ImageMagick could not create image
 * derivatives).
 *
 * Only config entity types are installed here: they have no database tables,
 * installing them just records the definition. Missing content entity types
 * are logged, they need a database update written for them.
 */
class InstallRepair {

  /**
   * Installs the config entity types that Drupal reports as missing.
   *
   * @param string[]|null $modules
   *   Only entity types provided by these modules, NULL for all modules.
   *
   * @return string[]
   *   IDs of the installed entity types.
   */
  public static function installMissingConfigEntityTypes(?array $modules = NULL): array {
    $updateManager = \Drupal::entityDefinitionUpdateManager();
    $entityTypeManager = \Drupal::entityTypeManager();
    $installed = [];
    foreach ($updateManager->getChangeList() as $entityTypeId => $changes) {
      if (($changes['entity_type'] ?? NULL) !== $updateManager::DEFINITION_CREATED) {
        continue;
      }
      $entityType = $entityTypeManager->getDefinition($entityTypeId, FALSE);
      if (!$entityType || ($modules !== NULL && !in_array($entityType->getProvider(), $modules, TRUE))) {
        continue;
      }
      if (!$entityType instanceof ConfigEntityTypeInterface) {
        \Drupal::logger('maintenance')->warning('The content entity type @type of module @module is not installed. It needs a database update.', [
          '@type' => $entityTypeId,
          '@module' => $entityType->getProvider(),
        ]);
        continue;
      }
      $updateManager->installEntityType($entityType);
      $installed[] = $entityTypeId;
    }
    if ($installed) {
      \Drupal::logger('maintenance')->notice('Installed missing entity types: @types.', ['@types' => implode(', ', $installed)]);
    }
    return $installed;
  }

  /**
   * Completes simple configuration from the modules' config/install.
   *
   * Creates simple configuration (settings) that is missing, and adds the
   * top-level keys that are missing in existing configuration (e.g. the
   * image_formats of imagemagick.settings, if an update hook saved only some
   * values). Existing values are never changed. Config entities are not
   * created: a missing config entity may have been deleted on purpose.
   *
   * @param string[]|null $modules
   *   Only these modules, NULL for all enabled modules.
   *
   * @return string[]
   *   Names of the created or completed configuration objects.
   */
  public static function completeSimpleConfig(?array $modules = NULL): array {
    $moduleHandler = \Drupal::moduleHandler();
    $configManager = \Drupal::service('config.manager');
    $configFactory = \Drupal::configFactory();
    $modules ??= array_keys($moduleHandler->getModuleList());
    $changed = [];
    foreach ($modules as $module) {
      if (!$moduleHandler->moduleExists($module)) {
        continue;
      }
      $installStorage = new FileStorage($moduleHandler->getModule($module)->getPath() . '/' . InstallStorage::CONFIG_INSTALL_DIRECTORY);
      foreach ($installStorage->listAll($module . '.') as $name) {
        if ($configManager->getEntityTypeIdByName($name) !== NULL) {
          continue;
        }
        $default = $installStorage->read($name);
        if (!is_array($default)) {
          continue;
        }
        unset($default['_core']);
        $config = $configFactory->getEditable($name);
        if ($config->isNew()) {
          // Same hash as the config installer adds.
          $default = ['_core' => ['default_config_hash' => Crypt::hashBase64(serialize($default))]] + $default;
          $config->setData($default)->save(TRUE);
          $changed[] = $name;
          continue;
        }
        $raw = $config->getRawData();
        $missing = array_diff_key($default, $raw);
        if ($missing) {
          // Keep the order of the default configuration, so an export shows
          // only the added keys.
          $data = isset($raw['_core']) ? ['_core' => $raw['_core']] : [];
          foreach ($default as $key => $value) {
            $data[$key] = array_key_exists($key, $raw) ? $raw[$key] : $value;
          }
          $config->setData($data + $raw)->save(TRUE);
          $changed[] = $name . ' (' . implode(', ', array_keys($missing)) . ')';
        }
      }
    }
    if ($changed) {
      \Drupal::logger('maintenance')->notice('Completed default configuration: @names.', ['@names' => implode('; ', $changed)]);
    }
    return $changed;
  }

}
