<?php

namespace Admidio\Tests\Unit\CoreUpdater;

use Admidio\Tests\Support\AdmidioTestCase;
use AdmidioCoreUpdater as Updater;
use Symfony\Component\Process\Process;

/**
 * Exercise web entry points with a preauthenticated child-organization administrator.
 */
final class WebAccessTest extends AdmidioTestCase
{
    private string $root = '';

    /**
     * Stage the real entry points with an isolated application bootstrap and no database.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $repository = dirname(__DIR__, 3);
        require_once $repository . '/install/core-update/lib/bootstrap.php';
        $this->root = sys_get_temp_dir() . '/adm_web_access_' . uniqid();
        mkdir($this->root . '/system', 0777, true);
        mkdir($this->root . '/modules');
        mkdir($this->root . '/adm_my_files');

        copy($repository . '/modules/preferences.php', $this->root . '/modules/preferences.php');
        copy($repository . '/system/login_valid.php', $this->root . '/system/login_valid.php');
        symlink($repository . '/languages', $this->root . '/languages');

        file_put_contents($this->root . '/adm_my_files/config.php', '<?php $gDbType = "unavailable";');
        file_put_contents($this->root . '/system/common.php', '<?php $repository = '
            . var_export($repository, true) . ';' . PHP_EOL . <<<'BOOTSTRAP'
        require_once $repository . '/vendor/autoload.php';
        require_once $repository . '/system/bootstrap/function.php';

        $gCurrentOrganization = new class extends \Admidio\Organizations\Entity\Organization {
            /** Initialize the test organization without a database. */
            public function __construct() {}
            /** Report that the active organization is a child. */
            public function isChildOrganization(): bool { return true; }
        };
        $gCurrentUser = new class extends \Admidio\Users\Entity\User {
            /** Initialize the test administrator without a database. */
            public function __construct() {}
            /** Report that the authenticated user administers the active organization. */
            public function isAdministrator(): bool { return true; }
        };
        $gValidLogin = true;
        $gLogger = new \Psr\Log\NullLogger();
        $gL10n = new class {
            /**
             * Preserve the message key so the assertion is independent of locale.
             * @param string $key Requested translation key.
             */
            public function get(string $key): string { return $key; }
        };
        $purifierConfig = \HTMLPurifier_Config::createDefault();
        $purifierConfig->set('Cache.DefinitionImpl', null);
        $gHtmlPurifierFilter = new \HTMLPurifier($purifierConfig);
        BOOTSTRAP);
    }

    /**
     * Remove the temporary application tree.
     */
    protected function tearDown(): void
    {
        Updater\deleteDirectory($this->root);
        parent::tearDown();
    }

    /**
     * The child administrator reaches the same authorization refusal in each preferences mode.
     */
    public function testPreferencesActionsRequireTopLevelOrganization(): void
    {
        foreach (array('backup', 'backup_download', 'backup_delete', 'update_check') as $mode) {
            $process = new Process(array(PHP_BINARY, '-r', <<<'PHP_CODE'
                $_GET['mode'] = $argv[2];
                $_SERVER['REQUEST_METHOD'] = in_array($argv[2], array('backup', 'backup_delete', 'update_check'), true) ? 'POST' : 'GET';
                $_SERVER['SCRIPT_FILENAME'] = $argv[1];
                require $argv[1];
                PHP_CODE, $this->root . '/modules/preferences.php', $mode));
            $process->mustRun();

            $response = $mode === 'update_check'
                ? json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR)['message']
                : $process->getOutput();
            $this->assertSame('SYS_NO_RIGHTS', $response, $mode);
        }
    }

    /**
     * A child-organization session is told to switch organizations and starts no update.
     */
    public function testUpdaterRequiresTopLevelOrganization(): void
    {
        $process = new Process(array(PHP_BINARY, '-r', <<<'PHP_CODE'
            define('ADMIDIO_CORE_UPDATE_ROOT', $argv[1]);
            require $argv[2];
            PHP_CODE, $this->root, dirname(__DIR__, 3) . '/install/core-update/updater.php'));
        $process->mustRun();

        $this->assertStringContainsString('Switch to a top-level organization where you are an administrator', $process->getOutput());
        $this->assertFileDoesNotExist($this->root . '/adm_my_files/core-update/active.json');
    }
}
