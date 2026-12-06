<?php

namespace Admidio\Infrastructure\Plugins;

use RuntimeException;
use Throwable;

/**
 * The db_scripts/uninstall.php of a plugin failed, so its removal stopped before anything was taken
 * away. The administrator may remove the plugin without the script, see PluginInstaller::remove().
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class PluginUninstallScriptException extends RuntimeException
{
    /**
     * @param string $pluginId ID of the plugin whose script failed.
     * @param Throwable $previous What the script threw.
     */
    public function __construct(public readonly string $pluginId, Throwable $previous)
    {
        parent::__construct(
            'The uninstall script of the plugin "' . $pluginId . '" failed: ' . $previous->getMessage(),
            0,
            $previous
        );
    }

    /**
     * What the script reported, without the explanation around it.
     * @return string
     */
    public function getReason(): string
    {
        return (string)$this->getPrevious()?->getMessage();
    }
}
