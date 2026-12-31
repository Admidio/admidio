<?php

namespace Admidio\UI\Theme;

use Smarty\Resource\FilePlugin;
use Smarty\Smarty;
use Smarty\Template;
use Smarty\Template\Source;

/**
 * The file resource of Smarty for the templates of a custom theme. It finds a template like the
 * standard file resource, theme first, then the fallback theme. A template of the custom theme that
 * does not work with this version of Admidio (see ThemeTemplateGuard) is skipped, and the template
 * of the fallback theme with the same name is used instead. All other templates of the theme stay
 * in use.
 *
 * A replaced template gets its own compiled file, so the compiled standard template is never
 * mistaken for the compiled template of the theme once the theme's file is repaired.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class ThemeFilePlugin extends FilePlugin
{
    /**
     * Create the resource for a custom theme.
     * @param string $theme The name of the custom theme, the name of its folder in themes/.
     * @param string $themeTemplates The templates folder of the custom theme.
     * @param string $fallbackTemplates The templates folder of the fallback theme.
     */
    public function __construct(
        private readonly string $theme,
        private readonly string $themeTemplates,
        private readonly string $fallbackTemplates
    ) {
    }

    /**
     * Fill the source object like the standard file resource. If the template of the theme is
     * replaced by the template of the fallback theme, the source gets another unique ID, so that
     * both templates have their own compiled file.
     * @param Source $source The source object of the template.
     * @param Template|null $_template The template that is loaded.
     * @return void
     * @throws \Smarty\Exception
     */
    public function populate(Source $source, ?Template $_template = null): void
    {
        parent::populate($source, $_template);

        if ($source->exists && $this->resolve($source->name, $source->getSmarty(), $source->isConfig)['replaced']) {
            $source->uid = sha1('theme-fallback:' . $source->uid);
        }
    }

    /**
     * The file of a template: the file the standard file resource finds, unless it is a template
     * of the custom theme that does not work with this version of Admidio.
     * @param string $file The name of the template, as a template or an include names it.
     * @param Smarty $smarty The Smarty object whose template folders are searched.
     * @param bool $isConfig Whether a config file instead of a template is searched.
     * @return string|false Returns the path of the file, or false if there is none.
     */
    public function getFilePath($file, Smarty $smarty, bool $isConfig = false)
    {
        return $this->resolve($file, $smarty, $isConfig)['path'];
    }

    /**
     * Find the file of a template and replace a broken template of the custom theme by the template
     * of the fallback theme, if the fallback theme has one.
     * @param string $file The name of the template, as a template or an include names it.
     * @param Smarty $smarty The Smarty object whose template folders are searched.
     * @param bool $isConfig Whether a config file instead of a template is searched.
     * @return array{path: string|false, replaced: bool} Returns the path of the file and whether it is the replacement of a template of the theme.
     */
    private function resolve($file, Smarty $smarty, bool $isConfig): array
    {
        $path = parent::getFilePath($file, $smarty, $isConfig);
        if ($path === false || $isConfig) {
            return array('path' => $path, 'replaced' => false);
        }

        $template = ThemeTemplateGuard::templateOfFolder($path, $this->themeTemplates);
        if ($template === null || !ThemeTemplateGuard::isReplaced($this->theme, $template, (int)filemtime($path))) {
            return array('path' => $path, 'replaced' => false);
        }

        $replacement = rtrim($this->fallbackTemplates, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $template);
        if (!is_file($replacement)) {
            return array('path' => $path, 'replaced' => false);
        }

        return array('path' => $replacement, 'replaced' => true);
    }
}
