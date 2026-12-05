<?php
/**
 * The manifest reader. Every case runs against a real fixture directory below
 * tests/fixtures/plugins, because reading a plugin is a filesystem operation and a stub of the
 * filesystem would only prove that the stub matches the assumption.
 */

namespace Admidio\Tests\Unit\Plugins;

use Admidio\Infrastructure\Plugins\Plugin;
use Admidio\Tests\Unit\Plugins\Support\PluginSettingsDouble;
use Admidio\Tests\Unit\Plugins\Support\PluginTestCase;

final class PluginTest extends PluginTestCase
{
    /**
     * @testdox A complete manifest is read into the descriptor
     */
    public function testValidPluginIsRead(): void
    {
        $plugin = Plugin::read(self::fixturePath('hello'));

        $this->assertNull($plugin->error);
        $this->assertNull($plugin->errorCode);
        $this->assertTrue($plugin->isValid());
        $this->assertSame('hello', $plugin->id);
        $this->assertSame('Hello', $plugin->name);
        $this->assertSame('1.2.0', $plugin->version);
        $this->assertSame('bi-emoji-smile', $plugin->icon);
        $this->assertSame(self::fixturePath('hello') . '/plugin.php', $plugin->getEntryFile());
    }

    /**
     * @testdox An autoload mapping becomes an absolute directory inside the plugin
     */
    public function testAutoloadIsResolved(): void
    {
        $plugin = Plugin::read(self::fixturePath('hello'));

        $this->assertSame(array('AdmidioPlugin\\Hello\\'), array_keys($plugin->autoload));
        $this->assertSame(
            realpath(self::fixturePath('hello') . '/src'),
            str_replace('/', DIRECTORY_SEPARATOR, $plugin->autoload['AdmidioPlugin\\Hello\\'])
        );
    }

    /**
     * @testdox The declared settings keep their type and default
     */
    public function testSettingsAreRead(): void
    {
        $plugin = Plugin::read(self::fixturePath('hello'));

        $this->assertSame(
            array('hello_greeting', 'hello_shout', 'hello_repeat', 'hello_delay', 'hello_names', 'hello_volume', 'hello_order'),
            array_keys($plugin->settings)
        );
        $this->assertSame('Hello', $plugin->settings['hello_greeting']['default']);
        $this->assertFalse($plugin->settings['hello_shout']['default']);
        $this->assertSame('boolean', $plugin->settings['hello_shout']['type']);
    }

    /**
     * @testdox A numeric setting may declare the bounds a generated form offers
     */
    public function testSettingBoundsAreRead(): void
    {
        $settings = Plugin::read(self::fixturePath('hello'))->settings;

        $this->assertSame(0, $settings['hello_repeat']['min']);
        $this->assertSame(20, $settings['hello_repeat']['max']);
        $this->assertSame(1, $settings['hello_repeat']['step']);

        // A bound the manifest quotes is still a number, because hand-written JSON often quotes one.
        $this->assertSame(1, $settings['hello_delay']['min']);
        $this->assertSame(60, $settings['hello_delay']['max']);

        // A bound that is not a number at all is dropped, so the form simply offers no step.
        $this->assertNull($settings['hello_delay']['step']);

        // A setting that declares no bound has none, rather than a zero the form would enforce.
        $this->assertNull($settings['hello_greeting']['min']);
        $this->assertNull($settings['hello_greeting']['max']);
        $this->assertNull($settings['hello_greeting']['step']);
    }


    /**
     * @testdox A module the plugin needs is reported when it is switched off
     */
    public function testDisabledModuleIsReported(): void
    {
        $GLOBALS['gSettingsManager'] = new PluginSettingsDouble(array(
            'documents_files_module_enabled' => '0'
        ));

        $this->assertSame(
            array('documents-files'),
            Plugin::read(self::fixturePath('needs-module'))->getDisabledModules()
        );
    }

    /**
     * @testdox A module the plugin needs is not reported when it is switched on
     */
    public function testEnabledModuleIsNotReported(): void
    {
        $GLOBALS['gSettingsManager'] = new PluginSettingsDouble(array(
            'documents_files_module_enabled' => '1'
        ));

        $this->assertSame(array(), Plugin::read(self::fixturePath('needs-module'))->getDisabledModules());
    }

    /**
     * @testdox A module this installation does not have is not reported
     *
     * A manifest naming a module Admidio does not know says nothing about this installation, so it
     * is ignored rather than reported as switched off.
     */
    public function testUnknownModuleIsNotReported(): void
    {
        $GLOBALS['gSettingsManager'] = new PluginSettingsDouble(array());

        $this->assertSame(array(), Plugin::read(self::fixturePath('needs-module'))->getDisabledModules());
    }

    /**
     * @testdox The two modules whose preference was never renamed are still found
     *
     * photos and messages are switched by photo_module_enabled and mail_module_enabled. Deriving the
     * preference from the name alone would look at preferences that do not exist, and a plugin whose
     * module is off would silently look fine.
     * @dataProvider renamedModules
     */
    public function testModulesWithARenamedPreferenceAreFound(string $module, string $preference): void
    {
        $GLOBALS['gSettingsManager'] = new PluginSettingsDouble(array($preference => '0'));

        $plugin = Plugin::read(self::fixturePath('needs-module'));

        $reflection = new \ReflectionMethod(Plugin::class, 'getModulePreference');

        $this->assertSame($preference, $reflection->invoke(null, $module));
        $this->assertNotNull($plugin);
    }

    /**
     * The modules whose preference does not follow from their name.
     * @return array<string,array<int,string>>
     */
    public static function renamedModules(): array
    {
        return array(
            'photos' => array('photos', 'photo_module_enabled'),
            'messages' => array('messages', 'mail_module_enabled')
        );
    }
    /**
     * @testdox A manifest may name the preferences tab its settings appear in
     */
    public function testPreferencesSectionIsRead(): void
    {
        $plugin = Plugin::read(self::fixturePath('hello'));

        $this->assertSame('content_management', $plugin->preferences['section']);
        $this->assertSame(30, $plugin->preferences['sequence']);
    }

    /**
     * @testdox A manifest that names no preferences tab leaves the choice to PluginPanel
     *
     * The descriptor only reads what the manifest says. Which tab a plugin ends up in when it names
     * none is not a property of the plugin, it is a property of the preferences page.
     */
    public function testPreferencesSectionIsOptional(): void
    {
        $plugin = Plugin::read(self::fixturePath('no-entry'));

        $this->assertSame('', $plugin->preferences['section']);
        $this->assertNull($plugin->preferences['sequence']);
    }

    /**
     * @testdox An enum may name its values, and is still validated against the values themselves
     *
     * The names of "0", "1" and "2" survive json_decode(), which is the whole reason the manifest is
     * read a second time: with associative arrays such an object is indistinguishable from the list
     * ["0", "1", "2"].
     */
    public function testEnumValuesMayBeNamed(): void
    {
        $settings = Plugin::read(self::fixturePath('hello'))->settings;

        $this->assertSame(array('0', '1', '2'), $settings['hello_volume']['values']);
        $this->assertSame(
            array('0' => 'Quiet', '1' => 'Normal', '2' => 'Loud'),
            $settings['hello_volume']['valueLabels']
        );

        // A plain list stays a plain list and has nothing to name the values with.
        $this->assertSame(array('ASC', 'DESC'), $settings['hello_order']['values']);
        $this->assertSame(array(), $settings['hello_order']['valueLabels']);
    }

    /**
     * @testdox Only the conventional directories that exist are reported
     */
    public function testConventionalDirectories(): void
    {
        $plugin = Plugin::read(self::fixturePath('hello'));

        $this->assertNotNull($plugin->getDirectory(Plugin::DIR_LANGUAGES));
        $this->assertNotNull($plugin->getDirectory(Plugin::DIR_TEMPLATES));
        $this->assertNull($plugin->getDirectory(Plugin::DIR_DB_SCRIPTS));
    }

    /**
     * @testdox The preference that enables a plugin is derived from its ID
     */
    public function testEnabledSettingName(): void
    {
        $this->assertSame('plugin_hello_enabled', Plugin::read(self::fixturePath('hello'))->getEnabledSettingName());
        $this->assertSame('plugin_no_entry_enabled', Plugin::read(self::fixturePath('no-entry'))->getEnabledSettingName());
    }

    /**
     * @testdox The preference that decides who sees a plugin is derived from its ID
     */
    public function testAccessSettingName(): void
    {
        $this->assertSame('hello_plugin_enabled', Plugin::read(self::fixturePath('hello'))->getAccessSettingName());
        $this->assertSame('no_entry_plugin_enabled', Plugin::read(self::fixturePath('no-entry'))->getAccessSettingName());
    }

    /**
     * @testdox Reading a broken plugin reports the problem instead of throwing
     * @dataProvider brokenPlugins
     */
    public function testBrokenPluginIsReported(string $directory, string $expectedFragment, string $expectedCode): void
    {
        $plugin = Plugin::read(self::fixturePath($directory));

        $this->assertFalse($plugin->isValid());
        $this->assertStringContainsString($expectedFragment, (string)$plugin->error);
        $this->assertSame($expectedCode, $plugin->errorCode);
    }

    /**
     * @return array<string,array<int,string>>
     */
    public static function brokenPlugins(): array
    {
        return array(
            'invalid JSON' => array('broken-json', 'not a valid JSON object', Plugin::ERROR_INVALID_MANIFEST),
            'autoload leaves the plugin' => array('escaping', 'is not a directory inside the plugin', Plugin::ERROR_BROKEN_MANIFEST),
            'autoload claims the core namespace' => array('core-namespace', 'belongs to the Admidio core', Plugin::ERROR_BROKEN_MANIFEST)
        );
    }

    /**
     * @testdox An invalid plugin folder name is reported with its own error code
     */
    public function testInvalidIdErrorCode(): void
    {
        $plugin = Plugin::read(self::fixturePath('Not Valid'));

        $this->assertFalse($plugin->isValid());
        $this->assertSame(Plugin::ERROR_INVALID_ID, $plugin->errorCode);
    }

    /**
     * @testdox A broken plugin still reports no disabled modules instead of a warning
     *
     * A broken plugin never reached readRequires(), so its requires array must still carry every
     * key getDisabledModules() reads, or the plugin list crashes while rendering the very error the
     * administrator needs to see.
     */
    public function testBrokenPluginReportsNoDisabledModules(): void
    {
        $GLOBALS['gSettingsManager'] = new PluginSettingsDouble(array());

        $plugin = Plugin::read(self::fixturePath('does-not-exist'));

        $this->assertFalse($plugin->isValid());
        $this->assertSame(array(), $plugin->getDisabledModules());
    }

    /**
     * @testdox A directory that is not there at all is reported as a missing manifest
     */
    public function testMissingDirectory(): void
    {
        $plugin = Plugin::read(self::fixturePath('does-not-exist'));

        $this->assertFalse($plugin->isValid());
        $this->assertStringContainsString('manifest plugin.json is missing', (string)$plugin->error);
        $this->assertSame(Plugin::ERROR_NO_MANIFEST, $plugin->errorCode);
    }

    /**
     * @testdox The preference names of a plugin ignore the case of its ID and treat hyphens as underscores
     */
    public function testSettingKey(): void
    {
        $this->assertSame('birthdaylist', Plugin::getSettingKey('BirthdayList'));
        $this->assertSame('who_is_online', Plugin::getSettingKey('Who-Is-Online'));
        $this->assertSame('search_member', Plugin::getSettingKey('search_member'));
    }

    /**
     * @testdox A plugin ID is a directory name with single hyphens or underscores
     */
    public function testValidId(): void
    {
        $this->assertTrue(Plugin::isValidId('hello'));
        $this->assertTrue(Plugin::isValidId('who-is-online'));
        $this->assertTrue(Plugin::isValidId('search_member'));
        $this->assertTrue(Plugin::isValidId('a1'));
        $this->assertTrue(Plugin::isValidId('BirthdayList'));
        $this->assertFalse(Plugin::isValidId('Birthday List'));
        $this->assertFalse(Plugin::isValidId('-hello'));
        $this->assertFalse(Plugin::isValidId('_hello'));
        $this->assertFalse(Plugin::isValidId('hello--world'));
        $this->assertFalse(Plugin::isValidId('hello__world'));
        $this->assertFalse(Plugin::isValidId('hello-_world'));
        $this->assertFalse(Plugin::isValidId('../hello'));
    }

    /**
     * @testdox A version constraint is a list of terms that all have to match
     * @dataProvider constraints
     */
    public function testVersionMatches(string $version, string $constraint, bool $expected): void
    {
        $this->assertSame($expected, Plugin::versionMatches($version, $constraint));
    }

    /**
     * @return array<string,array{0:string,1:string,2:bool}>
     */
    public static function constraints(): array
    {
        return array(
            'empty matches everything' => array('5.1.0', '', true),
            'star matches everything' => array('5.1.0', '*', true),
            'bare version means at least' => array('5.1.0', '5.0', true),
            'bare version below' => array('4.9.0', '5.0', false),
            'range inside' => array('5.1.0', '>=5.0 <6.0', true),
            'range above' => array('6.0.0', '>=5.0 <6.0', false),
            'exact' => array('5.1.0', '=5.1.0', true),
            'excluded' => array('5.1.0', '!=5.1.0', false),
            'unreadable constraint never passes' => array('5.1.0', 'whatever', false)
        );
    }

    /**
     * @testdox An unsatisfied requirement is reported for each missing piece
     */
    public function testRequirementProblems(): void
    {
        $plugin = Plugin::read(self::fixturePath('dependent'));

        $this->assertSame(array('hello' => '>=1.0'), $plugin->requires['plugins']);
        $this->assertSame(array(), $plugin->checkRequirements(array('hello' => '1.2.0')));
        $this->assertSame(
            array('The plugin "hello" is required, but it is not installed and enabled.'),
            $plugin->checkRequirements(array())
        );
        $this->assertSame(
            array('The plugin "hello" >=1.0 is required, but version 0.9.0 is installed.'),
            $plugin->checkRequirements(array('hello' => '0.9.0'))
        );
    }

    /**
     * @testdox A plugin that cannot be read reports its problem as a requirement too
     */
    public function testBrokenPluginFailsTheRequirementCheck(): void
    {
        $this->assertNotSame(array(), Plugin::read(self::fixturePath('broken-json'))->checkRequirements());
    }

    /**
     * @testdox The URLs of a plugin point into its own directory
     *
     * Which form a page URL takes depends on whether the pages are published below modules/, which
     * PluginPagesTest covers; here the pages are not published.
     */
    public function testUrls(): void
    {
        $plugin = Plugin::read(self::fixturePath('hello'));

        $this->assertSame(ADMIDIO_URL . '/plugins/hello/modules/list.php', $plugin->getUrl('list.php'));
        $this->assertSame(ADMIDIO_URL . '/plugins/hello/assets/css/missing.css', $plugin->getAssetUrl('css/missing.css'));
        $this->assertSame(
            ADMIDIO_URL . '/plugins/hello/assets/css/hello.css?v=' . filemtime(self::fixturePath('hello') . '/assets/css/hello.css'),
            $plugin->getAssetUrl('css/hello.css'),
            'an existing asset carries its modification time, so browsers do not keep an outdated copy'
        );
        $this->assertSame(ADMIDIO_URL . '/plugins/hello/modules/index.php', $plugin->getUrl(),
            'the menu URL is the start page modules/index.php');
        $this->assertSame('', Plugin::read(self::fixturePath('dependent'))->getUrl(),
            'a plugin without modules/index.php has no menu URL');
    }

    /**
     * @testdox A plugin without an entry file is valid
     */
    public function testEntryFileIsOptional(): void
    {
        $plugin = Plugin::read(self::fixturePath('no-entry'));

        $this->assertNull($plugin->error);
        $this->assertFalse($plugin->hasEntryFile());
        $this->assertTrue(Plugin::read(self::fixturePath('hello'))->hasEntryFile());
    }

    /**
     * @testdox Only a plugin with the start page modules/index.php gets a menu entry
     */
    public function testMenuEntryNeedsTheIndexPage(): void
    {
        $directory = sys_get_temp_dir() . '/adm_menu_entry_' . uniqid() . '/listplugin';
        mkdir($directory . '/modules', 0777, true);
        file_put_contents($directory . '/plugin.json', '{"name": "List plugin", "version": "1.0.0"}');
        file_put_contents($directory . '/modules/list.php', "<?php\n");

        try {
            $plugin = Plugin::read($directory);
            $this->assertTrue($plugin->hasPages());
            $this->assertFalse($plugin->hasIndexPage());
            $this->assertFalse($plugin->wantsMenuEntry(), 'a page that is not the start page gets no menu entry');
            $this->assertSame('', $plugin->getUrl());

            file_put_contents($directory . '/modules/index.php', "<?php\n");
            $plugin = Plugin::read($directory);
            $this->assertTrue($plugin->hasIndexPage());
            $this->assertTrue($plugin->wantsMenuEntry());
        } finally {
            foreach (array('/modules/list.php', '/modules/index.php', '/plugin.json') as $file) {
                if (is_file($directory . $file)) {
                    unlink($directory . $file);
                }
            }
            rmdir($directory . '/modules');
            rmdir($directory);
            rmdir(dirname($directory));
        }
    }

    /**
     * @testdox The menu entry goes below Extensions unless the manifest names another node, and an unknown node is an error
     */
    public function testMenuParent(): void
    {
        $this->assertSame('extensions', Plugin::read(self::fixturePath('hello'))->getMenuParent());

        $directory = sys_get_temp_dir() . '/adm_menu_parent_' . uniqid() . '/menuplugin';
        mkdir($directory . '/src', 0777, true);
        file_put_contents($directory . '/plugin.php', "<?php\n");

        try {
            foreach (array('modules', 'administration', 'extensions') as $declared) {
                $manifest = json_decode((string)file_get_contents(self::fixturePath('hello') . '/plugin.json'), true);
                $manifest['menuParent'] = $declared;
                file_put_contents($directory . '/plugin.json', json_encode($manifest));

                $plugin = Plugin::read($directory);
                $this->assertNull($plugin->error, $declared);
                $this->assertSame($declared, $plugin->getMenuParent(), $declared);
            }

            $manifest['menuParent'] = 'nonsense';
            file_put_contents($directory . '/plugin.json', json_encode($manifest));
            $broken = Plugin::read($directory);
            $this->assertSame(Plugin::ERROR_BROKEN_MANIFEST, $broken->errorCode);
            $this->assertStringContainsString('menuParent', (string)$broken->error);
        } finally {
            unlink($directory . '/plugin.json');
            unlink($directory . '/plugin.php');
            rmdir($directory . '/src');
            rmdir($directory);
            rmdir(dirname($directory));
        }
    }

    /**
     * @testdox A setting is read in the type the manifest declares for it
     */
    public function testSettingValuesAreTyped(): void
    {
        $GLOBALS['gSettingsManager'] = new PluginSettingsDouble(array(
            'hello_greeting' => 'Moin',
            'hello_shout' => '1',
            'hello_repeat' => '7',
            'hello_names' => 'Ada,Grace'
        ));

        $this->assertSame(
            array(
                'hello_greeting' => 'Moin',
                'hello_shout' => true,
                'hello_repeat' => 7,
                'hello_delay' => 5,
                'hello_names' => array('Ada', 'Grace'),
                'hello_volume' => '1',
                'hello_order' => 'ASC'
            ),
            Plugin::read(self::fixturePath('hello'))->getSettingValues()
        );
    }

    /**
     * @testdox A setting this organization has no row for answers the declared default
     */
    public function testSettingValuesFallBackToTheDeclaredDefault(): void
    {
        $GLOBALS['gSettingsManager'] = new PluginSettingsDouble(array('hello_greeting' => 'Moin'));

        $this->assertSame(
            array(
                'hello_greeting' => 'Moin',
                'hello_shout' => false,
                'hello_repeat' => 3,
                'hello_delay' => 5,
                'hello_names' => array(),
                'hello_volume' => '1',
                'hello_order' => 'ASC'
            ),
            Plugin::read(self::fixturePath('hello'))->getSettingValues(),
            'registering a preference does not give it a row, so reading one must not fail'
        );
    }

    /**
     * @testdox A list whose entries carry keys of their own reads them from its companion preference
     */
    public function testSettingValuesReadListKeys(): void
    {
        $GLOBALS['gSettingsManager'] = new PluginSettingsDouble(array(
            'hello_names' => 'Ada,Grace',
            'hello_names_keys' => '3,5'
        ));

        $this->assertSame(
            array(3 => 'Ada', 5 => 'Grace'),
            Plugin::read(self::fixturePath('hello'))->getSettingValues()['hello_names']
        );
    }

    /**
     * @testdox A role selection is read as the IDs of the roles, whatever else was stored
     * @dataProvider roleIdsProvider
     * @param array<int,int> $expected
     */
    public function testRoleIdsAreReadFromAStoredSelection(mixed $stored, array $expected): void
    {
        $this->assertSame($expected, Plugin::toRoleIds($stored));
    }

    /**
     * @return array<string,array{0:mixed,1:array<int,int>}>
     */
    public static function roleIdsProvider(): array
    {
        return array(
            'stored list' => array('2,5,11', array(2, 5, 11)),
            'nothing selected' => array('', array()),
            'the word older plugins stored for all roles' => array('All', array()),
            'a declared default' => array(array(), array()),
            'a declared default of older plugins' => array(array('All'), array()),
            'form values' => array(array('3', '7'), array(3, 7)),
            'spaces and duplicates' => array(' 4, 4 ,9', array(4, 9)),
            'no IDs' => array('0,-3,1.5,abc', array())
        );
    }

    /**
     * @testdox A setting of the type roles answers the role IDs, and the empty list without a row
     */
    public function testSettingValuesReadARoleSelection(): void
    {
        $directory = sys_get_temp_dir() . '/admidio-roles-plugin-' . bin2hex(random_bytes(4)) . '/roles-plugin';
        mkdir($directory, 0o777, true);
        file_put_contents($directory . '/plugin.php', '<?php');
        file_put_contents($directory . '/plugin.json', json_encode(array(
            'name' => 'Roles plugin',
            'version' => '1.0.0',
            'settings' => array(
                'roles_plugin_view' => array('type' => 'roles', 'default' => array(), 'label' => 'View'),
                'roles_plugin_edit' => array('type' => 'roles', 'default' => array('All'), 'label' => 'Edit')
            )
        )));

        try {
            $GLOBALS['gSettingsManager'] = new PluginSettingsDouble(array('roles_plugin_view' => '2,5'));

            $this->assertSame(
                array('roles_plugin_view' => array(2, 5), 'roles_plugin_edit' => array()),
                Plugin::read($directory)->getSettingValues()
            );
        } finally {
            unlink($directory . '/plugin.php');
            unlink($directory . '/plugin.json');
            rmdir($directory);
            rmdir(dirname($directory));
        }
    }

    /**
     * @testdox A manifest may state the ID, but only the one the directory is named after
     */
    public function testDeclaredIdHasToMatchTheDirectory(): void
    {
        $directory = sys_get_temp_dir() . '/adm_declared_id_' . uniqid() . '/idplugin';
        mkdir($directory . '/src', 0777, true);
        file_put_contents($directory . '/plugin.php', "<?php\n");
        $manifest = json_decode((string)file_get_contents(self::fixturePath('hello') . '/plugin.json'), true);
        unset($manifest['autoload']);

        try {
            $manifest['id'] = 'idplugin';
            file_put_contents($directory . '/plugin.json', json_encode($manifest));
            $plugin = Plugin::read($directory);
            $this->assertNull($plugin->error);
            $this->assertSame('idplugin', $plugin->id);

            $manifest['id'] = 'otherplugin';
            file_put_contents($directory . '/plugin.json', json_encode($manifest));
            $plugin = Plugin::read($directory);
            $this->assertSame(Plugin::ERROR_INVALID_ID, $plugin->errorCode);
            $this->assertStringContainsString('otherplugin', (string)$plugin->error);
        } finally {
            unlink($directory . '/plugin.json');
            unlink($directory . '/plugin.php');
            rmdir($directory . '/src');
            rmdir($directory);
            rmdir(dirname($directory));
        }
    }
}
