<?php

declare(strict_types=1);

use Drupal\Core\Serialization\Yaml;

/**
 * Adds gender-neutral options to the salutation list of webforms.
 *
 * Adds "Divers" and "Keine Anrede" to the "title" webform options and to their
 * existing translations. Options a site already has are kept.
 */
function maintenance_post_update_webform_title_neutral_options(): string {
  $name = 'webform.webform_options.title';
  $config = \Drupal::configFactory()->getEditable($name);
  if ($config->isNew() || !is_string($config->get('options'))) {
    return 'No "title" webform options found.';
  }

  $labels = [
    'de' => ['d' => 'Divers', 'x' => 'Keine Anrede'],
    'en' => ['d' => 'Diverse', 'x' => 'No salutation'],
    'fr' => ['d' => 'Divers', 'x' => 'Sans civilité'],
    'it' => ['d' => 'Diverso', 'x' => 'Nessun appellativo'],
  ];
  $addOptions = static function (string $yaml, array $new): ?string {
    $options = Yaml::decode($yaml);
    if (!is_array($options)) {
      return NULL;
    }
    $changed = FALSE;
    foreach ($new as $key => $label) {
      if (!array_key_exists($key, $options) && !in_array($label, $options, TRUE)) {
        $options[$key] = $label;
        $changed = TRUE;
      }
    }
    return $changed ? rtrim(Yaml::encode($options)) : NULL;
  };

  $updated = [];
  $sourceLangcode = $config->get('langcode') ?: 'de';
  $options = $addOptions($config->get('options'), $labels[$sourceLangcode] ?? $labels['en']);
  if ($options !== NULL) {
    $config->set('options', $options)->save();
    $updated[] = $sourceLangcode;
  }

  $languageManager = \Drupal::languageManager();
  if (method_exists($languageManager, 'getLanguageConfigOverride')) {
    foreach (array_keys($languageManager->getLanguages()) as $langcode) {
      if ($langcode === $sourceLangcode) {
        continue;
      }
      $override = $languageManager->getLanguageConfigOverride($langcode, $name);
      if ($override->isNew() || !is_string($override->get('options'))) {
        continue;
      }
      $options = $addOptions($override->get('options'), $labels[$langcode] ?? $labels['en']);
      if ($options !== NULL) {
        $override->set('options', $options)->save();
        $updated[] = $langcode;
      }
    }
  }

  return $updated
    ? 'Added gender-neutral salutation options (' . implode(', ', $updated) . ').'
    : 'Gender-neutral salutation options already present.';
}

/**
 * Uses "Ms." instead of "Mrs." in the English salutation list of webforms.
 *
 * "Mrs." implies a married woman. Only an unchanged "Mrs." is replaced.
 */
function maintenance_post_update_webform_title_ms(): string {
  $name = 'webform.webform_options.title';
  $languageManager = \Drupal::languageManager();
  $configs = [];
  $source = \Drupal::configFactory()->getEditable($name);
  if (!$source->isNew() && ($source->get('langcode') ?? '') === 'en') {
    $configs[] = $source;
  }
  if (method_exists($languageManager, 'getLanguageConfigOverride') && $languageManager->getLanguage('en')) {
    $override = $languageManager->getLanguageConfigOverride('en', $name);
    if (!$override->isNew()) {
      $configs[] = $override;
    }
  }

  foreach ($configs as $config) {
    $options = is_string($config->get('options')) ? Yaml::decode($config->get('options')) : NULL;
    if (!is_array($options)) {
      continue;
    }
    $key = array_search('Mrs.', $options, TRUE);
    if ($key === FALSE) {
      continue;
    }
    $options[$key] = 'Ms.';
    $config->set('options', rtrim(Yaml::encode($options)))->save();
    return 'Replaced "Mrs." with "Ms." in the English salutation list.';
  }
  return 'No English "Mrs." salutation found.';
}

/**
 * Enables Pathauto for the imprint, privacy and accessibility pages.
 *
 * With Pathauto disabled, TMGMT sends the URL alias to the translator, which
 * creates aliases like "/privacy policy" (rendered as "/privacy%20policy").
 * With Pathauto enabled, TMGMT skips the alias and Pathauto creates it from the
 * translated title, e.g. "/privacy-policy".
 *
 * A page is only switched if Pathauto creates the same alias as the current one
 * in its original language, so existing URLs do not change. Aliases of
 * translations are regenerated; with the redirect module ("auto_redirect"), the
 * old alias redirects to the new one.
 */
function maintenance_post_update_legal_pages_pathauto(): string {
  if (!\Drupal::moduleHandler()->moduleExists('pathauto') || !\Drupal::hasService('ebr.service')) {
    return 'Pathauto or ebr not available.';
  }
  /** @var \Drupal\pathauto\PathautoGeneratorInterface $generator */
  $generator = \Drupal::service('pathauto.generator');
  $aliasManager = \Drupal::service('path_alias.manager');
  $state = \Drupal::keyValue('pathauto_state.node');

  $messages = [];
  foreach (['imprint', 'privacy', 'accessibility'] as $internalId) {
    $node = \Drupal::service('ebr.service')->getEntity('node', $internalId);
    if (!$node instanceof \Drupal\node\NodeInterface) {
      continue;
    }
    if ((int) $state->get($node->id()) === \Drupal\pathauto\PathautoState::CREATE) {
      $messages[] = "{$internalId}: already enabled";
      continue;
    }
    $original = $node->getUntranslated();
    $path = '/node/' . $node->id();
    $current = $aliasManager->getAliasByPath($path, $original->language()->getId());
    $generated = $generator->createEntityAlias($original, 'return');
    if ($generated === NULL || $generated !== $current) {
      $messages[] = "{$internalId}: kept, {$current} would change to " . ($generated ?? 'no alias');
      continue;
    }

    $state->set($node->id(), \Drupal\pathauto\PathautoState::CREATE);
    $translations = [];
    foreach (array_keys($node->getTranslationLanguages(FALSE)) as $langcode) {
      $translation = $node->getTranslation($langcode);
      $before = $aliasManager->getAliasByPath($path, $langcode);
      $generator->updateEntityAlias($translation, 'bulkupdate', ['force' => TRUE]);
      $aliasManager->cacheClear($path);
      $after = $aliasManager->getAliasByPath($path, $langcode);
      $translations[] = $before === $after ? "{$langcode} {$after}" : "{$langcode} {$before} => {$after}";
    }
    $messages[] = "{$internalId}: enabled" . ($translations ? ' (' . implode(', ', $translations) . ')' : '');
  }

  return $messages ? 'Pathauto for legal pages: ' . implode('; ', $messages) . '.' : 'No legal pages found.';
}

/**
 * Switches the image toolkit from GD to ImageMagick.
 *
 * GD saves WebP always with quality 80 and halves the color resolution, which
 * blurs colored text in images. ImageMagick uses the quality setting for all
 * formats, "webp:use-sharp-yuv" keeps colored edges clean and "-strip" removes
 * EXIF data like GPS positions (GD drops them anyway). All image derivatives
 * are flushed and regenerated on the next request.
 *
 * The module drupal/imagemagick comes with webtourismus/drupal-metapackage
 * 1.7.11. "robo update" checks that the ImageMagick binaries exist on prod.
 */
function maintenance_post_update_imagemagick_toolkit(): string {
  if (!\Drupal::service('extension.list.module')->exists('imagemagick')) {
    throw new \RuntimeException('Module imagemagick is missing. Update webtourismus/drupal-metapackage to 1.7.11 or newer, then run the updates again.');
  }
  if (!\Drupal::moduleHandler()->moduleExists('imagemagick')) {
    \Drupal::service('module_installer')->install(['imagemagick']);
  }

  $configFactory = \Drupal::configFactory();
  $configFactory->getEditable('imagemagick.settings')
    ->set('quality', 85)
    ->set('binaries', 'imagemagick')
    ->set('imagemagick_version', 'v6')
    ->set('path_to_binaries', '/usr/bin/')
    ->set('prepend', '-define webp:use-sharp-yuv=true -strip')
    ->set('advanced.colorspace', 'sRGB')
    ->save();
  // GD stays the fallback toolkit, use the same quality.
  $configFactory->getEditable('system.image.gd')->set('jpeg_quality', 85)->save();
  $configFactory->getEditable('system.image')->set('toolkit', 'imagemagick')->save();

  $styles = \Drupal::entityTypeManager()->getStorage('image_style')->loadMultiple();
  foreach ($styles as $style) {
    $style->flush();
  }

  return 'Image toolkit switched to ImageMagick (quality 85), ' . count($styles) . ' image styles flushed.';
}

/**
 * Completes module installations that Drupal left unfinished.
 *
 * After "robo update" to Drupal 11.5 some sites had modules that were enabled
 * by an update hook or a config import, but not fully installed: the status
 * report said "The entity type Key / Key Configuration Override / Cookie
 * consent service needs to be installed", and file_mdm.settings or the
 * image_formats of imagemagick.settings were missing, so no image derivatives
 * could be created (HTTP 500 for all image styles).
 *
 * Installs all missing config entity types and completes the default
 * configuration of the modules known to be affected. Export the configuration
 * afterwards ("drush cex"), otherwise the next import removes it again.
 */
function maintenance_post_update_complete_module_installs(): string {
  $types = \Drupal\maintenance\InstallRepair::installMissingConfigEntityTypes();
  $config = \Drupal\maintenance\InstallRepair::completeSimpleConfig(['file_mdm', 'imagemagick', 'key', 'cookie_consent', 'tmgmt_deepl']);
  return sprintf('Entity types installed: %s. Configuration completed: %s.',
    $types ? implode(', ', $types) : 'none',
    $config ? implode('; ', $config) : 'none');
}

/**
 * Pagebuilder lists: filter by the language of the page.
 *
 * The node lists of the "pagebuilder" view filtered on "Default translation =
 * Yes" and rendered in the interface language. So the status filter only
 * checked the original: an unpublished translation was still listed, and a
 * node without translation was listed with its original text.
 *
 * Replaces that filter with "Translation language = Content language selected
 * for page" and renders each row in its own translation. Exposed or changed
 * filters stay as they are. Run "drush cex" afterwards.
 */
function maintenance_post_update_pagebuilder_language_filter(): string {
  $view = \Drupal\views\Entity\View::load('pagebuilder');
  if (!$view || $view->get('base_table') !== 'node_field_data') {
    return 'No pagebuilder view for nodes, nothing to do.';
  }
  $changed = [];
  foreach (array_keys($view->get('display')) as $displayId) {
    $display = &$view->getDisplay($displayId);
    $options = &$display['display_options'];
    $filter = $options['filters']['default_langcode'] ?? NULL;
    if (!$filter
      || ($filter['table'] ?? '') !== 'node_field_data'
      || ($filter['relationship'] ?? 'none') !== 'none'
      || !empty($filter['exposed'])
      || (string) ($filter['value'] ?? '') !== '1'
      || ($filter['operator'] ?? '=') !== '='
      || isset($options['filters']['langcode'])) {
      continue;
    }
    $langcode = [
      'id' => 'langcode',
      'table' => 'node_field_data',
      'field' => 'langcode',
      'entity_type' => 'node',
      'entity_field' => 'langcode',
      'plugin_id' => 'language',
      'operator' => 'in',
      'value' => ['***LANGUAGE_language_content***' => '***LANGUAGE_language_content***'],
      'exposed' => FALSE,
    ] + $filter;
    $langcode['expose'] = ($filter['expose'] ?? []) + ['reduce' => FALSE];
    // Keep the position of the replaced filter.
    $filters = [];
    foreach ($options['filters'] as $key => $value) {
      if ($key === 'default_langcode') {
        $filters['langcode'] = $langcode;
      }
      else {
        $filters[$key] = $value;
      }
    }
    $options['filters'] = $filters;
    if (($options['rendering_language'] ?? '') === '***LANGUAGE_language_interface***') {
      $options['rendering_language'] = '***LANGUAGE_entity_translation***';
    }
    $changed[] = $displayId;
    unset($display, $options);
  }
  if (!$changed) {
    return 'Pagebuilder view already filters by page language.';
  }
  $view->save();
  return 'Pagebuilder view filters by page language: ' . implode(', ', $changed) . '.';
}
