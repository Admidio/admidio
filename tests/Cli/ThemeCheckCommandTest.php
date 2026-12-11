<?php
/**
 * The command theme:check, which compiles the templates of the custom themes the organizations use.
 * The check itself is covered by tests/Unit/UI/ThemeTemplateFallbackTest.php.
 */

namespace Admidio\Tests\Cli;

use Admidio\Infrastructure\Cli\CliApplication;
use Admidio\Infrastructure\Cli\CliTaskRegistry;
use Admidio\Infrastructure\Cli\CoreTasks;
use Admidio\Tests\Support\DatabaseTestCase;

class ThemeCheckCommandTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (CliTaskRegistry::get('user:show') === null) {
            CoreTasks::register();
        }
    }

    /**
     * @testdox theme:check is a command for administrators of the preferences
     */
    public function testCommandIsRegistered(): void
    {
        $task = CliTaskRegistry::get('theme:check');
        $this->assertNotNull($task);
        $this->assertSame('PREFERENCES', $task['component']);
        $this->assertTrue($task['actorRequired']);
    }

    /**
     * @testdox Without a custom theme theme:check finds nothing and succeeds
     */
    public function testNoCustomTheme(): void
    {
        $this->assertSame(CliApplication::EXIT_SUCCESS, CoreTasks::themeCheck(array(), array('format' => 'json-api')));
    }
}
