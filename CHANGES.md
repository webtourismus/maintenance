# CHANGES

##### 2026-12-18 1.3.34

- Forms are validated on the server only, as Drupal 12 does by default
  (setting "enable_html5_validation" is removed in Drupal 13). Errors are
  shown at the fields.
  - "robo settings:migrate" (also run by "robo update" on dev and prod) adds
    $settings['enable_html5_validation'] = FALSE to settings.php, or changes
    an explicit TRUE.
  - "robo update" installs the core module inline_form_errors and adds
    styles for ".form-item--error" and ".form-item--error-message" to the
    frontend theme's base.default.css, unless it has them already.
- FIX: The starterkit's layout template rendered all regions twice, once to
  bubble cache metadata and once for the output. A webform in a layout was
  built and validated twice (duplicate error summary), every layout cost
  twice the rendering time. "robo update" replaces the line if the template
  still contains it unchanged, otherwise it prints a warning. Cache metadata
  and attachments are unchanged.

##### 2026-12-18 1.3.33

- RoboFile "update": updates packages with "composer update" instead of
  deleting composer.lock first. If composer fails, composer.json,
  composer.lock, composer.phar, patches and scaffold files are restored from
  git and the previous packages are reinstalled.
- RoboFile "update": also syncs "config.allow-plugins" and composer.phar from
  the starterkit. Uses yes/no confirmations, tolerates missing sections in
  COMPOSER.REMOVE.json and writes composer.json with unescaped Unicode and a
  final newline.
- RoboFile "pull": if the deployment fails after "git pull", the site
  directory is hardened again and a clear message says that the site is still
  in maintenance mode. If "git pull" itself fails, maintenance mode is ended.
  The website check after pulling on prod follows redirects and has timeouts.
- RoboFile "golive": all steps on prod can run again after a failure (clone
  only without .git, github.com host key only once), PATH gets the absolute
  vendor/bin directory instead of "./vendor/bin", and the crontab line for
  Drupal's cron is printed unless it already exists.
- RoboFile: one helper for ssh commands to prod. "robo list" and "robo help"
  also work outside the dev and prod servers. Small fixes in messages,
  patterns and typos.

##### 2026-12-16 1.3.32

- FIX: Pagebuilder lists (view "pagebuilder") filtered on "Default translation
  = Yes" and rendered rows in the interface language. The status filter only
  checked the original, so unpublished translations were listed, and nodes
  without translation were listed with their original text. A post update
  replaces the filter with "Translation language = Content language selected
  for page" and renders each row in its own translation. Exposed or changed
  filters are left alone. Run "drush cex" afterwards.

##### 2026-12-16 1.3.31

- FIX: Modules that Drupal installed during "drush updb" or a config import
  were sometimes not fully installed (seen with Drupal 11.5): the status report
  said "The entity type Key / Key Configuration Override / Cookie consent
  service needs to be installed", or file_mdm.settings and the image formats
  of imagemagick.settings were missing, so all image styles returned HTTP 500.
  - Post update: installs all missing config entity types and completes the
    default configuration of file_mdm, imagemagick, key, cookie_consent and
    tmgmt_deepl. Run "drush cex" afterwards, otherwise the next import removes
    the configuration again.
  - hook_modules_installed(): does the same for every module installed from
    now on. During a config import only entity types are installed, the sync
    directory decides about configuration.
  - Missing content entity types are only logged (they need a database
    update), existing configuration values are never changed.

##### 2026-12-11 1.3.30

- CHANGE: Unused files: file usage records of deleted entities no longer
  count. Drupal removes the usage of a deleted node only for the files of its
  current revision, so files replaced in older revisions (e.g. PDFs updated by
  an import) stayed "in use" forever. The list shows them as "can be deleted
  (usage of deleted node 123)". The database path search still applies.
  Same change in scripts/orphan-files-legacy.php.

##### 2026-12-10 1.3.29

- FIX: Unused files search failed with "Illegal mix of collations" if a file
  name contained non-ASCII characters (e.g. umlauts), so the daily cron and
  "drush maintenance:orphan-files" aborted. Columns are compared as utf8mb4.
- NEW: scripts/orphan-files-legacy.php, the same check as a single file for
  old projects without this module (Drupal 9, PHP 7.4), run with
  "drush php:script".

##### 2026-12-10 1.3.28

- NEW: Cron deletes unused files once a day (hook_cron, ultimate_cron job
  "maintenance_cron", can be disabled per site), e.g. the old file after the
  file of a "download_" media item was replaced. Files changed less than a
  day ago are kept, as well as files referenced by path and the media type
  icons. Each deleted file is logged (channel "maintenance").
- "drush maintenance:orphan-files": new option "--min-age" (days), deleted
  files are logged, the list shows the change date. The logic moved to the
  service "maintenance.orphan_files".

##### 2026-12-10 1.3.27

- NEW: "drush maintenance:orphan-files" (alias "orphan-files") lists
  permanent files without any file usage, e.g. files of deleted media items.
  With "--delete" it deletes them through Drupal's API (image style
  derivatives and crops included), after a confirmation. Files are always
  kept if their path is found anywhere in the database (also URL encoded,
  e.g. embedded by URL in text or configuration) and the media type icons
  (no-thumbnail.png etc.) are never deleted.

##### 2026-12-09 1.3.26

- "robo pull" makes web/sites/default writable before "git pull" and
  "composer install", and restores Drupal's permission hardening afterwards
  if ENV is "prod" (directory 555, settings.php 444; "files" is not touched).
  Without this, git cannot replace default.settings.php or
  default.services.yml in a hardened site directory.
- settings.php migration: "skip_permissions_hardening" is only TRUE outside
  of prod (webtourismus/drupal-starterkit 1.10.74).

##### 2026-12-03 1.3.25

- NEW: Post update switches the image toolkit from GD to ImageMagick
  (drupal/imagemagick from webtourismus/drupal-metapackage 1.7.11). GD saves
  WebP always with quality 80 and blurs colored text. Settings: quality 85,
  binaries in /usr/bin/, "-define webp:use-sharp-yuv=true -strip" (clean
  colored edges, no EXIF/GPS data in derivatives), colorspace sRGB. GD
  fallback quality is 85 too. All image styles are flushed.
- "robo update" and "robo golive" abort if /usr/bin/convert with WebP support
  is missing on the prod server.

##### 2026-12-02 1.3.24

- BUGFIX: "robo prod:composer-auth" failed on servers with an older curl that
  cannot read its config from stdin, or that print PHP deprecations to stdout.
  The token check now uses a private temporary file and composer runs with
  PHP notices turned off.

##### 2026-12-02 1.3.23

- NEW: "robo prod:composer-auth [--force]" gives composer on the prod server
  read access to private webtourismus packages (webtourismus/fa6). The token
  comes from FA6_GITHUB_TOKEN in the .env of the dev server, is sent via
  stdin and stored in the global composer config of the prod account. An
  existing token is kept unless "--force" is given. Afterwards the command
  checks that the token can read the fa6 repo.
- "robo update" and "robo golive" run this step before composer runs on prod.

##### 2026-11-24 1.3.22

- BUGFIX: The imprint, privacy and accessibility pages use Pathauto ("Generate
  automatic URL alias"). Previously Pathauto was disabled for them, so TMGMT
  translated the URL alias as text and machine translation created aliases
  like "/privacy policy" (rendered as "/privacy%20policy"). Now Pathauto
  creates the alias from the translated title, e.g. "/privacy-policy".
  - "drush maintenance:create-default-content" creates these pages with
    Pathauto enabled (German aliases unchanged).
  - Post update enables Pathauto on existing sites if the alias in the
    original language stays the same, and regenerates the aliases of
    translations. With the redirect module, the old alias redirects to the
    new one.

##### 2026-11-24 1.3.21

- FEATURE: "robo update" syncs `composer-exit-on-patch-failure` from the
  starterkit, so a failing patch stops the install instead of silently
  installing the unpatched package.

##### 2026-11-12 1.3.20

- FEATURE: Post update replaces "Mrs." with "Ms." in the English "title"
  (salutation) webform options. "Mrs." implies a married woman. Customized
  labels are kept.

##### 2026-11-12 1.3.19

- FEATURE: Post update adds the gender-neutral options "Divers" and
  "Keine Anrede" to the "title" (Anrede) webform options and to their existing
  translations (en, fr, it; other languages get the English labels). Existing
  options are kept. Runs with "drush updatedb", e.g. during "robo update".

##### 2026-11-11 1.3.18

- BUGFIX: "robo golive" removes the hardcoded `$databases` block that
  "drush site:install" appends to settings.php before the file is copied to
  prod. Previously prod could connect with the dev database credentials
  instead of the ones from .env. "robo kickoff:install-drupal" uses the same
  cleanup, which no longer depends on the order of the keys in the block.
  Aborts if DB_NAME or DB_USER is missing in .env.

##### 2026-11-05 1.3.17

- BUGFIX: "drush maintenance:create-default-content" links the front page popup block to its
  block content again (misplaced parenthesis in the `strpos()` check).

##### 2026-11-03 1.3.16

- FEATURE: "robo settings:migrate" adds `error_reporting(E_ALL & ~E_DEPRECATED
  & ~E_USER_DEPRECATED)` to an existing project's settings.php, so PHP
  deprecation notices no longer fill the watchdog table. Real errors and
  warnings are still logged. Runs with "robo pull" and "robo update".

##### 2026-11-02 1.3.15

- BUGFIX: Version in maintenance.info.yml matches the release.

##### 2026-10-28 1.3.14

- FEATURE: New command "robo settings:migrate": replaces outdated code in an
  existing project's settings.php (deprecated assert_options(), ENV default)
  and sets ENV="dev" in .env on the dev server. Run by "robo pull" and
  "robo update", and on prod after the forward sync of "robo update".
- FEATURE: "robo update" also syncs the composer scripts from the starterkit,
  e.g. the htaccess patch command.

##### 2026-10-28 1.3.13

- FEATURE: "robo kickoff:init-dev" writes ENV="dev" to the project's .env, so
  stage systems run in dev mode. Without ENV, settings.php of
  webtourismus/drupal-starterkit falls back to "prod" outside of DDEV.

##### 2025-06-11 1.3.7

- BUGFIX: Fixed robo file developer settings.
- BUGFIX: Fixed robo file db sync.
