<?php

namespace Admidio\UI\Theme;

use Admidio\Infrastructure\Utils\FileSystemUtils;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Invalidates the compiled Smarty templates shared by the core and plugins.
 */
final class CompiledTemplates
{
    /** The compile directory relative to the Admidio data directory. */
    public const DIRECTORY = '/templates/compile/';

    /**
     * Clear compiled templates after deploying plugin files or completing an update.
     * @param string $pluginId The plugin whose installation or update triggered the cleanup.
     */
    public static function clear(string $pluginId): void
    {
        global $gLogger;

        if (!defined('ADMIDIO_PATH') || !defined('FOLDER_DATA')) {
            return;
        }

        $directory = ADMIDIO_PATH . FOLDER_DATA . self::DIRECTORY;
        if (!is_dir($directory)) {
            return;
        }

        try {
            FileSystemUtils::deleteDirectoryContentIfExists($directory);
        } catch (RuntimeException $exception) {
            if ($gLogger instanceof LoggerInterface) {
                $gLogger->warning('Compiled Smarty templates could not be cleared.', array(
                    'plugin' => $pluginId,
                    'path' => $directory,
                    'exception' => $exception
                ));
            }
        }
    }
}
