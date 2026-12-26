<?php
/**
 * Plugin Lifecycle Tests
 *
 * Tests PluginInstaller against a real database. Installing, updating, enabling, disabling and
 * removing a plugin each write to the component table, to the preferences of every organization, to
 * the menu and to the file system, so none of them can be described without a database - which is
 * why the unit test beside this one can only cover the guard that refuses a built-in plugin.
 *
 * The plugin under test is a copy of tests/fixtures/plugins/hello in a directory of the test run,
 * because removing a plugin deletes its files, and the pages are published into a directory of the
 * test run as well. Neither plugins/ nor modules/ of the checkout is touched.
 */

namespace Admidio\Tests\Integration\Plugins;

use Admidio\Hooks\Hooks;
use Admidio\Infrastructure\Cli\CliApplication;
use Admidio\Infrastructure\Cli\CoreTasks;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\InstallationSettings;
use Admidio\Infrastructure\Plugins\LegacyConfig;
use Admidio\Infrastructure\Plugins\Plugin;
use Admidio\Infrastructure\Plugins\PluginInstaller;
use Admidio\Infrastructure\Plugins\PluginLoader;
use Admidio\Infrastructure\Plugins\PluginPackage;
use Admidio\Infrastructure\Plugins\PluginPages;
use Admidio\Infrastructure\Plugins\PluginRegistry;
use Admidio\Infrastructure\Plugins\PluginStore;
use Admidio\Infrastructure\Plugins\PluginUninstallScriptException;
use Admidio\Infrastructure\Utils\FileSystemUtils;
use Admidio\Menu\Entity\MenuEntry;
use Admidio\Preferences\Service\PreferenceDefinitions;
use Admidio\Preferences\Service\PreferencesService;
use Admidio\Session\Entity\Session;
use Admidio\Tests\Support\AdmidioTestFixture;
use Admidio\Tests\Support\FilesystemTestCase;
use Admidio\Tests\Support\PermissionContext;
use Admidio\UI\Presenter\FormPresenter;
use Admidio\UI\Presenter\PagePresenter;
use Admidio\UI\Presenter\PluginsPresenter;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Smarty\Template;
use ZipArchive;

/**
 * Verify plugin lifecycle operations with real organizations and isolated plugin files.
 */
class PluginInstallerTest extends FilesystemTestCase
{
    use PermissionContext;

    /**
     * The fixture plugin, and the version its manifest declares.
     */
    private const PLUGIN_ID = 'hello';
    private const PLUGIN_VERSION = '1.2.0';

    /**
     * A plugin that requires "hello", so that a requirement can be left unsatisfied.
     */
    private const DEPENDENT_ID = 'dependent';

    /**
     * The commands are called directly. As json-api they collect what they would print.
     */
    private const CLI_OPTIONS = array('format' => 'json-api');

    /**
     * The node "Extensions" of the standard menu, below which a plugin gets its entry.
     */
    private const EXTENSIONS_NODE_ID = 3;

    /**
     * The directories the plugin classes are pointed at for the duration of one test.
     */
    private string $pluginsPath = '';
    private string $modulesPath = '';

    /**
     * The preferences registered before the test. Loading a plugin registers the ones of its
     * manifest for the rest of the process, and a test that rewrites the manifest of the fixture
     * re-encodes the values of an enum as a list; the next load of the plugin would then conflict
     * with what an earlier test registered, which a request of its own never sees.
     * @var array<string,mixed>
     */
    private array $registeredPreferences = array();

    protected function setUp(): void
    {
        parent::setUp();

        $this->registeredPreferences = (new ReflectionProperty(PreferenceDefinitions::class, 'registered'))->getValue();

        $root = $this->createIsolatedDirectory('plugin-installer');
        $this->pluginsPath = $root . '/plugins';
        $this->modulesPath = $root . '/modules';
        FileSystemUtils::createDirectoryIfNotExists($this->pluginsPath);
        FileSystemUtils::createDirectoryIfNotExists($this->modulesPath);

        foreach (array(self::PLUGIN_ID, self::DEPENDENT_ID) as $fixture) {
            FileSystemUtils::copyDirectory(
                ADMIDIO_PATH . '/tests/fixtures/plugins/' . $fixture,
                $this->pluginsPath . '/' . $fixture
            );
        }

        PluginRegistry::setPluginsPath($this->pluginsPath);
        PluginRegistry::reset();
        PluginPages::setModulesPath($this->modulesPath);
        PluginLoader::reset();
    }

    protected function tearDown(): void
    {
        unset(
            $GLOBALS['helloPluginUpdateFirstStepRuns'],
            $GLOBALS['helloPluginUpdatePreviousStepRuns'],
            $GLOBALS['helloPluginUpdateShouldFail'],
            $GLOBALS['helloPluginLifecycleRuns'],
            $GLOBALS['helloPluginLifecycleShouldFail'],
            $GLOBALS['helloPluginIsTakeOver']
        );

        PluginRegistry::setPluginsPath(null);
        PluginRegistry::setInstallations(null);
        PluginRegistry::reset();
        PluginPages::setModulesPath(null);
        PluginLoader::reset();

        // A case that published a release points the store at its own catalogue and its own cache.
        PluginStore::setUrl(null);
        PluginStore::setCacheFile(null);
        PluginStore::reset();

        // the entry file of the fixture registers this filter every time it is included
        Hooks::reset('hello_greeting');
        Hooks::reset('plugin_enabled');
        Hooks::reset('plugin_disabled');

        // what the commands collected: the warnings and the session reload they asked for
        (new ReflectionMethod(CliApplication::class, 'resetJsonApiState'))->invoke(null, false);
        (new ReflectionProperty(CliApplication::class, 'reloadAllSessions'))->setValue(null, false);
        (new ReflectionProperty(PreferenceDefinitions::class, 'registered'))->setValue(null, $this->registeredPreferences);

        parent::tearDown();
    }

    protected function getFixture(): AdmidioTestFixture
    {
        return new AdmidioTestFixture($this->getDatabase());
    }

    /**
     * The plugin under test, read from the copy in the directory of this test.
     */
    private function plugin(string $id = self::PLUGIN_ID): Plugin
    {
        $plugin = PluginRegistry::get($id);
        $this->assertInstanceOf(Plugin::class, $plugin, 'The fixture plugin "' . $id . '" was not found.');

        return $plugin;
    }

    /**
     * The component record of the plugin, or an empty array while it has none.
     *
     * @return array<string,mixed>
     */
    private function component(string $id = self::PLUGIN_ID): array
    {
        $sql = 'SELECT * FROM ' . TBL_COMPONENTS . ' WHERE com_type = ? AND com_name_intern = ?';
        $row = $this->getDatabase()
            ->queryPrepared($sql, array(PluginRegistry::COMPONENT_TYPE, $id))
            ->fetch();

        return $row === false ? array() : $row;
    }

    /**
     * The preferences the plugin owns in one organization, as name => value.
     *
     * The names come from the production list, so a preference that PluginInstaller forgets to seed
     * or to remove is missing here rather than being missing from the assertion.
     *
     * @return array<string,string>
     */
    private function preferences(int $organizationId, Plugin $plugin): array
    {
        $names = PluginInstaller::getPreferenceNames($plugin);
        $placeholders = implode(', ', array_fill(0, count($names), '?'));

        $sql = 'SELECT prf_name, prf_value FROM ' . TBL_PREFERENCES . '
                 WHERE prf_org_id = ?
                   AND prf_name IN (' . $placeholders . ')';
        $rows = $this->getDatabase()
            ->queryPrepared($sql, array_merge(array($organizationId), $names))
            ->fetchAll();

        return array_column($rows, 'prf_value', 'prf_name');
    }

    /**
     * The menu entry of the plugin, or an empty array while it has none.
     *
     * @return array<string,mixed>
     */
    private function menuEntry(string $id = self::PLUGIN_ID): array
    {
        $sql = 'SELECT men_id, men_men_id_parent, men_com_id, men_name, men_url FROM ' . TBL_MENU . '
                 WHERE men_name_intern = ?';
        $row = $this->getDatabase()->queryPrepared($sql, array($id))->fetch();

        return $row === false ? array() : $row;
    }

    /**
     * The message a language key produces in this installation.
     *
     * Admidio\Infrastructure\Exception translates while it is constructed, so the message of an
     * exception is English text and not the key. Naming the key here keeps the assertion about
     * which string the code uses rather than about how that string is currently worded.
     *
     * @param array<int,string> $parameters
     */
    private function translated(string $key, array $parameters = array()): string
    {
        global $gL10n;

        return $gL10n->get($key, $parameters);
    }

    /**
     * Allow Admidio to write the pages of a plugin below the modules directory.
     */
    private function allowModulePages(): void
    {
        (new InstallationSettings($this->getDatabase()))->set(PluginPages::SETTING, '1');
    }

    /**
     * Test that enabling a plugin nobody installed yet installs it
     *
     * @testdox The first organization that enables a plugin installs it
     */
    public function testEnableInstallsThePluginTheFirstTime(): void
    {
        global $gCurrentOrgId;

        $plugin = $this->plugin();
        $this->assertSame(PluginRegistry::STATE_AVAILABLE, PluginRegistry::getState($plugin));
        $this->assertSame(array(), $this->component());

        PluginInstaller::enable($plugin);

        // the component record, which is what "installed" means
        $component = $this->component();
        $this->assertNotSame(array(), $component, 'The plugin was enabled without a component record.');
        $this->assertSame(PluginRegistry::COMPONENT_TYPE, $component['com_type']);
        $this->assertSame(self::PLUGIN_VERSION, $component['com_version']);
        $this->assertSame('Hello', $component['com_name']);
        $this->assertValidUuid($component['com_uuid']);

        $this->assertTrue(PluginRegistry::isInstalled(self::PLUGIN_ID));
        $this->assertTrue(PluginRegistry::isEnabled(self::PLUGIN_ID));
        $this->assertSame(self::PLUGIN_VERSION, PluginRegistry::getInstalledVersion(self::PLUGIN_ID));
        $this->assertSame(PluginRegistry::STATE_ENABLED, PluginRegistry::getState(self::PLUGIN_ID));

        // every preference the manifest declares, with the default the manifest declares
        $preferences = $this->preferences((int)$gCurrentOrgId, $plugin);
        $this->assertSame('1', $preferences[$plugin->getEnabledSettingName()]);
        $this->assertSame('Hello', $preferences['hello_greeting']);
        $this->assertSame('3', $preferences['hello_repeat']);
        $this->assertSame('ASC', $preferences['hello_order']);
        $this->assertCount(count(PluginInstaller::getPreferenceNames($plugin)), $preferences);

        // and the entry below "Extensions" that opens it
        $entry = $this->menuEntry();
        $this->assertNotSame(array(), $entry, 'The plugin was installed without a menu entry.');
        $this->assertSame(self::EXTENSIONS_NODE_ID, (int)$entry['men_men_id_parent']);
        $this->assertSame((int)$component['com_id'], (int)$entry['men_com_id']);
        $this->assertSame('Hello', $entry['men_name']);
    }

    /**
     * Test that a plugin whose files were just added is installed and enabled at once
     *
     * @testdox A plugin whose files were just added is installed and enabled
     */
    public function testEnableAddedInstallsAndEnablesANewPlugin(): void
    {
        $this->assertFalse(PluginRegistry::isInstalled(self::PLUGIN_ID));

        $this->assertTrue(PluginInstaller::enableAdded(self::PLUGIN_ID));

        $this->assertTrue(PluginRegistry::isInstalled(self::PLUGIN_ID));
        $this->assertSame(PluginRegistry::STATE_ENABLED, PluginRegistry::getState(self::PLUGIN_ID));
    }

    /**
     * Test that replacing the files of an installed plugin leaves its state alone
     *
     * @testdox A disabled plugin whose files were replaced stays disabled
     */
    public function testEnableAddedLeavesAnInstalledPluginAsItWas(): void
    {
        $plugin = $this->plugin();
        PluginInstaller::enable($plugin);
        PluginInstaller::disable($plugin);

        $this->assertFalse(PluginInstaller::enableAdded(self::PLUGIN_ID));

        $this->assertFalse(PluginRegistry::isEnabled(self::PLUGIN_ID));
    }

    /**
     * Test that the reason a just added plugin could not be enabled reaches the browser as text
     *
     * The installation from the plugin directory and the ZIP upload both answer with this message,
     * and both show it as HTML. The reason quotes the manifest of the plugin, which is not trusted.
     *
     * @testdox The reason a just added plugin could not be enabled is encoded for HTML
     */
    public function testTheReasonAnAddedPluginWasNotEnabledIsEncoded(): void
    {
        $folder = $this->pluginsPath . '/unmet';
        FileSystemUtils::createDirectoryIfNotExists($folder);
        $this->createFixtureFile($folder, 'plugin.json', (string)json_encode(array(
            'name' => 'Unmet',
            'version' => '1.0.0',
            'requires' => array('extensions' => array('<img src=x onerror=alert(1)>'))
        )));
        $this->createFixtureFile($folder, 'plugin.php', "<?php\n");
        PluginRegistry::reset();

        $response = PluginsPresenter::enableAddedPlugin('unmet');

        $this->assertSame('error', $response['status']);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $response['message']);
        $this->assertStringNotContainsString('<img', $response['message']);
        $this->assertFalse(PluginRegistry::isInstalled('unmet'));
    }

    /**
     * Test that plugin:install fails when the plugin it added cannot be enabled
     *
     * @testdox plugin:install fails and points to plugin:enable when the added plugin cannot be enabled
     */
    public function testCliInstallFailsWhenTheAddedPluginCannotBeEnabled(): void
    {
        // "dependent" requires "hello", which is not enabled
        $archive = $this->packAndRemove(self::DEPENDENT_ID);

        try {
            CoreTasks::pluginInstall(array($archive), self::CLI_OPTIONS);
            $this->fail('plugin:install was expected to fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('could not be enabled', $exception->getMessage());
            $this->assertStringContainsString('plugin:enable ' . self::DEPENDENT_ID, $exception->getMessage());
        }

        $this->assertDirectoryExists($this->pluginsPath . '/' . self::DEPENDENT_ID, 'The files must be kept.');
        $this->assertFalse(PluginRegistry::isInstalled(self::DEPENDENT_ID));
    }

    /**
     * Test that plugin:install points to plugin:update and plugin:enable when the update scripts fail
     *
     * Only a plugin that takes over an earlier version runs its update scripts when it is installed:
     * here the archive replaces the folder of a plugin from before the plugin system. Enabling such
     * a plugin would switch it on with its database changes incomplete, and the update alone leaves
     * it disabled, because the installation stopped before it was switched on.
     *
     * @testdox plugin:install fails and points to plugin:update, then plugin:enable, when the update scripts of the added plugin fail
     */
    public function testCliInstallPointsToTheUpdateWhenTheUpdateScriptsFail(): void
    {
        $this->writeUpdateScript('1_2', array(10 => 'updateStep10Succeed', 20 => 'updateStep20FailWhileRequested'));
        $GLOBALS['helloPluginUpdateShouldFail'] = true;
        $archive = $this->packAndRemove(self::PLUGIN_ID);
        $this->writeLegacyFolder();

        try {
            CoreTasks::pluginInstall(array($archive), array_merge(self::CLI_OPTIONS, array('replace' => true)));
            $this->fail('plugin:install was expected to fail.');
        } catch (RuntimeException $exception) {
            $this->assertMatchesRegularExpression(
                '/plugin:update ' . self::PLUGIN_ID . '.*plugin:enable ' . self::PLUGIN_ID . '/',
                $exception->getMessage()
            );
        }

        $this->assertSame(PluginRegistry::STATE_UPDATE, PluginRegistry::getState(self::PLUGIN_ID));
        $this->assertFalse(PluginRegistry::isEnabled(self::PLUGIN_ID));

        // following the advice gets the plugin running
        $GLOBALS['helloPluginUpdateShouldFail'] = false;
        CoreTasks::pluginUpdate(array(self::PLUGIN_ID), self::CLI_OPTIONS);
        CoreTasks::pluginEnable(array(self::PLUGIN_ID), self::CLI_OPTIONS);
        $this->assertSame(PluginRegistry::STATE_ENABLED, PluginRegistry::getState(self::PLUGIN_ID));
    }

    /**
     * Test that plugin:install enables the plugin and marks the web sessions for a reload
     *
     * The command line has no web session that PluginInstaller::enable() could mark, and the
     * sessions cache the preferences that decide whether the plugin is shown.
     *
     * @testdox plugin:install enables the added plugin and has every web session reloaded
     */
    public function testCliInstallEnablesThePluginAndReloadsTheSessions(): void
    {
        $archive = $this->packAndRemove(self::PLUGIN_ID);

        $this->assertSame(CliApplication::EXIT_SUCCESS, CoreTasks::pluginInstall(array($archive), self::CLI_OPTIONS));

        $this->assertSame(PluginRegistry::STATE_ENABLED, PluginRegistry::getState(self::PLUGIN_ID));
        $this->assertTrue(self::isSessionReloadQueued());
    }

    /**
     * Test that replacing the files of an installed plugin by a newer version reports the pending update
     *
     * @testdox plugin:install --replace with a newer version reports that the plugin waits for its update
     */
    public function testCliReplaceReportsAPendingUpdate(): void
    {
        PluginInstaller::enable($this->plugin());
        $this->writeManifestVersion('1.3.0');
        $archive = $this->packAndRemove(self::PLUGIN_ID);

        $this->assertSame(
            CliApplication::EXIT_STATE_NOT_OK,
            CoreTasks::pluginInstall(array($archive), array_merge(self::CLI_OPTIONS, array('replace' => true)))
        );
        $this->assertSame(PluginRegistry::STATE_UPDATE, PluginRegistry::getState(self::PLUGIN_ID));
        $this->assertContains('PLUGIN_UPDATE_PENDING', array_column(self::jsonApiWarnings(), 'code'));
    }

    /**
     * Test that a plugin whose entry file fails is installed, but not switched on
     *
     * PluginLoader::load() records the failure instead of throwing it, so enabling has to ask.
     *
     * @testdox A plugin whose entry file fails is installed but stays disabled
     */
    public function testAPluginWhoseEntryFileFailsIsNotEnabled(): void
    {
        $folder = $this->pluginsPath . '/faulty';
        FileSystemUtils::createDirectoryIfNotExists($folder);
        $this->createFixtureFile($folder, 'plugin.json', (string)json_encode(array('name' => 'Faulty', 'version' => '1.0.0')));
        $this->createFixtureFile($folder, 'plugin.php', "<?php\nthrow new RuntimeException('The faulty entry file failed.');\n");
        PluginRegistry::reset();

        try {
            PluginInstaller::enableAdded('faulty');
            $this->fail('Enabling a plugin whose entry file fails was expected to fail.');
        } catch (Exception $exception) {
            $this->assertStringContainsString('The faulty entry file failed.', $exception->getMessage());
        }

        $this->assertTrue(PluginRegistry::isInstalled('faulty'));
        $this->assertFalse(PluginRegistry::isEnabled('faulty'));
    }

    /**
     * Test what the browser is told when the update scripts of an added plugin fail
     *
     * @testdox The browser is told to update and then enable a plugin whose update scripts failed
     */
    public function testTheBrowserIsToldToUpdateAPluginWhoseUpdateScriptsFailed(): void
    {
        global $gL10n;

        // what the plugin manager leaves when it replaced a plugin from before the plugin system
        $this->createFixtureFile($this->pluginsPath . '/' . self::PLUGIN_ID, LegacyConfig::CARRIED_FILE, "<?php\n");
        $this->writeUpdateScript('1_2', array(10 => 'updateStep10Succeed', 20 => 'updateStep20FailWhileRequested'));
        $GLOBALS['helloPluginUpdateShouldFail'] = true;

        $response = PluginsPresenter::enableAddedPlugin(self::PLUGIN_ID);

        $this->assertSame('error', $response['status']);
        $this->assertStringStartsWith(
            strstr($gL10n->get('SYS_PLUGIN_INSTALLED_UPDATE_INCOMPLETE', array(self::PLUGIN_ID, '')), ':', true),
            $response['message']
        );
    }

    /**
     * Test what the browser is told when the files of an installed plugin were replaced by a newer version
     *
     * @testdox The browser is told that a plugin whose files were replaced by a newer version waits for its update
     */
    public function testTheBrowserIsToldThatAReplacedPluginWaitsForItsUpdate(): void
    {
        global $gL10n;

        PluginInstaller::enable($this->plugin());
        $this->writeManifestVersion('1.3.0');

        $response = PluginsPresenter::enableAddedPlugin(self::PLUGIN_ID);

        $this->assertSame('success', $response['status']);
        $this->assertSame($gL10n->get('SYS_PLUGIN_PACKAGE_REPLACED_UPDATE_PENDING', array(self::PLUGIN_ID)), $response['message']);
    }

    /**
     * Test that the manifest decides below which top-level node the menu entry is created
     *
     * @testdox The menu entry goes below the node the manifest names in menuParent
     * @dataProvider menuParentProvider
     */
    public function testMenuEntryGoesBelowTheNodeTheManifestNames(string $menuParent): void
    {
        $manifestFile = $this->pluginsPath . '/' . self::PLUGIN_ID . '/plugin.json';
        $manifest = json_decode((string)file_get_contents($manifestFile), true);
        $manifest['menuParent'] = $menuParent;
        file_put_contents($manifestFile, json_encode($manifest));
        PluginRegistry::reset();

        $nodeId = (int)$this->getDatabase()->queryPrepared(
            'SELECT men_id FROM ' . TBL_MENU . ' WHERE men_men_id_parent IS NULL AND men_name_intern = ?',
            array($menuParent)
        )->fetchColumn();
        $this->assertGreaterThan(0, $nodeId, 'The standard menu has no node "' . $menuParent . '".');

        PluginInstaller::enable($this->plugin());

        $this->assertSame($nodeId, (int)$this->menuEntry()['men_men_id_parent']);
    }

    /**
     * @return array<string,array<int,string>>
     */
    public static function menuParentProvider(): array
    {
        return array(
            'modules' => array('modules'),
            'administration' => array('administration'),
            'extensions' => array('extensions'),
        );
    }

    /**
     * Test that the plugin is loaded by the operation that installs it
     *
     * @testdox Installing a plugin loads it, because its preferences cannot be seeded otherwise
     */
    public function testInstallLoadsThePluginItInstalls(): void
    {
        $runsBefore = (int)($GLOBALS['helloPluginEntryFileRuns'] ?? 0);

        PluginInstaller::enable($this->plugin());

        $this->assertSame($runsBefore + 1, (int)$GLOBALS['helloPluginEntryFileRuns']);
        $this->assertTrue(PluginLoader::isLoaded(self::PLUGIN_ID));
    }

    /**
     * Create a child of the current organization for plugin permission checks.
     * @return int ID of the new child organization.
     */
    private function createChildOrganization(): int
    {
        global $gCurrentOrgId;

        return $this->getFixture()->createAndSaveOrganization('Child Organization', 'CHILD', $gCurrentOrgId)['org_id'];
    }

    /**
     * Provide the CLI operations that modify plugins for the entire installation.
     * @return array<string,array{string}> Command callback for each operation.
     */
    public static function installationCommands(): array
    {
        return array(
            'install' => array('pluginInstall'),
            'first activation' => array('pluginEnable'),
            'update' => array('pluginUpdate'),
            'remove' => array('pluginRemove'),
            'refresh catalogue' => array('pluginStoreRefresh'),
            'synchronize pages' => array('pluginSyncPages')
        );
    }

    /**
     * Verify that a child organization cannot perform an installation-wide plugin operation.
     * @param string $method CLI callback for the operation under test.
     * @dataProvider installationCommands
     */
    public function testChildOrganizationCannotManageInstallation(string $method): void
    {
        global $gCurrentUser, $gL10n;

        $childId = $this->createChildOrganization();
        if (in_array($method, array('pluginUpdate', 'pluginRemove'), true)) {
            PluginInstaller::enable($this->plugin());
        }

        $this->expectException(Exception::class);
        $this->expectExceptionMessage($gL10n->get('SYS_NO_RIGHTS'));

        $this->withCurrentUser($gCurrentUser, $childId, true, function () use ($method) {
            CoreTasks::$method(array(self::PLUGIN_ID), self::CLI_OPTIONS);
        });
    }

    /**
     * Verify that a child organization can enable and disable a plugin installed in the root organization.
     */
    public function testChildOrganizationCanToggleInstalledPlugin(): void
    {
        global $gCurrentUser;

        $childId = $this->createChildOrganization();
        $plugin = $this->plugin();
        PluginInstaller::enable($plugin);
        $componentId = PluginRegistry::getComponentId(self::PLUGIN_ID);

        $this->withCurrentUser($gCurrentUser, $childId, true, function () use ($plugin) {
            $this->assertFalse(PluginRegistry::isEnabled(self::PLUGIN_ID));
            PluginInstaller::enable($plugin);
            $this->assertTrue(PluginRegistry::isEnabled(self::PLUGIN_ID));
            PluginInstaller::disable($plugin);
            $this->assertFalse(PluginRegistry::isEnabled(self::PLUGIN_ID));
        });

        $this->assertTrue(PluginRegistry::isEnabled(self::PLUGIN_ID));
        $this->assertSame($componentId, PluginRegistry::getComponentId(self::PLUGIN_ID));
    }

    /**
     * Verify child administrators see the root organization when an installed plugin needs updating.
     */
    public function testChildAdministratorIsDirectedToRootForPluginUpdate(): void
    {
        global $gCurrentUser, $gCurrentOrganization;

        $childId = $this->createChildOrganization();
        PluginInstaller::enable($this->plugin());
        PluginRegistry::setInstallations(array(self::PLUGIN_ID => array(
            'comId' => PluginRegistry::getComponentId(self::PLUGIN_ID),
            'version' => '1.0.0'
        )));
        $this->expectException(Exception::class);
        $this->expectExceptionMessage($this->translated('SYS_PLUGIN_UPDATE_REQUIRED_CONTACT_ORGANIZATION', array(
            $this->plugin()->name,
            $gCurrentOrganization->getValue('org_longname')
        )));

        $this->withCurrentUser($gCurrentUser, $childId, true, function () {
            PluginInstaller::enable($this->plugin());
            PluginRegistry::requireEnabled(self::PLUGIN_ID);
        });
    }

    /**
     * Test that a second organization does not install the plugin again
     *
     * @testdox A plugin is installed once for the installation and enabled per organization
     */
    public function testEnablingForASecondOrganizationOnlyFlipsItsPreference(): void
    {
        $second = $this->getFixture()->createAndSaveOrganization('Second Organization', 'SECOND');

        $plugin = $this->plugin();
        PluginInstaller::enable($plugin);

        $componentId = (int)$this->component()['com_id'];

        // the preferences reached the organization that was not enabling anything
        $preferences = $this->preferences($second['org_id'], $plugin);
        $this->assertSame('Hello', $preferences['hello_greeting']);

        // The plugin was added to this installation, so it is off until an organization asks for
        // it. The row is there, because nothing but a preference enables a plugin.
        $this->assertSame('0', $preferences[$plugin->getEnabledSettingName()]);

        $this->assertSame(
            array('Test Organization'),
            PluginRegistry::getEnabledOrganizations(self::PLUGIN_ID)
        );

        // enabling it again for the organization that already has it changes nothing else
        PluginInstaller::enable($plugin);
        $this->assertSame($componentId, (int)$this->component()['com_id']);

        $sql = 'SELECT COUNT(*) FROM ' . TBL_COMPONENTS . ' WHERE com_type = ? AND com_name_intern = ?';
        $this->assertSame(
            1,
            (int)$this->getDatabase()
                ->queryPrepared($sql, array(PluginRegistry::COMPONENT_TYPE, self::PLUGIN_ID))
                ->fetchColumn()
        );
    }

    /**
     * Test that a plugin of the Admidio distribution does not have to be switched on
     *
     * @testdox A plugin of the Admidio distribution is enabled in an organization that never asked
     */
    public function testABuiltInPluginIsEnabledWithoutBeingAskedFor(): void
    {
        /*
         * An organization is created with exactly the registered defaults - the installation seeds
         * them, and so does OrganizationService::create() for one that is added later. What they
         * say about a plugin is therefore what an organization that was never asked gets.
         */
        PluginLoader::load($this->plugin());
        $defaults = PreferenceDefinitions::defaults();

        // the plugin under test was added to this installation, so it is off
        $this->assertSame('0', $defaults[$this->plugin()->getEnabledSettingName()]);

        // and the plugins of the distribution, which the test database was installed with, are on
        foreach (PluginRegistry::BUILT_IN as $id) {
            $name = 'plugin_' . str_replace('-', '_', $id) . '_enabled';
            $this->assertSame('1', $defaults[$name], $name . ' does not enable the plugin.');
        }
    }

    /**
     * Test that disabling keeps everything
     *
     * @testdox Disabling a plugin changes nothing but the preference that loads it
     */
    public function testDisableKeepsEverythingButThePreference(): void
    {
        global $gCurrentOrgId;

        $plugin = $this->plugin();
        PluginInstaller::enable($plugin);
        $componentId = (int)$this->component()['com_id'];

        PluginInstaller::disable($plugin);

        $this->assertFalse(PluginRegistry::isEnabled(self::PLUGIN_ID));
        $this->assertTrue(PluginRegistry::isInstalled(self::PLUGIN_ID));
        $this->assertSame(PluginRegistry::STATE_DISABLED, PluginRegistry::getState(self::PLUGIN_ID));

        // deciding against the plugin is what takes an organization off the list
        $this->assertSame(array(), PluginRegistry::getEnabledOrganizations(self::PLUGIN_ID));

        $this->assertSame($componentId, (int)$this->component()['com_id']);
        $this->assertNotSame(array(), $this->menuEntry());

        $preferences = $this->preferences((int)$gCurrentOrgId, $plugin);
        $this->assertSame('0', $preferences[$plugin->getEnabledSettingName()]);
        $this->assertSame('Hello', $preferences['hello_greeting']);
    }

    /**
     * Component::isVisible() decides a plugin's menu entry (and whether its pages may be opened)
     * from the very preference enable()/disable() flip, but that preference is cached in the
     * session of every active user - including this one, on its next request - exactly like every
     * other organization-wide preference change. Without asking every session to reload, enabling
     * or disabling a plugin would only reach the menu once something else invalidated that cache.
     *
     * @testdox Enabling a plugin flags the running sessions for reload
     */
    public function testEnableFlagsSessionsForReload(): void
    {
        [$session, $readReloadFlag] = $this->sessionFlaggedForReload();
        $this->assertFalse($readReloadFlag());

        $previousSession = $GLOBALS['gCurrentSession'] ?? null;
        $GLOBALS['gCurrentSession'] = $session;

        try {
            PluginInstaller::enable($this->plugin());
        } finally {
            $GLOBALS['gCurrentSession'] = $previousSession;
        }

        $this->assertTrue($readReloadFlag());
    }

    /**
     * @testdox Disabling a plugin flags the running sessions for reload
     */
    public function testDisableFlagsSessionsForReload(): void
    {
        $plugin = $this->plugin();
        PluginInstaller::enable($plugin);

        [$session, $readReloadFlag] = $this->sessionFlaggedForReload();
        $this->assertFalse($readReloadFlag());

        $previousSession = $GLOBALS['gCurrentSession'] ?? null;
        $GLOBALS['gCurrentSession'] = $session;

        try {
            PluginInstaller::disable($plugin);
        } finally {
            $GLOBALS['gCurrentSession'] = $previousSession;
        }

        $this->assertTrue($readReloadFlag());
    }

    /**
     * A real, saved session with its reload flag cleared, and a closure that reads it back.
     * @return array{0: Session, 1: callable(): bool}
     */
    private function sessionFlaggedForReload(): array
    {
        $db = $this->getDatabase();

        $session = new Session($db, COOKIE_PREFIX);
        $session->save();
        $sessionId = $session->getValue('ses_session_id');

        $db->queryPrepared('UPDATE ' . TBL_SESSIONS . ' SET ses_reload = false WHERE ses_session_id = ?', array($sessionId));

        $readReloadFlag = static function () use ($db, $sessionId): bool {
            $sql = 'SELECT ses_reload FROM ' . TBL_SESSIONS . ' WHERE ses_session_id = ?';

            return (bool)$db->queryPrepared($sql, array($sessionId))->fetch()['ses_reload'];
        };

        return array($session, $readReloadFlag);
    }

    /**
     * Test that a setting an organization changed survives being switched off and on again
     *
     * @testdox A setting an organization changed is still there after disabling and enabling
     */
    public function testDisableAndEnableKeepAChangedSetting(): void
    {
        global $gCurrentOrgId, $gSettingsManager;

        $plugin = $this->plugin();
        PluginInstaller::enable($plugin);

        $gSettingsManager->set('hello_greeting', 'Moin');

        PluginInstaller::disable($plugin);
        PluginInstaller::enable($plugin);

        $preferences = $this->preferences((int)$gCurrentOrgId, $plugin);
        $this->assertSame('Moin', $preferences['hello_greeting']);
    }

    /**
     * Test the guards of the operations that need an installed plugin
     *
     * @testdox Disabling and updating refuse a plugin that is not installed
     */
    public function testDisableAndUpdateRefuseAPluginThatIsNotInstalled(): void
    {
        $plugin = $this->plugin();

        try {
            PluginInstaller::disable($plugin);
            $this->fail('disabling a plugin that is not installed was expected to fail');
        } catch (Exception $exception) {
            $this->assertSame($this->translated('SYS_PLUGIN_NOT_INSTALLED', array(self::PLUGIN_ID)), $exception->getMessage());
        }

        try {
            PluginInstaller::update($plugin);
            $this->fail('updating a plugin that is not installed was expected to fail');
        } catch (Exception $exception) {
            $this->assertSame($this->translated('SYS_PLUGIN_NOT_INSTALLED', array(self::PLUGIN_ID)), $exception->getMessage());
        }
    }

    /**
     * Test that a plugin is not installed twice
     *
     * @testdox Installing a plugin that is already installed is refused
     */
    public function testInstallRefusesAPluginThatIsAlreadyInstalled(): void
    {
        $plugin = $this->plugin();
        PluginInstaller::install($plugin);

        $this->expectExceptionMessage(
            $this->translated('SYS_PLUGIN_ALREADY_INSTALLED', array(self::PLUGIN_ID))
        );
        PluginInstaller::install($plugin);
    }

    /**
     * Test that an unsatisfied requirement stops the installation before it writes anything
     *
     * @testdox A plugin whose requirements are not met is not installed at all
     */
    public function testInstallRefusesAPluginWithAnUnsatisfiedRequirement(): void
    {
        $dependent = $this->plugin(self::DEPENDENT_ID);

        try {
            PluginInstaller::install($dependent);
            $this->fail('a plugin that requires a plugin nobody enabled was expected to fail');
        } catch (Exception $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }

        // nothing of it may be left behind, or the plugin administration would show it as installed
        $this->assertSame(array(), $this->component(self::DEPENDENT_ID));
        $this->assertFalse(PluginRegistry::isInstalled(self::DEPENDENT_ID));
        $this->assertSame(array(), $this->menuEntry(self::DEPENDENT_ID));
    }

    /**
     * Test that the requirement is satisfied once the required plugin is enabled
     *
     * @testdox A plugin is installed once the plugin it requires is enabled
     */
    public function testInstallAcceptsAPluginWhoseRequirementIsSatisfied(): void
    {
        PluginInstaller::enable($this->plugin());

        PluginInstaller::enable($this->plugin(self::DEPENDENT_ID));

        $this->assertTrue(PluginRegistry::isInstalled(self::DEPENDENT_ID));
        $this->assertSame(PluginRegistry::STATE_ENABLED, PluginRegistry::getState(self::DEPENDENT_ID));
    }

    /**
     * Test that a new installation does not run the update scripts, and that a later update does not either
     *
     * install.sql creates the newest shape, as db.sql does for Admidio itself. The component record
     * starts at the last step of the update file of the installed version.
     *
     * @testdox A new installation does not run the update scripts and records the last step of its version
     */
    public function testANewInstallationDoesNotRunTheUpdateScripts(): void
    {
        $this->writeUpdateScript('1_1', array(10 => 'updateStep10Succeed'));
        $this->writeUpdateScript('1_2', array(10 => 'updateStep10Succeed', 20 => 'updateStep20FailWhileRequested'));
        $GLOBALS['helloPluginUpdateShouldFail'] = true;

        PluginInstaller::enable($this->plugin());

        $component = $this->component();
        $this->assertSame(self::PLUGIN_VERSION, $component['com_version']);
        $this->assertSame('', $component['com_update_version']);
        $this->assertSame(20, (int)$component['com_update_step']);
        $this->assertTrue((bool)$component['com_update_completed']);
        $this->assertArrayNotHasKey('helloPluginUpdateFirstStepRuns', $GLOBALS);
        $this->assertSame(PluginRegistry::STATE_ENABLED, PluginRegistry::getState(self::PLUGIN_ID));

        // a patch release runs nothing of the version that was installed
        $this->writeManifestVersion('1.2.1');
        PluginInstaller::update($this->plugin());

        $this->assertSame('1.2.1', $this->component()['com_version']);
        $this->assertArrayNotHasKey('helloPluginUpdateFirstStepRuns', $GLOBALS);
    }

    /**
     * Test that taking over an earlier version runs the update scripts, and that a later update does not run them again
     *
     * @testdox Taking over an earlier version runs the update scripts from the first one and records the last step
     */
    public function testTakingOverRunsTheUpdateScriptsFromTheFirstOne(): void
    {
        $this->writeUpdateScript('1_1', array(10 => 'updateStep10Succeed'));
        $this->writeUpdateScript('1_2', array(10 => 'updateStep10Succeed', 20 => 'updateStep20FailWhileRequested'));

        PluginInstaller::install($this->plugin(), takeOver: true);

        $component = $this->component();
        $this->assertSame(self::PLUGIN_VERSION, $component['com_version']);
        $this->assertSame('', $component['com_update_version']);
        $this->assertSame(20, (int)$component['com_update_step']);
        $this->assertTrue((bool)$component['com_update_completed']);
        $this->assertSame(2, $GLOBALS['helloPluginUpdateFirstStepRuns']);

        // a patch release runs nothing of what the installation already ran
        $this->writeManifestVersion('1.2.1');
        PluginInstaller::update($this->plugin());

        $this->assertSame('1.2.1', $this->component()['com_version']);
        $this->assertSame(2, $GLOBALS['helloPluginUpdateFirstStepRuns']);
    }

    /**
     * Test that the plugin manager remembers that it replaced an old folder without a config.php
     *
     * @testdox Replacing a folder without a manifest is a takeover, also when the old folder had no config.php
     */
    public function testReplacingAnOldFolderWithoutConfigIsATakeover(): void
    {
        $this->writeUpdateScript('1_2', array(10 => 'updateStep10Succeed'));
        $archive = $this->packAndRemove(self::PLUGIN_ID);
        $this->writeLegacyFolder(false);

        CoreTasks::pluginInstall(array($archive), array_merge(self::CLI_OPTIONS, array('replace' => true)));

        $this->assertSame(1, $GLOBALS['helloPluginUpdateFirstStepRuns'] ?? 0, 'The update scripts take the earlier version over.');
        $this->assertSame(PluginRegistry::STATE_ENABLED, PluginRegistry::getState(self::PLUGIN_ID));
        $this->assertFileDoesNotExist($this->pluginsPath . '/' . self::PLUGIN_ID . '/' . LegacyConfig::REPLACED_MARKER);
    }

    /**
     * Test that the remembered replacement does not hide the settings an earlier version left in adm_plugins
     *
     * @testdox A replaced folder without config.php still takes over the config.php that is left in adm_plugins
     */
    public function testAReplacedFolderKeepsTheOldConfigInAdmPlugins(): void
    {
        global $gCurrentOrgId;

        $oldPlugins = ADMIDIO_PATH . '/adm_plugins';
        if (file_exists($oldPlugins)) {
            $this->markTestSkipped('The checkout has an adm_plugins folder of its own, which this test must not touch.');
        }

        $this->writeUpdateScript('1_2', array(30 => 'updateStep30ImportLegacyConfig'));
        $archive = $this->packAndRemove(self::PLUGIN_ID);
        $this->writeLegacyFolder(false);
        FileSystemUtils::createDirectoryIfNotExists($oldPlugins . '/' . self::PLUGIN_ID);
        file_put_contents($oldPlugins . '/' . self::PLUGIN_ID . '/' . LegacyConfig::FILE, "<?php\n\$plg_greeting = 'Servus';\n");

        try {
            CoreTasks::pluginInstall(array($archive), array_merge(self::CLI_OPTIONS, array('replace' => true)));
        } finally {
            FileSystemUtils::deleteDirectoryIfExists($oldPlugins, true);
        }

        $this->assertSame('Servus', $this->preferences((int)$gCurrentOrgId, $this->plugin())['hello_greeting']);
    }

    /**
     * Test the documented way to copy a new version over an old folder by hand
     *
     * A config.php beside plugin.json belongs to the new version, so the administrator renames the
     * old one before copying the new files over the folder.
     *
     * @testdox Copying the new files over an old folder by hand takes it over once the old config.php was renamed to config.legacy.php
     */
    public function testCopyingANewVersionOverAnOldFolderByHand(): void
    {
        global $gCurrentOrgId;

        $folder = $this->pluginsPath . '/' . self::PLUGIN_ID;
        // what is left of the old version next to the new files
        $this->createFixtureFile($folder, 'index.php', "<?php\n");
        $this->createFixtureFile($folder, LegacyConfig::CARRIED_FILE, "<?php\n\$plg_greeting = 'Servus';\n");
        $this->writeUpdateScript('1_2', array(10 => 'updateStep10Succeed', 30 => 'updateStep30ImportLegacyConfig'));

        $plugin = $this->plugin();
        PluginInstaller::enable($plugin);

        $this->assertSame(1, $GLOBALS['helloPluginUpdateFirstStepRuns'] ?? 0, 'The update scripts take the earlier version over.');
        $this->assertSame('Servus', $this->preferences((int)$gCurrentOrgId, $plugin)['hello_greeting']);
        $this->assertFileDoesNotExist($folder . '/' . LegacyConfig::CARRIED_FILE);
    }

    /**
     * Test that the plugin's code decides about a takeover where no folder of the earlier version is left
     *
     * @testdox UpdateStepsCode::isTakeOver() makes an installation a takeover
     * @dataProvider provideIsTakeOver
     * @param bool $isTakeOver What the method of the plugin returns.
     */
    public function testIsTakeOverOfThePlugin(bool $isTakeOver): void
    {
        $this->writeUpdateScript('1_2', array(10 => 'updateStep10Succeed'));
        $GLOBALS['helloPluginIsTakeOver'] = $isTakeOver;

        PluginInstaller::enable($this->plugin());

        $this->assertSame($isTakeOver ? 1 : 0, $GLOBALS['helloPluginUpdateFirstStepRuns'] ?? 0);
        $this->assertSame(PluginRegistry::STATE_ENABLED, PluginRegistry::getState(self::PLUGIN_ID));
    }

    /**
     * @return array<string,array{0:bool}>
     */
    public static function provideIsTakeOver(): array
    {
        return array(
            'isTakeOver() returns true' => array(true),
            'isTakeOver() returns false' => array(false)
        );
    }

    /**
     * Test that an old folder the update to 6.0 could not move makes the installation a takeover
     *
     * @testdox A folder of the plugin that is still in adm_plugins makes an installation a takeover, also without a config.php
     */
    public function testAnOldFolderInAdmPluginsIsATakeover(): void
    {
        $oldPlugins = ADMIDIO_PATH . '/adm_plugins';
        if (file_exists($oldPlugins)) {
            $this->markTestSkipped('The checkout has an adm_plugins folder of its own, which this test must not touch.');
        }

        $this->writeUpdateScript('1_2', array(10 => 'updateStep10Succeed'));
        FileSystemUtils::createDirectoryIfNotExists($oldPlugins . '/' . self::PLUGIN_ID);

        try {
            PluginInstaller::enable($this->plugin());
        } finally {
            FileSystemUtils::deleteDirectoryIfExists($oldPlugins, true);
        }

        $this->assertSame(1, $GLOBALS['helloPluginUpdateFirstStepRuns'] ?? 0);
    }

    /**
     * Test that a takeover whose update scripts fail resumes with the update
     *
     * Starting the installation over would run install.sql on the tables it already created, so the
     * component record stays at the last step that ran. The plugin waits for its update - also when
     * its version is the one of its first update script, as here - and the update runs the
     * remaining steps and completes the installation with its menu entry.
     *
     * @testdox A plugin whose installation fails waits for its update, which resumes and completes it
     */
    public function testFailedInstallIsCompletedByTheUpdate(): void
    {
        $this->writeUpdateScript('1_2', array(10 => 'updateStep10Succeed', 20 => 'updateStep20FailWhileRequested'));
        $GLOBALS['helloPluginUpdateShouldFail'] = true;

        try {
            PluginInstaller::install($this->plugin(), takeOver: true);
            $this->fail('The deliberately broken installation was expected to fail.');
        } catch (Exception $exception) {
            $this->assertStringContainsString('STEP: 20', $exception->getMessage());
        }

        $component = $this->component();
        $this->assertSame(10, (int)$component['com_update_step']);
        $this->assertFalse((bool)$component['com_update_completed']);
        $this->assertSame(PluginRegistry::STATE_UPDATE, PluginRegistry::getState(self::PLUGIN_ID));
        $this->assertNotContains(self::PLUGIN_ID, array_map(static fn (Plugin $plugin): string => $plugin->id, PluginRegistry::getLoadable()));
        $this->assertSame(array(), $this->menuEntry());

        $GLOBALS['helloPluginUpdateShouldFail'] = false;
        PluginInstaller::update($this->plugin());

        $component = $this->component();
        $this->assertSame(self::PLUGIN_VERSION, $component['com_version']);
        $this->assertSame(20, (int)$component['com_update_step']);
        $this->assertTrue((bool)$component['com_update_completed']);
        $this->assertSame(1, $GLOBALS['helloPluginUpdateFirstStepRuns'], 'The step that ran must not run again.');
        $this->assertNotSame(array(), $this->menuEntry());
    }

    /**
     * Test that the settings the plugin manager carried over are preferred and then removed
     *
     * @testdox The old settings the plugin manager carried over win over a config.php of the new version, and are removed once taken over
     */
    public function testInstallTakesOverTheCarriedConfigAndRemovesIt(): void
    {
        global $gCurrentOrgId;

        $folder = $this->pluginsPath . '/' . self::PLUGIN_ID;
        $this->createFixtureFile($folder, LegacyConfig::CARRIED_FILE, "<?php\n\$plg_greeting = 'Servus';\n");
        $this->createFixtureFile($folder, 'config.php', "<?php\n\$plg_greeting = 'Default';\n");
        $this->writeUpdateScript('1_2', array(30 => 'updateStep30ImportLegacyConfig'));

        $plugin = $this->plugin();
        PluginInstaller::enable($plugin);

        $this->assertSame('Servus', $this->preferences((int)$gCurrentOrgId, $plugin)['hello_greeting']);
        $this->assertFileDoesNotExist($folder . '/' . LegacyConfig::CARRIED_FILE);
        $this->assertFileExists($folder . '/config.php', 'A file of the plugin itself is not touched.');
    }

    /**
     * Test that a config.php of a plugin with a manifest is a file of that plugin
     *
     * It is not the file of an earlier version: it is neither run nor taken over, and the plugin is
     * installed as a new one.
     *
     * @testdox A config.php beside the manifest is a file of the plugin and does not make its installation a takeover
     */
    public function testAConfigBesideTheManifestIsNoLegacyConfig(): void
    {
        $folder = $this->pluginsPath . '/' . self::PLUGIN_ID;
        $this->createFixtureFile($folder, LegacyConfig::FILE, "<?php\n\$GLOBALS['helloPluginConfigRuns'] = true;\n");
        $this->writeUpdateScript('1_2', array(10 => 'updateStep10Succeed', 30 => 'updateStep30ImportLegacyConfig'));

        try {
            $this->assertNull(LegacyConfig::find(self::PLUGIN_ID));

            PluginInstaller::enable($this->plugin());

            $this->assertArrayNotHasKey('helloPluginUpdateFirstStepRuns', $GLOBALS, 'A new installation runs no update step.');
            $this->assertArrayNotHasKey('helloPluginConfigRuns', $GLOBALS, 'The config.php of the plugin must not be run.');
            $this->assertSame(30, (int)$this->component()['com_update_step']);
            $this->assertFileExists($folder . '/' . LegacyConfig::FILE);
        } finally {
            unset($GLOBALS['helloPluginConfigRuns']);
        }
    }

    /**
     * Test that the settings the plugin manager carried over stay while no update step imports them
     *
     * @testdox The old settings the plugin manager carried over are kept by a version that does not import them
     * @dataProvider provideUpdateScriptsWithoutImport
     * @param array<int,string> $steps The steps of the update script, none for a plugin without one.
     */
    public function testInstallWithoutImportKeepsTheCarriedConfig(array $steps): void
    {
        global $gCurrentOrgId;

        $folder = $this->pluginsPath . '/' . self::PLUGIN_ID;
        $this->createFixtureFile($folder, LegacyConfig::CARRIED_FILE, "<?php\n\$plg_greeting = 'Servus';\n");
        if ($steps !== array()) {
            $this->writeUpdateScript('1_2', $steps);
        }

        $plugin = $this->plugin();
        PluginInstaller::enable($plugin);
        PluginInstaller::update($this->plugin());

        $this->assertTrue((bool)$this->component()['com_update_completed']);
        $this->assertNotSame('Servus', $this->preferences((int)$gCurrentOrgId, $plugin)['hello_greeting']);
        $this->assertFileExists($folder . '/' . LegacyConfig::CARRIED_FILE, 'Nothing took the old settings over, so they must be kept.');
    }

    /**
     * @return array<string,array{0:array<int,string>}>
     */
    public static function provideUpdateScriptsWithoutImport(): array
    {
        return array(
            'no update scripts' => array(array()),
            'update scripts without an import' => array(array(10 => 'updateStep10Succeed'))
        );
    }

    /**
     * Test that the config.php of a plugin from before the plugin system reaches every organization
     *
     * @testdox Installing over an old config.php takes its settings over for every organization
     */
    public function testInstallTakesOverTheOldConfigForEveryOrganization(): void
    {
        global $gCurrentOrgId;

        $second = $this->getFixture()->createAndSaveOrganization('Second Organization', 'SECOND');
        $this->createFixtureFile(
            $this->pluginsPath . '/' . self::PLUGIN_ID,
            LegacyConfig::CARRIED_FILE,
            "<?php\n\$plg_greeting = 'Servus';\n\$plg_unknown = 1;\n"
        );
        $this->writeUpdateScript('1_2', array(30 => 'updateStep30ImportLegacyConfig'));

        $plugin = $this->plugin();
        PluginInstaller::enable($plugin);

        $this->assertSame('Servus', $this->preferences((int)$gCurrentOrgId, $plugin)['hello_greeting']);
        $this->assertSame('Servus', $this->preferences($second['org_id'], $plugin)['hello_greeting']);
        // what the old file does not name keeps its default
        $this->assertSame('3', $this->preferences($second['org_id'], $plugin)['hello_repeat']);
    }

    /**
     * Test that an old config.php that cannot run is neither lost nor replaced by the defaults
     *
     * @testdox An old config.php that cannot be read stops the installation, is kept, and is taken over once corrected
     */
    public function testAnUnreadableOldConfigStopsTheInstallation(): void
    {
        global $gCurrentOrgId;

        $folder = $this->pluginsPath . '/' . self::PLUGIN_ID;
        // a syntax error: the semicolon is missing
        $this->createFixtureFile($folder, LegacyConfig::CARRIED_FILE, "<?php\n\$plg_greeting = 'Servus'\n");
        $this->writeUpdateScript('1_2', array(30 => 'updateStep30ImportLegacyConfig'));

        try {
            PluginInstaller::enable($this->plugin());
            $this->fail('The installation was expected to stop at the unreadable config.php.');
        } catch (Exception $exception) {
            $this->assertStringContainsString(LegacyConfig::CARRIED_FILE, $exception->getMessage());
        }

        $this->assertFileExists($folder . '/' . LegacyConfig::CARRIED_FILE, 'The old configuration must be kept.');
        $this->assertFalse((bool)$this->component()['com_update_completed']);
        $this->assertSame(PluginRegistry::STATE_UPDATE, PluginRegistry::getState(self::PLUGIN_ID));

        file_put_contents($folder . '/' . LegacyConfig::CARRIED_FILE, "<?php\n\$plg_greeting = 'Servus';\n");
        $plugin = $this->plugin();
        PluginInstaller::update($plugin);

        $this->assertTrue((bool)$this->component()['com_update_completed']);
        $this->assertSame('Servus', $this->preferences((int)$gCurrentOrgId, $plugin)['hello_greeting']);
    }

    /**
     * Test that what an old config.php prints does not reach the response
     *
     * @testdox An old config.php with a BOM and blank lines after its closing tag prints nothing
     */
    public function testAnOldConfigPrintsNothing(): void
    {
        global $gCurrentOrgId;

        $this->createFixtureFile(
            $this->pluginsPath . '/' . self::PLUGIN_ID,
            LegacyConfig::CARRIED_FILE,
            "\xEF\xBB\xBF<?php\n\$plg_greeting = 'Servus';\n?>\n\n"
        );
        $this->writeUpdateScript('1_2', array(30 => 'updateStep30ImportLegacyConfig'));

        $this->expectOutputString('');
        $plugin = $this->plugin();
        PluginInstaller::enable($plugin);

        $this->assertSame('Servus', $this->preferences((int)$gCurrentOrgId, $plugin)['hello_greeting']);
    }

    /**
     * Test the converters a plugin uses for old settings that name categories and roles
     *
     * @testdox Old category names become the IDs of every organization's categories, and no roles mean all
     */
    public function testTheLegacyConvertersOfCategoriesAndRoles(): void
    {
        global $gCurrentOrgId;

        $second = $this->getFixture()->createAndSaveOrganization('Second Organization', 'SECOND');
        $name = 'Concerts ' . bin2hex(random_bytes(3));
        $first = $this->getFixture()->createAndSaveCategory($name, 'EVT', (int)$gCurrentOrgId);
        $other = $this->getFixture()->createAndSaveCategory($name, 'EVT', $second['org_id']);
        $this->getFixture()->createAndSaveCategory($name, 'ANN', (int)$gCurrentOrgId);

        $events = LegacyConfig::categories('EVT');
        $this->assertEqualsCanonicalizing(array($first['cat_id'], $other['cat_id']), $events(array($name, 'Unknown')));
        $this->assertSame(array('All'), $events(array($name, 'all')));
        $this->assertSame(array('All'), $events(array('Unknown')));
        $this->assertSame(array('All'), $events('not a list'));

        $this->assertSame(array(2, 3), LegacyConfig::roles(array(2, 3)));
        $this->assertSame(array('All'), LegacyConfig::roles(array()));
        $this->assertSame(array('All'), LegacyConfig::roles(null));
    }

    /**
     * Test that an old config.php without read permission is not taken for a missing one
     *
     * @testdox An old config.php that may not be read stops the installation and is kept
     */
    public function testAnOldConfigWithoutReadPermissionStopsTheInstallation(): void
    {
        $folder = $this->pluginsPath . '/' . self::PLUGIN_ID;
        $file = $folder . '/' . LegacyConfig::CARRIED_FILE;
        $this->createFixtureFile($folder, LegacyConfig::CARRIED_FILE, "<?php\n\$plg_greeting = 'Servus';\n");
        chmod($file, 0000);
        if (is_readable($file)) {
            chmod($file, 0644);
            $this->markTestSkipped('The tests run as a user that can read every file.');
        }
        $this->writeUpdateScript('1_2', array(30 => 'updateStep30ImportLegacyConfig'));

        // PHPUnit turns warnings into exceptions; a production installation only logs the warning
        // include gives for a file it cannot open, and include then returns false
        set_error_handler(static fn (): bool => true, E_WARNING);
        try {
            PluginInstaller::enable($this->plugin());
            $this->fail('The installation was expected to stop at the config.php it may not read.');
        } catch (Exception $exception) {
            $this->assertStringContainsString(LegacyConfig::CARRIED_FILE, $exception->getMessage());
        } finally {
            restore_error_handler();
            chmod($file, 0644);
        }

        $this->assertFileExists($file, 'The old configuration must be kept.');
        $this->assertFalse((bool)$this->component()['com_update_completed']);
    }

    /**
     * Test that the update of a plugin that is not loaded finds the class of its update steps
     *
     * A plugin whose installation failed, or whose update is otherwise pending, is not loaded with
     * the others. In a request of its own - the plugin manager, the CLI or a repeated update of
     * Admidio - nothing has registered its classes yet when the update scripts run. The plugin has
     * a namespace of its own, so that no other test of this process can have declared the class.
     *
     * @testdox A failed installation is completed in a request of its own, in which the plugin is not loaded
     */
    public function testAFailedInstallIsCompletedInAFreshRequest(): void
    {
        $id = 'resumer';
        $namespace = 'AdmidioPlugin\\Resumer' . bin2hex(random_bytes(4)) . '\\';
        $folder = $this->pluginsPath . '/' . $id;
        FileSystemUtils::createDirectoryIfNotExists($folder . '/src/Service');
        FileSystemUtils::createDirectoryIfNotExists($folder . '/db_scripts');
        $this->createFixtureFile($folder, 'plugin.json', json_encode(array(
            'name' => 'Resumer',
            'version' => '1.0.0',
            'requires' => array('admidio' => '>=5.0', 'php' => '>=8.2'),
            'autoload' => array($namespace => 'src/')
        ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->createFixtureFile($folder, 'plugin.php', "<?php\n");
        $this->createFixtureFile(
            $folder . '/src/Service',
            'UpdateStepsCode.php',
            "<?php\nnamespace " . rtrim($namespace, '\\') . "\\Service;\n\nfinal class UpdateStepsCode\n{\n"
            . "    public static function setDatabase(\\Admidio\\Infrastructure\\Database \$database): void\n    {\n    }\n\n"
            . "    public static function updateStep10Complete(): void\n    {\n"
            . "        \$GLOBALS['resumerPluginStepRuns'] = (\$GLOBALS['resumerPluginStepRuns'] ?? 0) + 1;\n    }\n}\n"
        );
        PluginRegistry::reset();
        PluginInstaller::install($this->plugin($id), false);

        // what an installation leaves behind whose update scripts failed before their first step
        $this->createFixtureFile(
            $folder . '/db_scripts',
            'update_1_0.xml',
            "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<update>\n"
            . "    <step id=\"10\">UpdateStepsCode::updateStep10Complete</step>\n    <step>stop</step>\n</update>\n"
        );
        $this->getDatabase()->queryPrepared(
            'UPDATE ' . TBL_COMPONENTS . ' SET com_update_step = 0, com_update_completed = false
              WHERE com_type = ? AND com_name_intern = ?',
            array(PluginRegistry::COMPONENT_TYPE, $id)
        );

        // the next request: nothing is loaded, and the waiting plugin is not loaded either
        PluginRegistry::reset();
        PluginLoader::reset();
        $this->assertSame(PluginRegistry::STATE_UPDATE, PluginRegistry::getState($id));
        $this->assertFalse(class_exists($namespace . 'Service\\UpdateStepsCode', false));

        try {
            PluginInstaller::update($this->plugin($id));

            $this->assertSame(1, $GLOBALS['resumerPluginStepRuns'] ?? 0);
            $this->assertTrue((bool)$this->component($id)['com_update_completed']);
        } finally {
            unset($GLOBALS['resumerPluginStepRuns']);
        }
    }

    /**
     * Test the step with which a plugin of the Admidio distribution takes over its old config.php
     *
     * @testdox A plugin of the Admidio distribution converts the settings of its old config.php
     */
    public function testABuiltInPluginConvertsItsOldConfig(): void
    {
        global $gCurrentOrgId;

        FileSystemUtils::copyDirectory(ADMIDIO_PATH . '/plugins/birthday', $this->pluginsPath . '/birthday');
        $this->createFixtureFile(
            $this->pluginsPath . '/birthday',
            LegacyConfig::CARRIED_FILE,
            "<?php\n\$plg_show_age = 1;\n\$plg_show_hinweis_keiner = 0;\n\$plg_show_zeitraum = 5;\n"
            . "\$plg_rolle_sql = array(2, 3);\n\$plg_birthday_roles_view_plugin = array();\n"
        );
        PluginRegistry::reset();

        $plugin = $this->plugin('birthday');
        PluginLoader::load($plugin);
        \AdmidioPlugin\Birthday\Service\UpdateStepsCode::setDatabase($this->getDatabase());
        \AdmidioPlugin\Birthday\Service\UpdateStepsCode::updateStep10RetrievePreviousSettings();

        $preferences = $this->preferences((int)$gCurrentOrgId, $plugin);
        $this->assertSame('1', $preferences['birthday_show_age']);
        $this->assertSame('0', $preferences['birthday_show_notice_none']);
        $this->assertSame('5', $preferences['birthday_show_past']);
        $this->assertSame('2,3', $preferences['birthday_roles_sql']);
        $this->assertSame('All', $preferences['birthday_roles_view_plugin']);
        // a setting the old file does not name is left as it is
        $this->assertSame('2', $preferences['birthday_show_future']);
    }

    /**
     * Test that a plugin the update to 6.0 found in adm_plugins stays active in every organization
     *
     * @testdox A plugin the update marked as enabled is enabled in every organization once installed
     */
    public function testAPluginEnabledBeforeItsInstallationStaysEnabledEverywhere(): void
    {
        $second = $this->getFixture()->createAndSaveOrganization('Second Organization', 'SECOND');
        $plugin = $this->plugin();

        // what updateStep51CheckFor3rdPartyPlugins does for a folder it finds in adm_plugins
        PreferencesService::setForAllOrganizations(array($plugin->getEnabledSettingName() => '1'));
        $this->assertFalse(PluginRegistry::isEnabled(self::PLUGIN_ID), 'A plugin that is not installed is not enabled.');

        PluginInstaller::install($plugin);

        $this->assertTrue(PluginRegistry::isEnabled(self::PLUGIN_ID));
        $this->assertSame('1', $this->preferences($second['org_id'], $plugin)[$plugin->getEnabledSettingName()]);
    }

    /**
     * Test that a menu entry an update step gave to the plugin is the one it keeps
     *
     * @testdox A menu entry the update scripts took over is kept instead of adding a second one
     */
    public function testInstallKeepsAMenuEntryTheUpdateScriptsTookOver(): void
    {
        $legacy = new MenuEntry($this->getDatabase());
        $legacy->setValue('men_men_id_parent', self::EXTENSIONS_NODE_ID);
        $legacy->setValue('men_name', 'My greeting');
        $legacy->setValue('men_url', '/plugins/' . self::PLUGIN_ID . '/modules/index.php');
        $legacy->save();
        $legacy->readDataById((int)$legacy->getValue('men_id'));
        $legacy->setValue('men_name_intern', 'hello_legacy');
        $legacy->save();

        $this->writeUpdateScript('1_2', array(40 => 'updateStep40TakeOverMenuEntry'));

        PluginInstaller::install($this->plugin(), takeOver: true);

        $this->assertSame(array(), $this->menuEntry(), 'The plugin got a second menu entry.');
        $entry = $this->menuEntry('hello_legacy');
        $this->assertSame((int)$this->component()['com_id'], (int)$entry['men_com_id']);
        $this->assertSame('My greeting', $entry['men_name']);
        $this->assertSame('/plugins/' . self::PLUGIN_ID . '/modules/index.php', $entry['men_url']);
    }

    /**
     * Test that the menu entries of a plugin that no longer has modules/index.php are removed,
     * while an entry an administrator pointed somewhere else stays
     *
     * @testdox An update that drops modules/index.php removes the menu entries that led to the plugin
     */
    public function testUpdateWithoutIndexPageRemovesTheOwnMenuEntries(): void
    {
        PluginInstaller::enable($this->plugin());
        $componentId = (int)$this->component()['com_id'];
        $this->assertNotSame(array(), $this->menuEntry(), 'The plugin did not get a menu entry.');

        $entryFileId = $this->createPluginMenuEntry($componentId, '/plugins/' . self::PLUGIN_ID . '/plugin.php');
        $customId = $this->createPluginMenuEntry($componentId, '/modules/announcements/announcements.php');

        unlink($this->pluginsPath . '/' . self::PLUGIN_ID . '/modules/index.php');
        $this->writeManifestVersion('1.3.0');
        $plugin = $this->plugin();
        $this->assertFalse($plugin->hasIndexPage());

        PluginInstaller::update($plugin);

        $this->assertSame(array(), $this->menuEntry(), 'The entry that led to modules/index.php is still there.');
        $remaining = $this->getDatabase()
            ->queryPrepared('SELECT men_id FROM ' . TBL_MENU . ' WHERE men_com_id = ?', array($componentId))
            ->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertNotContains($entryFileId, array_map('intval', $remaining), 'The entry that led to plugin.php is still there.');
        $this->assertSame(array($customId), array_map('intval', $remaining), 'An entry pointed elsewhere was removed.');
    }

    /**
     * Create a menu entry below "Extensions" that belongs to the component of a plugin.
     * @param int $componentId ID of the component of the plugin the entry belongs to.
     * @param string $url The URL the entry stores, relative to the Admidio root.
     * @return int The ID of the new menu entry.
     * @throws Exception
     */
    private function createPluginMenuEntry(int $componentId, string $url): int
    {
        $entry = new MenuEntry($this->getDatabase());
        $entry->setValue('men_men_id_parent', self::EXTENSIONS_NODE_ID);
        $entry->setValue('men_com_id', $componentId);
        $entry->setValue('men_name', 'Entry for ' . $url);
        $entry->setValue('men_url', $url);
        $entry->save();

        return (int)$entry->getValue('men_id');
    }

    /**
     * Test that the menu entries install.php creates with the ID of the plugin as prefix are linked
     * to the plugin, and removed together with it, while the plugin still gets its own entry
     *
     * @testdox Menu entries install.php names after the plugin are linked to it and removed with it
     */
    public function testInstallLinksTheMenuEntriesInstallPhpCreated(): void
    {
        $this->writeLifecycleFile('install.php', <<<'PHP'
            <?php
            if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
                exit('This page may not be called directly!');
            }

            global $gDb;

            $entry = new \Admidio\Menu\Entity\MenuEntry($gDb);
            $entry->setValue('men_men_id_parent', 3);
            $entry->setValue('men_name', 'Hello list');
            $entry->setValue('men_url', '/plugins/hello/modules/list.php');
            $entry->save();
            $entry->readDataById((int)$entry->getValue('men_id'));
            $entry->setValue('men_name_intern', 'hello-list');
            $entry->save();
            PHP);

        // an entry of another plugin whose ID merely starts with the same letters
        $foreign = new MenuEntry($this->getDatabase());
        $foreign->setValue('men_men_id_parent', self::EXTENSIONS_NODE_ID);
        $foreign->setValue('men_name', 'Hello world list');
        $foreign->setValue('men_url', '/plugins/helloworld/modules/index.php');
        $foreign->save();
        $foreign->readDataById((int)$foreign->getValue('men_id'));
        $foreign->setValue('men_name_intern', 'helloworld-list');
        $foreign->save();

        // and one of a plugin whose ID continues "hello-", which is that plugin's and not this one's
        FileSystemUtils::createDirectoryIfNotExists($this->pluginsPath . '/hello-extra');
        PluginRegistry::reset();
        $continued = new MenuEntry($this->getDatabase());
        $continued->setValue('men_men_id_parent', self::EXTENSIONS_NODE_ID);
        $continued->setValue('men_name', 'Hello extra list');
        $continued->setValue('men_url', '/plugins/hello-extra/modules/index.php');
        $continued->save();
        $continued->readDataById((int)$continued->getValue('men_id'));
        $continued->setValue('men_name_intern', 'hello-extra-list');
        $continued->save();

        PluginInstaller::enable($this->plugin());
        $componentId = (int)$this->component()['com_id'];

        $this->assertSame($componentId, (int)$this->menuEntry('hello-list')['men_com_id'], 'The entry of install.php was not linked.');
        $this->assertSame($componentId, (int)$this->menuEntry()['men_com_id'], 'The plugin did not get its own entry.');
        $this->assertSame(0, (int)$this->menuEntry('helloworld-list')['men_com_id'], 'The entry of another plugin was linked.');
        $this->assertSame(0, (int)$this->menuEntry('hello-extra-list')['men_com_id'], 'The entry of the plugin "hello-extra" was linked.');

        $this->assertTrue(PluginInstaller::remove($this->plugin()));

        $this->assertSame(array(), $this->menuEntry('hello-list'), 'The entry of install.php outlived the plugin.');
        $this->assertNotSame(array(), $this->menuEntry('helloworld-list'), 'The entry of another plugin was removed.');
        $this->assertNotSame(array(), $this->menuEntry('hello-extra-list'), 'The entry of the plugin "hello-extra" was removed.');
    }

    /**
     * Test that enabling and disabling announce a change of the state, and only a change
     *
     * The plugin is installed in an earlier request, so it is not loaded when it is enabled: it has
     * to be loaded before the action, or it could not receive it about itself.
     *
     * @testdox Enabling and disabling a plugin fire plugin_enabled and plugin_disabled once per change
     */
    public function testEnableAndDisableAnnounceTheChange(): void
    {
        global $gCurrentOrgId;

        $plugin = $this->plugin();
        PluginInstaller::install($plugin);
        PluginLoader::reset();

        $calls = array();
        foreach (array('plugin_enabled', 'plugin_disabled') as $action) {
            Hooks::addAction($action, static function (Plugin $changed) use ($action, &$calls, $gCurrentOrgId): void {
                $calls[] = array($action, $changed->id, PluginLoader::isLoaded($changed->id),
                    PluginRegistry::isEnabled($changed->id), (int)$gCurrentOrgId);
            });
        }

        PluginInstaller::enable($plugin);
        PluginInstaller::enable($plugin);
        PluginInstaller::disable($plugin);
        PluginInstaller::disable($plugin);

        $this->assertSame(array(
            array('plugin_enabled', self::PLUGIN_ID, true, true, (int)$gCurrentOrgId),
            array('plugin_disabled', self::PLUGIN_ID, true, false, (int)$gCurrentOrgId)
        ), $calls);
    }

    /**
     * Test that a callback of plugin_enabled that throws refuses the change
     *
     * @testdox A plugin_enabled callback that throws leaves the plugin disabled
     */
    public function testAPluginEnabledCallbackThatThrowsLeavesThePluginDisabled(): void
    {
        global $gCurrentOrgId;

        $plugin = $this->plugin();
        Hooks::addAction('plugin_enabled', static function (): void {
            throw new RuntimeException('The organization cannot be prepared.');
        });

        try {
            PluginInstaller::enable($plugin);
            $this->fail('The throwing callback was expected to refuse enabling the plugin.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The organization cannot be prepared.', $exception->getMessage());
        }

        // the installation stays, only the decision of the organization is taken back
        $this->assertTrue(PluginRegistry::isInstalled(self::PLUGIN_ID));
        $this->assertFalse(PluginRegistry::isEnabled(self::PLUGIN_ID));
        $this->assertSame('0', $this->preferences((int)$gCurrentOrgId, $plugin)[$plugin->getEnabledSettingName()]);
    }

    /**
     * Verify that replacing plugin files from a ZIP clears the old compilation immediately.
     */
    public function testReplacingPluginZipClearsCompiledTemplate(): void
    {
        PluginInstaller::enable($this->plugin());
        $template = $this->createTemplateForUpdate();
        $compiledPath = $template->getCompiled()->filepath;
        $this->assertSame('old template', $template->fetch());
        $this->assertFileExists($compiledPath);

        $archive = $this->createIsolatedDirectory('plugin-archive') . '/hello.zip';
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($archive, ZipArchive::CREATE));
        $this->assertTrue($zip->addFromString('hello/plugin.json', '{"version":"1.3.0"}'));
        $this->assertTrue($zip->addFromString('hello/templates/plugin.hello.tpl', 'new template'));
        $this->assertTrue($zip->setMtimeName('hello/templates/plugin.hello.tpl', time() - 3600));
        $this->assertTrue($zip->close());

        PluginPackage::install($archive, true);

        $this->assertFileDoesNotExist($compiledPath);
        $this->assertDirectoryExists(dirname($compiledPath));
        $this->assertSame('new template', $this->getTemplateForUpdate()->fetch());
    }

    /**
     * Verify that updating manually replaced plugin files recompiles a backdated template.
     */
    public function testUpdatingManuallyReplacedPluginClearsCompiledTemplate(): void
    {
        PluginInstaller::enable($this->plugin());
        $template = $this->createTemplateForUpdate();
        $compiledPath = $template->getCompiled()->filepath;
        $this->assertSame('old template', $template->fetch());

        $templatePath = $this->pluginsPath . '/hello/templates/plugin.hello.tpl';
        $this->assertNotFalse(file_put_contents($templatePath, 'new template'));
        $this->assertTrue(touch($templatePath, time() - 3600));
        clearstatcache(true, $templatePath);
        $this->assertSame('old template', $this->getTemplateForUpdate()->fetch());
        $this->writeManifestVersion('1.3.0');

        PluginInstaller::update($this->plugin());

        $this->assertSame('1.3.0', PluginRegistry::getInstalledVersion(self::PLUGIN_ID));
        $this->assertFileDoesNotExist($compiledPath);
        $this->assertSame('new template', $this->getTemplateForUpdate()->fetch());
    }

    /**
     * Prepare the old fixture template and register its compile artifact for cleanup.
     */
    private function createTemplateForUpdate(): Template
    {
        $directory = $this->pluginsPath . '/hello/templates';
        $path = $this->createFixtureFile($directory, 'plugin.hello.tpl', 'old template');
        $this->assertTrue(touch($path, time() - 7200));
        $template = $this->getTemplateForUpdate();
        $this->registerCleanupPath($template->getCompiled()->filepath);

        return $template;
    }

    /**
     * Resolve the plugin template with a fresh Smarty instance, as in a new request.
     */
    private function getTemplateForUpdate(): Template
    {
        return PagePresenter::createSmartyObject()->createTemplate($this->pluginsPath . '/hello/templates/plugin.hello.tpl');
    }

    /**
     * Test that an update raises the version of the component
     *
     * @testdox A plugin whose files declare a newer version is updated to it
     */
    public function testUpdateRaisesTheVersionOfTheComponent(): void
    {
        $plugin = $this->plugin();
        PluginInstaller::enable($plugin);
        $componentId = (int)$this->component()['com_id'];

        $this->writeManifestVersion('1.3.0');

        $updated = $this->plugin();
        $this->assertSame('1.3.0', $updated->version);
        $this->assertSame(PluginRegistry::STATE_UPDATE, PluginRegistry::getState($updated));

        PluginInstaller::update($updated);

        $this->assertSame($componentId, (int)$this->component()['com_id']);
        $this->assertSame('1.3.0', $this->component()['com_version']);
        $this->assertSame('1.3.0', PluginRegistry::getInstalledVersion(self::PLUGIN_ID));
        $this->assertSame(PluginRegistry::STATE_ENABLED, PluginRegistry::getState(self::PLUGIN_ID));
    }

    /**
     * @testdox A prerelease version is stored, compared and updated as the complete version string
     */
    public function testPrereleaseVersionsAreInstalledAndUpdated(): void
    {
        $this->writeManifestVersion('2.0.0-beta.1');
        PluginInstaller::enable($this->plugin());

        $this->assertSame('2.0.0-beta.1', $this->component()['com_version']);
        $this->assertSame('2.0.0-beta.1', PluginRegistry::getInstalledVersion(self::PLUGIN_ID));
        $this->assertSame(PluginRegistry::STATE_ENABLED, PluginRegistry::getState(self::PLUGIN_ID));
        $this->assertFalse(Plugin::versionMatches(PluginRegistry::getInstalledVersion(self::PLUGIN_ID), '>=2.0.0'));

        foreach (array('2.0.0-beta.2', '2.0.0-rc.1', '2.0.0') as $version) {
            $this->writeManifestVersion($version);
            $this->assertSame(PluginRegistry::STATE_UPDATE, PluginRegistry::getState(self::PLUGIN_ID), $version);
            PluginInstaller::update($this->plugin());

            $this->assertSame($version, $this->component()['com_version']);
            $this->assertSame($version, PluginRegistry::getInstalledVersion(self::PLUGIN_ID));
            $this->assertSame(PluginRegistry::STATE_ENABLED, PluginRegistry::getState(self::PLUGIN_ID), $version);
        }
    }

    /**
     * @testdox A patch update runs new steps of its current minor migration
     */
    public function testPatchUpdateRunsNewStepsOfTheCurrentMinorMigration(): void
    {
        PluginInstaller::enable($this->plugin());
        $this->setComponentUpdateState('1.2.0', 10);

        $this->writeManifestVersion('1.2.1');
        $this->writePatchUpdateScript();
        $GLOBALS['helloPluginUpdateShouldFail'] = true;

        try {
            PluginInstaller::update($this->plugin());
            $this->fail('The deliberately broken patch update was expected to fail.');
        } catch (Exception $exception) {
            $this->assertStringContainsString('STEP: 20', $exception->getMessage());
        }

        $component = $this->component();
        $this->assertSame('1.2.0', $component['com_version']);
        $this->assertSame('1.2.0', $component['com_update_version']);
        $this->assertSame(10, (int) $component['com_update_step']);
        $this->assertFalse((bool) $component['com_update_completed']);
        $this->assertSame(0, $GLOBALS['helloPluginUpdatePreviousStepRuns'] ?? 0);

        $GLOBALS['helloPluginUpdateShouldFail'] = false;
        PluginInstaller::update($this->plugin());

        $component = $this->component();
        $this->assertSame('1.2.1', $component['com_version']);
        $this->assertSame('', $component['com_update_version']);
        $this->assertSame(20, (int) $component['com_update_step']);
        $this->assertTrue((bool) $component['com_update_completed']);
        $this->assertSame(0, $GLOBALS['helloPluginUpdatePreviousStepRuns'] ?? 0);
    }

    /**
     * A failed plugin update must leave its successful steps intact while its stored version
     * remains unchanged. Retrying after the faulty step was repaired must neither replay the
     * previous migration nor skip the unfinished steps of the failed migration.
     *
     * @testdox An interrupted plugin update resumes at its first unfinished step
     */
    public function testInterruptedPluginUpdateResumesAtTheFirstUnfinishedStep(): void
    {
        PluginInstaller::enable($this->plugin());
        $this->setComponentUpdateState('1.2.5', 100);

        $this->writeManifestVersion('1.3.0');
        $this->writePluginUpdateScripts();
        $GLOBALS['helloPluginUpdateShouldFail'] = true;

        try {
            PluginInstaller::update($this->plugin());
            $this->fail('The deliberately broken plugin update was expected to fail.');
        } catch (Exception $exception) {
            $this->assertStringContainsString('STEP: 20', $exception->getMessage());
        }

        $component = $this->component();
        $this->assertSame('1.2.5', $component['com_version']);
        $this->assertSame('1.3.0', $component['com_update_version']);
        $this->assertSame(10, (int) $component['com_update_step']);
        $this->assertFalse((bool) $component['com_update_completed']);
        $this->assertSame(1, $GLOBALS['helloPluginUpdateFirstStepRuns']);
        $this->assertSame(0, $GLOBALS['helloPluginUpdatePreviousStepRuns'] ?? 0);

        $GLOBALS['helloPluginUpdateShouldFail'] = false;

        PluginInstaller::update($this->plugin());

        $component = $this->component();
        $this->assertSame('1.3.0', $component['com_version']);
        $this->assertSame('', $component['com_update_version']);
        $this->assertSame(20, (int) $component['com_update_step']);
        $this->assertTrue((bool) $component['com_update_completed']);
        $this->assertSame(1, $GLOBALS['helloPluginUpdateFirstStepRuns']);
        $this->assertSame(0, $GLOBALS['helloPluginUpdatePreviousStepRuns'] ?? 0);
    }

    /**
     * Test that an update fetches what the store publishes
     *
     * This is the one action the administrator performs, in the web interface and on the command
     * line alike: where the store has newer files they are put in place first, and the update
     * scripts then run against them.
     *
     * @testdox Updating a plugin puts the newer files of the store in place and then runs the scripts
     */
    public function testUpdateFetchesTheNewerFilesFromTheStore(): void
    {
        PluginInstaller::enable($this->plugin());
        $componentId = (int)$this->component()['com_id'];

        $this->publishRelease('1.4.0');

        $updated = PluginInstaller::updateWithNewerFiles($this->plugin());

        $this->assertSame('1.4.0', $updated->version);
        $this->assertSame($componentId, (int)$this->component()['com_id']);
        $this->assertSame('1.4.0', $this->component()['com_version']);
        $this->assertSame('1.4.0', PluginRegistry::getInstalledVersion(self::PLUGIN_ID));
        $this->assertSame(PluginRegistry::STATE_ENABLED, PluginRegistry::getState(self::PLUGIN_ID));

        // The files are the ones of the release, not the ones that were there.
        $this->assertFileExists($this->pluginsPath . '/' . self::PLUGIN_ID . '/from-the-release.php');
    }

    /**
     * Test that an update without a published release is the update it always was
     *
     * @testdox Updating a plugin the store has nothing newer for runs its update scripts alone
     */
    public function testUpdateWithoutANewerReleaseOnlyRunsTheScripts(): void
    {
        PluginInstaller::enable($this->plugin());

        // The store offers exactly what is installed, so there is nothing to fetch.
        $this->publishRelease(self::PLUGIN_VERSION);
        $this->writeManifestVersion('1.3.0');

        $updated = PluginInstaller::updateWithNewerFiles($this->plugin());

        $this->assertSame('1.3.0', $updated->version);
        $this->assertSame('1.3.0', $this->component()['com_version']);
        $this->assertFileDoesNotExist($this->pluginsPath . '/' . self::PLUGIN_ID . '/from-the-release.php');
    }

    /**
     * Test that an installation records the last update step of its version
     *
     * install.sql already created what the update file of the installed version describes. Without
     * its last step recorded the next update would run that file.
     *
     * @testdox Installing a plugin records the last step of its version, so the next update skips it
     */
    public function testAnUpdateDoesNotRepeatTheStepsOfTheInstalledVersion(): void
    {
        $this->writeUpdateStatement('1.2', "UPDATE %PREFIX%_components SET com_beta = com_beta + 1 WHERE com_type = 'PLUGIN' AND com_name_intern = 'hello'");
        $this->writeUpdateStatement('1.3', "UPDATE %PREFIX%_components SET com_name = 'step of 1.3 ran' WHERE com_type = 'PLUGIN' AND com_name_intern = 'hello'");

        PluginInstaller::enable($this->plugin());
        $this->assertSame(10, (int)$this->component()['com_update_step']);
        $this->assertSame(0, (int)$this->component()['com_beta'], 'A new installation does not run the update steps.');

        $this->writeManifestVersion('1.3.0');
        PluginInstaller::update($this->plugin());

        $this->assertSame(0, (int)$this->component()['com_beta'], 'The steps of the installed version must not run.');
        $this->assertSame('step of 1.3 ran', $this->component()['com_name'], 'The steps of the new version did run.');
        $this->assertSame('1.3.0', $this->component()['com_version']);
    }

    /**
     * Test that a plugin below version 2 has update steps at all
     *
     * @testdox The update steps of a plugin with a version below 2.0 are recorded too
     */
    public function testTheStepsOfAVersionBelowTwoAreRecorded(): void
    {
        $this->writeManifestVersion('0.4.0');
        $this->writeUpdateStatement('0.4', "UPDATE %PREFIX%_components SET com_beta = 4 WHERE com_type = 'PLUGIN' AND com_name_intern = 'hello'");

        PluginInstaller::enable($this->plugin());

        $this->assertSame(10, (int)$this->component()['com_update_step']);
        $this->assertSame(0, (int)$this->component()['com_beta'], 'A new installation does not run the update steps.');
    }

    /**
     * Test that a version without a minor component can be installed
     *
     * The manifest accepts "1". Reading its steps used to need two components and threw after
     * install.sql had run, which left the tables behind and made every retry fail.
     *
     * @testdox A plugin whose version has no minor component installs, "1" being read as 1.0
     */
    public function testAVersionWithoutAMinorComponentInstalls(): void
    {
        $this->writeManifestVersion('1');
        $this->writeUpdateStatement('1.0', "UPDATE %PREFIX%_components SET com_beta = 4 WHERE com_type = 'PLUGIN' AND com_name_intern = 'hello'");

        PluginInstaller::enable($this->plugin());

        $this->assertSame('1', $this->component()['com_version']);
        $this->assertSame(10, (int)$this->component()['com_update_step']);
    }

    /**
     * Test that an unreadable update file stops the installation before install.sql ran
     *
     * @testdox A malformed update file fails the installation before install.sql created any table
     */
    public function testAMalformedUpdateFileFailsBeforeInstallSqlRuns(): void
    {
        $directory = $this->pluginsPath . '/' . self::PLUGIN_ID . '/db_scripts';
        if (!is_dir($directory)) {
            mkdir($directory);
        }
        file_put_contents($directory . '/install.sql', 'CREATE TABLE %PREFIX%_hello_marker (hm_id INT)');
        file_put_contents($directory . '/update_' . str_replace('.', '_', substr(self::PLUGIN_VERSION, 0, 3)) . '.xml', '<update><step id="10">');

        try {
            PluginInstaller::enable($this->plugin());
            $this->fail('A malformed update file must fail the installation.');
        } catch (\Exception) {
            // expected
        }

        global $gDb;
        $this->assertFalse(
            $gDb->tableExists(TABLE_PREFIX . '_hello_marker'),
            'install.sql must not have run.'
        );
        $this->assertFalse(PluginRegistry::isInstalled(self::PLUGIN_ID));
    }

    /**
     * Test that removing takes everything away
     *
     * @testdox Removing a plugin takes its files, its component, its menu entry and its preferences
     */
    public function testRemoveTakesEverythingAway(): void
    {
        global $gCurrentOrgId;

        $second = $this->getFixture()->createAndSaveOrganization('Second Organization', 'SECOND');

        $plugin = $this->plugin();
        PluginInstaller::enable($plugin);
        $this->assertNotSame(array(), $this->component());

        $deleted = PluginInstaller::remove($plugin);

        $this->assertTrue($deleted, 'The directory of the plugin was not deleted.');
        $this->assertDirectoryDoesNotExist($this->pluginsPath . '/' . self::PLUGIN_ID);

        $this->assertSame(array(), $this->component());
        $this->assertSame(array(), $this->menuEntry());
        $this->assertFalse(PluginRegistry::isInstalled(self::PLUGIN_ID));

        // in every organization, not only in the one that removed it
        $this->assertSame(array(), $this->preferences((int)$gCurrentOrgId, $plugin));
        $this->assertSame(array(), $this->preferences($second['org_id'], $plugin));
    }

    /**
     * Test that a plugin whose files are already gone can still be removed
     *
     * @testdox A plugin whose files are gone is removed by its id
     */
    public function testRemoveByIdCleansUpAnOrphanedPlugin(): void
    {
        global $gCurrentOrgId;

        $plugin = $this->plugin();
        PluginInstaller::enable($plugin);

        // what a deployment does that replaces plugins/ without asking Admidio
        FileSystemUtils::deleteDirectoryIfExists($this->pluginsPath . '/' . self::PLUGIN_ID, true);
        PluginRegistry::reset();

        $this->assertSame(PluginRegistry::STATE_ORPHANED, PluginRegistry::getState(self::PLUGIN_ID));

        $this->assertTrue(PluginInstaller::remove(self::PLUGIN_ID));

        $this->assertSame(array(), $this->component());
        $this->assertSame(array(), $this->menuEntry());
        $this->assertFalse(PluginRegistry::isInstalled(self::PLUGIN_ID));

        // the only preference whose name is still known without the manifest
        $sql = 'SELECT COUNT(*) FROM ' . TBL_PREFERENCES . ' WHERE prf_org_id = ? AND prf_name = ?';
        $this->assertSame(
            0,
            (int)$this->getDatabase()
                ->queryPrepared($sql, array((int)$gCurrentOrgId, 'plugin_hello_enabled'))
                ->fetchColumn()
        );
    }

    /**
     * Test that install.php runs after install.sql and before the component record exists
     *
     * The plugin is only installed, not enabled, so its entry file has not been included when the
     * script runs; the classes of the plugin can be used all the same.
     *
     * @testdox install.php runs after install.sql, before the plugin has a component record, without its entry file
     */
    public function testInstallPhpRunsAfterInstallSql(): void
    {
        $this->setCoreBeta(0);
        $this->writeLifecycleFile('install.sql', "UPDATE %PREFIX%_components SET com_beta = 11 WHERE com_type = 'SYSTEM' AND com_name_intern = 'CORE'");
        $this->writeLifecycleScript('install.php');
        $GLOBALS['helloPluginEntryFileRuns'] = 0;

        PluginInstaller::install($this->plugin());

        $this->assertSame(array(array(
            'script' => 'install.php',
            'plugin' => self::PLUGIN_ID,
            'coreBeta' => 11,
            'components' => 0,
            'menuEntries' => 0,
            'entryFileRuns' => 0,
            'greeterLoadable' => true
        )), $GLOBALS['helloPluginLifecycleRuns']);
        $this->assertTrue(PluginRegistry::isInstalled(self::PLUGIN_ID));
        $this->assertFalse(PluginRegistry::isEnabled(self::PLUGIN_ID));
    }

    /**
     * Test that a failing install.php leaves the plugin uninstalled, and the next attempt starts over
     *
     * @testdox A failing install.php leaves no component record, and installing again runs install.sql and install.php again
     */
    public function testFailingInstallPhpLeavesThePluginUninstalled(): void
    {
        $this->setCoreBeta(0);
        $this->writeLifecycleFile('install.sql', "UPDATE %PREFIX%_components SET com_beta = com_beta + 1 WHERE com_type = 'SYSTEM' AND com_name_intern = 'CORE'");
        $this->writeLifecycleScript('install.php');
        $GLOBALS['helloPluginLifecycleShouldFail'] = true;

        try {
            PluginInstaller::enable($this->plugin());
            $this->fail('The failing install.php was expected to stop the installation.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The test plugin lifecycle script failed.', $exception->getMessage());
        }

        $this->assertSame(array(), $this->component());
        $this->assertSame(array(), $this->menuEntry());
        $this->assertFalse(PluginRegistry::isInstalled(self::PLUGIN_ID));

        $GLOBALS['helloPluginLifecycleShouldFail'] = false;
        PluginRegistry::reset();
        PluginInstaller::enable($this->plugin());

        $this->assertCount(2, $GLOBALS['helloPluginLifecycleRuns']);
        $this->assertSame(2, $this->getCoreBeta());
        $this->assertTrue(PluginRegistry::isEnabled(self::PLUGIN_ID));
    }

    /**
     * Test that uninstall.php runs first, for a plugin that is not enabled anywhere
     *
     * @testdox uninstall.php runs before anything is removed, also for a plugin that is not enabled
     */
    public function testUninstallPhpRunsFirstEvenWhenNotEnabled(): void
    {
        $this->setCoreBeta(0);
        $this->writeLifecycleFile('uninstall.sql', "UPDATE %PREFIX%_components SET com_beta = 21 WHERE com_type = 'SYSTEM' AND com_name_intern = 'CORE'");
        $this->writeLifecycleScript('uninstall.php');

        $plugin = $this->plugin();
        PluginInstaller::install($plugin);
        $this->assertFalse(PluginRegistry::isEnabled(self::PLUGIN_ID));
        $this->assertNotSame(array(), $this->menuEntry());
        $GLOBALS['helloPluginEntryFileRuns'] = 0;

        $this->assertTrue(PluginInstaller::remove($plugin));

        $this->assertSame(array(array(
            'script' => 'uninstall.php',
            'plugin' => self::PLUGIN_ID,
            'coreBeta' => 0,
            'components' => 1,
            'menuEntries' => 1,
            'entryFileRuns' => 0,
            'greeterLoadable' => true
        )), $GLOBALS['helloPluginLifecycleRuns']);
        $this->assertSame(21, $this->getCoreBeta());
        $this->assertSame(array(), $this->component());
    }

    /**
     * Test that a failing uninstall.php stops the removal before anything is taken away
     *
     * @testdox A failing uninstall.php keeps the plugin with its data, and removing it again runs the script again
     */
    public function testFailingUninstallPhpKeepsThePlugin(): void
    {
        $this->setCoreBeta(0);
        $this->writeLifecycleFile('uninstall.sql', "UPDATE %PREFIX%_components SET com_beta = 21 WHERE com_type = 'SYSTEM' AND com_name_intern = 'CORE'");
        $this->writeLifecycleScript('uninstall.php');

        $plugin = $this->plugin();
        PluginInstaller::enable($plugin);
        $menuEntry = $this->menuEntry();
        $GLOBALS['helloPluginLifecycleShouldFail'] = true;

        try {
            PluginInstaller::remove($plugin);
            $this->fail('The failing uninstall.php was expected to stop the removal.');
        } catch (PluginUninstallScriptException $exception) {
            $this->assertSame(self::PLUGIN_ID, $exception->pluginId);
            $this->assertSame('The test plugin lifecycle script failed.', $exception->getReason());
        }

        $this->assertNotSame(array(), $this->component());
        $this->assertSame($menuEntry, $this->menuEntry());
        $this->assertSame(0, $this->getCoreBeta(), 'uninstall.sql must not have run.');
        $this->assertDirectoryExists($this->pluginsPath . '/' . self::PLUGIN_ID);
        $this->assertTrue(PluginRegistry::isEnabled(self::PLUGIN_ID));

        $GLOBALS['helloPluginLifecycleShouldFail'] = false;
        $this->assertTrue(PluginInstaller::remove($plugin));

        $this->assertCount(2, $GLOBALS['helloPluginLifecycleRuns']);
        $this->assertSame(21, $this->getCoreBeta());
        $this->assertSame(array(), $this->component());
    }

    /**
     * Test that a plugin whose uninstall.php fails can be removed without it
     *
     * @testdox A plugin can be removed without its failing uninstall.php, and everything else of the removal still runs
     */
    public function testRemoveWithoutTheFailingUninstallPhp(): void
    {
        $this->setCoreBeta(0);
        $this->writeLifecycleFile('uninstall.sql', "UPDATE %PREFIX%_components SET com_beta = 21 WHERE com_type = 'SYSTEM' AND com_name_intern = 'CORE'");
        $this->writeLifecycleScript('uninstall.php');

        $plugin = $this->plugin();
        PluginInstaller::enable($plugin);
        $GLOBALS['helloPluginLifecycleShouldFail'] = true;

        $this->assertTrue(PluginInstaller::remove($plugin, true));

        $this->assertArrayNotHasKey('helloPluginLifecycleRuns', $GLOBALS, 'uninstall.php must not run.');
        $this->assertSame(21, $this->getCoreBeta(), 'uninstall.sql still runs.');
        $this->assertSame(array(), $this->component());
        $this->assertSame(array(), $this->menuEntry());
        $this->assertDirectoryDoesNotExist($this->pluginsPath . '/' . self::PLUGIN_ID);
    }

    /**
     * Test that plugin:remove only skips a failing uninstall.php when it is told to
     *
     * --yes confirms the removal, not leaving behind what the script should have cleaned up.
     *
     * @testdox plugin:remove --yes keeps a plugin whose uninstall.php fails and points to --skip-uninstall-script, which removes it
     */
    public function testCliRemoveSkipsAFailingUninstallPhpOnlyWhenTold(): void
    {
        $this->writeLifecycleScript('uninstall.php');
        PluginInstaller::enable($this->plugin());
        $GLOBALS['helloPluginLifecycleShouldFail'] = true;

        try {
            CoreTasks::pluginRemove(array(self::PLUGIN_ID), array_merge(self::CLI_OPTIONS, array('yes' => true)));
            $this->fail('plugin:remove was expected to fail.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('The test plugin lifecycle script failed.', $exception->getMessage());
            $this->assertStringContainsString('--skip-uninstall-script', $exception->getMessage());
        }
        $this->assertNotSame(array(), $this->component());

        PluginRegistry::reset();
        $this->assertSame(0, CoreTasks::pluginRemove(
            array(self::PLUGIN_ID),
            array_merge(self::CLI_OPTIONS, array('yes' => true, 'skip-uninstall-script' => true))
        ));

        $this->assertCount(1, $GLOBALS['helloPluginLifecycleRuns'], 'The second run must not run uninstall.php again.');
        $this->assertSame(array(), $this->component());
    }

    /**
     * Test that the pages are only written when the administrator allows it
     *
     * @testdox The pages of a plugin stay out of the modules directory until it is allowed
     */
    public function testPagesAreNotPublishedUnlessAllowed(): void
    {
        $plugin = $this->plugin();

        PluginInstaller::enable($plugin);

        $this->assertFalse(PluginPages::isPublished($plugin));
        $this->assertDirectoryDoesNotExist($this->modulesPath . '/' . self::PLUGIN_ID);
    }

    /**
     * Test the pages that installing writes, and that removing takes away again
     *
     * @testdox Installing publishes the pages of a plugin and removing unpublishes them
     */
    public function testPagesArePublishedOnInstallAndRemovedAgain(): void
    {
        $this->allowModulePages();

        $plugin = $this->plugin();
        PluginInstaller::enable($plugin);

        $target = $this->modulesPath . '/' . self::PLUGIN_ID;
        $this->assertTrue(PluginPages::isPublished($plugin));

        // one stub per page of the plugin, and the marker that says who the directory belongs to
        foreach ($plugin->getPages() as $page) {
            $this->assertFileExists($target . '/' . $page);
        }
        $this->assertFileExists($target . '/' . PluginPages::MARKER_FILE);
        $this->assertFileExists($target . '/index.html');
        $this->assertSame(self::PLUGIN_ID, trim((string)file_get_contents($target . '/' . PluginPages::MARKER_FILE)));

        PluginInstaller::remove($plugin);

        $this->assertDirectoryDoesNotExist($target);
    }

    /**
     * Verify that a form opened in the root organization cannot save the shared setting from a child.
     */
    public function testChildCannotSaveModulePagesPreferenceFromRootForm(): void
    {
        global $gCurrentUser, $gCurrentSession;

        $childId = $this->createChildOrganization();
        $previousSession = $gCurrentSession;
        $gCurrentSession = new Session($this->getDatabase(), COOKIE_PREFIX);
        try {
            $form = new FormPresenter('adm_preferences_form_common', 'preferences/preferences.common.tpl');
            $form->addCheckbox(PluginPages::SETTING, 'SYS_PLUGIN_MODULE_PAGES', false);
            $gCurrentSession->addFormObject($form);
            $formData = array('adm_csrf_token' => $form->getCsrfToken(), PluginPages::SETTING => '1');

            $this->expectException(Exception::class);
            $this->expectExceptionMessage($this->translated('SYS_NO_RIGHTS'));
            $this->withCurrentUser($gCurrentUser, $childId, true, static function () use ($formData): void {
                (new PreferencesService())->save('common', $formData);
            });
        } finally {
            $gCurrentSession = $previousSession;
            $this->assertFalse(PluginPages::isAllowed());
        }
    }

    /**
     * Verify the upgrade takes the oldest root's publishing setting and removes scoped rows.
     */
    public function testUpgradeMigratesModulePagesPreference(): void
    {
        global $gCurrentOrgId;

        $childId = $this->createChildOrganization();
        $db = $this->getDatabase();
        $db->queryPrepared(
            'DELETE FROM ' . TBL_PREFERENCES . ' WHERE prf_name IN (?, ?, ?)',
            array(PluginPages::SETTING, PluginPages::SETTING_APPLIED, PluginPages::SETTING_FORMAT)
        );
        $db->queryPrepared(
            'INSERT INTO ' . TBL_PREFERENCES . ' (prf_org_id, prf_name, prf_value) VALUES (?, ?, ?), (?, ?, ?), (?, ?, ?)',
            array($gCurrentOrgId, PluginPages::SETTING, '1', $childId, PluginPages::SETTING, '0',
                $childId, PluginPages::SETTING_FORMAT, '1')
        );

        $update = simplexml_load_file(ADMIDIO_PATH . '/install/db_scripts/update_6_0.xml');
        foreach (array('570', '580', '590') as $id) {
            $steps = $update->xpath('step[@id="' . $id . '"]');
            $this->assertCount(1, $steps);
            $db->query(str_replace('%PREFIX%', TABLE_PREFIX, (string)$steps[0]));
        }

        $settings = new InstallationSettings($db);
        $this->assertTrue(PluginPages::isAllowed());
        $this->assertSame('0', $settings->get(PluginPages::SETTING_FORMAT));
        $this->assertSame(0, (int)$db->queryPrepared(
            'SELECT COUNT(*) FROM ' . TBL_PREFERENCES . ' WHERE prf_org_id IS NOT NULL AND prf_name IN (?, ?, ?)',
            array(PluginPages::SETTING, PluginPages::SETTING_APPLIED, PluginPages::SETTING_FORMAT)
        )->fetchColumn());
    }

    /**
     * Test that the menu entry follows the preference in both directions
     *
     * @testdox Switching the module pages preference off and on again moves the menu entry with it
     */
    public function testMenuEntryFollowsThePagePreference(): void
    {
        $settings = new InstallationSettings($this->getDatabase());

        $this->allowModulePages();
        // the first request after the administrator changed the preference records it as applied
        PluginPages::reconcile();
        PluginInstaller::enable($this->plugin());
        $this->assertSame(FOLDER_MODULES . '/' . self::PLUGIN_ID . '/index.php', $this->menuEntry()['men_url']);

        $settings->set(PluginPages::SETTING, '0');
        PluginPages::reconcile();

        $this->assertFalse(PluginPages::isPublished(self::PLUGIN_ID));
        $this->assertSame(
            FOLDER_PLUGINS . '/' . self::PLUGIN_ID . '/' . Plugin::DIR_PAGES . '/index.php',
            $this->menuEntry()['men_url']
        );

        $settings->set(PluginPages::SETTING, '1');
        PluginPages::reconcile();

        $this->assertSame(FOLDER_MODULES . '/' . self::PLUGIN_ID . '/index.php', $this->menuEntry()['men_url']);
    }

    /**
     * Publish the plugin under test as a release of a catalogue this test controls.
     *
     * The archive holds the plugin as it is now, at the given version and with one file that only
     * that release has, so that a test can tell files that were fetched from files that were there.
     * The catalogue is a file on disk, which the store reads exactly as it reads a published one.
     * @param string $version
     * @return string Absolute path of the archive the catalogue offers.
     */
    private function publishRelease(string $version): string
    {
        $directory = $this->createIsolatedDirectory('plugin-release');

        FileSystemUtils::copyDirectory(
            $this->pluginsPath . '/' . self::PLUGIN_ID,
            $directory . '/' . self::PLUGIN_ID
        );

        $manifest = json_decode(
            (string)file_get_contents($directory . '/' . self::PLUGIN_ID . '/plugin.json'),
            true
        );
        $manifest['version'] = $version;
        file_put_contents(
            $directory . '/' . self::PLUGIN_ID . '/plugin.json',
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );
        file_put_contents($directory . '/' . self::PLUGIN_ID . '/from-the-release.php', "<?php\n");

        $archive = $directory . '/' . self::PLUGIN_ID . '-' . $version . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not write the release archive ' . $archive . '.');
        }
        foreach (self::filesBelow($directory . '/' . self::PLUGIN_ID) as $relative => $absolute) {
            $zip->addFile($absolute, self::PLUGIN_ID . '/' . $relative);
        }
        $zip->close();

        $catalogue = $directory . '/plugins.json';
        file_put_contents($catalogue, (string)json_encode(array(
            'format' => PluginStore::FORMAT,
            'plugins' => array(array(
                'id' => self::PLUGIN_ID,
                'name' => 'Hello',
                'releases' => array(array(
                    'version' => $version,
                    'requires' => array('admidio' => '>=5.0'),
                    'download' => $archive
                ))
            ))
        )));

        // The cache never reaches adm_my_files, and the catalogue is read from this file alone.
        PluginStore::setCacheFile($directory . '/cache.json');
        PluginStore::setUrl($catalogue);
        PluginStore::reset();

        return $archive;
    }

    /**
     * Whether a command asked for every web session to be reloaded.
     */
    private static function isSessionReloadQueued(): bool
    {
        return (new ReflectionProperty(CliApplication::class, 'reloadAllSessions'))->getValue();
    }

    /**
     * The warnings the commands collected for their json-api answer.
     * @return array<int,array{code: string, message: string}>
     */
    private static function jsonApiWarnings(): array
    {
        return (new ReflectionProperty(CliApplication::class, 'jsonApiWarnings'))->getValue();
    }

    /**
     * Pack a plugin of the directory of this test into a ZIP archive and take its folder away, so
     * that installing the archive adds the plugin as if it had never been there.
     * @param string $id
     * @return string Absolute path of the archive.
     */
    private function packAndRemove(string $id): string
    {
        $folder = $this->pluginsPath . '/' . $id;
        $archive = $this->createIsolatedDirectory('plugin-archive') . '/' . $id . '.zip';

        $zip = new ZipArchive();
        if ($zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not write the plugin archive ' . $archive . '.');
        }
        foreach (self::filesBelow($folder) as $relative => $absolute) {
            $zip->addFile($absolute, $id . '/' . $relative);
        }
        $zip->close();

        FileSystemUtils::deleteDirectoryIfExists($folder, true);
        PluginRegistry::reset();

        return $archive;
    }

    /**
     * Every file below a directory, by its path relative to it.
     * @param string $directory
     * @return array<string,string>
     */
    private static function filesBelow(string $directory): array
    {
        $files = array();
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $relative = substr(str_replace('\\', '/', $file->getPathname()), strlen($directory) + 1);
                $files[$relative] = $file->getPathname();
            }
        }

        return $files;
    }

    /**
     * Give the copied plugin an update file for one version, with the statement as its step 10.
     */
    private function writeUpdateStatement(string $version, string $statement): void
    {
        $directory = $this->pluginsPath . '/' . self::PLUGIN_ID . '/db_scripts';
        if (!is_dir($directory)) {
            mkdir($directory);
        }

        file_put_contents(
            $directory . '/update_' . str_replace('.', '_', $version) . '.xml',
            '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<update>' . "\n"
            . '    <step id="10">' . htmlspecialchars($statement, ENT_XML1) . '</step>' . "\n"
            . '    <step>stop</step>' . "\n"
            . '</update>' . "\n"
        );
        PluginRegistry::reset();
    }

    /**
     * Write a file into db_scripts/ of the copied plugin.
     */
    private function writeLifecycleFile(string $fileName, string $contents): void
    {
        $directory = $this->pluginsPath . '/' . self::PLUGIN_ID . '/db_scripts';
        FileSystemUtils::createDirectoryIfNotExists($directory);

        $this->createFixtureFile($directory, $fileName, $contents);
    }

    /**
     * Write install.php or uninstall.php of the fixture plugin. The script records what it found
     * in $GLOBALS['helloPluginLifecycleRuns'], and throws while
     * $GLOBALS['helloPluginLifecycleShouldFail'] is set.
     */
    private function writeLifecycleScript(string $fileName): void
    {
        $this->writeLifecycleFile($fileName, <<<'PHP'
            <?php
            if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
                exit('This page may not be called directly!');
            }

            global $gDb;

            $GLOBALS['helloPluginLifecycleRuns'][] = array(
                'script' => basename(__FILE__),
                'plugin' => $plugin->id,
                'coreBeta' => (int)$gDb->queryPrepared('SELECT com_beta FROM ' . TBL_COMPONENTS
                    . " WHERE com_type = 'SYSTEM' AND com_name_intern = 'CORE'")->fetchColumn(),
                'components' => (int)$gDb->queryPrepared('SELECT COUNT(*) FROM ' . TBL_COMPONENTS
                    . " WHERE com_type = 'PLUGIN' AND com_name_intern = 'hello'")->fetchColumn(),
                'menuEntries' => (int)$gDb->queryPrepared('SELECT COUNT(*) FROM ' . TBL_MENU
                    . " WHERE men_name_intern = 'hello'")->fetchColumn(),
                'entryFileRuns' => (int)($GLOBALS['helloPluginEntryFileRuns'] ?? 0),
                'greeterLoadable' => class_exists(\AdmidioPlugin\Hello\Greeter::class)
            );

            if (!empty($GLOBALS['helloPluginLifecycleShouldFail'])) {
                throw new RuntimeException('The test plugin lifecycle script failed.');
            }
            PHP);
    }

    /**
     * com_beta of the core component, which the SQL files of the lifecycle tests write to: a column
     * that exists in every installation and that no test reads otherwise.
     */
    private function setCoreBeta(int $value): void
    {
        $this->getDatabase()->queryPrepared(
            'UPDATE ' . TBL_COMPONENTS . " SET com_beta = ? WHERE com_type = 'SYSTEM' AND com_name_intern = 'CORE'",
            array($value)
        );
    }

    private function getCoreBeta(): int
    {
        return (int)$this->getDatabase()->queryPrepared(
            'SELECT com_beta FROM ' . TBL_COMPONENTS . " WHERE com_type = 'SYSTEM' AND com_name_intern = 'CORE'"
        )->fetchColumn();
    }

    /**
     * Put the folder of the fixture plugin as it was before the plugin system: no manifest, only
     * its code and its config.php.
     */
    private function writeLegacyFolder(bool $withConfig = true): void
    {
        $folder = $this->pluginsPath . '/' . self::PLUGIN_ID;
        FileSystemUtils::createDirectoryIfNotExists($folder);
        $this->createFixtureFile($folder, 'index.php', "<?php\n");
        if ($withConfig) {
            $this->createFixtureFile($folder, LegacyConfig::FILE, "<?php\n\$plg_greeting = 'Servus';\n");
        }
        PluginRegistry::reset();
    }

    /**
     * Rewrite the version in the manifest of the copied plugin, as a new release of it would.
     */
    private function writeManifestVersion(string $version): void
    {
        $file = $this->pluginsPath . '/' . self::PLUGIN_ID . '/plugin.json';
        $manifest = json_decode((string)file_get_contents($file), true);
        $manifest['version'] = $version;

        file_put_contents($file, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        PluginRegistry::reset();
    }

    /**
     * Set the version and checkpoint of the previously completed migration.
     */
    private function setComponentUpdateState(string $version, int $step): void
    {
        $sql = 'UPDATE ' . TBL_COMPONENTS . '
                   SET com_version = ?
                     , com_update_step = ?
                 WHERE com_type = ?
                   AND com_name_intern = ?';
        $this->getDatabase()->queryPrepared($sql, array($version, $step, PluginRegistry::COMPONENT_TYPE, self::PLUGIN_ID));
    }

    /**
     * Write an update script of the plugin.
     *
     * @param string $version The version of the script as it appears in the file name, e.g. **1_2**.
     * @param array<int,string> $steps The method of UpdateStepsCode each step calls, keyed by its ID.
     */
    private function writeUpdateScript(string $version, array $steps): void
    {
        $directory = $this->pluginsPath . '/' . self::PLUGIN_ID . '/db_scripts';
        FileSystemUtils::createDirectoryIfNotExists($directory);

        $content = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<update>\n";
        foreach ($steps as $id => $method) {
            $content .= '    <step id="' . $id . '">UpdateStepsCode::' . $method . "</step>\n";
        }

        $this->createFixtureFile($directory, 'update_' . $version . '.xml', $content . "    <step>stop</step>\n</update>\n");
    }

    /**
     * Write the completed 1.2 migration and the two 1.3 steps used to test a resumed update.
     */
    private function writePluginUpdateScripts(): void
    {
        $directory = $this->pluginsPath . '/' . self::PLUGIN_ID . '/db_scripts';
        FileSystemUtils::createDirectoryIfNotExists($directory);

        $this->createFixtureFile(
            $directory,
            'update_1_2.xml',
            "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<update>\n"
            . "    <step id=\"100\">UpdateStepsCode::updateStep100MustNotRun</step>\n"
            . "</update>\n"
        );
        $this->createFixtureFile(
            $directory,
            'update_1_3.xml',
            "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<update>\n"
            . "    <step id=\"10\">UpdateStepsCode::updateStep10Succeed</step>\n"
            . "    <step id=\"20\">UpdateStepsCode::updateStep20FailWhileRequested</step>\n"
            . "</update>\n"
        );
    }

    /**
     * Write a current-minor migration with one completed and one new patch update step.
     */
    private function writePatchUpdateScript(): void
    {
        $directory = $this->pluginsPath . '/' . self::PLUGIN_ID . '/db_scripts';
        FileSystemUtils::createDirectoryIfNotExists($directory);

        $this->createFixtureFile(
            $directory,
            'update_1_2.xml',
            "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<update>\n"
            . "    <step id=\"10\">UpdateStepsCode::updateStep100MustNotRun</step>\n"
            . "    <step id=\"20\">UpdateStepsCode::updateStep20FailWhileRequested</step>\n"
            . "</update>\n"
        );
    }
}
