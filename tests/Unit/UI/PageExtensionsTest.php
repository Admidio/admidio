<?php

namespace Admidio\Tests\Unit\UI;

use Admidio\Hooks\Hooks;
use Admidio\Menu\ValueObject\MenuNode;
use Admidio\UI\Component\PageExtensions;
use PHPUnit\Framework\TestCase;
use Smarty\Smarty;
use stdClass;

/**
 * The filters page_header_items, page_user_menu_items, page_notices and page_function_items, and the
 * template parts that render the header items and the buttons below the headline.
 */
class PageExtensionsTest extends TestCase
{
    protected function setUp(): void
    {
        Hooks::reset();
    }

    protected function tearDown(): void
    {
        Hooks::reset();
    }

    public function testNothingIsDispatchedWithoutFilters(): void
    {
        $this->assertSame(array(), PageExtensions::getHeaderItems(new stdClass()));
        $this->assertSame(array(), PageExtensions::getNotices(new stdClass()));
    }

    public function testHeaderItemsAreNormalizedAndSortedBySequence(): void
    {
        $page = new stdClass();
        Hooks::addFilter(PageExtensions::HOOK_HEADER_ITEMS, function (array $items, object $received) use ($page): array {
            $this->assertSame($page, $received);
            $items[] = array('id' => 'second', 'label' => 'Second', 'url' => '/b');
            $items[] = array('id' => 'first', 'label' => 'Language', 'icon' => 'bi-translate', 'sequence' => 10, 'items' => array(
                array('id' => 'de', 'label' => 'Deutsch', 'url' => '/de', 'active' => true),
                array('divider' => true),
                array('id' => 'reset', 'label' => 'Default', 'url' => '/reset')
            ));
            return $items;
        }, 10, 2);

        $items = PageExtensions::getHeaderItems($page);

        $this->assertSame(array('first', 'second'), array_column($items, 'id'));
        $this->assertSame('bi bi-translate', $items[0]['icon']);
        $this->assertCount(3, $items[0]['items']);
        $this->assertTrue($items[0]['items'][0]['active']);
        $this->assertTrue($items[0]['items'][1]['divider']);
        $this->assertSame(PageExtensions::DEFAULT_SEQUENCE, $items[1]['sequence']);
    }

    public function testEqualSequencesKeepTheOrderOfTheFilters(): void
    {
        Hooks::addFilter(PageExtensions::HOOK_USER_MENU_ITEMS, fn(array $items): array => array_merge($items, array(
            array('id' => 'a', 'label' => 'A'), array('id' => 'b', 'label' => 'B'), array('id' => 'c', 'label' => 'C')
        )));

        $this->assertSame(array('a', 'b', 'c'), array_column(PageExtensions::getUserMenuItems(new stdClass()), 'id'));
    }

    public function testAFailingFilterDropsTheExtensionsInsteadOfBreakingThePage(): void
    {
        Hooks::addFilter(PageExtensions::HOOK_HEADER_ITEMS, fn(array $items): string => 'not a list');
        $this->assertSame(array(), PageExtensions::getHeaderItems(new stdClass()));

        Hooks::reset();
        Hooks::addFilter(PageExtensions::HOOK_HEADER_ITEMS, function (array $items): array {
            throw new \RuntimeException('broken plugin');
        });
        $this->assertSame(array(), PageExtensions::getHeaderItems(new stdClass()));
    }

    public function testAnInvalidEntryDropsOnlyItself(): void
    {
        Hooks::addFilter(PageExtensions::HOOK_HEADER_ITEMS, fn(array $items): array => array_merge($items, array(
            array('label' => 'no id'),
            array('id' => 'x', 'label' => 'X', 'icon' => '"><script>'),
            array('id' => 'divider', 'divider' => true),
            array('id' => 'heading', 'header' => true, 'label' => 'Heading'),
            array('id' => 'menu', 'label' => 'Menu', 'items' => array(array('header' => true))),
            array('id' => 'x" onmouseover="alert(1)', 'label' => 'Example', 'header' => true),
            array('id' => 'y" onmouseover="alert(1)', 'label' => 'Example', 'divider' => true),
            array('id' => 'child', 'label' => 'Child', 'items' => array(array('id' => 'z" onmouseover="alert(1)', 'label' => 'Z', 'header' => true))),
            array('id' => 'nameless', 'icon' => 'bi-gear', 'url' => '/settings'),
            array('id' => 'good', 'label' => 'Good')
        )));
        $this->assertSame(array('good'), array_column(PageExtensions::getHeaderItems(new stdClass()), 'id'),
            'an entry without id, with a bad icon or id, a divider or header outside a dropdown, a header without label'
            . ' and an icon without label or tooltip are dropped');

        Hooks::reset();
        Hooks::addFilter(PageExtensions::HOOK_USER_MENU_ITEMS, fn(array $items): array => array(
            array('id' => 'nested', 'label' => 'Nested', 'items' => array(array('id' => 'x', 'label' => 'X'))),
            array('divider' => true),
            array('id' => 'x" onmouseover="alert(1)', 'label' => 'Example', 'header' => true),
            array('id' => 'switch', 'label' => 'Switch')
        ));
        $this->assertSame(array('switch'), array_column(PageExtensions::getUserMenuItems(new stdClass()), 'id'),
            'the profile menu has no submenus, dividers or headings');
    }

    public function testAnEntryWithAFieldOfTheWrongTypeDropsOnlyItself(): void
    {
        Hooks::addFilter(PageExtensions::HOOK_HEADER_ITEMS, fn(array $items): array => array(
            array('id' => 'object_label', 'label' => new stdClass()),
            array('id' => 'array_url', 'label' => 'Array', 'url' => array('/x')),
            array('id' => new stdClass(), 'label' => 'Object id'),
            array('id' => 'object_sequence', 'label' => 'Sequence', 'sequence' => new stdClass()),
            array('id' => 'object_child', 'label' => 'Menu', 'items' => array(array('id' => 'c', 'label' => 'C', 'tooltip' => new stdClass()))),
            array('id' => 'good', 'label' => 'Good', 'sequence' => '20')
        ));
        $items = PageExtensions::getHeaderItems(new stdClass());
        $this->assertSame(array('good'), array_column($items, 'id'));
        $this->assertSame(20, $items[0]['sequence']);

        Hooks::addFilter(PageExtensions::HOOK_USER_MENU_ITEMS, fn(array $items): array => array(
            array('id' => 'broken', 'label' => 'Broken', 'url' => new stdClass()),
            array('id' => 'class', 'label' => 'Class', 'class' => array('x')),
            array('id' => 'good', 'label' => 'Good')
        ));
        $this->assertSame(array('good'), array_column(PageExtensions::getUserMenuItems(new stdClass()), 'id'));

        Hooks::addFilter(PageExtensions::HOOK_NOTICES, fn(array $notices): array => array(
            array('id' => 'broken', 'html' => new stdClass()),
            array('id' => array('x'), 'html' => 'x'),
            array('id' => 'type', 'html' => 'x', 'type' => new stdClass()),
            array('id' => 'good', 'html' => 'Good')
        ));
        $this->assertSame(array('good'), array_column(PageExtensions::getNotices(new stdClass()), 'id'));
    }

    public function testChildrenAreSortedBySequence(): void
    {
        Hooks::addFilter(PageExtensions::HOOK_HEADER_ITEMS, fn(array $items): array => array(
            array('id' => 'menu', 'label' => 'Menu', 'items' => array(
                array('id' => 'b', 'label' => 'B', 'sequence' => 50),
                array('id' => 'a', 'label' => 'A', 'sequence' => 10),
                array('divider' => true, 'sequence' => 20)
            ))
        ));

        $children = PageExtensions::getHeaderItems(new stdClass())[0]['items'];
        $this->assertSame(array('a', '', 'b'), array_column($children, 'id'));
        $this->assertTrue($children[1]['divider']);
    }

    /**
     * @return array<string,array{0:string,1:string,2:bool}>
     */
    public static function urlProvider(): array
    {
        return array(
            'relative' => array('url', '/modules/x.php?a=1', true),
            'http' => array('url', 'http://example.org/', true),
            'https' => array('url', 'HTTPS://example.org/', true),
            'javascript' => array('url', 'javascript:alert(1)', false),
            'hidden javascript' => array('url', " java\tscript:alert(1)", false),
            'data link' => array('url', 'data:text/html,<script>alert(1)</script>', false),
            'image https' => array('image', 'https://example.org/de.svg', true),
            'image data' => array('image', 'data:image/png;base64,AAAA', true),
            'image javascript' => array('image', 'javascript:alert(1)', false)
        );
    }

    /**
     * @dataProvider urlProvider
     */
    public function testOnlyRelativeAndHttpUrlsAreAccepted(string $key, string $url, bool $accepted): void
    {
        Hooks::addFilter(PageExtensions::HOOK_HEADER_ITEMS, fn(array $items): array => array(
            array('id' => 'item', 'label' => 'Item', $key => $url)
        ));

        $this->assertCount($accepted ? 1 : 0, PageExtensions::getHeaderItems(new stdClass()));
    }

    public function testNotices(): void
    {
        Hooks::addFilter(PageExtensions::HOOK_NOTICES, fn(array $notices): array => array_merge($notices, array(
            array('id' => 'impersonate', 'html' => '<strong>Acting as</strong>', 'type' => 'warning')
        )));

        $this->assertSame(
            array(array('id' => 'impersonate', 'type' => 'warning', 'html' => '<strong>Acting as</strong>', 'sequence' => 100)),
            PageExtensions::getNotices(new stdClass())
        );

        Hooks::addFilter(PageExtensions::HOOK_NOTICES, fn(array $notices): array => array_merge($notices, array(
            array('id' => 'bad', 'html' => 'x', 'type' => 'blinking')
        )));
        $this->assertSame(array('impersonate'), array_column(PageExtensions::getNotices(new stdClass()), 'id'), 'the invalid notice is dropped, the valid one kept');
    }

    public function testTemplateEncodesTextsAndUrls(): void
    {
        Hooks::addFilter(PageExtensions::HOOK_HEADER_ITEMS, fn(array $items): array => array(
            array('id' => 'menu', 'label' => '<b>Menu</b>', 'icon' => 'bi-list', 'items' => array(
                array('id' => 'one', 'label' => 'One & two', 'url' => '/x?a=1&b="2"', 'active' => true)
            )),
            array('id' => 'badge', 'label' => 'DevTools', 'class' => 'text-bg-warning'),
            array('id' => 'dialog', 'label' => 'Dialog', 'url' => '/dialog.php', 'popup' => true, 'popupClass' => 'modal-lg'),
            array('id' => 'icononly', 'icon' => 'bi-gear', 'tooltip' => 'Settings', 'url' => '/settings'),
            array('id' => 'flag', 'label' => 'de', 'image' => '/flags/de.svg?a=1&b=2', 'url' => '/x')
        ));

        $compile = sys_get_temp_dir() . '/admidio-page-extensions-' . bin2hex(random_bytes(6));
        $smarty = new Smarty();
        $smarty->setTemplateDir(dirname(__DIR__, 3) . '/themes/simple/templates');
        $smarty->setCompileDir($compile);
        $smarty->assign('headerItems', PageExtensions::getHeaderItems(new stdClass()));
        $html = $smarty->fetch('sys-template-parts/page.header-items.tpl');
        array_map('unlink', glob($compile . '/*') ?: array());
        @rmdir($compile);

        $this->assertStringContainsString('id="adm_header_item_menu"', $html);
        $this->assertStringContainsString('&lt;b&gt;Menu&lt;/b&gt;', $html);
        $this->assertStringContainsString('href="/x?a=1&amp;b=&quot;2&quot;"', $html);
        $this->assertStringContainsString('One &amp; two', $html);
        $this->assertStringContainsString('class="badge me-2 admidio-header-item text-bg-warning"', $html);
        $this->assertStringContainsString('admidio-header-item admidio-header-item-default', $html, 'an item without a class takes the header colors');
        $this->assertStringContainsString('<img class="admidio-header-item-image" src="/flags/de.svg?a=1&amp;b=2" alt="">', $html);
        $this->assertMatchesRegularExpression('/class="[^"]*openPopup"\s+href="javascript:void\(0\);" data-class="modal-lg" data-href="\/dialog.php"/', $html);
        $this->assertMatchesRegularExpression('/id="adm_header_item_dialog"[^>]*>\s*<span>Dialog<\/span>/', $html, 'a label without an icon is shown on small screens too');
        $this->assertMatchesRegularExpression('/id="adm_header_item_flag"[^>]*aria-label="de"[^>]*>.*<span class="d-none d-sm-inline">de<\/span>/s', $html, 'next to an image the label hides on small screens and names the item');
        $this->assertMatchesRegularExpression('/id="adm_header_item_icononly"[^>]*aria-label="Settings"/', $html, 'an icon without label is named by its tooltip');
        $this->assertStringContainsString('<i class="bi bi-gear" aria-hidden="true"></i>', $html);

        $smarty = new Smarty();
        $smarty->setTemplateDir(dirname(__DIR__, 3) . '/themes/simple/templates');
        $smarty->setCompileDir($compile);
        $this->assertSame('', trim($smarty->fetch('sys-template-parts/page.header-items.tpl')), 'a page frame without the variable renders nothing');
        array_map('unlink', glob($compile . '/*') ?: array());
        @rmdir($compile);
    }

    /**
     * The buttons of a page as MenuNode::getAllItems() returns them: keyed by their id.
     * @return array<string,array<string,mixed>>
     */
    private function coreButtons(): array
    {
        return array(
            'menu_item_history' => array('id' => 'menu_item_history', 'name' => 'Change history', 'url' => '/history.php?a=1&b=2',
                'icon' => 'bi bi-clock-history', 'badgeCount' => 0, 'description' => ''),
            'menu_item_print' => array('id' => 'menu_item_print', 'name' => 'Print', 'url' => 'javascript:void(0);',
                'icon' => 'bi bi-printer-fill', 'badgeCount' => 0, 'description' => '')
        );
    }

    /**
     * Render the functions menu with the given buttons.
     * @param array<int,array<string,mixed>> $buttons The buttons as PageExtensions::getFunctionItems() returns them.
     * @return string
     */
    private function renderFunctionsMenu(array $buttons): string
    {
        $compile = sys_get_temp_dir() . '/admidio-page-extensions-' . bin2hex(random_bytes(6));
        $smarty = new Smarty();
        $smarty->setTemplateDir(dirname(__DIR__, 3) . '/themes/simple/templates');
        $smarty->setCompileDir($compile);
        $smarty->registerPlugin('function', 'array_key_exists', 'Admidio\Infrastructure\Plugins\Smarty::arrayKeyExists');
        $smarty->assign('menuFunctions', $buttons);
        $smarty->assign('l10n', new class {
            /**
             * Return the translation ID itself, the template only needs some text.
             * @param string $textId The ID of the text.
             * @return string
             */
            public function get(string $textId): string
            {
                return $textId;
            }
        });
        $html = $smarty->fetch('sys-template-parts/menu.functions.tpl');
        array_map('unlink', glob($compile . '/*') ?: array());
        @rmdir($compile);

        return $html;
    }

    public function testWithoutFiltersTheButtonsOfThePageStayAsTheyAre(): void
    {
        $this->assertSame($this->coreButtons(), PageExtensions::getFunctionItems(new stdClass(), $this->coreButtons()),
            'a theme can still look up a button by its id');
    }

    public function testAFilterSeesTheButtonsOfThePageAndMayChangeThem(): void
    {
        $page = new stdClass();
        Hooks::addFilter(PageExtensions::HOOK_FUNCTION_ITEMS, function (array $items, object $received) use ($page): array {
            $this->assertSame($page, $received);
            $this->assertSame(array('menu_item_history', 'menu_item_print'), array_column($items, 'id'));
            $items = array_values(array_filter($items, fn(array $item): bool => $item['id'] !== 'menu_item_print'));
            array_unshift($items, array('id' => 'myplugin_act', 'name' => 'Act', 'icon' => 'bi-incognito', 'url' => '/act.php',
                'dataMessage' => 'Sure?', 'dataHref' => "redirectPost('/act.php', {})"));
            return $items;
        }, 10, 2);

        $items = PageExtensions::getFunctionItems($page, $this->coreButtons());

        $this->assertSame(array('myplugin_act', 'menu_item_history'), array_keys($items), 'the buttons stay keyed by their id');
        $this->assertSame('bi bi-incognito', $items['myplugin_act']['icon']);
        $this->assertSame('yes-no', $items['myplugin_act']['buttons']);
        $this->assertSame('/history.php?a=1&b=2', $items['menu_item_history']['url'], 'a button of the core keeps its url');
        $this->assertArrayNotHasKey('dataMessage', $items['menu_item_history']);
    }

    public function testAFailingFilterKeepsTheButtonsOfThePage(): void
    {
        Hooks::addFilter(PageExtensions::HOOK_FUNCTION_ITEMS, function (array $items): array {
            throw new \RuntimeException('broken plugin');
        });

        $this->assertSame(array('menu_item_history', 'menu_item_print'),
            array_column(PageExtensions::getFunctionItems(new stdClass(), $this->coreButtons()), 'id'));
    }

    public function testAnInvalidButtonDropsOnlyItself(): void
    {
        Hooks::addFilter(PageExtensions::HOOK_FUNCTION_ITEMS, fn(array $items): array => array_merge($items, array(
            array('name' => 'no id'),
            array('id' => 'noname'),
            array('id' => 'x" onclick="alert(1)', 'name' => 'Bad id'),
            array('id' => 'badicon', 'name' => 'Bad icon', 'icon' => '"><script>'),
            array('id' => 'badbadge', 'name' => 'Badge', 'badgeCount' => 'many'),
            array('id' => 'nested', 'name' => 'Nested', 'items' => array(array('id' => 'child', 'name' => 'Child', 'items' => array()))),
            'not an array',
            array('id' => 'nopopupurl', 'name' => 'Popup', 'popup' => true),
            array('id' => 'nohref', 'name' => 'Confirm', 'dataMessage' => 'Sure?'),
            array('id' => 'nomessage', 'name' => 'Confirm', 'dataMessage' => '', 'dataHref' => 'doIt()'),
            array('id' => 'otherbuttons', 'name' => 'Confirm', 'dataMessage' => 'Sure?', 'dataHref' => 'doIt()', 'buttons' => 'ok'),
            array('id' => 'menu_item_print', 'name' => 'Second print'),
            array('id' => 'menu', 'name' => 'Menu', 'url' => '#', 'items' => array(array('id' => 'entry', 'name' => 'Entry', 'url' => '/e')))
        )));

        $items = PageExtensions::getFunctionItems(new stdClass(), $this->coreButtons());

        $this->assertSame(array('menu_item_history', 'menu_item_print', 'menu'), array_keys($items));
        $this->assertSame('Print', $items['menu_item_print']['name'], 'a second button with the same id is dropped');
        $this->assertSame('entry', $items['menu']['items'][0]['id']);
    }

    public function testTheFunctionsMenuRendersPopupsAndConfirmations(): void
    {
        Hooks::addFilter(PageExtensions::HOOK_FUNCTION_ITEMS, fn(array $items): array => array_merge($items, array(
            array('id' => 'myplugin_dialog', 'name' => 'Dialog', 'url' => '/dialog.php?a=1&b=2', 'popup' => true,
                'popupClass' => 'modal-lg', 'class' => 'btn-secondary'),
            array('id' => 'myplugin_act', 'name' => 'Act', 'url' => '#', 'dataMessage' => 'Act as <strong>A & B</strong>?',
                'dataHref' => "redirectPost('/act.php', {adm_csrf_token: 'x\"y'})"),
            array('id' => 'myplugin_menu', 'name' => 'Menu', 'url' => '#', 'items' => array(
                array('id' => 'myplugin_entry', 'name' => 'Entry', 'url' => '/e', 'dataMessage' => 'Sure?', 'dataHref' => 'doIt()')
            ))
        )));

        $html = $this->renderFunctionsMenu(PageExtensions::getFunctionItems(new stdClass(), $this->coreButtons()));

        $this->assertMatchesRegularExpression('/id="menu_item_history" class="nav-link btn btn-primary"\s+href="\/history.php\?a=1&amp;b=2"/', $html,
            'a button of the core is rendered as before, with the url encoded');
        $this->assertMatchesRegularExpression('/id="myplugin_dialog" class="nav-link btn btn-primary btn-secondary openPopup"\s+'
            . 'href="javascript:void\(0\);" data-class="modal-lg" data-href="\/dialog.php\?a=1&amp;b=2"/', $html);
        $this->assertMatchesRegularExpression('/id="myplugin_act" class="nav-link btn btn-primary admidio-messagebox"\s+'
            . 'href="javascript:void\(0\);" data-buttons="yes-no" data-message="Act as &lt;strong&gt;A &amp; B&lt;\/strong&gt;\?" '
            . 'data-href="redirectPost\(&#039;\/act.php&#039;, \{adm_csrf_token: &#039;x&quot;y&#039;\}\)"/', $html);
        $this->assertMatchesRegularExpression('/id="myplugin_entry" class="dropdown-item icon-link admidio-messagebox"\s+href="javascript:void\(0\);"/', $html);
    }

    public function testADropdownWithAConfirmationBecomesASplitButton(): void
    {
        Hooks::addFilter(PageExtensions::HOOK_FUNCTION_ITEMS, fn(array $items): array => array_merge($items, array(
            array('id' => 'myplugin_confirm', 'name' => 'Confirm', 'class' => 'btn-secondary', 'dataMessage' => 'Sure?',
                'dataHref' => 'doIt()', 'items' => array(array('id' => 'myplugin_entry', 'name' => 'Entry', 'url' => '/e'))),
            array('id' => 'myplugin_menu', 'name' => 'Menu', 'class' => 'btn-secondary',
                'items' => array(array('id' => 'myplugin_other', 'name' => 'Other', 'url' => '/o')))
        )));

        $html = $this->renderFunctionsMenu(PageExtensions::getFunctionItems(new stdClass(), $this->coreButtons()));

        $this->assertMatchesRegularExpression('/<a id="myplugin_confirm" class="nav-link btn btn-primary btn-secondary admidio-messagebox"\s+'
            . 'href="javascript:void\(0\);" data-buttons="yes-no" data-message="Sure\?" data-href="doIt\(\)"/', $html,
            'the button keeps its confirmation, the arrow opens the dropdown');
        $this->assertStringContainsString('<a id="myplugin_menu" class="nav-link btn btn-primary dropdown-toggle btn-secondary" data-bs-toggle="dropdown"', $html,
            'a dropdown without an action of its own keeps its classes');
    }

    public function testACoreButtonOpensAPopupWithoutJavaScriptOfThePage(): void
    {
        $menu = new MenuNode('admidio-menu-functions');
        $menu->addItem('menu_item_profile_tfa', 'Two-factor', 'https://admidio.test/tfa.php?user_uuid=1', 'bi-shield-lock-fill',
            options: array('popup' => true));
        $menu->addItem('menu_item_contacts_create_contact', 'Create', 'https://admidio.test/new.php', 'bi-plus-circle-fill',
            options: array('popup' => true, 'class' => 'btn-secondary', 'unknown' => 'ignored'));
        Hooks::addFilter(PageExtensions::HOOK_FUNCTION_ITEMS, fn(array $items): array => $items);

        $items = PageExtensions::getFunctionItems(new stdClass(), $menu->getAllItems());
        $html = $this->renderFunctionsMenu($items);

        $this->assertSame(array_column($menu->getAllItems(), 'url', 'id'), array_column($items, 'url', 'id'),
            'a filter that changes nothing keeps the buttons of the core');
        $this->assertTrue($items['menu_item_profile_tfa']['popup']);
        $this->assertArrayNotHasKey('unknown', $items['menu_item_contacts_create_contact']);
        $this->assertMatchesRegularExpression('/id="menu_item_profile_tfa" class="nav-link btn btn-primary openPopup"\s+'
            . 'href="javascript:void\(0\);" data-class="" data-href="https:\/\/admidio.test\/tfa.php\?user_uuid=1"/', $html);
        $this->assertMatchesRegularExpression('/id="menu_item_contacts_create_contact" class="nav-link btn btn-primary btn-secondary openPopup"/', $html);
    }
}
