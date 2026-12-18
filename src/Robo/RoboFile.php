<?php

declare(strict_types=1);

use Robo\Tasks;
use Robo\Symfony\ConsoleIO;
use Robo\Exception\AbortTasksException;
use Robo\Exception\TaskExitException;
use Composer\InstalledVersions;
use Composer\Semver\VersionParser;
use Composer\Semver\Comparator;

/**
 * Robo commands for projects based on webtourismus/drupal-starterkit.
 *
 * Every command checks its environment itself (ensureDevDir(),
 * ensureProdDir() or ensureProjectDir()), so "robo list" and "robo help" also
 * work outside of the dev and prod servers, e.g. in DDEV.
 */
class RoboFile extends Tasks
{

  /**
   * List of possible hostnames for dev environments.
   */
  public const DEV_HOSTNAMES = [
    'dedi3828.your-server.de',
  ];

  /**
   * List of possible hostnames for prod environments.
   */
  public const PROD_HOSTNAMES = [
    'dedi103.your-server.de',
    'dedi1661.your-server.de',
    'www659.your-server.de',
  ];

  /**
   * The relative/symlinked directory pattern for all projects on the dev environment.
   */
  public const DEV_ENV_DIR_PATTERN_REL = '|^/usr/home/wtdev\d+/public_html/([a-z0-9\-_]+)/?$|';

  /**
   * The absolute directory pattern for all projects on the dev environment.
   */
  public const DEV_ENV_DIR_PATTERN_ABS = '|^/usr/www/users/wtdev\d+/([a-z0-9\-_]+)/?$|';

  /**
   * The relative/symlinked directory pattern for all projects on the prod environment.
   */
  public const PROD_ENV_DIR_PATTERN_REL = '|^/usr/home/([a-z0-9\-_]+)/public_html/?$|';

  /**
   * The absolute directory path pattern for all projects on the prod environment.
   */
  public const PROD_ENV_DIR_PATTERN_ABS = '|^/usr/www/users/([a-z0-9\-_]+)/?$|';

  /**
   * SSH port of the prod servers, same as in the drush alias "@prod".
   */
  public const PROD_SSH_PORT = 222;

  /**
   * Returns true if the script is run inside a project root dir on the dev server.
   */
  protected function isDevDir(): bool {
    if (
      preg_match(self::DEV_ENV_DIR_PATTERN_REL, dirname(__FILE__)) !== 1 &&
      preg_match(self::DEV_ENV_DIR_PATTERN_ABS, dirname(__FILE__)) !== 1
    ) {
      return FALSE;
    }
    if (!in_array(gethostname(), self::DEV_HOSTNAMES)) {
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Ensures the script is run inside a project root dir on the dev server.
   * @throws AbortTasksException
   */
  protected function ensureDevDir() {
    if (!$this->isDevDir()) {
      throw new AbortTasksException('This script must be executed in the root directory of a Drupal project on the dev server.');
    }
  }

  /**
   * Returns true if the script is run inside a project root dir on the prod server.
   */
  protected function isProdDir(): bool {
    if (preg_match(self::PROD_ENV_DIR_PATTERN_REL, dirname(__FILE__)) !== 1 &&
      preg_match(self::PROD_ENV_DIR_PATTERN_ABS, dirname(__FILE__)) !== 1
    ) {
      return FALSE;
    }
    if (!in_array(gethostname(), self::PROD_HOSTNAMES)) {
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Ensures the script is run inside a project root dir on the prod server.
   * @throws AbortTasksException
   */
  protected function ensureProdDir() {
    if (!$this->isProdDir()) {
      throw new AbortTasksException('This script must be executed in the root directory of a Drupal project on the prod server.');
    }
  }

  /**
   * Ensures the script is run inside a webtourismus/drupal-starterkit project dir.
   * @throws AbortTasksException
   */
  protected function ensureProjectDir() {
    if (!$this->isDevDir() && !$this->isProdDir()) {
      throw new AbortTasksException('This script must be executed in the root directory of a webtourismus/drupal-starterkit project.');
    }
  }

  /**
   * Returns the project name (must be same as directory name and git repo name).
   */
  protected function getProjectName() {
    return basename(dirname(__FILE__));
  }

  /**
   * Replaces outdated code in the project's settings.php.
   *
   * The settings.php is created once from the starterkit's scaffold and is not
   * updated by composer, so changes of default.settings.php.append which must
   * reach existing projects are migrated here. Only matches the exact old
   * code, so running it again does nothing.
   */
  protected function migrateSettings(ConsoleIO $io): void {
    $file = './web/sites/default/settings.php';
    if (!is_file($file)) {
      return;
    }
    $settings = file_get_contents($file);
    $migrated = preg_replace(
      [
        // assert_options() is deprecated since PHP 8.3.
        '/^assert_options\(ASSERT_ACTIVE, \$_ENV\[\'ENV\'\] === \'dev\'\);$/m',
        // Default to "dev" in DDEV, to "prod" everywhere else.
        '/^\$_ENV\[\'ENV\'\] = \$_ENV\[\'ENV\'\] \?\? \'prod\';$/m',
        // Permission hardening on prod only.
        '/^ \* Disable permission hardening to avoid deployment problems\n \*\/\n\$settings\[\'skip_permissions_hardening\'\] = TRUE;$/m',
      ],
      [
        "if ((int) ini_get('zend.assertions') !== -1) {\n  ini_set('zend.assertions', \$_ENV['ENV'] === 'dev' ? '1' : '0');\n}",
        "\$_ENV['ENV'] = \$_ENV['ENV'] ?? (getenv('IS_DDEV_PROJECT') === 'true' ? 'dev' : 'prod');",
        " * Disable permission hardening outside of prod.\n *\n * On prod Drupal makes the site directory and settings.php read-only, the\n * \"robo pull\" deployment makes them writable while it runs. Uploads to the\n * \"files\" directory are not affected.\n */\n\$settings['skip_permissions_hardening'] = (\$_ENV['ENV'] !== 'prod');",
      ],
      $settings,
    );
    // Do not log PHP deprecation notices, so they do not fill the watchdog
    // table. Inserted before the block that follows it in the starterkit.
    if ($migrated !== NULL && !str_contains($migrated, 'E_DEPRECATED')) {
      $migrated = preg_replace(
        '/^(\/\*\*\n \* Disable permission hardening)/m',
        "/**\n * Do not log PHP deprecation notices.\n *\n * Drupal's error handler only logs errors enabled in error_reporting(), so\n * deprecations of contrib or older code on newer PHP versions do not fill the\n * watchdog table. Real errors and warnings are still logged.\n */\nerror_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);\n\n\$1",
        $migrated,
        1,
      );
    }
    // Server-side form validation only (default in Drupal 12, the setting is
    // removed in Drupal 13). Inserted before the local overrides, so
    // settings.local.php can still change it.
    if ($migrated !== NULL) {
      $migrated = preg_replace('/^\$settings\[\'enable_html5_validation\'\] = TRUE;$/m', "\$settings['enable_html5_validation'] = FALSE;", $migrated);
    }
    if ($migrated !== NULL && preg_match('/^\$settings\[\'enable_html5_validation\'\]/m', $migrated) !== 1) {
      $migrated = preg_replace(
        '/^(\/\*\*\n \* include local overrides)/m',
        "/**\n * Disable the browser's HTML5 form validation (default in Drupal 12).\n *\n * Forms are validated on the server only, errors are shown inline at the\n * fields (module inline_form_errors). Browser validation bubbles are not\n * accessible and look different in every browser.\n * @see https://www.drupal.org/node/3537128\n */\n\$settings['enable_html5_validation'] = FALSE;\n\n\$1",
        $migrated,
        1,
      );
    }
    if ($migrated === NULL || $migrated === $settings) {
      return;
    }
    // Drupal may have made settings.php read-only.
    $permissions = fileperms($file) & 0777;
    chmod($file, $permissions | 0200);
    file_put_contents($file, $migrated);
    chmod($file, $permissions);
    $io->say('Migrated outdated code in settings.php.');
  }

  /**
   * Updates project files that came from the starterkit once and are not
   * updated by composer (custom module "backend", frontend theme).
   *
   * Only changes exactly known code, so customized files are left alone and
   * running it again does nothing.
   */
  protected function migrateProjectFiles(ConsoleIO $io): void {
    // The layout template rendered all regions twice: once to bubble the
    // cache metadata, then for the output. A webform in a layout was built
    // and validated twice, every layout cost twice the rendering time.
    $file = './web/modules/custom/backend/templates/layout/default.html.twig';
    if (is_file($file)) {
      $old = "{% set dummy_ensure_cache_processing = content|render %}\n";
      $new = "{# Bubbles the cache metadata and attachments of the layout itself. The regions\n   are left out, they are rendered below and would otherwise be built twice\n   (e.g. a webform in a layout would be built and validated twice). #}\n{% set dummy_ensure_cache_processing = content|without(content|children|keys)|render %}\n";
      $twig = file_get_contents($file);
      if (str_contains($twig, $old)) {
        file_put_contents($file, str_replace($old, $new, $twig));
        $io->say('Layout template no longer renders its regions twice.');
      }
      elseif (!str_contains($twig, 'content|without(content|children|keys)|render')) {
        $io->warning("{$file} is customized, check it for \"content|render\" by hand.");
      }
    }

    // Inline form errors (module inline_form_errors), needed since forms are
    // validated on the server only (enable_html5_validation = FALSE).
    $file = './web/themes/custom/frontend/tailwind/base.default.css';
    if (is_file($file)) {
      $css = file_get_contents($file);
      if (!str_contains($css, 'form-item--error')) {
        $css = rtrim($css) . "\n\n" . <<<'CSS'
@layer base {
  /* Server-side validation errors, shown inline by the inline_form_errors module.
     Same colors as error messages, so they are readable on every color scheme. */
  :where(.form-item--error) {
    select,
    textarea,
    input:where(:not([type=radio], [type=checkbox])),
    .chosen-container-multi .chosen-choices,
    .chosen-container-single .chosen-single {
      --input-border-width: 2px;
      --input-border-color: #d93025;
    }
  }

  :where(.form-item--error-message) {
    @apply inline-block mt-[4px] rounded px-2 py-1 text-[12px] font-weight-thick bg-[#f39b9d] text-[#583333];
  }
}

CSS;
        file_put_contents($file, $css);
        $io->say('Added styles for inline form errors to base.default.css.');
      }
    }
    else {
      $io->warning('web/themes/custom/frontend/tailwind/base.default.css not found, add styles for ".form-item--error" and ".form-item--error-message" to the theme by hand.');
    }
  }

  /**
   * Removes hardcoded database credentials from the project's settings.php.
   *
   * "drush site:install" appends a $databases block with the literal
   * credentials of the current environment. It overrides the .env based block,
   * so on prod it would connect with the dev credentials. Only matches the
   * var_export() format ("array (") written by Drupal, never the starterkit's
   * "[" block reading $_ENV.
   */
  protected function removeHardcodedDatabases(ConsoleIO $io): void {
    $file = './web/sites/default/settings.php';
    if (!is_file($file)) {
      return;
    }
    $settings = file_get_contents($file);
    $pattern = '/^\$databases\[\'default\'\]\[\'default\'\]\s*=\s*array\s*\(\n.*?^\);\n?/ms';
    if (preg_match($pattern, $settings) !== 1) {
      return;
    }
    if (empty($_ENV['DB_NAME']) || empty($_ENV['DB_USER'])) {
      throw new AbortTasksException('settings.php contains hardcoded database credentials, but DB_NAME or DB_USER is missing in .env. Add them to .env first.');
    }
    // Drupal may have made settings.php read-only.
    $permissions = fileperms($file) & 0777;
    chmod($file, $permissions | 0200);
    file_put_contents($file, preg_replace($pattern, '', $settings));
    chmod($file, $permissions);
    $io->say('Removed hardcoded $databases block from settings.php.');
  }

  /**
   * Ensures ENV="dev" in the .env file of projects on the dev server.
   *
   * Without ENV, settings.php falls back to "prod" outside of DDEV.
   */
  protected function ensureDevEnv(ConsoleIO $io): void {
    if (!$this->isDevDir() || !is_file('.env') || preg_match('/^ENV="dev"$/m', file_get_contents('.env')) === 1) {
      return;
    }
    $this->taskWriteToFile('.env')
      ->append(TRUE)
      ->regexReplace('/^ENV=.*$/m', 'ENV="dev"')
      ->appendUnlessMatches('/^ENV=/m', "ENV=\"dev\"\n")
      ->run();
    $io->say('Set ENV="dev" in .env.');
  }

  /**
   * Migrates settings.php and .env of an existing project to the starterkit.
   */
  public function settingsMigrate(ConsoleIO $io) {
    $this->ensureProjectDir();
    $this->migrateSettings($io);
    $this->ensureDevEnv($io);
  }

  /**
   * Makes the site directory writable for "git pull" and composer.
   *
   * With permission hardening (prod) Drupal makes web/sites/default read-only
   * whenever it checks its requirements, e.g. on the status report. Git and
   * the composer scaffold (default.settings.php) need to write into it.
   */
  protected function unlockSiteDir(): void {
    $dir = './web/sites/default';
    if (is_dir($dir)) {
      chmod($dir, (fileperms($dir) & 0777) | 0700);
    }
  }

  /**
   * Restores Drupal's permission hardening after a deployment on prod.
   *
   * Same permissions as Drupal sets: no write access to web/sites/default and
   * settings.php. The "files" directory keeps its own permissions.
   */
  protected function hardenSiteDir(): void {
    if (($_ENV['ENV'] ?? '') !== 'prod') {
      return;
    }
    foreach (['./web/sites/default', './web/sites/default/settings.php'] as $path) {
      if (file_exists($path)) {
        chmod($path, fileperms($path) & 0555);
      }
    }
  }

  /**
   * Builds an ssh command line that runs a shell command on the prod account.
   *
   * The command is escaped once for the local shell; on the server it runs
   * in the project root (~/public_html), like "drush @prod site:ssh". Use it
   * instead of "drush @prod site:ssh" for commands with quotes or variables.
   */
  protected function prodSshCommand(string $sshHost, string $sshUser, string $remoteCommand, bool $inProjectRoot = TRUE): string {
    if ($inProjectRoot) {
      $remoteCommand = 'cd ~/public_html && ' . $remoteCommand;
    }
    return sprintf(
      'ssh -p %d -o BatchMode=yes %s %s',
      self::PROD_SSH_PORT,
      escapeshellarg("{$sshUser}@{$sshHost}"),
      escapeshellarg($remoteCommand),
    );
  }

  /**
   * Returns true if the current project has a prod environment configuration.
   */
  protected function hasProdEnv() {
    $envFile = file_get_contents('.env');
    if (str_contains($envFile, 'PROD_SSH_HOST') && str_contains($envFile, 'PROD_SSH_USER')) {
      return TRUE;
    }
    return FALSE;
  }

  /**
   * Gives composer on the prod server read access to private webtourismus
   * packages (Font Awesome Pro in webtourismus/fa6).
   *
   * The token FA6_GITHUB_TOKEN comes from the .env of the dev server. It is
   * sent via stdin, so it never shows up in a command line, and is stored in
   * the global composer config of the prod account, not in the project.
   */
  public function prodComposerAuth(ConsoleIO $io, array $opts = ['force' => FALSE]) {
    $this->ensureDevDir();
    if (!$this->hasProdEnv()) {
      throw new AbortTasksException('No prod environment configured for this project.');
    }
    $this->ensureProdComposerAuth($io, $_ENV['PROD_SSH_HOST'], $_ENV['PROD_SSH_USER'], (bool) $opts['force']);
  }

  /**
   * Ensures the ImageMagick binaries with WebP support exist on the prod server.
   *
   * The image toolkit is ImageMagick (see maintenance_post_update_imagemagick_toolkit()).
   * Without the binaries, prod could not create any image derivative.
   */
  protected function ensureProdImagemagick(string $sshHost, string $sshUser): void {
    $command = $this->prodSshCommand($sshHost, $sshUser, 'test -x /usr/bin/convert && /usr/bin/convert -list format | grep -q "WEBP.*rw" && echo imagemagick-ok', FALSE) . ' 2>&1';
    exec($command, $output);
    if (!in_array('imagemagick-ok', $output, TRUE)) {
      throw new AbortTasksException("ImageMagick with WebP support is missing on {$sshUser}@{$sshHost} (/usr/bin/convert). Enable the ImageMagick tools for this account first. " . implode(' ', array_slice($output, -2)));
    }
  }

  /**
   * Sets the composer GitHub token on the prod server, unless one exists.
   *
   * @see self::prodComposerAuth()
   */
  protected function ensureProdComposerAuth(ConsoleIO $io, string $sshHost, string $sshUser, bool $force = FALSE): void {
    $token = (string) ($_ENV['FA6_GITHUB_TOKEN'] ?? getenv('FA6_GITHUB_TOKEN') ?: '');
    if ($token === '') {
      throw new AbortTasksException('FA6_GITHUB_TOKEN is missing in the .env of the dev server.');
    }
    // Reads the new token from stdin, keeps an existing one unless forced,
    // then checks that the stored token can read the fa6 repo.
    $remote = <<<'SH'
cd ~/public_html || exit 1
IFS= read -r new
# Some prod accounts print PHP deprecations to stdout, keep them out of $cur.
composer="php -d error_reporting=0 -d display_errors=0 ./composer.phar"
cur=$($composer config -g github-oauth.github.com 2>/dev/null | tail -n 1 || true)
if [ -n "$cur" ] && [ "$FORCE" != 1 ]; then
  state=present
else
  $composer config -g github-oauth.github.com "$new" >/dev/null 2>&1 || exit 1
  cur=$new
  state=set
fi
# Header via a private temp file: keeps the token out of the process list,
# and older curl versions cannot read "-K -" from stdin.
cfg=$(umask 077; mktemp) || exit 1
printf 'header = "Authorization: Bearer %s"\n' "$cur" > "$cfg"
code=$(curl -s -K "$cfg" -o /dev/null -w '%{http_code}' https://api.github.com/repos/webtourismus/fa6)
rm -f "$cfg"
echo "$state $code"
SH;
    $command = $this->prodSshCommand($sshHost, $sshUser, 'FORCE=' . ($force ? '1' : '0') . ' sh -c ' . escapeshellarg($remote), FALSE);
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
      throw new AbortTasksException("Could not connect to {$sshUser}@{$sshHost}.");
    }
    fwrite($pipes[0], $token . "\n");
    fclose($pipes[0]);
    $output = trim((string) stream_get_contents($pipes[1]));
    $error = trim((string) stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    if ($exitCode !== 0 || preg_match('/^(present|set) (\d{3})$/m', $output, $match) !== 1) {
      throw new AbortTasksException("Could not set the composer GitHub token on {$sshUser}@{$sshHost}. {$error}");
    }
    if ($match[2] !== '200') {
      throw new AbortTasksException("The composer GitHub token on {$sshUser}@{$sshHost} cannot read webtourismus/fa6 (HTTP {$match[2]}). Run \"robo prod:composer-auth --force\" to replace it.");
    }
    $io->say($match[1] === 'set'
      ? "Composer GitHub token set on {$sshUser}@{$sshHost}."
      : "Composer GitHub token already present on {$sshUser}@{$sshHost}.");
  }

  /**
   * Creates files required for an automated Drupal installation process
   */
  public function kickoffInitDev(ConsoleIO $io) {
    $this->ensureDevDir();
    $projectName = $this->getProjectName();
    $dbPattern = str_replace('-', '_', $projectName);
    $dbPattern = substr($dbPattern, 0, 14);
    $dbPattern = str_pad($dbPattern, 6, '_', STR_PAD_RIGHT);
    $dbName = $io->ask('Enter database name on dev ', $_ENV['DB_NAME'] ?? $dbPattern);
    $dbUser = $io->ask('Enter database user on dev ', $_ENV['DB_USER'] ?? $dbPattern);
    if (!file_exists('./private/scaffold/default.settings.php.append') || !file_exists('../.env')) {
      throw new AbortTasksException('This script can only be used by webtourismus/drupal-starterkit projects.');
    }
    if (!empty($_ENV['PROJECT_NAME']) || !empty($_ENV['DB_NAME'])) {
      throw new AbortTasksException('Project specific ".env" settings detected. Aborting.');
    }
    if (file_exists('./web/sites/default/settings.php')) {
      throw new AbortTasksException('A "settings.php" file was found. Aborting.');
    }
    $this->stopOnFail(TRUE);
    $this->taskWriteToFile('.env')
      // Without ENV, settings.php falls back to "prod" outside of DDEV.
      ->line('ENV="dev"')
      ->line("PROJECT_NAME=\"{$projectName}\"")
      ->line("DB_NAME=\"{$dbName}\"")
      ->line("DB_USER=\"{$dbUser}\"")
      ->run();
    $this->_exec("cp ./web/sites/default/default.settings.php ./web/sites/default/settings.php");
    $io->say("Created minimal env and settings file for dev system.");
  }

  /**
   * Installs a Drupal website with default config and default data from webtourismus/drupal-starterkit
   */
  public function kickoffInstallDrupal(ConsoleIO $io) {
    $this->ensureDevDir();
    $projectName = $this->getProjectName();
    if (!file_exists('./.env') || !file_exists('./web/sites/default/settings.php')) {
      throw new AbortTasksException('"settings.php" or ".env" file is missing. Run "robo kickoff:init-dev" first.');
    }
    if (file_exists('./web/sites/default/files/')) {
      throw new AbortTasksException('Drupal "files" storage directory found. This project already seems to be installed.');
    }
    $this->stopOnFail(TRUE);
    $this->_exec("chmod -R u+w ./web/sites/default");
    // ensure variables_order in php.ini includes the "E" option, e.g. variables_order = "EGPCS"
    $this->_exec("./vendor/bin/drush site:install --existing-config --site-name=\"{$projectName}\" --account-name=entwicklung --account-mail=entwicklung@webtourismus.at --no-interaction");
    $this->_exec("chmod -R u+w ./web/sites/default");
    // remove hardcoded $database settings created by drush site:install again
    $this->removeHardcodedDatabases($io);
    $this->_exec("./vendor/bin/drush php:eval \"\Drupal::keyValue('development_settings')->setMultiple(['disable_rendered_output_cache_bins' => TRUE, 'twig_debug' => TRUE, 'twig_cache_disable' => TRUE]);\"");
    $this->_exec("./vendor/bin/drush cache:rebuild");
    if (is_dir('../factory/web/sites/default/files/amenity')) {
      $this->_copyDir(
        '../factory/web/sites/default/files/amenity',
        './web/sites/default/files/amenity',
      );
    }
    $this->_exec("./vendor/bin/drush maintenance:create-default-content -y");
    // import translations for modules not available on drupal.org
    $this->_exec("./vendor/bin/drush locale:import de modules/contrib/ebr/translations/ebr.de.po");
    $this->_exec("./vendor/bin/drush locale:import de modules/contrib/gin_custom/translations/gin_custom.de.po");
    $this->_exec("./vendor/bin/drush locale:import de modules/contrib/seasonal_paragraphs/translations/seasonal_paragraphs.de.po");
    $this->_exec("./vendor/bin/drush locale:import de modules/custom/backend/translations/backend.de.po");
    // create TailwindCSS classes used by Twig layouts and backend modules for Gin theme
    $this->_exec("./vendor/bin/drush css");
  }

  /**
   * Initializes and connects a local Drupal installation with a Github repo
   */
  public function kickoffInitGit(ConsoleIO $io) {
    $this->ensureDevDir();
    $projectName = $this->getProjectName();
    if (!is_dir('./web/sites/default/files/')) {
      throw new AbortTasksException('Drupal "files" storage directory not found. Run "robo kickoff:install-drupal" first.');
    }
    $this->stopOnFail(TRUE);
    $this->_exec("git init -b master");
    $this->_exec("~/bin/gh repo create webtourismus/{$projectName} --private");
    $this->_exec("git remote add origin git@github.com:webtourismus/{$projectName}.git");
    $this->_exec("./vendor/bin/drush config:export -y");
    $this->_exec("git add -A");
    $this->_exec("git commit -m \"Initial commit\"");
    $this->_exec("git push origin master");
    $this->_exec("git branch --set-upstream-to=origin/master");
    $io->say("Initial commit to Github done.");
    $io->say("Site {$projectName} was created. Have fun with your project. Some hints:");
    $io->listing([
      'Start with designing the custom frontend theme.',
      'Use "robo push" & "robo pull" often!',
      'Use "drush css" update frontend styles in the admin theme (like headers or buttons in CKeditor).',
      'Use "robo update" to keep the project\'s composer.json in sync with updates in the starterkit (like patches).',
    ]);
  }

  /**
   * Like "drush config:export && git push"
   */
  public function push(ConsoleIO $io, $message="") {
    $this->ensureProjectDir();
    exec("git fetch && git status", $output);
    foreach($output as $line) {
      if (str_contains($line, ' behind ') || str_contains($line, ' hinter ')) {
        throw new AbortTasksException('Environment is behind origin repository.');
      }
    }
    if (empty($message) && !empty($_ENV['ENV'])) {
      $date = date('Y-m-d H:i:s');
      $message = "Sync from {$_ENV['ENV']} on {$date}";
    }
    if (empty($message)) {
      $message = $io->ask('Commit message: ');
    }
    $this->stopOnFail(TRUE);
    $this->_exec("./vendor/bin/drush config:export -y");
    $this->_exec("./vendor/bin/drush backend:css");
    $this->_exec("git add -A");
    $this->_exec("git diff-index --quiet HEAD || git commit -m \"{$message}\"");
    $this->_exec("git push origin master");
    $io->say("Pushed to origin repository.");
  }

  /**
   * Like "git pull && composer install && drush config:import"
   */
  public function pull(ConsoleIO $io) {
    $this->ensureProjectDir();
    exec("git fetch && git status", $output);
    foreach($output as $line) {
      if (str_contains($line, ' ahead ') || str_contains($line, ' vor ')) {
        throw new AbortTasksException('Environment is ahead of origin repository.');
      }
    }
    unset($output);
    exec("./vendor/bin/drush config:status --format=table", $output);
    $line = array_shift($output);
    if (!empty($line) && strpos($line, 'No differences between DB and sync directory.') === FALSE) {
      $io->block($output, NULL, 'fg=yellow');
      $answer = $io->confirm('There are config changes between active config in DB and sync directory. If you continue you\'ll loose changes in active config. Continue? ', FALSE);
      if (!$answer) {
        throw new AbortTasksException('Aborted due changes in active config.');
      }
    }
    $this->stopOnFail(TRUE);
    $this->settingsMigrate($io);
    $this->unlockSiteDir();
    $this->_exec("./vendor/bin/drush state:set system.maintenance_mode 1");
    $codeChanged = FALSE;
    try {
      $this->_exec("git pull origin master");
      $codeChanged = TRUE;
      $this->_exec("git clean -fd config/sync");
      // always use the project's own local composer to prevent version incompatibilities
      $this->_exec("./composer.phar install --no-dev --prefer-dist -o");
      $this->_exec("./vendor/bin/drush deploy");
      $this->_exec("./vendor/bin/drush backend:css");
    }
    catch (TaskExitException $e) {
      // Clean up as far as possible, then report the original error.
      $this->stopOnFail(FALSE);
      $this->hardenSiteDir();
      if (!$codeChanged) {
        // Nothing changed yet, so the site can go back online.
        $this->taskExec('./vendor/bin/drush state:set system.maintenance_mode 0')->run();
        $io->error('"git pull" failed, nothing was changed. The site is online again.');
      }
      else {
        $io->error([
          'The deployment failed after "git pull". The site is still in MAINTENANCE MODE.',
          'Fix the problem and run "robo pull" again, or end the maintenance mode with "drush state:set system.maintenance_mode 0".',
        ]);
      }
      throw $e;
    }
    $this->_exec("./vendor/bin/drush state:set system.maintenance_mode 0");
    $this->hardenSiteDir();
    if ($this->isProdDir()) {
      unset($output);

      exec('./vendor/bin/drush php:eval "echo (string) \Drupal::keyValue(\'development_settings\')->get(\'twig_debug\');"', $output);
      foreach($output as $line) {
        if ($line == '1') {
          $this->_exec('./vendor/bin/drush php:eval "\Drupal::keyValue(\'development_settings\')->setMultiple([\'disable_rendered_output_cache_bins\' => FALSE, \'twig_debug\' => FALSE, \'twig_cache_disable\' => FALSE]);"');
          $this->_exec('./vendor/bin/drush cache:rebuild');
          break;
        }
      }
      if (empty($_ENV['PROD_URI'])) {
        throw new AbortTasksException('PROD_URI is missing in .env, so the website could not be checked after pulling.');
      }
      $curlHandle = curl_init();
      curl_setopt_array($curlHandle, [
        CURLOPT_URL => $_ENV['PROD_URI'],
        CURLOPT_RETURNTRANSFER => TRUE,
        CURLOPT_FOLLOWLOCATION => TRUE,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
      ]);
      curl_exec($curlHandle);
      $httpCode = curl_getinfo($curlHandle, CURLINFO_HTTP_CODE);
      if ($httpCode !== 200) {
        $reason = $httpCode === 0 ? curl_error($curlHandle) : "HTTP {$httpCode}";
        throw new AbortTasksException("Production website not available after pulling ({$reason})! Check {$_ENV['PROD_URI']} in your browser!");
      }
    }
    $io->say("Pulled everything from origin repository.");
  }

  /**
   * Copies a project from dev server to prod server
   */
  public function golive(ConsoleIO $io) {
    $this->ensureDevDir();
    $this->stopOnFail(TRUE);
    $io->say('Before starting the launch process, make sure that:');
    $io->listing([
      'Public SSH key of dev server is already provided on the prod server.',
      'If old Drupal project exists: unset old Drush prod SSH credentials in dev project dir',
      'If old Drupal project exists: remove deploy key from old Github repo',
      'Deploy key of prod server is already added to Github repo',
      'PHP is configured on prod server (remote URLs, memory limit, upload size, max_input_vars, ImageMagick)',
      'Backup of old site (files + database) is saved in prod user\'s home directory.',
    ]);
    $sshHost = $io->choice('Select live host', self::PROD_HOSTNAMES, $_ENV['PROD_SSH_HOST'] ?? NULL);
    $sshUser = $io->ask('Enter SSH username on prod host', $_ENV['PROD_SSH_USER'] ?? NULL);
    $domain = $io->ask('Enter production domain (usually starting with www.)', $_ENV['PROD_DOMAIN'] ?? NULL);
    // settings.php is copied to prod by "core:rsync" below, so it must not
    // contain the hardcoded dev credentials written by "drush site:install".
    $this->removeHardcodedDatabases($io);
    $this->taskWriteToFile('.env')
      ->append(TRUE)
      // if the setting exists, replace it
      ->regexReplace('/^PROD_SSH_HOST=.*$/m', "PROD_SSH_HOST=\"{$sshHost}\"")
      // otherwise append the setting
      ->appendUnlessMatches('/^PROD_SSH_HOST=.*$/m', "PROD_SSH_HOST=\"{$sshHost}\"\n")
      ->regexReplace('/^PROD_SSH_USER=.*$/m', "PROD_SSH_USER=\"{$sshUser}\"")
      ->appendUnlessMatches('/^PROD_SSH_USER=.*$/m', "PROD_SSH_USER=\"{$sshUser}\"\n")
      ->regexReplace('/^PROD_DOMAIN=.*$/m', "PROD_DOMAIN=\"{$domain}\"")
      ->appendUnlessMatches('/^PROD_DOMAIN=.*$/m', "PROD_DOMAIN=\"{$domain}\"\n")
      ->regexReplace('/^PROD_URI=.*$/m', "PROD_URI=\"https://{$domain}\"")
      ->appendUnlessMatches('/^PROD_URI=.*$/m', "PROD_URI=\"https://{$domain}\"\n")
      ->run();
    $this->_exec('cp .env.example .env.prod');
    $dbName = $io->ask('Enter database name on prod', "{$sshUser}_db1");
    $dbUser = $io->ask('Enter database user on prod', "{$sshUser}_1");
    $dbHost = $io->ask('Enter database host on prod', "localhost");
    $dbPass = $io->ask('Enter database password on prod');
    $this->taskWriteToFile('.env.prod')
      ->append(TRUE)
      ->regexReplace('/^ENV=.*$/m', "ENV=\"prod\"")
      ->regexReplace('/^PROJECT_NAME=.*$/m', "PROJECT_NAME=\"{$_ENV['PROJECT_NAME']}\"")
      ->regexReplace('/^PROD_SSH_HOST=.*$/m', "PROD_SSH_HOST=\"{$sshHost}\"")
      ->regexReplace('/^PROD_SSH_USER=.*$/m', "PROD_SSH_USER=\"{$sshUser}\"")
      ->regexReplace('/^PROD_DOMAIN=.*$/m', "PROD_DOMAIN=\"{$domain}\"")
      ->regexReplace('/^PROD_URI=.*$/m', "PROD_URI=\"https://{$domain}\"")
      ->regexReplace('/^DB_NAME=.*$/m', "DB_NAME=\"{$dbName}\"")
      ->regexReplace('/^DB_USER=.*$/m', "DB_USER=\"{$dbUser}\"")
      ->regexReplace('/^DB_HOST=.*$/m', "DB_HOST=\"{$dbHost}\"")
      ->regexReplace('/^DB_PASS_NEW_UPDATE=.*$/m', "DB_PASS_NEW_UPDATE=\"{$dbPass}\"")
      ->run();
    $io->newLine(3);
    $io->say('Please verify .env settings for prod');
    $io->block(file_get_contents('.env.prod'), NULL, 'fg=yellow');
    $answer = $io->confirm('Are the settings above correct?');
    if (!$answer) {
      throw new AbortTasksException('Aborted due incorrect settings.');
    }

    // "cron" and "cache:rebuilt" greatly reduce the size of the DB
    $this->_exec('./vendor/bin/drush cron');
    $this->_exec('./vendor/bin/drush cache:rebuild');

    $date = date('Y-m-d H:i:s');
    $message = "===== GO LIVE on {$date} =====";
    $this->push($io, $message);
    // Each step can run again, so "robo golive" can be repeated after a failure.
    $repo = 'git@github.com:webtourismus/' . $_ENV['PROJECT_NAME'] . '.git';
    $this->_exec($this->prodSshCommand($sshHost, $sshUser, 'rm -f index.html'));
    // Trust github.com once, without adding its key again on every run.
    $this->_exec($this->prodSshCommand($sshHost, $sshUser, 'mkdir -p ~/.ssh && chmod 700 ~/.ssh && (ssh-keygen -F github.com >/dev/null 2>&1 || ssh-keyscan -t ed25519 github.com >> ~/.ssh/known_hosts)', FALSE));
    // Absolute path, a relative "./vendor/bin" in PATH would run binaries of whatever directory is current.
    $this->_exec($this->prodSshCommand($sshHost, $sshUser, 'grep -q "public_html/vendor/bin" ~/.bashrc || printf \'\nexport PATH="$PATH:$HOME/public_html/vendor/bin"\n\' >> ~/.bashrc', FALSE));
    $this->_exec($this->prodSshCommand($sshHost, $sshUser, 'test -d .git || git clone ' . escapeshellarg($repo) . ' .'));
    $this->_exec($this->prodSshCommand($sshHost, $sshUser, 'git branch --set-upstream-to=origin/master'));
    $this->ensureProdComposerAuth($io, $sshHost, $sshUser);
    $this->ensureProdImagemagick($sshHost, $sshUser);
    $this->_exec($this->prodSshCommand($sshHost, $sshUser, './composer.phar install --no-dev --prefer-dist -o'));
    $this->_exec('./vendor/bin/drush core:rsync ./ @prod:. --exclude-paths=.git:.vscode:.idea:vendor:web/core:web/modules/contrib:web/themes/contrib:web/libraries');
    $this->_exec($this->prodSshCommand($sshHost, $sshUser, 'chmod o+rx . && cp .env.prod .env && rm .env.prod'));
    $this->_exec('rm .env.prod');
    // The ".env" file got changed during this golive function, but those changes are not yet propagated to the local env -->
    // manually refresh the PROD_URI because the subsequent "drush @prod ..." commands need it
    $_ENV['PROD_URI'] = 'https://' . $domain;
    putenv("PROD_URI=https://{$domain}");
    $this->_exec('./vendor/bin/drush sql:sync @self @prod');
    $this->_exec('./vendor/bin/drush @prod cache:rebuild');
    // Fixed escapes with " instead of ' for this command.
    $this->_exec("./vendor/bin/drush @prod php:eval \"\Drupal::keyValue('development_settings')->setMultiple(['disable_rendered_output_cache_bins' => FALSE, 'twig_debug' => FALSE, 'twig_cache_disable' => FALSE]);\"");
    $this->_exec('./vendor/bin/drush @prod cache:rebuild');
    $io->say('Files and database copied to prod server. To finish go live:');
    $io->listing([
      'Set Apache docroot to "/web" on prod server.',
      'Install Let\'s encrypt SSL certificate on prod server.',
      'Add Drupal\'s cronjob on prod server (see below).',
    ]);
    $this->sayProdCron($io, $sshHost, $sshUser, $domain);
    $io->say('Optional checks:');
    $io->listing([
      'Webcam / FTP account needed?',
      'Deactivate old Drupal project on dev server?',
      'Redirect Addon Domains?',
    ]);
  }

  /**
   * Prints the crontab line for Drupal's cron on prod and checks if it exists.
   *
   * Only reads the crontab, it never changes it. The cron key is the same as
   * on dev, because "robo golive" copies the database with "sql:sync".
   */
  protected function sayProdCron(ConsoleIO $io, string $sshHost, string $sshUser, string $domain): void {
    unset($output);
    exec('./vendor/bin/drush state:get system.cron_key 2>/dev/null', $output);
    $cronKey = trim(implode('', $output));
    if ($cronKey === '') {
      $io->warning('Could not read the cron key ("drush state:get system.cron_key").');
      return;
    }
    $lockFile = "/usr/home/{$sshUser}/.tmp/" . substr(md5($domain), 0, 12) . '.lck';
    $line = "@hourly '/usr/bin/flock' -n -E 0 '{$lockFile}' '/bin/bash' -c '/usr/bin/wget -O - -q -t 1 https://{$domain}/cron/{$cronKey}'";
    unset($output);
    exec($this->prodSshCommand($sshHost, $sshUser, 'crontab -l 2>/dev/null', FALSE), $output);
    if (str_contains(implode("\n", $output), "https://{$domain}/cron/{$cronKey}")) {
      $io->say('Drupal\'s cronjob is already in the crontab of the prod account.');
      return;
    }
    $io->say('Add this line to the crontab of the prod account (create ~/.tmp first if it is missing):');
    $io->block($line, NULL, 'fg=yellow');
  }

  /**
   * Re-syncs the project's "composer.json" with the starterkit and updates all packages
   */
  public function update(ConsoleIO $io) {
    $this->ensureDevDir();
    $this->stopOnFail(TRUE);

    if (
      hash_file('xxh3', '../factory/web/modules/contrib/maintenance/src/Robo/RoboFile.php') !=
      hash_file('xxh3', './RoboFile.php')
    ) {
      $io->say('RoboFile in current project differs from factory project, temporarily copying new version...');
      // The RoboFile can't "composer update webtourismus/maintenance" itself while it is running.
      $this->_exec('cp ../factory/web/modules/contrib/maintenance/src/Robo/RoboFile.php ./');
      throw new AbortTasksException('Sync failed due outdated RoboFile. RoboFile is now updated. Re-run "robo update" now.');
    }

    if ($this->hasProdEnv()) {
      $this->ensureProdImagemagick($_ENV['PROD_SSH_HOST'], $_ENV['PROD_SSH_USER']);
      if ($io->confirm('Prod environment detected. Do you want to push & pull from prod first?', TRUE)) {
        $this->_exec('./vendor/bin/drush @prod site:ssh ./vendor/bin/robo push');
        $this->_exec('./vendor/bin/robo pull');
      }
    }

    $starterkit = json_decode(file_get_contents('../_dev/drupal-starterkit/composer.json'));
    $project = json_decode(file_get_contents('./composer.json'));

    /* sync mandatory repo sources */
    foreach ($starterkit->repositories as $key => $item) {
      $project->repositories->{$key} = $item;
    }

    /* sync mandatory packages */
    foreach ($starterkit->require as $key => $item) {
      $project->require->{$key} = $item;
    }

    /* sync allowed composer plugins, otherwise a new plugin stops the non-interactive install */
    if (isset($starterkit->config->{'allow-plugins'})) {
      $project->config ??= new stdClass();
      $project->config->{'allow-plugins'} ??= new stdClass();
      foreach ($starterkit->config->{'allow-plugins'} as $key => $item) {
        $project->config->{'allow-plugins'}->{$key} = $item;
      }
    }

    /* sync composer scripts, e.g. the htaccess patch command */
    $project->scripts ??= new stdClass();
    foreach ($starterkit->scripts as $key => $item) {
      $project->scripts->{$key} = $item;
    }

    /* sync mandatory patches */
    $this->_exec("cp ../_dev/drupal-starterkit/private/patches/* ./private/patches/");
    $project->extra ??= new stdClass();
    $project->extra->patches ??= new stdClass();
    foreach ($starterkit->extra->patches ?? [] as $package => $patch) {
      if (!property_exists($project->extra->patches, $package)) {
        $project->extra->patches->{$package} = new stdClass();
      }
      foreach ($patch as $key => $file) {
        $project->extra->patches->{$package}->{$key} = $file;
      }
    }
    /* sync patch settings, e.g. stop the install if a patch fails */
    if (property_exists($starterkit->extra, 'composer-exit-on-patch-failure')) {
      $project->extra->{'composer-exit-on-patch-failure'} = $starterkit->extra->{'composer-exit-on-patch-failure'};
    }

    /* sync scaffold files */
    $this->_exec("cp ../_dev/drupal-starterkit/private/scaffold/* ./private/scaffold/");
    $this->settingsMigrate($io);
    $this->migrateProjectFiles($io);

    /* sync the project's composer, which "robo pull" uses on dev and prod */
    if (is_file('../_dev/drupal-starterkit/composer.phar')) {
      $this->_exec("cp ../_dev/drupal-starterkit/composer.phar ./composer.phar");
    }

    $composerRemove = json_decode(file_get_contents('./private/patches/COMPOSER.REMOVE.json'));

    /* remove deprecated repos */
    foreach ($composerRemove?->remove?->repositories ?? [] as $repo) {
      if (property_exists($project->repositories, $repo)) {
        unset($project->repositories->{$repo});
      }
    }

    /* remove deprecated packages */
    foreach ($composerRemove?->remove?->require ?? [] as $package) {
      if (property_exists($project->require, $package)) {
        unset($project->require->{$package});
      }
    }

    /* remove deprecated patches */
    foreach ($composerRemove?->remove?->extra?->patches ?? [] as $package => $patch) {
      foreach ($patch as $key => $description) {
        if (
          property_exists($project->extra->patches, $package) &&
          property_exists($project->extra->patches->{$package}, $key)
        ) {
          unset($project->extra->patches->{$package}->{$key});
          if (count(get_object_vars($project->extra->patches->{$package})) == 0) {
            unset($project->extra->patches->{$package});
          }
        }
      }
    }

    $jsonIndentedBy4 = json_encode($project, JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
    $jsonIndentedBy2 = preg_replace('/^(  +?)\\1(?=[^ ])/m', '$1', $jsonIndentedBy4);
    file_put_contents('./composer.json', $jsonIndentedBy2 . "\n");

    // Update all packages to the newest versions allowed by composer.json.
    // Unlike "rm composer.lock && composer install", a failed dependency
    // resolution leaves composer.lock alone. Always use the project's own
    // local composer to prevent version incompatibilities.
    try {
      $this->_exec("./composer.phar update --no-dev --prefer-dist -o --no-interaction");
    }
    catch (TaskExitException $e) {
      $this->stopOnFail(FALSE);
      $io->error('"composer update" failed. Restoring composer.json, composer.lock and composer.phar from git and reinstalling the previous packages.');
      $this->taskExec('git checkout -- composer.json composer.lock composer.phar private/patches private/scaffold')->run();
      $this->taskExec('./composer.phar install --no-dev --prefer-dist -o --no-interaction')->run();
      throw $e;
    }
    $this->_exec("./vendor/bin/drush updatedb");
    // Forms are validated on the server only (enable_html5_validation = FALSE),
    // errors are shown at the fields. Exported by "robo push" below, prod gets
    // it with the config import of "robo pull".
    $this->_exec("./vendor/bin/drush pm:install inline_form_errors -y");
    $this->_exec("./vendor/bin/drush cache:rebuild");
    $this->_exec('./vendor/bin/robo push "Re-sync with webtourismus/drupal-starterkit and update packages"');

    if ($this->hasProdEnv()) {
      if ($io->confirm('Do you want to pull the updates into the prod environment?', TRUE)) {
        $this->ensureProdComposerAuth($io, $_ENV['PROD_SSH_HOST'], $_ENV['PROD_SSH_USER']);
        $this->_exec('./vendor/bin/drush @prod site:ssh ./vendor/bin/robo pull');
        // The pull above still ran prod's previous RoboFile, which might not
        // know the migration yet.
        $this->_exec('./vendor/bin/drush @prod site:ssh ./vendor/bin/robo settings:migrate');
      }
    }
  }
}
