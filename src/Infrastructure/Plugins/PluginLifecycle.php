<?php

namespace Admidio\Infrastructure\Plugins;

use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Utils\FileSystemUtils;

/**
 * Persists the progress of a plugin installation or removal in adm_my_files.
 *
 * A checkpoint belongs to a plugin ID, a lifecycle script and a package version. Installation can
 * therefore record progress before the plugin has a component record. During removal, the pending
 * checkpoint also tells the registry to keep the plugin inactive until removal finishes.
 *
 * The installer holds the same per-plugin lock from reading the checkpoint through completing the
 * operation. A retry skips completed steps. The first unfinished step may have made partial changes
 * before failing, so that step needs to tolerate re-execution.
 */
final class PluginLifecycle
{
    public const INSTALL = 'install.xml';
    public const UNINSTALL = 'uninstall.xml';

    /**
     * Resolve a checkpoint or lock path. Hashing the ID keeps it out of the filename syntax.
     * @param string $suffix A lifecycle script name or the literal lock suffix.
     */
    private static function path(string $id, string $suffix): string
    {
        return ADMIDIO_PATH . FOLDER_DATA . '/plugin-lifecycle/' . hash('sha256', $id) . '.' . $suffix;
    }

    /**
     * Check whether the lifecycle operation has started and still needs to finish.
     * Refresh the file status so the registry can observe changes made by another request.
     */
    public static function isPending(string $id, string $script): bool
    {
        $path = self::path($id, $script);
        clearstatcache(true, $path);
        return is_file($path);
    }

    /**
     * Serialize install and remove operations for the same plugin and return the callback's result.
     * Keep the lock file in place so waiting processes continue to lock the same file.
     * @param callable(): mixed $operation The operation to run while holding the exclusive lock.
     * @throws Exception If the lock file cannot be opened or locked.
     */
    public static function withLock(string $id, callable $operation): mixed
    {
        $path = self::path($id, 'lock');
        $directory = dirname($path);
        try {
            FileSystemUtils::createDirectoryIfNotExists($directory);
        } catch (\RuntimeException $exception) {
            if (!is_dir($directory)) {
                throw $exception;
            }
        }
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            throw new Exception('SYS_FILE_NOT_CREATED', array(basename($path)));
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new Exception('INS_ERROR_OPEN_FILE', array(basename($path)));
            }

            return $operation();
        } finally {
            fclose($handle);
        }
    }

    /**
     * Read the last completed step under the plugin lock. Store step zero before a fresh run.
     * @throws Exception If the stored checkpoint is invalid or belongs to a different version.
     */
    public static function checkpoint(Plugin $plugin, string $script): int
    {
        if (!self::isPending($plugin->id, $script)) {
            self::save($plugin, $script, 0);
            return 0;
        }

        $contents = @file_get_contents(self::path($plugin->id, $script));
        $checkpoint = $contents === false ? null : json_decode($contents, true);
        if (($checkpoint['version'] ?? null) !== $plugin->version || !is_int($checkpoint['step'] ?? null)
            || $checkpoint['step'] < 0) {
            throw new Exception('INS_ERROR_OPEN_FILE', array($script));
        }

        return $checkpoint['step'];
    }

    /**
     * Publish a checkpoint under the plugin lock. Replacing the complete file prevents readers
     * from seeing partially written JSON.
     * @param int $step The completed step ID, or zero before execution starts.
     * @throws Exception If the checkpoint cannot be written.
     */
    public static function save(Plugin $plugin, string $script, int $step): void
    {
        $path = self::path($plugin->id, $script);
        $temporary = @tempnam(dirname($path), 'step-');
        if ($temporary === false) {
            throw new Exception('SYS_FILE_NOT_CREATED', array($script));
        }
        try {
            $contents = json_encode(array('version' => $plugin->version, 'step' => $step), JSON_THROW_ON_ERROR);
            if (@file_put_contents($temporary, $contents) !== strlen($contents) || !@rename($temporary, $path)) {
                throw new Exception('SYS_FILE_NOT_CREATED', array($script));
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    /**
     * Clear the checkpoint after the component record has been created or removed.
     * @throws Exception If the checkpoint still exists and cannot be removed.
     */
    public static function complete(string $id, string $script): void
    {
        if (self::isPending($id, $script) && !@unlink(self::path($id, $script))) {
            throw new Exception('INS_ERROR_OPEN_FILE', array($script));
        }
    }
}
