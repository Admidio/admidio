<?php

namespace Admidio\Tests\Integration\Preferences;

use Admidio\Infrastructure\Plugins\PluginRegistry;
use Admidio\Infrastructure\Plugins\PluginWidget;
use Admidio\Preferences\Service\PreferencesService;
use Admidio\Tests\Support\DatabaseTestCase;
use Admidio\UI\Presenter\PreferencesPresenter;

/**
 * The overview panel of the preferences: the number of columns of the overview and the order and
 * width of its widgets, from the rendered form through the save path into the database.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
final class OverviewPreferencesTest extends DatabaseTestCase
{
    /**
     * The session of the test run, restored after each test.
     */
    private mixed $previousSession;

    /**
     * Give the test its own session for the form objects and declare one overview widget of the
     * fixture plugin hello.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->previousSession = $GLOBALS['gCurrentSession'];
        $GLOBALS['gCurrentSession'] = new \Admidio\Session\Entity\Session($this->getDatabase(), COOKIE_PREFIX);

        PluginRegistry::setPluginsPath(dirname(__DIR__, 2) . '/fixtures/plugins');
        PluginRegistry::reset();
        PluginWidget::reset();
        PluginWidget::register(PluginRegistry::get('hello'), static fn(): string => '<p>Hello</p>');
    }

    /**
     * Restore the session, the plugin registry and the declared widgets.
     */
    protected function tearDown(): void
    {
        PluginWidget::reset();
        PluginRegistry::setPluginsPath(null);
        PluginRegistry::reset();
        $GLOBALS['gCurrentSession'] = $this->previousSession;

        parent::tearDown();
    }

    /**
     * @testdox The form offers the number of columns and stores the width of a widget with it
     */
    public function testFormSavesColumnsAndWidth(): void
    {
        $xpath = $this->renderForm();

        $this->assertSame(1, $xpath->query('//select[@name="overview_columns"]')->length);
        $this->assertSame('1', $this->inputValue($xpath, 'hello_overview_width'));
        $this->assertSame(1, $xpath->query('//div[@data-width-key="hello_overview_width" and contains(@class, "admidio-overview-width-1")]')->length);

        (new PreferencesService())->save('overview', array(
            'adm_csrf_token' => $this->inputValue($xpath, 'adm_csrf_token'),
            'overview_columns' => '3',
            'hello_overview_sequence' => '1',
            'hello_overview_width' => '2'
        ));

        $this->assertSame('3', $this->storedValue('overview_columns'));
        $this->assertSame('2', $this->storedValue('hello_overview_width'));

        // the form shows what was saved
        $xpath = $this->renderForm();
        $this->assertSame('2', $this->inputValue($xpath, 'hello_overview_width'));
        $this->assertSame(1, $xpath->query('//div[contains(@class, "admidio-overview-editor") and contains(@class, "admidio-overview-columns-3")]')->length);
    }

    /**
     * @testdox A widget is saved at most as wide as the overview has columns
     */
    public function testWidthIsLimitedToTheColumnsWhenSaved(): void
    {
        $xpath = $this->renderForm();

        (new PreferencesService())->save('overview', array(
            'adm_csrf_token' => $this->inputValue($xpath, 'adm_csrf_token'),
            'overview_columns' => '2',
            'hello_overview_sequence' => '1',
            'hello_overview_width' => '5'
        ));

        $this->assertSame('2', $this->storedValue('overview_columns'));
        $this->assertSame('2', $this->storedValue('hello_overview_width'));
    }

    /**
     * Render the overview form and return it ready for queries.
     * @return \DOMXPath
     */
    private function renderForm(): \DOMXPath
    {
        if (!defined('THEME_URL')) {
            define('THEME_URL', ADMIDIO_URL . '/themes/simple');
        }

        $presenter = new PreferencesPresenter();
        $presenter->getSmartyTemplate()->setTemplateDir(ADMIDIO_PATH . '/themes/simple/templates');
        $presenter->getSmartyTemplate()->setCompileDir(ADMIDIO_PATH . '/.phpunit.cache');

        $dom = new \DOMDocument();
        @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $presenter->createOverviewForm());

        return new \DOMXPath($dom);
    }

    /**
     * The value of an input of the rendered form.
     * @param \DOMXPath $xpath The rendered form.
     * @param string $name Name of the input.
     * @return string
     */
    private function inputValue(\DOMXPath $xpath, string $name): string
    {
        $input = $xpath->query('//input[@name="' . $name . '"]')->item(0);
        $this->assertNotNull($input, 'The form has no input ' . $name . '.');

        return $input->getAttribute('value');
    }

    /**
     * The value of a preference of the current organization as it is stored in the database.
     * @param string $name Name of the preference.
     * @return string|false False if the preference has no row.
     */
    private function storedValue(string $name): string|false
    {
        $sql = 'SELECT prf_value FROM ' . TBL_PREFERENCES . ' WHERE prf_org_id = ? AND prf_name = ?';

        return $this->getDatabase()
            ->queryPrepared($sql, array($GLOBALS['gCurrentOrgId'], $name))
            ->fetchColumn();
    }
}
