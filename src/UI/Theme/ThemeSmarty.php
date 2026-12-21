<?php

namespace Admidio\UI\Theme;

use Smarty\CompilerException;
use Smarty\Smarty;
use Smarty\Template;

/**
 * The Smarty object of Admidio. With a custom theme, a template of the theme that does not work with
 * this version of Admidio is replaced by the template of the fallback theme (see ThemeFilePlugin).
 *
 * The templates are checked ahead of time after an update, when the theme is selected and on request
 * (see ThemeTemplateGuard::check()), so usually a broken template is replaced before a visitor ever
 * gets it. A template that was changed after the last check is noticed while a page is rendered:
 * if fetch() or display() fail because a template of the theme cannot be compiled, the template is
 * recorded as broken and the page is rendered once more, now with the template of the fallback
 * theme. Later requests skip the template from the start.
 *
 * This also works for a template object of createTemplate() as long as it is rendered through
 * fetch() or display() of this object, for example **$smarty->fetch($template)**. Calling fetch() of
 * the template object itself bypasses the fallback.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class ThemeSmarty extends Smarty
{
    /**
     * A page is rendered again at most this often, once for each broken template it uses.
     */
    private const MAX_RETRIES = 5;

    /**
     * The name of the custom theme, or an empty string if the theme has no fallback theme.
     */
    private string $theme = '';

    /**
     * The templates folder of the custom theme.
     */
    private string $themeTemplates = '';

    /**
     * The templates folder of the fallback theme.
     */
    private string $fallbackTemplates = '';

    /**
     * Replace the templates of a custom theme that do not work with this version of Admidio by the
     * templates of the fallback theme. The template folders themselves are set by the caller.
     * @param string $theme The name of the custom theme, the name of its folder in themes/.
     * @param string $themeTemplates The templates folder of the custom theme.
     * @param string $fallbackTemplates The templates folder of the fallback theme.
     * @return void
     */
    public function enableThemeFallback(string $theme, string $themeTemplates, string $fallbackTemplates): void
    {
        $this->theme = $theme;
        $this->themeTemplates = $themeTemplates;
        $this->fallbackTemplates = $fallbackTemplates;
        $this->registerResource('file', new ThemeFilePlugin($theme, $themeTemplates, $fallbackTemplates));
    }

    /**
     * Render a template and return its output. A broken template of the custom theme is replaced
     * by the template of the fallback theme, see the description of the class.
     * @param mixed $template The name of the template or a template object.
     * @param mixed $cache_id The cache ID of the template.
     * @param mixed $compile_id The compile ID of the template.
     * @return string Returns the output of the template.
     * @throws \Smarty\Exception
     */
    public function fetch($template = null, $cache_id = null, $compile_id = null)
    {
        return $this->renderWithFallback(
            fn ($attempt, $compileId) => parent::fetch($attempt, $cache_id, $compileId),
            $template,
            $compile_id
        );
    }

    /**
     * Render a template and send its output. A broken template of the custom theme is replaced by
     * the template of the fallback theme, see the description of the class. Smarty buffers the
     * output until the template is complete, so a failed attempt sends nothing.
     * @param mixed $template The name of the template or a template object.
     * @param mixed $cache_id The cache ID of the template.
     * @param mixed $compile_id The compile ID of the template.
     * @return void
     * @throws \Smarty\Exception
     */
    public function display($template = null, $cache_id = null, $compile_id = null)
    {
        $this->renderWithFallback(
            fn ($attempt, $compileId) => parent::display($attempt, $cache_id, $compileId),
            $template,
            $compile_id
        );
    }

    /**
     * Render a template; if a template of the custom theme cannot be compiled, record it as broken
     * and render again. Smarty keeps the templates it has loaded, together with the file it found,
     * for the lifetime of the Smarty object, and identifies them by name and compile ID. So the
     * next attempt uses another compile ID, which makes Smarty look up every template again; its
     * compiled files are removed afterwards. A template object keeps the file it found, so the next
     * attempt uses a new template object with the same name and the variables that were assigned
     * to the template object itself.
     * @param callable(mixed, mixed): mixed $render Renders the given template name or object with the given compile ID.
     * @param mixed $template The name of the template or a template object, as the caller passed it.
     * @param mixed $compileId The compile ID the caller asked for.
     * @return mixed Returns what the rendering returns.
     * @throws \Smarty\Exception
     */
    private function renderWithFallback(callable $render, mixed $template, mixed $compileId): mixed
    {
        $canRetry = is_string($template) || $template instanceof Template;
        $retryIds = array();
        try {
            for ($attempt = 0; ; ++$attempt) {
                try {
                    if ($attempt === 0) {
                        return $render($template, $compileId);
                    }
                    return $render($template instanceof Template ? $this->recreateTemplate($template, end($retryIds)) : $template, end($retryIds));
                } catch (CompilerException $exception) {
                    if (!$canRetry || $this->theme === '' || $attempt >= self::MAX_RETRIES
                        || !ThemeTemplateGuard::recordFailure($exception, $this->theme, $this->themeTemplates, $this->fallbackTemplates)) {
                        throw $exception;
                    }
                    $retryIds[] = 'theme-fallback-' . bin2hex(random_bytes(4));
                }
            }
        } finally {
            foreach ($retryIds as $retryId) {
                $this->clearCompiledTemplate(null, $retryId);
            }
        }
    }

    /**
     * A new template object for the same template as a template object whose rendering failed, so
     * that Smarty looks up its file again. It has the same parent, cache ID and caching and gets the
     * variables that were assigned to the failed template object itself; the variables of its
     * parent are still found through the parent.
     * @param Template $template The template object whose rendering failed.
     * @param string $compileId The compile ID of the new attempt.
     * @return Template Returns the new template object.
     * @throws \Smarty\Exception
     */
    private function recreateTemplate(Template $template, string $compileId): Template
    {
        $retry = $this->createTemplate($template->template_resource, $template->cache_id, $compileId, $template->parent);
        $retry->caching = $template->caching;
        foreach ($template->getTemplateVars(null, false) as $name => $value) {
            $retry->assign($name, $value);
        }

        return $retry;
    }
}
