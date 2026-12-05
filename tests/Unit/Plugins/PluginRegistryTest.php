<?php
/**
 * Discovery and the state of a plugin. The installation state is supplied instead of read from the
 * components table - it is one query whose result is a plain array, and every rule that is worth
 * testing is applied to that array, not to the query.
 */

namespace Admidio\Tests\Unit\Plugins;

use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Plugins\Plugin;
use Admidio\Infrastructure\Plugins\PluginRegistry;
use Admidio\Tests\Unit\Plugins\Support\PluginTestCase;

final class PluginRegistryTest extends PluginTestCase
{

    /**
     * @testdox The component record of an installed plugin has a UUID the changelog can relate to
     */
    public function testComponentUuidIsRead(): void
    {
        PluginRegistry::setInstallations(array(
            'hello' => array('comId' => 2, 'uuid' => 'b784156e-0461-417d-bf67-affd3b9e2f14', 'version' => '1.2.0')
        ));

        $this->assertSame('b784156e-0461-417d-bf67-affd3b9e2f14', PluginRegistry::getComponentUuid('hello'));
    }

    /**
     * @testdox A plugin with no component record has no UUID, and is not linked to
     */
    public function testUninstalledPluginHasNoComponentUuid(): void
    {
        PluginRegistry::setInstallations(array());

        $this->assertSame('', PluginRegistry::getComponentUuid('hello'));
    }

    /**
     * @testdox A preference a plugin declares is traced back to that plugin
     *
     * This is what lets a changelog entry name the plugin it belongs to, and the plugin
     * administration link to the history of one plugin rather than of every setting there is.
     */
    public function testSettingIsTracedToItsPlugin(): void
    {
        $this->assertSame('hello', PluginRegistry::getOwnerOfSetting('hello_greeting')?->id);
    }

    /**
     * @testdox The flag that enables a plugin belongs to it too
     */
    public function testEnabledFlagIsTracedToItsPlugin(): void
    {
        $this->assertSame('hello', PluginRegistry::getOwnerOfSetting('plugin_hello_enabled')?->id);
    }

    /**
     * @testdox A preference no plugin declares belongs to no plugin
     */
    public function testCorePreferenceHasNoPluginOwner(): void
    {
        $this->assertNull(PluginRegistry::getOwnerOfSetting('documents_files_module_enabled'));
    }
    /**
     * @testdox Every directory is discovered, sorted and without executing any plugin code
     */
    public function testDiscovery(): void
    {
        $GLOBALS['helloPluginEntryFileRuns'] = 0;

        $plugins = PluginRegistry::all();

        $this->assertSame(
            array('broken-json', 'core-namespace', 'crashing', 'dependent', 'escaping', 'hello', 'needs-module', 'no-entry'),
            array_keys($plugins)
        );
        $this->assertSame(0, $GLOBALS['helloPluginEntryFileRuns']);
    }

    /**
     * @testdox Plugins whose preference names would be the same are all refused
     */
    public function testConflictingIdsAreRefused(): void
    {
        $root = sys_get_temp_dir() . '/adm_conflict_plugins_' . uniqid();
        $dirs = array('Birthday-List', 'birthday_list', 'Other');
        foreach ($dirs as $dir) {
            mkdir($root . '/' . $dir, 0777, true);
            file_put_contents($root . '/' . $dir . '/plugin.json', '{"name": "Test", "version": "1.0.0"}');
            file_put_contents($root . '/' . $dir . '/plugin.php', '<?php');
        }

        try {
            PluginRegistry::setPluginsPath($root);
            $plugins = PluginRegistry::all();

            $this->assertTrue($plugins['Other']->isValid());
            foreach (array('Birthday-List', 'birthday_list') as $id) {
                $this->assertFalse($plugins[$id]->isValid(), $id);
                $this->assertSame(Plugin::ERROR_ID_CONFLICT, $plugins[$id]->errorCode, $id);
            }
        } finally {
            foreach ($dirs as $dir) {
                unlink($root . '/' . $dir . '/plugin.json');
                unlink($root . '/' . $dir . '/plugin.php');
                rmdir($root . '/' . $dir);
            }
            rmdir($root);
        }
    }

    /**
     * @testdox A broken plugin is listed instead of breaking the discovery
     */
    public function testBrokenPluginIsListed(): void
    {
        $plugins = PluginRegistry::all();

        $this->assertFalse($plugins['broken-json']->isValid());
        $this->assertSame(PluginRegistry::STATE_BROKEN, PluginRegistry::getState($plugins['broken-json']));
    }

    /**
     * @testdox A plugin that is not installed is available
     */
    public function testAvailableState(): void
    {
        $this->assertSame(PluginRegistry::STATE_AVAILABLE, PluginRegistry::getState('hello'));
        $this->assertFalse(PluginRegistry::isInstalled('hello'));
        $this->assertFalse(PluginRegistry::isEnabled('hello'));
    }

    /**
     * @testdox An installed plugin is enabled where the organization switched it on
     */
    public function testInstalledPluginIsEnabledWhereItIsSwitchedOn(): void
    {
        PluginRegistry::setInstallations(array('hello' => array('comId' => 7, 'version' => '1.2.0')));

        $this->assertTrue(PluginRegistry::isInstalled('hello'));
        $this->assertSame(7, PluginRegistry::getComponentId('hello'));
        $this->assertSame('1.2.0', PluginRegistry::getInstalledVersion('hello'));

        // installing a plugin is a decision of the installation, enabling it one of the organization
        $this->assertFalse(PluginRegistry::isEnabled('hello'));
        $this->assertSame(PluginRegistry::STATE_DISABLED, PluginRegistry::getState('hello'));

        $this->setEnabledInstallations(array('hello' => array('comId' => 7, 'version' => '1.2.0')));

        $this->assertTrue(PluginRegistry::isEnabled('hello'));
        $this->assertSame(PluginRegistry::STATE_ENABLED, PluginRegistry::getState('hello'));
    }

    /**
     * @testdox Files that are newer than the database put the plugin into the update state
     */
    public function testUpdateState(): void
    {
        unset($GLOBALS['gCurrentUser']);
        $this->setEnabledInstallations(array('hello' => array('comId' => 7, 'version' => '1.1.0')));

        $this->assertSame(PluginRegistry::STATE_UPDATE, PluginRegistry::getState('hello'));
        $this->assertSame(array(), PluginRegistry::getLoadable(), 'a plugin waiting for its update must not be loaded');

        $this->expectException(Exception::class);
        PluginRegistry::requireEnabled('hello');
    }

    /**
     * @testdox A plugin name in the update-required message is escaped for non-administrators
     */
    public function testUpdateRequiredMessageEscapesPluginNameForNonAdministrators(): void
    {
        unset($GLOBALS['gCurrentUser']);
        $manifestFile = self::fixturePath('hello/plugin.json');
        $originalManifest = (string) file_get_contents($manifestFile);
        try {
            $this->writeHelloManifestName('<script>alert(1)</script>');
            $this->setEnabledInstallations(array('hello' => array('comId' => 7, 'version' => '1.1.0')));

            try {
                PluginRegistry::requireEnabled('hello');
                $this->fail('An outdated plugin was expected to be unavailable.');
            } catch (Exception $exception) {
                $this->assertSame('SYS_PLUGIN_UPDATE_REQUIRED_NO_ACCESS', $exception->getMessage());
            }

            $this->assertSame('SYS_PLUGIN_UPDATE_REQUIRED_NO_ACCESS', $GLOBALS['gL10n']->lastTextId);
            $this->assertSame(array('&lt;script&gt;alert(1)&lt;/script&gt;'), $GLOBALS['gL10n']->lastParameters);
        } finally {
            file_put_contents($manifestFile, $originalManifest);
            PluginRegistry::reset();
        }
    }

    private function writeHelloManifestName(string $name): void
    {
        $file = self::fixturePath('hello/plugin.json');
        $manifest = json_decode((string) file_get_contents($file), true);
        $manifest['name'] = $name;
        file_put_contents($file, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        PluginRegistry::reset();
    }

    /**
     * @testdox A plugin that only exists in the database is orphaned
     */
    public function testOrphanedState(): void
    {
        PluginRegistry::setInstallations(array('gone' => array('comId' => 9, 'version' => '1.0.0')));

        $this->assertSame(PluginRegistry::STATE_ORPHANED, PluginRegistry::getState('gone'));
    }

    /**
     * @testdox An unsatisfied requirement keeps a plugin out of the available state
     */
    public function testUnsatisfiedRequirement(): void
    {
        $this->assertSame(PluginRegistry::STATE_BROKEN, PluginRegistry::getState('dependent'),
            'dependent requires hello, which is not installed');

        $this->setEnabledInstallations(array('hello' => array('comId' => 7, 'version' => '1.2.0')));

        $this->assertSame(PluginRegistry::STATE_AVAILABLE, PluginRegistry::getState('dependent'));
    }

    /**
     * @testdox Only installed, enabled and up to date plugins are loadable
     */
    public function testLoadableSelection(): void
    {
        $this->setEnabledInstallations(array(
            'hello' => array('comId' => 7, 'version' => '1.2.0'),
            'broken-json' => array('comId' => 8, 'version' => '1.0.0'),
            'no-entry' => array('comId' => 9, 'version' => '1.0.0')
        ));

        $this->assertSame(
            array('hello', 'no-entry'),
            array_map(static fn($plugin) => $plugin->id, PluginRegistry::getLoadable()),
            'a broken manifest keeps a plugin out, a missing entry file does not'
        );
    }

    /**
     * @testdox A plugin is ordered behind the plugins it requires
     */
    public function testDependencyOrder(): void
    {
        $this->setEnabledInstallations(array(
            'dependent' => array('comId' => 1, 'version' => '1.0.0'),
            'hello' => array('comId' => 2, 'version' => '1.2.0')
        ));

        $this->assertSame(
            array('hello', 'dependent'),
            array_map(static fn($plugin) => $plugin->id, PluginRegistry::getLoadable()),
            'alphabetically dependent comes first, but it requires hello'
        );
    }
}
