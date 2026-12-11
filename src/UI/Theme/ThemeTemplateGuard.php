<?php

namespace Admidio\UI\Theme;

use Admidio\Infrastructure\Utils\FileSystemUtils;
use Admidio\UI\Presenter\PagePresenter;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Smarty\Resource\FilePlugin;
use Throwable;

/**
 * Keeps track of the templates of custom themes that do not work with this version of Admidio.
 *
 * A custom theme usually replaces only some templates of the standard theme and gets all others from
 * its fallback theme. After an update of Admidio, such a template may use tags or functions that no
 * longer exist, and every page that uses it fails. The guard compiles the templates of a theme ahead
 * of time (check()): after an update of the database, when the theme is selected in the
 * preferences, on request in the preferences and with the command theme:check. A template that is
 * changed after the check is recorded when a page fails to compile it (recordFailure()).
 *
 * A recorded template is replaced by the template of the fallback theme with the same name (see
 * ThemeFilePlugin); all other templates and the CSS of the theme stay in use. The record is kept in
 * **adm_my_files/theme-templates-failed.json** with the modification time of each template. An
 * entry only applies as long as the file is not changed, so a repaired template is used again on
 * the next request. A template the fallback theme does not have cannot be replaced; it is recorded
 * so that the administrator sees it, and a page that uses it still fails.
 *
 * Only compile errors are found. A template that compiles but expects other variables shows wrong
 * content without an error; for those the core updater warns about the templates of custom themes
 * whose standard template changed.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
final class ThemeTemplateGuard
{
    /**
     * Name of the record in the adm_my_files directory.
     */
    public const RECORD_FILE = 'theme-templates-failed.json';

    /**
     * An error message is shown to administrators and kept in a file, so it is cut to this length.
     */
    private const MAX_ERROR_LENGTH = 1000;

    /**
     * Overrides the record file. Only used by tests.
     */
    private static ?string $recordFile = null;

    /**
     * Overrides the folder of the themes. Only used by tests.
     */
    private static ?string $themesPath = null;

    /**
     * The decoded record, or **null** while it has not been read in this request.
     * @var array<string,array{checked: string, templates: array<string,array{mtime: int, error: string, time: string}>}>|null
     */
    private static ?array $records = null;

    /**
     * The class only offers static methods and must not be instantiated.
     */
    private function __construct()
    {
    }

    /**
     * Whether a template of a theme is recorded as broken and has not been changed since.
     * @param string $theme The name of the theme.
     * @param string $template The path of the template, relative to the templates folder of the theme.
     * @param int $mtime The modification time of the template file now.
     * @return bool Returns true if the template has to be replaced.
     */
    public static function isReplaced(string $theme, string $template, int $mtime): bool
    {
        $entry = self::getRecords()[$theme]['templates'][$template] ?? null;

        return $entry !== null && $entry['mtime'] === $mtime;
    }

    /**
     * The path of a file relative to a templates folder, or **null** if the file is not in it.
     * @param string $file The path of the file.
     * @param string $folder The templates folder.
     * @return string|null Returns the relative path with forward slashes.
     */
    public static function templateOfFolder(string $file, string $folder): ?string
    {
        $file = str_replace('\\', '/', $file);
        foreach (array($folder, (string)realpath($folder)) as $candidate) {
            $candidate = rtrim(str_replace('\\', '/', $candidate), '/') . '/';
            if ($candidate !== '/' && str_starts_with($file, $candidate)) {
                return substr($file, strlen($candidate));
            }
        }

        return null;
    }

    /**
     * Record the template of a custom theme that failed to compile while a page was rendered, so
     * that it is replaced by the template of the fallback theme.
     * @param \Smarty\Exception $exception The exception Smarty threw; it names the template file.
     * @param string $theme The name of the custom theme.
     * @param string $themeTemplates The templates folder of the custom theme.
     * @param string $fallbackTemplates The templates folder of the fallback theme.
     * @return bool Returns true if a template was recorded that the fallback theme can replace, so that rendering the page again can succeed.
     */
    public static function recordFailure(\Smarty\Exception $exception, string $theme, string $themeTemplates, string $fallbackTemplates): bool
    {
        global $gLogger;

        $file = $exception->getFile();
        $template = self::templateOfFolder($file, $themeTemplates);
        if ($template === null || !is_file($file)) {
            return false;
        }
        $mtime = (int)filemtime($file);
        if (self::isReplaced($theme, $template, $mtime)) {
            // the replacement itself failed, recording it again would not help
            return false;
        }

        $error = self::shorten($exception->getMessage());
        self::update(static function (array $records) use ($theme, $template, $mtime, $error): array {
            $records[$theme] ??= array('checked' => '', 'templates' => array());
            $records[$theme]['templates'][$template] = array('mtime' => $mtime, 'error' => $error, 'time' => date(DATE_ATOM));

            return $records;
        });

        $replaced = is_file(rtrim($fallbackTemplates, '/\\') . '/' . $template);
        if (isset($gLogger)) {
            $gLogger->warning('TEMPLATE: The template "' . $template . '" of the theme "' . $theme . '" does not work with this version of Admidio'
                . ($replaced ? ' and is replaced by the template of the fallback theme.' : '.'),
                array('theme' => $theme, 'template' => $template, 'error' => $error));
        }

        return $replaced;
    }

    /**
     * Compile all templates of a theme and record those that fail, replacing what was recorded for
     * the theme before. Nothing is rendered and no data is needed, so this can run at any time. A
     * theme that is its own fallback theme has nothing to check.
     * @param string $theme The name of the theme, the name of its folder in themes/.
     * @param string $fallbackTheme The name of the fallback theme.
     * @return array<string,array{error: string, replaced: bool}> Returns the broken templates of the theme, by their path relative to its templates folder.
     */
    public static function check(string $theme, string $fallbackTheme): array
    {
        global $gLogger;

        $themeTemplates = self::getThemesPath() . '/' . $theme . '/templates';
        $fallbackTemplates = self::getThemesPath() . '/' . $fallbackTheme . '/templates';
        if (!self::isValidThemeName($theme) || !self::isValidThemeName($fallbackTheme) || $theme === $fallbackTheme
            || !is_dir($themeTemplates) || is_link($themeTemplates)) {
            return array();
        }

        // The templates are compiled into a folder of their own next to the compiled templates of the
        // pages, which is removed afterwards: their compiled files would never be used, as a page
        // loads its templates by name.
        $compileDir = dirname(self::getRecordFile()) . '/templates/theme-check-' . bin2hex(random_bytes(6)) . '/';
        $failures = array();
        try {
            $smarty = PagePresenter::createSmartyObject();
            $smarty->setTemplateDir(array($themeTemplates . '/', $fallbackTemplates . '/'));
            $smarty->setCompileDir($compileDir);
            // every template of the theme is compiled as it is, not its replacement
            $smarty->registerResource('file', new FilePlugin());

            foreach (self::findTemplates($themeTemplates) as $template) {
                try {
                    $smarty->createTemplate($template)->compileTemplateSource();
                } catch (Throwable $exception) {
                    $failures[$template] = array(
                        'mtime' => (int)filemtime($themeTemplates . '/' . $template),
                        'error' => self::shorten($exception->getMessage()),
                        'time' => date(DATE_ATOM)
                    );
                }
            }
        } finally {
            try {
                FileSystemUtils::deleteDirectoryIfExists($compileDir, true);
            } catch (Throwable) {
                // a folder that is left behind is removed with the compiled templates on the next update
            }
        }

        self::update(static function (array $records) use ($theme, $failures): array {
            $records[$theme] = array('checked' => date(DATE_ATOM), 'templates' => $failures);

            return $records;
        });

        $result = array();
        foreach ($failures as $template => $failure) {
            $result[$template] = array('error' => $failure['error'], 'replaced' => is_file($fallbackTemplates . '/' . $template));
        }
        if ($result !== array() && isset($gLogger)) {
            $gLogger->warning('TEMPLATE: Templates of the theme "' . $theme . '" do not work with this version of Admidio.',
                array('theme' => $theme, 'templates' => array_keys($result)));
        }

        return $result;
    }

    /**
     * Check the themes that the organizations use (see check()). A theme that is used by several
     * organizations is checked once for each fallback theme.
     * @return array<string,array<string,array{error: string, replaced: bool}>> Returns the broken templates by theme; a theme without broken templates has an empty list.
     * @throws \Admidio\Infrastructure\Exception
     */
    public static function checkThemesInUse(): array
    {
        global $gDb;

        $sql = 'SELECT prf_org_id, prf_name, prf_value
                  FROM ' . TBL_PREFERENCES . '
                 WHERE prf_name IN (\'theme\', \'theme_fallback\')';
        $statement = $gDb->queryPrepared($sql);
        $organizations = array();
        while ($row = $statement->fetch()) {
            $organizations[(int)$row['prf_org_id']][$row['prf_name']] = (string)$row['prf_value'];
        }

        $results = array();
        $checked = array();
        foreach ($organizations as $preferences) {
            $theme = $preferences['theme'] ?? 'simple';
            $fallbackTheme = $preferences['theme_fallback'] ?? 'simple';
            if ($theme === $fallbackTheme || isset($checked[$theme . '/' . $fallbackTheme])) {
                continue;
            }
            $checked[$theme . '/' . $fallbackTheme] = true;
            $results[$theme] = array_merge($results[$theme] ?? array(), self::check($theme, $fallbackTheme));
        }

        return $results;
    }

    /**
     * The recorded templates of a theme that still apply, because their file has not been changed
     * since. They are replaced by the template of the fallback theme if it has one.
     * @param string $theme The name of the theme.
     * @param string $fallbackTheme The name of the fallback theme, which decides whether a template can be replaced.
     * @return array<string,array{error: string, replaced: bool, time: string}> Returns the broken templates by their path relative to the templates folder of the theme, sorted.
     */
    public static function getBrokenTemplates(string $theme, string $fallbackTheme): array
    {
        if (!self::isValidThemeName($theme) || !self::isValidThemeName($fallbackTheme) || $theme === $fallbackTheme) {
            return array();
        }

        $themeTemplates = self::getThemesPath() . '/' . $theme . '/templates/';
        $fallbackTemplates = self::getThemesPath() . '/' . $fallbackTheme . '/templates/';
        $broken = array();
        foreach (self::getRecords()[$theme]['templates'] ?? array() as $template => $entry) {
            $file = $themeTemplates . $template;
            if (is_file($file) && (int)filemtime($file) === $entry['mtime']) {
                $broken[$template] = array('error' => $entry['error'], 'replaced' => is_file($fallbackTemplates . $template), 'time' => $entry['time']);
            }
        }
        ksort($broken, SORT_STRING);

        return $broken;
    }

    /**
     * When the templates of a theme were checked the last time.
     * @param string $theme The name of the theme.
     * @return string Returns the time in the format DATE_ATOM, or an empty string if they were never checked.
     */
    public static function getCheckTime(string $theme): string
    {
        return self::getRecords()[$theme]['checked'] ?? '';
    }

    /**
     * Read the record from another file and the themes from another folder. Pass **null** to
     * restore the regular ones. Only tests use this.
     * @param string|null $recordFile The record file to use instead of the regular one.
     * @param string|null $themesPath The folder of the themes to use instead of the regular one.
     * @return void
     */
    public static function setPaths(?string $recordFile, ?string $themesPath): void
    {
        self::$recordFile = $recordFile;
        self::$themesPath = $themesPath;
        self::$records = null;
    }

    /**
     * All template files of a templates folder, as paths relative to it. Hidden files and folders
     * are left out.
     * @param string $folder The templates folder.
     * @return array<int,string> Returns the paths with forward slashes, sorted.
     */
    private static function findTemplates(string $folder): array
    {
        $templates = array();
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));
        foreach ($entries as $entry) {
            $template = self::templateOfFolder($entry->getPathname(), $folder);
            if ($template !== null && $entry->isFile() && str_ends_with($template, '.tpl')
                && !str_starts_with($template, '.') && !str_contains($template, '/.')) {
                $templates[] = $template;
            }
        }
        sort($templates, SORT_STRING);

        return $templates;
    }

    /**
     * Whether a name can be the name of a theme folder.
     * @param string $theme The name of the theme.
     * @return bool Returns true for a plain folder name.
     */
    private static function isValidThemeName(string $theme): bool
    {
        return $theme !== '' && $theme !== '.' && $theme !== '..' && strpbrk($theme, '/\\') === false;
    }

    /**
     * Cut an error message, as it is shown to administrators and kept in a file.
     * @param string $error The error message.
     * @return string Returns the message, at most MAX_ERROR_LENGTH bytes long.
     */
    private static function shorten(string $error): string
    {
        return strlen($error) > self::MAX_ERROR_LENGTH ? mb_strcut($error, 0, self::MAX_ERROR_LENGTH) . ' ...' : $error;
    }

    /**
     * The folder of the themes.
     * @return string Returns the absolute path without a trailing slash.
     */
    private static function getThemesPath(): string
    {
        return self::$themesPath ?? ADMIDIO_PATH . FOLDER_THEMES;
    }

    /**
     * Absolute path of the record.
     * @return string Returns the path of the record file.
     */
    private static function getRecordFile(): string
    {
        return self::$recordFile ?? ADMIDIO_PATH . FOLDER_DATA . '/' . self::RECORD_FILE;
    }

    /**
     * The record, read once per request. A record that cannot be read or decoded is treated as
     * empty: the worst outcome is that a broken template fails once more and is recorded again.
     * @return array<string,array{checked: string, templates: array<string,array{mtime: int, error: string, time: string}>}> Returns the record by theme.
     */
    private static function getRecords(): array
    {
        if (self::$records !== null) {
            return self::$records;
        }

        self::$records = array();
        $file = self::getRecordFile();
        if (!is_file($file)) {
            return self::$records;
        }

        $handle = @fopen($file, 'rb');
        if ($handle === false) {
            return self::$records;
        }
        flock($handle, LOCK_SH);
        $json = stream_get_contents($handle);
        flock($handle, LOCK_UN);
        fclose($handle);

        self::$records = self::decode($json === false ? '' : $json);

        return self::$records;
    }

    /**
     * Change the record under an exclusive lock, so that two requests that record a template at
     * the same time do not lose an entry.
     * @param callable(array<string,array<string,mixed>>): array<string,array<string,mixed>> $change Gets the current record and returns the new one.
     * @return void
     */
    private static function update(callable $change): void
    {
        global $gLogger;

        $file = self::getRecordFile();
        $handle = @fopen($file, 'c+b');
        if ($handle === false) {
            if (isset($gLogger)) {
                $gLogger->error('TEMPLATE: The record of broken theme templates could not be opened.', array('file' => $file));
            }
            return;
        }

        flock($handle, LOCK_EX);
        $json = stream_get_contents($handle);
        $records = self::decode(json_encode($change(self::decode($json === false ? '' : $json))) ?: '');

        ftruncate($handle, 0);
        rewind($handle);
        if ($records !== array()) {
            fwrite($handle, json_encode($records, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL);
        }
        fflush($handle);
        flock($handle, LOCK_UN);
        fclose($handle);

        self::$records = $records;
    }

    /**
     * Decode the record, dropping anything that is not an entry.
     * @param string $json The content of the record file.
     * @return array<string,array{checked: string, templates: array<string,array{mtime: int, error: string, time: string}>}> Returns the record by theme.
     */
    private static function decode(string $json): array
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return array();
        }

        $records = array();
        foreach ($decoded as $theme => $record) {
            if (!is_string($theme) || !is_array($record)) {
                continue;
            }
            $templates = array();
            foreach ((array)($record['templates'] ?? array()) as $template => $entry) {
                if (is_string($template) && is_array($entry)) {
                    $templates[$template] = array(
                        'mtime' => (int)($entry['mtime'] ?? 0),
                        'error' => (string)($entry['error'] ?? ''),
                        'time' => (string)($entry['time'] ?? '')
                    );
                }
            }
            $records[$theme] = array('checked' => (string)($record['checked'] ?? ''), 'templates' => $templates);
        }

        return $records;
    }
}
