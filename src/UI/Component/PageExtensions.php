<?php
namespace Admidio\UI\Component;

use Admidio\Hooks\Hooks;
use Admidio\Infrastructure\Language;
use UnexpectedValueException;

/**
 * @brief The places of the page frame that plugins may fill: header bar, profile menu, notices and
 * the buttons below the headline
 *
 * The frame of every page - the header bar with the profile menu, the area above the content, the
 * buttons below the headline - is rendered by the theme from index.tpl. Plugins add to it through
 * four filters instead of moving HTML around in the browser. Each filter receives a list and the
 * PagePresenter of the page and returns the list; it is dispatched once per page, right after
 * **page_before_render**. A page in the reduced layout (inline or print view) has no frame, so the
 * filters are not dispatched for it.
 *
 * **page_header_items** – items of the header bar, left of the profile photo (and left of the login
 * link for visitors). An item is an array with these keys:
 * - **id** (required) Stable name, lowercase letters, digits, `-` and `_`; a plugin starts it with its
 *   plugin ID. It becomes the HTML id `adm_header_item_<id>`.
 * - **label** (required unless there is an icon or an image) The text, or a translation ID. Next to an
 *   icon or an image it is hidden on small screens and kept as the accessible name of the item. An
 *   item without a label needs a **tooltip**, which then is its accessible name.
 *   The **id**, **class** and **icon** are checked against their patterns and still encoded.
 * - **icon** (optional) Bootstrap icon class, e.g. `bi-translate`.
 * - **image** (optional) URL of a small image shown instead of the icon, e.g. a flag. It is scaled to
 *   the height of the text.
 * - **url** (optional) The link. An item without url and without items is shown as plain text.
 *   A url or an image is relative or uses http(s); an image may also be a `data:image/` URL.
 * - **popup** (optional) Open the url in the modal dialog of the page instead of following it; the url
 *   then answers with the content of the dialog (modal-header, modal-body), like the other popups of
 *   Admidio.
 * - **popupClass** (optional) Size class of that dialog, e.g. `modal-lg`; the default is the normal size.
 * - **tooltip** (optional) Title of the item, or a translation ID.
 * - **items** (optional) A list of entries of the same shape (without further items): the item becomes a
 *   dropdown. An entry with **header** => true is a heading (it needs a label), one with
 *   **divider** => true a separator; both need no id. **active** marks the current choice.
 * - **class** (optional) Additional CSS classes, e.g. `text-bg-warning`.
 * - **sequence** (optional, default 100) Lower values are shown further left, or further up in a dropdown.
 *
 * **page_user_menu_items** – entries of the profile menu, between "My profile" and "Logout". Same
 * keys as a header item, without **items**. Only filtered for a logged-in user.
 *
 * **page_notices** – banners at the top of the content area, e.g. "You are acting as …". A notice is
 * an array with **id**, **html** (trusted HTML of the plugin; it has to encode what it did not write
 * itself) and **type** (a Bootstrap alert type, default `info`), optionally **sequence**.
 *
 * **page_function_items** – the buttons below the headline of the page. Unlike the other filters it
 * receives the buttons the page already has, so a plugin may also hide, change or reorder them; the
 * list is rendered in the order the filter returns. A button is an array in the format of
 * PagePresenter::addPageFunctionsMenuItem(), with these keys:
 * - **id** (required) The HTML id of the button: letters, digits, `-` and `_`. The buttons of the core
 *   start with `menu_item_`; a plugin starts the id of its own buttons with its plugin ID.
 * - **name** (required) The text of the button, or a translation ID.
 * - **url** (optional) The link, e.g. from Plugin::getUrl().
 * - **icon** (optional) Bootstrap icon class, e.g. `bi-incognito`.
 * - **badgeCount** (optional) A number shown as a badge after the text, if it is greater than 0.
 * - **items** (optional) A list of buttons of the same shape (without further items): the button
 *   becomes a dropdown. If it has a url of its own, a popup or a confirmation, it becomes a split
 *   button: the button itself does its action, the arrow opens the dropdown.
 * - **class** (optional) Additional CSS classes.
 * - **popup** (optional) Open the url in the modal dialog of the page instead of following it; the url
 *   (required then) answers with the content of the dialog, like the other popups of Admidio.
 *   **popupClass** (optional) is the size class of that dialog, e.g. `modal-lg`.
 * - **dataMessage** (optional) Ask for confirmation first, with this text (HTML) in a dialog. On
 *   "yes" the dialog runs the JavaScript of **dataHref** (required then), e.g.
 *   `redirectPost('<url>', {adm_csrf_token: '<token>'})` for an action that needs a POST. **buttons**
 *   (optional) are the buttons of the dialog; `yes-no` is the only value and the default.
 *
 * The name of a button is HTML, as for the buttons of the core, which get it from $gL10n->get(); so
 * are the message of a confirmation and the JavaScript of dataHref. A plugin encodes what it did not
 * write itself, e.g. a user name with SecurityUtils::encodeHTML(). The url is encoded by the template.
 * The ids of the buttons are unique; a second button with the same id is dropped. A popup or a
 * confirmation only works with a theme whose functions menu knows these keys; another theme renders
 * the button as a plain link to its url.
 *
 * Texts and URLs of the other filters are encoded by the templates. A filter that fails is logged and ignored, and so is
 * every entry that is not valid: a broken plugin must neither take the page frame down nor hide the
 * entries of the other plugins.
 *
 * **Code example**
 * ```
 * Hooks::addFilter('page_header_items', function (array $items, PagePresenter $page): array {
 *     $items[] = array('id' => 'myplugin_help', 'label' => 'PLG_MYPLUGIN_HELP', 'icon' => 'bi-question-circle',
 *                      'url' => ADMIDIO_URL . '/plugins/myplugin/modules/help.php');
 *     return $items;
 * }, 10, 2, 'myplugin-header');
 * ```
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
final class PageExtensions
{
    public const HOOK_HEADER_ITEMS = 'page_header_items';
    public const HOOK_USER_MENU_ITEMS = 'page_user_menu_items';
    public const HOOK_NOTICES = 'page_notices';
    public const HOOK_FUNCTION_ITEMS = 'page_function_items';

    public const DEFAULT_SEQUENCE = 100;

    private const ALERT_TYPES = array('primary', 'secondary', 'success', 'info', 'warning', 'danger', 'light', 'dark');

    /**
     * The class only offers static methods and must not be instantiated.
     */
    private function __construct()
    {
    }

    /**
     * The items of the header bar.
     * @param object $page The page that is rendered (a PagePresenter).
     * @return array<int,array<string,mixed>>
     */
    public static function getHeaderItems(object $page): array
    {
        return self::collect(self::HOOK_HEADER_ITEMS, $page, static fn(mixed $item): array => self::normalizeItem($item, true));
    }

    /**
     * The additional entries of the profile menu.
     * @param object $page The page that is rendered (a PagePresenter).
     * @return array<int,array<string,mixed>>
     */
    public static function getUserMenuItems(object $page): array
    {
        return self::collect(self::HOOK_USER_MENU_ITEMS, $page, static fn(mixed $item): array => self::normalizeItem($item, false));
    }

    /**
     * The notices above the content.
     * @param object $page The page that is rendered (a PagePresenter).
     * @return array<int,array<string,mixed>>
     */
    public static function getNotices(object $page): array
    {
        return self::collect(self::HOOK_NOTICES, $page, array(self::class, 'normalizeNotice'));
    }

    /**
     * The buttons below the headline, after the **page_function_items** filters have changed them. If a
     * filter fails, the buttons of the page are kept as they were; a button that is not valid is
     * dropped on its own.
     * @param object $page The page that is rendered (a PagePresenter).
     * @param array<array-key,array<string,mixed>> $items The buttons the page has, in the format of
     *                                                     MenuNode::getAllItems().
     * @return array<array-key,array<string,mixed>> The buttons keyed by their id, as MenuNode::getAllItems()
     *                                              returns them. Without a filter they are $items unchanged.
     */
    public static function getFunctionItems(object $page, array $items): array
    {
        if (!Hooks::hasFilter(self::HOOK_FUNCTION_ITEMS)) {
            return $items;
        }

        try {
            $filtered = Hooks::applyTypedFilters(self::HOOK_FUNCTION_ITEMS, array_values($items), $page);
        } catch (\Throwable $exception) {
            self::logError('The buttons of the page could not be filtered.', array('hook' => self::HOOK_FUNCTION_ITEMS, 'error' => $exception->getMessage()));
            return $items;
        }

        $valid = array();
        foreach ($filtered as $index => $item) {
            try {
                $button = self::normalizeFunctionItem($item, true);
                if (isset($valid[$button['id']])) {
                    throw new UnexpectedValueException('the id "' . $button['id'] . '" is already used by another button.');
                }
                // keyed by the id, as MenuNode::getAllItems() returns the buttons to the theme
                $valid[$button['id']] = $button;
            } catch (\Throwable $exception) {
                self::logError('A button of the page was ignored because it is invalid.', array(
                    'hook' => self::HOOK_FUNCTION_ITEMS,
                    'position' => $index,
                    'id' => is_array($item) && is_scalar($item['id'] ?? null) ? (string)$item['id'] : '',
                    'error' => $exception->getMessage()
                ));
            }
        }

        return $valid;
    }

    /**
     * Run one filter, check every entry and sort them by their sequence. A failing filter drops all
     * entries, because the list it should have passed on is lost; an invalid entry drops only itself,
     * whatever the check throws.
     * @param callable(mixed):array<string,mixed> $normalize Throws for an invalid entry.
     * @return array<int,array<string,mixed>>
     */
    private static function collect(string $hook, object $page, callable $normalize): array
    {
        if (!Hooks::hasFilter($hook)) {
            return array();
        }

        try {
            $entries = Hooks::applyTypedFilters($hook, array(), $page);
        } catch (\Throwable $exception) {
            self::logError('The page extensions could not be collected.', array('hook' => $hook, 'error' => $exception->getMessage()));
            return array();
        }

        $valid = array();
        foreach ($entries as $index => $entry) {
            try {
                $valid[] = $normalize($entry);
            } catch (\Throwable $exception) {
                self::logError('A page extension was ignored because it is invalid.', array(
                    'hook' => $hook,
                    'position' => $index,
                    'id' => is_array($entry) && is_scalar($entry['id'] ?? null) ? (string)$entry['id'] : '',
                    'error' => $exception->getMessage()
                ));
            }
        }

        return self::sortBySequence($valid);
    }

    /**
     * Sort entries by their sequence. The sort is stable: entries of the same sequence keep the
     * order in which the filters added them.
     * @param array<int,array<string,mixed>> $entries
     * @return array<int,array<string,mixed>>
     */
    private static function sortBySequence(array $entries): array
    {
        if (count($entries) < 2) {
            return $entries;
        }

        $sequences = array_column($entries, 'sequence');
        $positions = array_keys($entries);
        array_multisort($sequences, SORT_NUMERIC, $positions, SORT_NUMERIC, $entries);
        return $entries;
    }

    /**
     * Log an error if a logger is available.
     * @param string $message
     * @param array<string,mixed> $context
     * @return void
     */
    private static function logError(string $message, array $context): void
    {
        global $gLogger;

        if ($gLogger instanceof \Psr\Log\LoggerInterface) {
            $gLogger->error($message, $context);
        }
    }

    /**
     * Read a text field of an entry. A string or a number is accepted; anything else, e.g. an array or
     * an object, is refused before it is converted, because the conversion would fail or give "Array".
     * @param array<mixed> $entry
     * @param string $key
     * @param string $default The text if the field is missing.
     * @return string
     * @throws UnexpectedValueException
     */
    private static function text(array $entry, string $key, string $default = ''): string
    {
        $value = $entry[$key] ?? $default;
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            throw new UnexpectedValueException('the "' . $key . '" of an entry is a string.');
        }

        return (string)$value;
    }

    /**
     * Read the sequence of an entry.
     * @param array<mixed> $entry
     * @return int The sequence, DEFAULT_SEQUENCE if the field is missing.
     * @throws UnexpectedValueException
     */
    private static function sequence(array $entry): int
    {
        $value = $entry['sequence'] ?? self::DEFAULT_SEQUENCE;
        if (!is_numeric($value)) {
            throw new UnexpectedValueException('the "sequence" of an entry is a number.');
        }

        return (int)$value;
    }

    /**
     * Check a link or an image address. It may be relative or use http(s); an image may also be a
     * `data:image/` URL. Anything else, above all `javascript:`, is refused, because escaping it for
     * the attribute does not make it harmless.
     * @param string $url
     * @param string $key The name of the key, for the error message.
     * @param bool $isImage Whether the address is the source of an image.
     * @return string
     * @throws UnexpectedValueException
     */
    private static function checkUrl(string $url, string $key, bool $isImage): string
    {
        // browsers ignore whitespace and control characters in a scheme, so they must not hide one here
        $probe = strtolower((string)preg_replace('/[\x00-\x20]/', '', $url));
        if (preg_match('/^([a-z][a-z0-9+.-]*):/', $probe, $matches)
            && !in_array($matches[1], array('http', 'https'), true)
            && !($isImage && str_starts_with($probe, 'data:image/'))) {
            throw new UnexpectedValueException('the "' . $key . '" of an item is a relative or an http(s) URL.');
        }

        return $url;
    }

    /**
     * Check an item of the header bar or the profile menu and bring it into the form the templates use.
     * @param mixed $item
     * @param bool $allowChildren Whether the item may have **items**.
     * @param bool $isChild Whether the item is an entry of a dropdown; only such an entry may be a
     *                      **header** or a **divider**.
     * @return array{id:string, label:string, icon:string, image:string, url:string, popup:bool, popupClass:string, tooltip:string, class:string, active:bool, header:bool, divider:bool, sequence:int, items:array<int,array<string,mixed>>}
     * @throws UnexpectedValueException
     */
    public static function normalizeItem(mixed $item, bool $allowChildren, bool $isChild = false): array
    {
        if (!is_array($item)) {
            throw new UnexpectedValueException('an item is an array.');
        }

        if (!$isChild && (!empty($item['divider']) || !empty($item['header']))) {
            throw new UnexpectedValueException('only an entry of a dropdown may be a "divider" or a "header".');
        }
        $divider = !empty($item['divider']);
        $header = !$divider && !empty($item['header']);

        $id = self::text($item, 'id');
        if (($id !== '' || (!$divider && !$header)) && !preg_match('/^[a-z0-9][a-z0-9_-]*$/', $id)) {
            throw new UnexpectedValueException('an item needs an "id" of lowercase letters, digits, "-" and "_".');
        }

        $label = Language::translateIfTranslationStrId(self::text($item, 'label'));
        $icon = self::text($item, 'icon');
        $image = self::checkUrl(self::text($item, 'image'), 'image', true);
        $url = self::checkUrl(self::text($item, 'url'), 'url', false);
        if ($header && $label === '') {
            throw new UnexpectedValueException('a "header" needs a "label".');
        }
        if ($label === '' && $icon === '' && $image === '' && !$divider) {
            throw new UnexpectedValueException('an item needs a "label", an "icon" or an "image".');
        }
        $tooltip = Language::translateIfTranslationStrId(self::text($item, 'tooltip'));
        if ($label === '' && $tooltip === '' && !$divider) {
            throw new UnexpectedValueException('an item without a "label" needs a "tooltip", which becomes its accessible name.');
        }
        if ($icon !== '' && !preg_match('/^[a-z0-9 -]+$/', $icon)) {
            throw new UnexpectedValueException('the "icon" of an item is a Bootstrap icon class such as "bi-translate".');
        }
        if ($icon !== '' && !str_starts_with($icon, 'bi ')) {
            $icon = 'bi ' . $icon;
        }

        $children = array();
        if (!empty($item['items'])) {
            if (!$allowChildren || !is_array($item['items'])) {
                throw new UnexpectedValueException('only an item of the header bar may have "items", and they are a list.');
            }
            foreach ($item['items'] as $child) {
                $children[] = self::normalizeItem($child, false, true);
            }
            $children = self::sortBySequence($children);
        }

        return array(
            'id' => $id,
            'label' => $label,
            'icon' => $icon,
            'image' => $image,
            'url' => $url,
            'popup' => !empty($item['popup']) && $url !== '',
            'popupClass' => (string)preg_replace('/[^A-Za-z0-9 _-]/', '', self::text($item, 'popupClass')),
            'tooltip' => $tooltip,
            'class' => (string)preg_replace('/[^A-Za-z0-9 _-]/', '', self::text($item, 'class')),
            'active' => !empty($item['active']),
            'header' => $header,
            'divider' => $divider,
            'sequence' => self::sequence($item),
            'items' => $children
        );
    }

    /**
     * Check a button below the headline and bring it into the form menu.functions.tpl uses. The keys
     * of MenuNode are kept as they are, because the buttons of the core come with them; the keys of
     * a popup or a confirmation are only set if the button uses them.
     * @param mixed $item The button as the filter returned it.
     * @param bool $allowChildren Whether the button may have **items**, i.e. whether it is not itself
     *                            an entry of a dropdown.
     * @return array<string,mixed>
     * @throws UnexpectedValueException
     */
    public static function normalizeFunctionItem(mixed $item, bool $allowChildren): array
    {
        if (!is_array($item)) {
            throw new UnexpectedValueException('a button is an array.');
        }

        $id = self::text($item, 'id');
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $id)) {
            throw new UnexpectedValueException('a button needs an "id" of letters, digits, "-" and "_".');
        }
        $name = Language::translateIfTranslationStrId(self::text($item, 'name'));
        if ($name === '') {
            throw new UnexpectedValueException('a button needs a "name".');
        }
        $icon = self::text($item, 'icon');
        if ($icon !== '' && !preg_match('/^[a-z0-9 -]+$/', $icon)) {
            throw new UnexpectedValueException('the "icon" of a button is a Bootstrap icon class such as "bi-incognito".');
        }
        if (str_starts_with($icon, 'bi-')) {
            $icon = 'bi ' . $icon;
        }
        $badgeCount = $item['badgeCount'] ?? 0;
        if (!is_int($badgeCount) && !(is_string($badgeCount) && ctype_digit($badgeCount))) {
            throw new UnexpectedValueException('the "badgeCount" of a button is a number.');
        }

        $url = self::text($item, 'url', '#');
        $button = array(
            'id' => $id,
            'name' => $name,
            'url' => $url,
            'icon' => $icon,
            'badgeCount' => (int)$badgeCount,
            'description' => Language::translateIfTranslationStrId(self::text($item, 'description')),
            'class' => (string)preg_replace('/[^A-Za-z0-9 _-]/', '', self::text($item, 'class'))
        );

        if (!empty($item['popup'])) {
            if (str_ends_with($url, '#')) {
                throw new UnexpectedValueException('a button that opens a popup needs the "url" of the popup.');
            }
            $button['popup'] = true;
            $button['popupClass'] = (string)preg_replace('/[^A-Za-z0-9 _-]/', '', self::text($item, 'popupClass'));
        } elseif (isset($item['dataMessage'])) {
            $button['dataMessage'] = self::text($item, 'dataMessage');
            $button['dataHref'] = self::text($item, 'dataHref');
            $button['buttons'] = self::text($item, 'buttons', 'yes-no');
            if ($button['dataMessage'] === '' || $button['dataHref'] === '') {
                throw new UnexpectedValueException('a button that asks for confirmation needs a "dataMessage" and a "dataHref".');
            }
            if ($button['buttons'] !== 'yes-no') {
                throw new UnexpectedValueException('the "buttons" of a confirmation are "yes-no".');
            }
        }

        if (array_key_exists('items', $item)) {
            if (!$allowChildren || !is_array($item['items'])) {
                throw new UnexpectedValueException('only a button below the headline may have "items", and they are a list.');
            }
            $button['items'] = array();
            foreach ($item['items'] as $child) {
                $button['items'][] = self::normalizeFunctionItem($child, false);
            }
        }

        return $button;
    }

    /**
     * Check a notice and bring it into the form the templates use.
     * @param mixed $notice
     * @return array{id:string, type:string, html:string, sequence:int}
     * @throws UnexpectedValueException
     */
    public static function normalizeNotice(mixed $notice): array
    {
        if (!is_array($notice)) {
            throw new UnexpectedValueException('a notice is an array with an "id" and "html".');
        }
        $id = self::text($notice, 'id');
        $html = self::text($notice, 'html');
        if (!preg_match('/^[a-z0-9][a-z0-9_-]*$/', $id) || !isset($notice['html'])) {
            throw new UnexpectedValueException('a notice is an array with an "id" and "html".');
        }
        $type = self::text($notice, 'type', 'info');
        if (!in_array($type, self::ALERT_TYPES, true)) {
            throw new UnexpectedValueException('the "type" of a notice is one of ' . implode(', ', self::ALERT_TYPES) . '.');
        }

        return array(
            'id' => $id,
            'type' => $type,
            'html' => $html,
            'sequence' => self::sequence($notice)
        );
    }
}
