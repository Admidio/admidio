<?php

namespace Admidio\Tests\Integration\UI;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Smarty\Smarty;

class ListFunctionsTemplateTest extends TestCase
{
    private Smarty $smarty;
    private string $compileDirectory;

    /**
     * Configure Smarty and the default plugin management permissions for template tests.
     */
    protected function setUp(): void
    {
        $this->compileDirectory = sys_get_temp_dir() . '/admidio-list-actions-' . bin2hex(random_bytes(8));
        $this->smarty = new Smarty();
        $this->smarty->setTemplateDir(dirname(__DIR__, 3) . '/themes/simple/templates');
        $this->smarty->setCompileDir($this->compileDirectory);
        $this->smarty->registerPlugin('function', 'array_key_exists', 'Admidio\Infrastructure\Plugins\Smarty::arrayKeyExists');
        $this->smarty->registerPlugin('function', 'list_actions', 'Admidio\UI\Component\ListActions::smartyFunction');
        $this->smarty->assign('canManageInstallation', true);
        $this->smarty->assign('crashedPlugins', array());
        $this->smarty->assign('l10n', new class {
            public function get(string $key): string
            {
                return $key;
            }
        });
    }

    protected function tearDown(): void
    {
        foreach (glob($this->compileDirectory . '/*') ?: array() as $file) {
            unlink($file);
        }
        if (is_dir($this->compileDirectory)) {
            rmdir($this->compileDirectory);
        }
    }

    private function render(array $actions, bool $cardActions = false): DOMXPath
    {
        $template = $this->smarty->createTemplate('sys-template-parts/list.functions.tpl');
        $template->assign('data', array('uuid' => 'test', 'actions' => $actions));
        $template->assign('cardActions', $cardActions);
        $html = $template->fetch();
        $document = new DOMDocument();
        $document->loadHTML('<html><body>' . $html . '</body></html>');
        return new DOMXPath($document);
    }

    public function testMoveActionsEscapeLabelsAndPreserveSortingHooks(): void
    {
        $label = 'Move "A & B" <up>';
        foreach (array('UP', 'DOWN', 'FREE') as $direction) {
            foreach (array(false, true) as $showText) {
                $template = $this->smarty->createTemplate('sys-template-parts/list.move.tpl');
                $template->assign('moveActions', array(array(
                    'direction' => $direction, 'label' => $label, 'showText' => $showText,
                    'class' => 'admidio-test-move', 'attributes' => array('data-id' => '"A & B" <id>')
                )));
                $document = new DOMDocument();
                $document->loadHTML('<html><body>' . $template->fetch() . '</body></html>');
                $xpath = new DOMXPath($document);
                $link = $xpath->query('//a')->item(0);
                self::assertSame($label, $link->getAttribute('aria-label'));
                self::assertSame($label, trim($link->textContent));
                self::assertSame('"A & B" <id>', $link->getAttribute('data-id'));
                self::assertStringContainsString('admidio-test-move', $link->getAttribute('class'));
                self::assertSame(!$showText, str_contains($link->getAttribute('class'), 'admidio-icon-link'));
                self::assertSame($direction !== 'FREE', $link->hasAttribute('data-direction'));
                if ($direction !== 'FREE') {
                    self::assertSame($direction, $link->getAttribute('data-direction'));
                }
                $icon = $xpath->query('//a/i')->item(0);
                $iconClass = array('UP' => 'bi-arrow-up-circle-fill', 'DOWN' => 'bi-arrow-down-circle-fill', 'FREE' => 'bi-arrows-move handle');
                self::assertSame('bi ' . $iconClass[$direction], $icon->getAttribute('class'));
                self::assertSame(!$showText, $icon->hasAttribute('data-bs-toggle'));
                self::assertSame(!$showText, $icon->hasAttribute('title'));
                if (!$showText) {
                    self::assertSame($label, $icon->getAttribute('title'));
                }
                self::assertCount($showText ? 0 : 1, $xpath->query('//span[@class="visually-hidden"]'));
            }
        }
    }

    public function testSsoClientCellsEscapeSearchAndOrderAttributes(): void
    {
        $label = 'Enabled "A & B" <client>';
        foreach (array('sso_saml_clients', 'sso_oidc_clients') as $module) {
            foreach (array(false, true) as $aligned) {
                $template = $this->smarty->createTemplate('modules/' . $module . '.list.tpl');
                $template->assign('headers', array('Status', 'Name'));
                $template->assign('rows', array(array('id' => 'client_test', 'enabledLabel' => $label, 'data' => array('Enabled', 'Client'))));
                if ($aligned) {
                    $template->assign('columnAlign', array('center', 'left'));
                }
                $html = $template->fetch();
                self::assertStringNotContainsString(' ">', $html);
                $document = new DOMDocument();
                $document->loadHTML($html);
                $xpath = new DOMXPath($document);
                $cells = $xpath->query('//tbody/tr/td');
                self::assertCount(2, $cells);
                self::assertSame($label, $cells->item(0)->getAttribute('data-order'));
                self::assertSame($label, $cells->item(0)->getAttribute('data-search'));
                self::assertFalse($cells->item(1)->hasAttribute('data-order'));
                self::assertFalse($cells->item(1)->hasAttribute('data-search'));
                foreach ($cells as $key => $cell) {
                    self::assertSame($aligned, $cell->hasAttribute('style'));
                    if ($aligned) {
                        self::assertSame('text-align:' . array('center', 'left')[$key] . ';', $cell->getAttribute('style'));
                    }
                }
            }
        }
    }

    public function testResponsiveActionCounts(): void
    {
        foreach (array(0, 1, 2, 3, 5) as $count) {
            $actions = array_fill(0, $count, array('url' => '/edit', 'icon' => 'bi bi-pencil-square', 'tooltip' => 'Edit'));
            $xpath = $this->render($actions);
            $direct = $xpath->query('//a[@href="/edit" and contains(@class, "admidio-icon-link")]');
            self::assertCount($count > 2 ? 1 : $count, $direct);
            foreach ($direct as $link) {
                self::assertSame($count > 2, str_contains($link->getAttribute('class'), 'd-none d-md-inline-flex'));
            }
            self::assertCount($count > 2 ? 1 : 0, $xpath->query('//a[@data-bs-toggle="dropdown"]'));
            self::assertCount($count > 2 ? $count : 0, $xpath->query('//li'));
            self::assertCount($count > 2 ? 1 : 0, $xpath->query('//li[@class="d-md-none"]'));
        }
    }

    public function testCardsShowAllIconsOnDesktopAndAllMenuEntriesOnPhones(): void
    {
        foreach (array(0, 1, 2, 3, 5) as $count) {
            $actions = array_fill(0, $count, array('url' => '/edit', 'icon' => 'bi bi-pencil-square', 'tooltip' => 'Edit'));
            $xpath = $this->render($actions, true);
            self::assertCount($count, $xpath->query('//a[@href="/edit" and contains(@class, "d-none d-md-inline-flex")]'));
            self::assertCount($count, $xpath->query('//li'));
            self::assertCount(0, $xpath->query('//li[@class="d-md-none"]'));
            self::assertCount($count > 0 ? 1 : 0, $xpath->query('//div[@class="dropdown d-md-none"]/a[@data-bs-toggle="dropdown"]'));
        }
    }

    public function testDialogAndCustomActionAttributesSurviveOverflow(): void
    {
        $xpath = $this->render(array(
            array('popup' => true, 'popupClass' => 'modal-xl', 'dataHref' => '/edit', 'icon' => 'bi bi-pencil-square', 'tooltip' => 'Edit'),
            array('dataMessage' => 'Delete "A & B"?', 'dataHref' => "callUrlHideElement('row_test', '/delete', 'csrf')", 'messageType' => 'warning', 'messageTitle' => 'Warning "A & B"', 'confirmLabel' => 'Delete', 'cancelLabel' => 'Cancel', 'icon' => 'bi bi-trash', 'tooltip' => 'Delete'),
            array('class' => 'admidio-field-move', 'attributes' => array('data-uuid' => 'test', 'data-direction' => 'UP', 'data-target' => 'row_test'), 'icon' => 'bi bi-arrow-up', 'tooltip' => 'Move up')
        ));
        self::assertCount(2, $xpath->query('//a[contains(@class, "openPopup") and @data-class="modal-xl" and @data-href="/edit"]'));
        $delete = $xpath->query('//a[contains(@class, "admidio-messagebox")]')->item(0);
        self::assertSame('Delete "A & B"?', $delete->getAttribute('data-message'));
        self::assertSame("callUrlHideElement('row_test', '/delete', 'csrf')", $delete->getAttribute('data-href'));
        self::assertSame('yes-no', $delete->getAttribute('data-buttons'));
        self::assertSame('warning', $delete->getAttribute('data-type'));
        self::assertSame('Warning "A & B"', $delete->getAttribute('data-title'));
        self::assertSame('Delete', $delete->getAttribute('data-confirm-label'));
        self::assertSame('Cancel', $delete->getAttribute('data-cancel-label'));
        self::assertCount(1, $xpath->query('//a[contains(@class, "admidio-field-move") and @data-direction="UP" and @data-uuid="test" and @data-target="row_test"]'));
    }

    public function testInformationDialogDoesNotOfferDestructiveConfirmation(): void
    {
        $xpath = $this->render(array(array('dataMessage' => 'Already borrowed', 'attributes' => array('data-type' => 'warning'), 'icon' => 'bi bi-box-arrow-right', 'tooltip' => 'Already borrowed')));
        $link = $xpath->query('//a[contains(@class, "admidio-messagebox")]')->item(0);
        self::assertSame('warning', $link->getAttribute('data-type'));
        self::assertFalse($link->hasAttribute('data-buttons'));
        self::assertFalse($link->hasAttribute('data-href'));
    }

    /**
     * @dataProvider pluginVersions
     */
    public function testPluginsUseListRulesInTheTableAndCardRulesOnPhones(string $version, string $prereleaseLabel): void
    {
        $requiresConfirmation = $prereleaseLabel !== '';
        $entry = array(
            'id' => 'example', 'name' => 'Example', 'icon' => '', 'description' => '',
            'author' => '', 'url' => '', 'version' => $version,
            'prereleaseLabel' => $prereleaseLabel,
            'versionState' => 'current', 'versionHint' => '', 'notes' => array(), 'diagnostics' => array(),
            'toggle' => array(
                'icon' => $requiresConfirmation ? 'bi bi-toggle-off' : 'bi bi-toggle-on',
                'class' => $requiresConfirmation ? 'text-secondary' : 'text-success',
                'label' => $requiresConfirmation ? 'Disabled' : 'Enabled',
                'tooltip' => $requiresConfirmation ? 'Enable' : 'Disable',
                'prereleaseConfirmation' => $requiresConfirmation ? '1' : '0',
                'dataHref' => "togglePlugin(this, '" . ($requiresConfirmation ? '/enable' : '/disable') . "', 'csrf', '/refresh')"
            ),
            'actions' => array(
                array('url' => '/settings', 'icon' => 'bi bi-gear', 'tooltip' => 'Settings'),
                array('url' => '/history', 'icon' => 'bi bi-clock-history', 'tooltip' => 'History')
            )
        );
        $this->smarty->assign('failures', array());
        $this->smarty->assign('list', array(array('id' => 'group', 'name' => 'Group', 'entries' => array($entry))));
        $html = $this->smarty->fetch('modules/plugins.list.tpl');
        $document = new DOMDocument();
        $document->loadHTML($html);
        $xpath = new DOMXPath($document);
        self::assertCount(1, $xpath->query('//a[@data-bs-toggle="dropdown"]'));
        self::assertCount(2, $xpath->query('//a[@onclick]'));
        self::assertCount(1, $xpath->query('//tr/td[1]/a[@onclick]'));
        self::assertCount(1, $xpath->query('//div[contains(@class, "card-header")]/a[@onclick]'));
        self::assertCount(1, $xpath->query('//a[contains(@class, "d-none d-md-inline-flex") and @href="/settings"]'));
        self::assertCount(1, $xpath->query('//*[@id="adm_dropdown_menu_button_mobile_example"]'));
        foreach ($xpath->query('//a[@onclick]') as $toggle) {
            self::assertSame($entry['toggle']['dataHref'], $toggle->getAttribute('onclick'));
            self::assertSame($entry['toggle']['prereleaseConfirmation'], $toggle->getAttribute('data-prerelease-confirmation'));
        }
        $badges = $xpath->query('//span[contains(@class, "badge")]');
        self::assertCount($requiresConfirmation ? 2 : 0, $badges);
        foreach ($badges as $badge) {
            self::assertSame($prereleaseLabel, $badge->textContent);
        }
    }

    /**
     * The plugin list shows one version column, and a plugin the store has a newer release for is
     * marked as such in the table and in the card - not as up to date next to its update action.
     */
    public function testPluginsShowOneVersionWithTheStoreUpdateHint(): void
    {
        $entry = array(
            'id' => 'example', 'name' => 'Example', 'icon' => '', 'description' => '',
            'author' => '', 'url' => '', 'version' => '1.2.0', 'prereleaseLabel' => '',
            'versionState' => 'store_update', 'versionHint' => 'Version 1.3.0 is available.',
            'notes' => array(), 'diagnostics' => array(), 'toggle' => null, 'actions' => array()
        );
        $this->smarty->assign('failures', array());
        $this->smarty->assign('list', array(array('id' => 'group', 'name' => 'Group', 'entries' => array($entry))));
        $html = $this->smarty->fetch('modules/plugins.list.tpl');
        $document = new DOMDocument();
        $document->loadHTML($html);
        $xpath = new DOMXPath($document);

        self::assertCount(5, $xpath->query('//table[@id="adm_table_plugins"]/thead/tr/th'));
        self::assertCount(2, $xpath->query('//small[normalize-space()="Version 1.3.0 is available."]'));
        self::assertCount(2, $xpath->query('//i[contains(@class, "bi-exclamation-triangle-fill")]'));
        self::assertCount(0, $xpath->query('//i[contains(@class, "bi-check-circle-fill")]'));
    }

    /**
     * Verify that child organizations see disabled plugin switches and can open settings on desktop and mobile.
     */
    public function testPluginsOnlyOfferSettingsInChildOrganizations(): void
    {
        $entry = array(
            'id' => 'example', 'name' => 'Example', 'icon' => '', 'description' => '',
            'author' => '', 'url' => '', 'version' => '1.0', 'prereleaseLabel' => '',
            'versionState' => 'current', 'versionHint' => '', 'notes' => array(), 'diagnostics' => array(),
            'toggle' => array('label' => 'SYS_DISABLED', 'icon' => 'bi bi-toggle-off'),
            'actions' => array()
        );
        $enabledEntry = array_replace($entry, array(
            'id' => 'enabled_example',
            'toggle' => array('label' => 'SYS_ENABLED', 'icon' => 'bi bi-toggle-on'),
            'actions' => array(array(
                'id' => 'settings', 'popup' => true, 'dataHref' => '/settings',
                'icon' => 'bi bi-gear', 'tooltip' => 'SYS_PLUGIN_PREFERENCES'
            ))
        ));
        $this->smarty->assign('canManageInstallation', false);
        $this->smarty->assign('failures', array());
        $this->smarty->assign('list', array(array('id' => 'group', 'name' => 'Group', 'entries' => array($entry, $enabledEntry))));
        $html = $this->smarty->fetch('modules/plugins.list.tpl');
        $document = new DOMDocument();
        $document->loadHTML($html);
        $xpath = new DOMXPath($document);

        self::assertStringContainsString('SYS_PLUGINS_ARE_MANAGED_BY_THE_PARENT_ORGANIZATION', $html);
        self::assertCount(2, $xpath->query('//button[@disabled and @aria-label="SYS_DISABLED"]/i[contains(@class, "bi-toggle-off")]'));
        self::assertCount(2, $xpath->query('//button[@disabled and @aria-label="SYS_ENABLED"]/i[contains(@class, "bi-toggle-on")]'));
        self::assertCount(1, $xpath->query('//tr[@id="adm_plugin_entry_enabled_example"]//a[@data-action-id="settings" and @data-href="/settings"]'));
        self::assertCount(1, $xpath->query('//div[@id="adm_plugin_card_entry_enabled_example"]//a[@data-action-id="settings" and @data-href="/settings"]'));
        self::assertCount(0, $xpath->query('//a[@onclick or @data-bs-toggle="dropdown" or (@data-href and not(@data-action-id="settings"))]'));
    }

    /** @return array<string,array{0: string, 1: string}> */
    public static function pluginVersions(): array
    {
        return array(
            'stable' => array('1.0', ''),
            'dev' => array('1.0.0-dev.20261110', 'Dev'),
            'alpha' => array('1.0.0-alpha.1', 'Alpha'),
            'beta' => array('1.0.0-beta.1', 'Beta'),
            'rc' => array('1.0.0-rc.1', 'RC')
        );
    }

    public function testReservationActionsKeepTheirAjaxAndCommentAttributes(): void
    {
        $this->smarty->assign('reservationList', array(
            'headers' => array_fill(0, 8, 'Column'),
            'rows' => array(array(
                'id' => 'reservation_test', 'status' => 'pending', 'statusIcon' => 'bi-clock', 'statusLabel' => 'Pending',
                'beginIso' => '', 'endIso' => '', 'timestampIso' => '', 'beginDateTimeIso' => '', 'endDateTimeIso' => '',
                'itemName' => 'Item', 'requester' => 'User', 'email' => '', 'timestamp' => '', 'begin' => '', 'end' => '',
                'originUrl' => '', 'origin' => '', 'mailUrl' => 'mailto:user@example.org', 'comment' => 'Comment "A & B"',
                'actions' => array(
                    array('id' => 'approve', 'url' => '/approve', 'icon' => 'bi-check', 'label' => 'Approve'),
                    array('id' => 'reject', 'url' => '/reject', 'icon' => 'bi-x', 'label' => 'Reject')
                )
            ))
        ));
        $html = $this->smarty->fetch('modules/inventory.reservations.list.tpl');
        $document = new DOMDocument();
        $document->loadHTML($html);
        $xpath = new DOMXPath($document);
        self::assertCount(1, $xpath->query('//a[@data-bs-toggle="dropdown"]'));
        self::assertCount(2, $xpath->query('//a[contains(@class, "admidio-inventory-reservation-update") and @data-url="/approve" and @data-row-id="reservation_test"]'));
        // every status action keeps its own stable ID, so plugins can tell approve and reject apart
        self::assertCount(2, $xpath->query('//a[@data-action-id="approve" and @data-url="/approve"]'));
        self::assertCount(1, $xpath->query('//a[@data-action-id="reject" and @data-url="/reject"]'), 'only in the menu');
        self::assertSame('Comment "A & B"', $xpath->query('//a[@data-comment]')->item(0)->getAttribute('data-comment'));
        self::assertCount(1, $xpath->query('//a[@href="mailto:user@example.org"]'));
    }


    public function testProfileInventoryDropdownIdsAreUniqueAcrossBothTables(): void
    {
        $actions = array(
            array('url' => '/borrow', 'icon' => 'bi bi-box-arrow-right', 'tooltip' => 'Borrow'),
            array('url' => '/edit', 'icon' => 'bi bi-pencil-square', 'tooltip' => 'Edit'),
            array('url' => '/copy', 'icon' => 'bi bi-copy', 'tooltip' => 'Copy')
        );
        $list = array('headers' => array('Item', 'Actions'), 'column_align' => array('start', 'end'), 'rows' => array(
            array('item_uuid' => 'same_item', 'data' => array('Item'), 'actions' => $actions)
        ));
        $this->smarty->assign('viewType', 'tab');
        $this->smarty->assign('keeperList', $list);
        $this->smarty->assign('receiverList', $list);
        $this->smarty->assign('keeperListHeader', 'Keeper');
        $this->smarty->assign('receiverListHeader', 'Receiver');
        $html = $this->smarty->fetch('modules/profile.view.inventory.tpl');
        $document = new DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $dropdowns = $xpath->query('//a[@data-bs-toggle="dropdown"]');
        self::assertCount(2, $dropdowns);
        self::assertNotSame($dropdowns->item(0)->getAttribute('id'), $dropdowns->item(1)->getAttribute('id'));
        self::assertCount(2, $xpath->query('//a[contains(@class, "d-none d-md-inline-flex") and @href="/borrow"]'));
    }


    private function renderList(array $actions, string $listId, array $row = array()): DOMXPath
    {
        $template = $this->smarty->createTemplate('sys-template-parts/list.functions.tpl');
        $template->assign('data', array('uuid' => 'test', 'actions' => $actions));
        $template->assign('listId', $listId);
        $template->assign('listRow', $row);
        $document = new DOMDocument();
        $document->loadHTML('<html><body>' . $template->fetch() . '</body></html>');
        return new DOMXPath($document);
    }

    public function testListRowActionsFilterChangesTheRenderedIcons(): void
    {
        \Admidio\Hooks\Hooks::reset();
        \Admidio\Hooks\Hooks::addFilter('list_row_actions', static function (array $actions, string $listId, array $row) {
            if ($listId !== 'example') {
                return $actions;
            }
            $actions = array_values(array_filter($actions, static fn($action) => ($action['id'] ?? '') !== 'delete'));
            array_unshift($actions, array('id' => 'locked', 'icon' => 'bi bi-shield-lock', 'tooltip' => 'Locked ' . $row['name']));
            return $actions;
        });

        try {
            $core = array(
                array('id' => 'edit', 'url' => '/edit', 'icon' => 'bi bi-pencil-square', 'tooltip' => 'Edit'),
                array('id' => 'delete', 'url' => '/delete', 'icon' => 'bi bi-trash', 'tooltip' => 'Delete'),
            );
            $xpath = $this->renderList($core, 'example', array('name' => 'X'));
            self::assertCount(0, $xpath->query('//a[@data-action-id="delete"]'));
            self::assertCount(1, $xpath->query('//a[@data-action-id="edit"]'));
            $locked = $xpath->query('//a[@data-action-id="locked"]');
            self::assertCount(1, $locked);
            self::assertSame('javascript:void(0);', $locked->item(0)->getAttribute('href'), 'an informational action does nothing');
            self::assertSame('Locked X', $locked->item(0)->getAttribute('aria-label'));

            // another list, and a list without an ID, are not touched
            self::assertCount(1, $this->renderList($core, 'other')->query('//a[@data-action-id="delete"]'));
            self::assertCount(1, $this->render($core)->query('//a[@href="/delete"]'));
        } finally {
            \Admidio\Hooks\Hooks::reset();
        }
    }

    public function testCardsApplyTheFilterOnceEvenWithoutCoreActions(): void
    {
        $calls = 0;
        \Admidio\Hooks\Hooks::reset();
        \Admidio\Hooks\Hooks::addFilter('list_row_actions', static function (array $actions, string $listId, array $row) use (&$calls) {
            if ($listId === 'announcements') {
                $calls++;
                $actions[] = array('id' => 'example_read', 'url' => '/read/' . $row['uuid'], 'icon' => 'bi bi-eye', 'tooltip' => 'Read');
            }
            return $actions;
        });

        try {
            $this->smarty->assign('urlAdmidio', '');
            $this->smarty->assign('pagination', '');
            $this->smarty->assign('cards', array(array(
                'uuid' => 'readonly', 'title' => 'Title', 'description' => '', 'userCreatedProfilePhotoUrl' => '',
                'userCreatedName' => '', 'userCreatedTimestamp' => '', 'categoryUUID' => '', 'category' => '',
                'editable' => false
            )));
            $document = new DOMDocument();
            $document->loadHTML($this->smarty->fetch('modules/announcements.cards.tpl'), LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($document);
            // a plugin action appears on a card the user may not edit, and only once
            self::assertCount(2, $xpath->query('//a[@data-action-id="example_read" and @href="/read/readonly"]'), 'icon and phone menu entry');
            self::assertSame(1, $calls);
        } finally {
            \Admidio\Hooks\Hooks::reset();
        }
    }

    public function testCardsWithoutAnyActionsRenderNoActionArea(): void
    {
        $this->smarty->assign('urlAdmidio', '');
        $this->smarty->assign('pagination', '');
        $this->smarty->assign('cards', array(array(
            'uuid' => 'readonly', 'title' => 'Title', 'description' => '', 'userCreatedProfilePhotoUrl' => '',
            'userCreatedName' => '', 'userCreatedTimestamp' => '', 'categoryUUID' => '', 'category' => '',
            'editable' => false
        )));
        $document = new DOMDocument();
        $document->loadHTML($this->smarty->fetch('modules/announcements.cards.tpl'), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        self::assertCount(0, $xpath->query('//div[contains(@class, "admidio-functions")]'));
        self::assertCount(0, $xpath->query('//div[contains(@class, "col-auto ms-auto")]'));
    }
}
