<?php
/**
 * Loading a plugin. The entry files, classes and hooks are the real ones of the fixture plugins, so
 * what is asserted here is what an actual plugin would experience.
 */

namespace Admidio\Tests\Unit\Plugins;

use Admidio\Hooks\Hooks;
use Admidio\Infrastructure\Plugins\Plugin;
use Admidio\Infrastructure\Plugins\PluginLoader;
use Admidio\Infrastructure\Plugins\PluginRegistry;
use Admidio\Preferences\Service\PreferenceDefinitions;
use Admidio\Tests\Unit\Plugins\Support\PluginSettingsDouble;
use Admidio\Tests\Unit\Plugins\Support\PluginTestCase;

final class PluginLoaderTest extends PluginTestCase
{
    private mixed $script = null;

    protected function setUp(): void
    {
        parent::setUp();

        Hooks::reset();
        $GLOBALS['helloPluginEntryFileRuns'] = 0;
        $GLOBALS['pluginLoadOrder'] = array();

        // The guard reads the running script; PHPUnit's own is outside the plugins directory.
        $this->script = $_SERVER['SCRIPT_FILENAME'] ?? null;
    }

    protected function tearDown(): void
    {
        Hooks::reset();
        if ($this->script === null) {
            unset($_SERVER['SCRIPT_FILENAME']);
        } else {
            $_SERVER['SCRIPT_FILENAME'] = $this->script;
        }

        parent::tearDown();
    }


    /**
     * @testdox The language file of a plugin can be registered without loading the plugin
     *
     * The plugin administration lists plugins that are not loaded, and the name and description it
     * shows for them are keys of their own language file. Without this it prints the raw keys.
     */
    public function testLanguagesCanBeRegisteredWithoutLoading(): void
    {
        $plugin = PluginRegistry::get('hello');
        $this->assertNotNull($plugin);

        PluginLoader::registerLanguages($plugin);

        $this->assertSame(array(), PluginLoader::getLoaded(), 'the plugin must not have been loaded');
        $this->assertContains(
            $plugin->getDirectory(Plugin::DIR_LANGUAGES),
            $GLOBALS['gL10n']->folderPaths
        );
    }

    /**
     * @testdox A plugin without a language directory registers nothing
     */
    public function testPluginWithoutLanguagesRegistersNothing(): void
    {
        $plugin = PluginRegistry::get('no-entry');
        $this->assertNotNull($plugin);

        PluginLoader::registerLanguages($plugin);

        $this->assertSame(array(), $GLOBALS['gL10n']->folderPaths);
    }
    /**
     * @testdox The entry file runs once, its classes resolve and its hooks are registered
     */
    public function testLoadingRunsTheEntryFile(): void
    {
        $this->assertTrue(PluginLoader::load(PluginRegistry::get('hello')));

        $this->assertSame(1, $GLOBALS['helloPluginEntryFileRuns']);
        $this->assertTrue(PluginLoader::isLoaded('hello'));
        $this->assertTrue(Hooks::hasFilter('hello_greeting'));
        $this->assertSame('Hello Ada!', Hooks::applyTypedFilters('hello_greeting', 'Hello', 'Ada'));
        $this->assertTrue(class_exists('AdmidioPlugin\\Hello\\Greeter'), 'the plugin autoloader resolves plugin classes');
    }

    /**
     * @testdox A plugin without an entry file is loaded all the same
     */
    public function testPluginWithoutEntryFileIsLoaded(): void
    {
        $this->assertTrue(PluginLoader::load(PluginRegistry::get('no-entry')));

        $this->assertTrue(PluginLoader::isLoaded('no-entry'));
        $this->assertArrayNotHasKey('no-entry', PluginLoader::getFailures());
    }

    /**
     * @testdox Loading the same plugin again does not run its entry file again
     */
    public function testLoadingIsIdempotent(): void
    {
        PluginLoader::load(PluginRegistry::get('hello'));
        PluginLoader::load(PluginRegistry::get('hello'));

        $this->assertSame(1, $GLOBALS['helloPluginEntryFileRuns']);
    }

    /**
     * @testdox The settings that the manifest declares become known preferences
     */
    public function testSettingsAreRegistered(): void
    {
        PluginLoader::load(PluginRegistry::get('hello'));

        $registered = PreferenceDefinitions::all();
        $this->assertSame(array('default' => 'Hello', 'type' => 'string'), $registered['hello_greeting']);
        $this->assertSame(array('default' => '0', 'type' => 'bool'), $registered['hello_shout'],
            'the manifest may spell the type as "boolean"');
    }

    /**
     * @testdox The preference that enables a plugin is registered for every installed plugin
     */
    public function testEnabledFlagIsRegisteredForEveryInstalledPlugin(): void
    {
        PluginRegistry::setInstallations(array(
            'hello' => array('comId' => 1, 'version' => '1.2.0'),
            'no-entry' => array('comId' => 2, 'version' => '1.0.0')
        ));
        // "hello" is switched off here, and "no-entry" has never been switched on.
        $GLOBALS['gSettingsManager'] = new PluginSettingsDouble(array('plugin_hello_enabled' => '0'));

        PluginLoader::loadEnabled();

        $this->assertFalse(PluginLoader::isLoaded('hello'));
        $this->assertFalse(PluginLoader::isLoaded('no-entry'));

        $registered = PreferenceDefinitions::all();
        foreach (array('plugin_hello_enabled', 'plugin_no_entry_enabled') as $name) {
            $this->assertArrayHasKey($name, $registered,
                'a plugin that is not loaded must still be enableable again');
            $this->assertSame('bool', $registered[$name]['type']);
            $this->assertSame('0', $registered[$name]['default'],
                'a plugin that somebody added is off until an organization switches it on');
        }
    }

    /**
     * @testdox A broken plugin is reported and skipped instead of taking the request down
     */
    public function testBrokenPluginIsSkipped(): void
    {
        $this->assertFalse(PluginLoader::load(PluginRegistry::get('broken-json')));

        $this->assertFalse(PluginLoader::isLoaded('broken-json'));
        $this->assertArrayHasKey('broken-json', PluginLoader::getFailures());
    }

    /**
     * @testdox loadEnabled() loads the enabled plugins in dependency order and announces itself
     */
    public function testLoadEnabled(): void
    {
        $this->setEnabledInstallations(array(
            'dependent' => array('comId' => 1, 'version' => '1.0.0'),
            'hello' => array('comId' => 2, 'version' => '1.2.0')
        ));

        $announced = array();
        Hooks::addAction('plugins_loaded', function (array $plugins) use (&$announced) {
            $announced = array_keys($plugins);
        });

        PluginLoader::loadEnabled();

        $this->assertSame(array('hello', 'dependent'), $GLOBALS['pluginLoadOrder']);
        $this->assertSame(array('hello', 'dependent'), $announced);
    }

    /**
     * @testdox loadEnabled() does its work only once per request
     */
    public function testLoadEnabledRunsOnce(): void
    {
        $this->setEnabledInstallations(array('hello' => array('comId' => 2, 'version' => '1.2.0')));

        PluginLoader::loadEnabled();
        PluginLoader::loadEnabled();

        $this->assertSame(1, $GLOBALS['helloPluginEntryFileRuns']);
    }

    /**
     * @testdox The template directory of a loaded plugin is offered to the template engine
     */
    public function testTemplateDirectories(): void
    {
        PluginLoader::load(PluginRegistry::get('hello'));

        $this->assertSame(
            array(self::fixturePath('hello') . '/' . Plugin::DIR_TEMPLATES),
            PluginLoader::getTemplateDirectories()
        );
    }

    /**
     * @testdox A page of an enabled plugin may be requested directly
     */
    public function testDirectPageRequestIsAllowed(): void
    {
        $this->setEnabledInstallations(array('hello' => array('comId' => 2, 'version' => '1.2.0')));
        $_SERVER['SCRIPT_FILENAME'] = self::fixturePath('hello') . '/modules/list.php';

        PluginLoader::loadEnabled();

        $this->assertTrue(PluginLoader::isLoaded('hello'));
    }

    /**
     * @testdox A page of a plugin that is not enabled here is refused
     */
    public function testDirectPageRequestOfDisabledPluginIsRefused(): void
    {
        $_SERVER['SCRIPT_FILENAME'] = self::fixturePath('hello') . '/modules/list.php';

        $this->expectExceptionMessage('SYS_NO_RIGHTS');
        PluginLoader::loadEnabled();
    }

    /**
     * @testdox Only a declared page is an entry point, the entry file itself is not
     * @dataProvider forbiddenEntryPoints
     */
    public function testOnlyPagesAreEntryPoints(string $relativePath): void
    {
        $this->setEnabledInstallations(array('hello' => array('comId' => 2, 'version' => '1.2.0')));
        $_SERVER['SCRIPT_FILENAME'] = self::fixturePath('hello') . $relativePath;

        $this->expectExceptionMessage('SYS_INVALID_PAGE_VIEW');
        PluginLoader::loadEnabled();
    }

    /**
     * @return array<string,array<int,string>>
     */
    public static function forbiddenEntryPoints(): array
    {
        return array(
            'the entry file' => array('/plugin.php'),
            'a class' => array('/src/Greeter.php'),
            'a file that is not a page' => array('/modules/notes.txt')
        );
    }

    /**
     * @testdox A script of a directory without a manifest, an old-style plugin, may be requested directly
     */
    public function testDirectRequestOfOldStylePluginIsAllowed(): void
    {
        $root = sys_get_temp_dir() . '/adm_legacy_plugins_' . uniqid();
        mkdir($root . '/oldstyle', 0777, true);
        file_put_contents($root . '/oldstyle/list.php', '<?php');

        try {
            PluginRegistry::setPluginsPath($root);
            $_SERVER['SCRIPT_FILENAME'] = $root . '/oldstyle/list.php';

            PluginLoader::loadEnabled();

            $this->assertFalse(PluginLoader::isLoaded('oldstyle'));
        } finally {
            unlink($root . '/oldstyle/list.php');
            rmdir($root . '/oldstyle');
            rmdir($root);
        }
    }

    /**
     * @testdox A script of a directory whose manifest is broken is still refused
     */
    public function testDirectRequestOfBrokenPluginIsRefused(): void
    {
        $_SERVER['SCRIPT_FILENAME'] = self::fixturePath('broken-json') . '/plugin.php';

        $this->expectExceptionMessage('SYS_NO_RIGHTS');
        PluginLoader::loadEnabled();
    }

    /**
     * @testdox A request outside the plugins directory is not affected
     */
    public function testRequestOutsideThePluginsDirectory(): void
    {
        $this->setEnabledInstallations(array('hello' => array('comId' => 2, 'version' => '1.2.0')));
        $_SERVER['SCRIPT_FILENAME'] = ADMIDIO_PATH . '/modules/announcements.php';

        PluginLoader::loadEnabled();

        $this->assertTrue(PluginLoader::isLoaded('hello'));
    }

    /**
     * @testdox The plugin autoloader stays inside the mapped directories
     */
    public function testAutoloaderDoesNotResolveForeignClasses(): void
    {
        PluginLoader::load(PluginRegistry::get('hello'));

        $this->assertFalse(class_exists('AdmidioPlugin\\Hello\\DoesNotExist'));
        $this->assertFalse(class_exists('AdmidioPlugin\\Elsewhere\\Greeter'));
    }
}
