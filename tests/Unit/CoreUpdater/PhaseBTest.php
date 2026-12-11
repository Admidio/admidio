<?php
/**
 * Phase B from the verified package to installed and verified files
 * (install/core-update/lib/phase-b.php). The release, its signed update.txt and the installation
 * are made by the test in a temporary directory; phase A is represented by the workspace it leaves.
 */

namespace Admidio\Tests\Unit\CoreUpdater;

use Admidio\Tests\Support\AdmidioTestCase;
use AdmidioCoreUpdater as U;
use AdmidioCoreUpdater\UpdaterException;
use ZipArchive;

final class PhaseBTest extends AdmidioTestCase
{
    use PreparedUpdate;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::loadUpdater();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->createInstallation();
    }

    protected function tearDown(): void
    {
        $this->removeInstallation();

        parent::tearDown();
    }

    public static function databaseServerVersions(): array
    {
        return array(
            'MySQL' => array('8.0.40', 'mysql'),
            'MariaDB' => array('5.5.5-10.11.6-MariaDB', 'mariadb')
        );
    }

    /** @dataProvider databaseServerVersions */
    public function testStatisticsPreviewIsRetainedAcrossRequests(string $serverVersion, string $expectedType): void
    {
        [$ctx, $id] = $this->prepared();
        $ctx['config']['dbType'] = 'mysql';
        $ctx['pdo'] = new class($serverVersion) extends \PDO {
            public function __construct(private string $serverVersion)
            {
                parent::__construct('sqlite::memory:');
            }

            public function getAttribute(int $attribute): mixed
            {
                return $attribute === \PDO::ATTR_SERVER_VERSION ? $this->serverVersion : parent::getAttribute($attribute);
            }
        };
        $ctx['pdo']->exec('CREATE TABLE adm_organizations (org_id INTEGER)');
        $ctx['pdo']->exec('INSERT INTO adm_organizations VALUES (1)');
        $ctx['pdo']->exec('CREATE TABLE adm_preferences (prf_org_id INTEGER, prf_name TEXT, prf_value TEXT)');
        $ctx['pdo']->exec('CREATE TABLE adm_components (com_id INTEGER, com_type TEXT, com_name_intern TEXT)');
        $ctx['pdo']->exec("INSERT INTO adm_components VALUES (1, 'PLUGIN', 'enabled-plugin'), (2, 'PLUGIN', 'disabled')");
        $ctx['pdo']->exec("INSERT INTO adm_preferences VALUES (2, 'plugin_enabled_plugin_enabled', '1'), (2, 'plugin_uninstalled_enabled', '1')");
        // Legacy organization consent must not hide the checkbox for the new global setting.
        $ctx['pdo']->exec("INSERT INTO adm_preferences VALUES (1, 'system_statistics_enabled', '1')");
        $identity = '12345678-1234-4234-8234-123456789abc';
        $ctx['pdo']->exec("INSERT INTO adm_preferences VALUES (NULL, 'system_tenant_id', '" . $identity . "')");
        foreach (array('enabled-plugin', 'disabled', 'uninstalled') as $plugin) {
            mkdir($this->root . '/plugins/' . $plugin, 0777, true);
            file_put_contents($this->root . '/plugins/' . $plugin . '/plugin.json', '{"version":"1.2.3"}');
        }

        U\updateState($this->root, $id, static function (array $state): array {
            unset($state['statisticsData']);
            $state['state'] = 'review';
            return $state;
        });
        $first = U\statisticsPreview($ctx, $id);
        self::assertSame(array('type' => $expectedType, 'version' => $serverVersion), $first['statisticsData']['database']);
        self::assertFalse($first['statisticsEnabled']);
        self::assertFalse($first['statisticsAlreadyEnabled']);
        self::assertSame($identity, $first['statisticsData']['id']);
        self::assertSame(array('enabled-plugin' => '1.2.3'), $first['statisticsData']['admidio']['plugins']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $first['statisticsData']['timestamp']);
        self::assertSame('5.1.0', $first['statisticsData']['admidio']['version']);
        self::assertSame('5.0.14', $first['statisticsData']['admidio']['previous_version']);
        self::assertMatchesRegularExpression('/^[a-f0-9-]{36}$/', $first['statisticsData']['id']);
        $ctx['pdo']->exec("INSERT INTO adm_preferences VALUES (NULL, 'system_statistics_enabled', '1')");
        self::assertSame($first['statisticsData'], U\statisticsPreview($ctx, $id)['statisticsData']);
        U\updateState($this->root, $id, static function (array $state): array {
            unset($state['statisticsData']);
            return $state;
        });
        self::assertTrue(U\statisticsPreview($ctx, $id)['statisticsAlreadyEnabled']);
        $ctx['pdo']->exec("DELETE FROM adm_preferences WHERE prf_org_id IS NULL");
        U\updateState($this->root, $id, static function (array $state): array {
            unset($state['statisticsData']);
            return $state;
        });
        $firstUpdate = U\statisticsPreview($ctx, $id);
        self::assertTrue($firstUpdate['statisticsEnabled']);
        self::assertFalse($firstUpdate['statisticsAlreadyEnabled']);
    }

    public static function statisticsChoices(): array
    {
        return array(
            'opt out from disabled' => array(false, false, false),
            'opt in from disabled' => array(true, false, true),
            'retain opt out' => array(null, false, false),
            'opt out from enabled' => array(false, true, false),
            'opt in from enabled' => array(true, true, true),
            'retain opt in' => array(null, true, true)
        );
    }

    /** @dataProvider statisticsChoices */
    public function testStatisticsChoiceSurvivesConfirmation(?bool $choice, bool $alreadyEnabled, bool $expected): void
    {
        [$ctx, $id] = $this->prepared();
        U\updateState($this->root, $id, static fn(array $state): array => array_merge($state,
            array('state' => 'review', 'planChecks' => array(), 'statisticsAlreadyEnabled' => $alreadyEnabled)));
        $state = U\phaseBConfirm($ctx, $id, 'own', $choice, false);
        self::assertFalse($state['saveStatisticsPreference']);
        self::assertSame($expected, $state['statisticsEnabled']);
        self::assertSame('12345678-1234-4234-8234-123456789abc', $state['statisticsData']['id']);
    }

    public function testExistingConsentRemainsEnabledWithoutCheckbox(): void
    {
        [$ctx, $id] = $this->prepared();
        U\updateState($this->root, $id, static fn(array $state): array => array_merge($state,
            array('state' => 'review', 'planChecks' => array(), 'statisticsAlreadyEnabled' => true)));
        self::assertTrue(U\phaseBConfirm($ctx, $id, 'own', null)['statisticsEnabled']);
    }

    /**
     * Run until the update needs a decision. After the extraction the page loads the updater of the
     * new release, the test goes on.
     * @param array<string,mixed> $context
     * @return array<string,mixed> The last answer.
     */
    private function runToDecision(array $context, string $updateId): array
    {
        for ($request = 0; $request < 50; $request++) {
            $result = U\runStep($context, $updateId);
            if ($result['status'] !== 'success' && $result['status'] !== 'prepared') {
                return $result;
            }
        }

        $this->fail('phase B did not reach a decision');
    }

    /**
     * @testdox The plan replaces changed files, creates new ones, removes what the release no longer has and leaves the rest
     */
    public function testPlan(): void
    {
        [$context, $updateId] = $this->prepared();

        $this->assertSame('review', $this->runToDecision($context, $updateId)['status']);

        $state = U\readState($this->root, $updateId);
        $this->assertSame(array('create' => 1, 'replace' => 3, 'delete' => 2, 'kept' => 5, 'unchanged' => 1, 'inventory' => false), $state['plan'],
            'the manifest of the release, which is installed as well, is not counted; without an inventory every replaced or removed file is kept');
        $this->assertFalse(U\checksHaveErrors($state['planChecks']));
        $this->assertSame($this->root . '/adm_my_files/backups', $state['backupsDirectory'], 'without a preference the default directory');

        $plan = U\readPlan(U\workspace($this->root, $updateId));
        $this->assertSame(array('system/bootstrap/bootstrap.php', 'index.php', 'install/core-update/index.php', 'src/New/Fresh.php', 'src/Old/Gone.php',
            'src/Unknown.php', 'install/update-manifest.json'), array_column($plan, 'path'),
            'system/bootstrap/ first, removals after, the manifest last; the updater is installed like every other file');
        $this->assertSame('OLD INDEX', $this->read('index.php'), 'nothing is changed before the confirmation');
        $this->assertFileDoesNotExist($this->root . '/adm_my_files/maintenance.json');
    }

    /**
     * @testdox The confirmed update installs and verifies the files in maintenance mode, ready for the database update
     */
    public function testInstall(): void
    {
        [$context, $updateId] = $this->prepared();
        $this->runToDecision($context, $updateId);

        U\phaseBConfirm($context, $updateId, 'own');
        $this->assertCount(1, U\readState($this->root, $updateId)['credentials'], 'the browser gets the updater cookie');
        $result = $this->runToDecision($context, $updateId);

        $this->assertSame('reload', $result['status'], $result['message']);
        $this->assertSame('files_installed', U\readState($this->root, $updateId)['state']);
        $this->assertSame('NEW INDEX', $this->read('index.php'));
        $this->assertSame('NEW BOOTSTRAP', $this->read('system/bootstrap/bootstrap.php'));
        $this->assertSame('NEW FILE', $this->read('src/New/Fresh.php'));
        $this->assertSame('NEW UPDATER', $this->read('install/core-update/index.php'));
        $this->assertFileDoesNotExist($this->root . '/src/Old/Gone.php');
        $this->assertDirectoryDoesNotExist($this->root . '/src/Old', 'a directory the removals emptied is removed');
        $this->assertDirectoryExists($this->root . '/src/Empty', 'a directory that was empty before stays');
        $this->assertFileDoesNotExist($this->root . '/src/Unknown.php', 'an unknown file in a managed directory is removed');
        $this->assertSame('MY NOTES', $this->read('my-notes.txt'), 'an unknown root file is never touched');
        $this->assertSame('MY LOGO', $this->read('custom_logo.png'));
        $this->assertFileDoesNotExist($this->root . '/adm_my_files/config_example.php', 'adm_my_files is never written');
        $this->assertSame('5.1.0', U\filesVersion($this->root), 'the manifest of the release is the inventory of the next update');

        $maintenance = json_decode($this->read('adm_my_files/maintenance.json'), true);
        $this->assertSame('core-update:' . $updateId, $maintenance['owner']);
        $this->assertSame(array('install/core-update/index.php', 'install/update.php'), $maintenance['allowedScripts']);
        $this->assertSame(array('schema', 'owner', 'startedAt', 'retryAfter', 'title', 'message', 'allowedScripts'), array_keys($maintenance),
            'the format of MaintenanceMode::enable()');

        $log = (string)file_get_contents(U\workspace($this->root, $updateId) . '/update.log');
        foreach (array('state prepared', 'state review {"create":1', 'confirmed by the administrator, database backup: own', 'state installing',
            'state archiving', 'state verifying', 'state files_installed') as $line) {
            $this->assertStringContainsString($line, $log);
        }
    }

    /**
     * @testdox The source archive of a developer channel adds and replaces files, removes nothing and leaves no inventory
     */
    public function testDeveloperPackage(): void
    {
        [$context, $updateId, $workspace] = $this->preparedDeveloper(array());

        $result = $this->runToDecision($context, $updateId);
        $this->assertSame('review', $result['status'], $result['message']);
        $plan = U\readPlan($workspace);
        $this->assertSame(array('composer.json', 'index.php', 'install/core-update/index.php', 'src/New/Fresh.php', 'install/update-manifest.json'),
            array_column($plan, 'path'));
        $this->assertSame('delete', $plan[4]['action'], 'the inventory of the installed release goes');

        U\phaseBConfirm($context, $updateId, 'own');
        $this->assertSame('reload', $this->runToDecision($context, $updateId)['status']);
        $this->assertSame('files_installed', U\readState($this->root, $updateId)['state']);
        $this->assertSame('DEV INDEX', $this->read('index.php'));
        $this->assertSame('NEW FILE', $this->read('src/New/Fresh.php'));
        $this->assertSame('REMOVED BY THE RELEASE', $this->read('src/Old/Gone.php'), 'nothing is removed');
        $this->assertSame('UNKNOWN', $this->read('src/Unknown.php'));
        $this->assertFileDoesNotExist($this->root . '/tests/DevTest.php', 'only what a release would contain is installed');
        $this->assertFileDoesNotExist($this->root . '/install/update-manifest.json');
        $this->assertNull(U\installedInventory($this->root), 'the next update keeps every file it replaces');
        $this->assertMatchesRegularExpression('#^files_[0-9_-]+_5\.0\.14_to_5\.1\.0-feature-x-ababab[a-f0-9]_[a-f0-9]{32}\.zip$#',
            (string)U\readState($this->root, $updateId)['keptArchive']);
    }

    /**
     * @testdox A version without the updater ends with its files, and its database is updated by hand
     */
    public function testDeveloperPackageWithoutUpdater(): void
    {
        [$context, $updateId] = $this->preparedDeveloper(array('withoutUpdater' => true));
        $this->runToDecision($context, $updateId);

        U\phaseBConfirm($context, $updateId, 'own');
        $this->assertSame('reload', $this->runToDecision($context, $updateId)['status']);

        $state = U\readState($this->root, $updateId);
        $this->assertSame('completed', $state['state']);
        $this->assertTrue($state['databaseManual']);
        $this->assertSame('DEV INDEX', $this->read('index.php'));
        $this->assertFileDoesNotExist($this->root . '/adm_my_files/maintenance.json', 'nobody else would switch it off');
        $this->assertSame('skipped', U\updateSteps($state)['database']);
    }

    /**
     * The workspace of a developer channel as phase A leaves it: a source archive of the branch
     * feature/x and the manifest the updater made for it. The installed release has an inventory,
     * which no longer fits after a developer install, and index.php was changed locally.
     * @param array<string,mixed> $fields More fields of the state.
     * @return array{0: array<string,mixed>, 1: string, 2: string} context, update ID and workspace
     */
    private function preparedDeveloper(array $fields): array
    {
        $this->write(array('install/update-manifest.json' => json_encode(array('version' => '5.0.14', 'files' => array(
            'index.php' => hash('sha256', 'ORIGINAL INDEX'), 'src/Same.php' => hash('sha256', 'SAME'), 'src/Old/Gone.php' => hash('sha256', 'REMOVED BY THE RELEASE'))))));

        $state = U\createUpdate($this->root, array('installedVersion' => '5.0.14'));
        $updateId = $state['updateId'];
        $workspace = U\workspace($this->root, $updateId);
        $zip = new ZipArchive();
        $zip->open($workspace . '/package.zip', ZipArchive::CREATE);
        foreach (array('index.php' => 'DEV INDEX', 'src/Same.php' => 'SAME', 'src/New/Fresh.php' => 'NEW FILE', 'install/core-update/index.php' => 'NEW UPDATER',
            'tests/DevTest.php' => 'A TEST', 'composer.json' => '{"archive": {"exclude": ["tests/*"]}}') as $path => $content) {
            $zip->addFromString('admidio-feature-x/' . $path, $content);
        }
        $zip->setArchiveComment(str_repeat('ab', 20));
        $zip->close();
        $package = U\openPackage($workspace . '/package.zip', U\MAX_EXTRACTED_SIZE);
        file_put_contents($workspace . '/update-manifest.json', json_encode(U\developerManifest($package, '5.1.0')));
        $package['zip']->close();
        mkdir($workspace . '/extracted');
        U\updateState($this->root, $updateId, static fn(array $s): array => array_merge($s, array('state' => 'extracting', 'cursor' => 0, 'cursorTotal' => 0, 'channel' => 'branch',
            'ref' => 'feature/x', 'commit' => str_repeat('ab', 20), 'packageSha256' => hash_file('sha256', $workspace . '/package.zip'),
            'targetVersion' => '5.1.0', 'targetVersionText' => '5.1.0 (feature/x ababab)') + $fields));
        $context = array('config' => U\loadConfig($this->root), 'pdo' => null, 'texts' => array('language' => 'en', 'texts' => array()),
            'updaterPath' => $this->root . '/install/core-update', 'http' => array(), 'chunkSize' => U\CHUNK_SIZE);

        return array($context, $updateId, $workspace);
    }

    /**
     * @testdox Restoring brings back every file and switches maintenance mode off
     */
    public function testRollback(): void
    {
        [$context, $updateId] = $this->prepared();
        $this->runToDecision($context, $updateId);
        U\phaseBConfirm($context, $updateId, 'own');
        $this->runToDecision($context, $updateId);

        U\phaseBRollback($context, $updateId);
        $result = $this->runToDecision($context, $updateId);

        $this->assertSame('rolled_back', $result['status'], $result['message']);
        $this->assertSame('OLD INDEX', $this->read('index.php'));
        $this->assertSame('OLD BOOTSTRAP', $this->read('system/bootstrap/bootstrap.php'));
        $this->assertSame('REMOVED BY THE RELEASE', $this->read('src/Old/Gone.php'));
        $this->assertSame('UNKNOWN', $this->read('src/Unknown.php'));
        $this->assertSame('OLD UPDATER', $this->read('install/core-update/index.php'), 'the installed updater comes back as well');
        $this->assertFileDoesNotExist($this->root . '/src/New/Fresh.php');
        $this->assertDirectoryDoesNotExist($this->root . '/src/New', 'a directory the update created is removed again');
        $this->assertFileDoesNotExist($this->root . '/install/update-manifest.json');
        $this->assertFileDoesNotExist($this->root . '/adm_my_files/maintenance.json');
        $this->assertNull(U\activeUpdateId($this->root));
        $this->assertCount(1, U\readState($this->root, $updateId)['credentials'], 'the browser still sees the result');

        U\phaseBRolledBack($context, $updateId);
        $this->assertSame(array(), U\readState($this->root, $updateId)['credentials'], 'then nobody can continue the update');
    }

    /**
     * @testdox A replaced file keeps its permissions, and restoring brings back those of every file
     */
    public function testPermissionsAreKept(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows knows no Unix permissions.');
        }

        chmod($this->root . '/index.php', 0640);
        chmod($this->root . '/src/Old/Gone.php', 0600);
        [$context, $updateId] = $this->prepared();
        $this->runToDecision($context, $updateId);
        U\phaseBConfirm($context, $updateId, 'own');
        $this->runToDecision($context, $updateId);
        clearstatcache();
        $this->assertSame(0640, fileperms($this->root . '/index.php') & 0777, 'the new file has the permissions of the one it replaced');

        U\phaseBRollback($context, $updateId);
        $this->runToDecision($context, $updateId);
        clearstatcache();
        $this->assertSame('OLD INDEX', $this->read('index.php'));
        $this->assertSame(0640, fileperms($this->root . '/index.php') & 0777);
        $this->assertSame(0600, fileperms($this->root . '/src/Old/Gone.php') & 0777);
    }

    /**
     * @testdox A step that was cut off continues at its cursor
     *
     * The browser works in pieces of a few seconds; the command line does a whole step at once,
     * so the cursor of a piece is set here.
     */
    public function testExtractionContinuesAtItsCursor(): void
    {
        [$context, $updateId] = $this->prepared();

        // The package lists index.php, bootstrap.php, Same.php, then Fresh.php: a piece did the first three.
        U\updateState($this->root, $updateId, static fn(array $s): array => array_merge($s, array('cursor' => 3)));
        U\runStep($context, $updateId);

        $workspace = U\workspace($this->root, $updateId);
        $this->assertSame('prepared', U\readState($this->root, $updateId)['state']);
        $this->assertFileExists($workspace . '/extracted/src/New/Fresh.php');
        $this->assertFileDoesNotExist($workspace . '/extracted/index.php', 'what the cursor has passed is not extracted again');
    }

    /**
     * @testdox The maintenance mode of the updater is the file that MaintenanceMode writes and the bootstrap reads
     *
     * The tests point FOLDER_DATA elsewhere, so the definitions of a real installation are read.
     */
    public function testMaintenanceFileIsTheOneOfAdmidio(): void
    {
        $root = dirname(__DIR__, 3);
        $this->assertMatchesRegularExpression("/^const FOLDER_DATA = '\\/adm_my_files';/m", (string)file_get_contents($root . '/system/bootstrap/constants.php'));
        $stateFile = (new \ReflectionClassConstant(\Admidio\Infrastructure\Utils\MaintenanceMode::class, 'STATE_FILE'))->getValue();
        $this->assertSame('/srv/admidio/adm_my_files/' . $stateFile, U\maintenanceFile('/srv/admidio'));
        $this->assertStringContainsString("ADMIDIO_PATH . FOLDER_DATA . '/" . $stateFile . "'", (string)file_get_contents($root . '/system/bootstrap/bootstrap.php'));
    }

    /**
     * @testdox The password of the backup comes from the command line, else from the preferences, never from config.php
     *
     * The preference needs the database, which this test does not have; DatabaseRestoreTest uses it.
     */
    public function testDumpPasswordOrder(): void
    {
        $context = array('config' => U\configFromValues($this->root, array('gCoreUpdateDumpPassword' => 'from-config')), 'pdo' => null);
        $this->assertSame('', U\dumpPassword($context));
        $this->assertSame('from-command-line', U\dumpPassword(array_merge($context, array('dumpPassword' => 'from-command-line'))));
    }

    /**
     * @testdox Restoring is refused once the database update has started
     */
    public function testNoRollbackAfterTheDatabaseStarted(): void
    {
        [$context, $updateId] = $this->prepared();
        $this->runToDecision($context, $updateId);
        U\phaseBConfirm($context, $updateId, 'own');
        $this->runToDecision($context, $updateId);
        U\updateState($this->root, $updateId, static fn(array $s): array => array_merge($s, array('state' => 'database_failed', 'databaseStarted' => true)));

        $this->expectExceptionMessage('SYS_CORE_UPDATE_REQUEST_INVALID');
        U\phaseBRollback($context, $updateId);
    }

    /**
     * @testdox Restoring is refused while a migration holds its lock, even before it has recorded its start
     */
    public function testNoRollbackWhileTheMigrationStarts(): void
    {
        [$context, $updateId] = $this->prepared();
        $this->runToDecision($context, $updateId);
        U\phaseBConfirm($context, $updateId, 'own');
        $this->runToDecision($context, $updateId);
        $this->assertSame('files_installed', U\readState($this->root, $updateId)['state']);

        $migration = U\lockDatabaseUpdate($this->root, $updateId);
        $this->assertNotNull($migration);
        try {
            U\phaseBRollback($context, $updateId);
            $this->fail('the rollback was accepted');
        } catch (UpdaterException $exception) {
            $this->assertSame('SYS_CORE_UPDATE_REQUEST_INVALID', $exception->getMessage());
        }
        $this->assertSame('files_installed', U\readState($this->root, $updateId)['state']);

        flock($migration, LOCK_UN);
        fclose($migration);
        $this->assertSame('rolling_back', U\phaseBRollback($context, $updateId)['state'], 'possible again once the lock has ended');
    }

    /**
     * @testdox An operation cut off halfway is undone and repeated
     */
    public function testResumeAfterAnInterruptedOperation(): void
    {
        [$context, $updateId] = $this->prepared();
        $this->runToDecision($context, $updateId);
        U\phaseBConfirm($context, $updateId, 'own');
        U\runStep($context, $updateId); // maintenance on
        $workspace = U\workspace($this->root, $updateId);

        // The request died after the journal entry of the first operation and half a copy.
        mkdir($workspace . '/backup/system/bootstrap', 0777, true);
        copy($this->root . '/system/bootstrap/bootstrap.php', $workspace . '/backup/system/bootstrap/bootstrap.php');
        U\appendJournal($workspace, array('index' => 0, 'phase' => 'prepared', 'action' => 'replace', 'path' => 'system/bootstrap/bootstrap.php',
            'mode' => null, 'directories' => array()));
        file_put_contents($this->root . '/system/bootstrap/bootstrap.php', 'HALF');
        file_put_contents($workspace . '/journal.jsonl', '{"index":1,"pha', FILE_APPEND);

        $result = $this->runToDecision($context, $updateId);

        $this->assertSame('reload', $result['status'], $result['message']);
        $this->assertSame('NEW BOOTSTRAP', $this->read('system/bootstrap/bootstrap.php'));
    }

    /**
     * @testdox A file that does not match the manifest ends the update before anything is changed
     */
    public function testDamagedPackage(): void
    {
        [$context, $updateId] = $this->prepared(array('src/New/Fresh.php' => 'MANIPULATED'));

        $result = $this->runToDecision($context, $updateId);

        $this->assertSame('failed', $result['status']);
        $this->assertSame('SYS_CORE_UPDATE_PACKAGE_INVALID', $result['message']);
        $this->assertNull(U\activeUpdateId($this->root));
        $this->assertDirectoryDoesNotExist(U\workspace($this->root, $updateId));
        $this->assertSame('OLD INDEX', $this->read('index.php'));
    }

    /**
     * @testdox An error while installing stops in rollback_required, from where the update continues
     */
    public function testErrorWhileInstalling(): void
    {
        [$context, $updateId] = $this->prepared();
        $this->runToDecision($context, $updateId);
        U\phaseBConfirm($context, $updateId, 'own');
        U\runStep($context, $updateId); // maintenance on
        $extracted = U\workspace($this->root, $updateId) . '/extracted/index.php';
        rename($extracted, $extracted . '.away');

        $result = $this->runToDecision($context, $updateId);
        $this->assertSame('error', $result['status']);
        $this->assertSame('rollback_required', $result['state']);
        $this->assertSame('SYS_CORE_UPDATE_FILE_FAILED', U\readState($this->root, $updateId)['lastError']);
        $this->assertFileExists($this->root . '/adm_my_files/maintenance.json', 'maintenance mode stays on');

        rename($extracted . '.away', $extracted);
        $this->assertSame('reload', $this->runToDecision($context, $updateId)['status'], 'continued after the cause was fixed');
        $this->assertSame('NEW INDEX', $this->read('index.php'));
        $this->assertSame('OLD INDEX', (string)file_get_contents(U\workspace($this->root, $updateId) . '/backup/index.php'),
            'the replaced file is in the rollback copy');
    }

    /**
     * @testdox A failed backup of the database goes back to the review, without maintenance mode
     */
    public function testFailedBackupGoesBackToTheReview(): void
    {
        [$context, $updateId] = $this->prepared();
        $this->runToDecision($context, $updateId);
        U\phaseBConfirm($context, $updateId, 'own');
        // The updater is to back up the database, which this installation does not have.
        U\updateState($this->root, $updateId, static fn(array $s): array => array_merge($s, array('backup' => 'dump', 'dumpMethod' => 'mysql')));
        U\runStep($context, $updateId); // maintenance on
        $this->assertSame('dumping', U\readState($this->root, $updateId)['state']);

        $result = U\runStep($context, $updateId);
        $this->assertSame('error', $result['status']);
        $this->assertSame('review', $result['state']);
        $this->assertSame('SYS_CORE_UPDATE_DUMP_FAILED', U\readState($this->root, $updateId)['lastError']);
        $this->assertFileDoesNotExist($this->root . '/adm_my_files/maintenance.json', 'maintenance mode is off again');
        $this->assertDirectoryDoesNotExist(U\workspace($this->root, $updateId) . '/dump');
        $this->assertSame('OLD INDEX', $this->read('index.php'), 'no file was changed');
    }

    /**
     * @testdox An error before maintenance mode is on leaves the update ready, to be tried again or cancelled
     */
    public function testErrorBeforeMaintenanceModeKeepsTheUpdateReady(): void
    {
        [$context, $updateId] = $this->prepared();
        $this->runToDecision($context, $updateId);
        U\phaseBConfirm($context, $updateId, 'own');
        file_put_contents($this->root . '/adm_my_files/maintenance.json', json_encode(array('owner' => 'someone else')));

        $result = U\runStep($context, $updateId);
        $this->assertSame('error', $result['status']);
        $this->assertSame('ready', $result['state']);
        $this->assertSame('SYS_CORE_UPDATE_MAINTENANCE_OTHER', $result['message']);
        U\cancelUpdate($context, $updateId);
        $this->assertNull(U\activeUpdateId($this->root), 'nothing was changed, so it can still be cancelled');
    }

    /**
     * @testdox A file changed in the workspace after its extraction is found by the verification, and the previous files come back
     */
    public function testChangedWorkspaceFileIsFoundByTheVerification(): void
    {
        [$context, $updateId] = $this->prepared();
        $this->runToDecision($context, $updateId);
        U\phaseBConfirm($context, $updateId, 'own');
        U\runStep($context, $updateId); // maintenance on
        file_put_contents(U\workspace($this->root, $updateId) . '/extracted/index.php', 'BROKEN');

        $result = $this->runToDecision($context, $updateId);
        $this->assertSame('rollback_required', $result['state']);
        $this->assertSame('SYS_CORE_UPDATE_VERIFY_FAILED', U\readState($this->root, $updateId)['lastError']);

        U\phaseBRollback($context, $updateId);
        $this->assertSame('rolled_back', $this->runToDecision($context, $updateId)['status']);
        $this->assertSame('OLD INDEX', $this->read('index.php'));
        $this->assertSame('REMOVED BY THE RELEASE', $this->read('src/Old/Gone.php'));
        $this->assertSame('UNKNOWN', $this->read('src/Unknown.php'));
        $this->assertFileDoesNotExist($this->root . '/src/New/Fresh.php');
    }

    /**
     * @testdox An operation cut off after its file was moved into place is recognised as complete
     *
     * The file of the package is moved, not copied, so it is no longer in the workspace to repeat
     * the operation with.
     */
    public function testResumeAfterAMovedFile(): void
    {
        [$context, $updateId] = $this->prepared();
        $this->runToDecision($context, $updateId);
        U\phaseBConfirm($context, $updateId, 'own');
        U\runStep($context, $updateId); // maintenance on
        $workspace = U\workspace($this->root, $updateId);

        // The request died after both moves of the first operation, before its journal entry "done".
        mkdir($workspace . '/backup/system/bootstrap', 0777, true);
        rename($this->root . '/system/bootstrap/bootstrap.php', $workspace . '/backup/system/bootstrap/bootstrap.php');
        rename($workspace . '/extracted/system/bootstrap/bootstrap.php', $this->root . '/system/bootstrap/bootstrap.php');
        U\appendJournal($workspace, array('index' => 0, 'phase' => 'prepared', 'action' => 'replace', 'path' => 'system/bootstrap/bootstrap.php',
            'mode' => null, 'directories' => array()));

        $this->assertSame('reload', $this->runToDecision($context, $updateId)['status']);
        $this->assertSame('NEW BOOTSTRAP', $this->read('system/bootstrap/bootstrap.php'));

        // A rollback restores the file from its rollback copy.
        U\phaseBRollback($context, $updateId);
        $this->runToDecision($context, $updateId);
        $this->assertSame('OLD BOOTSTRAP', $this->read('system/bootstrap/bootstrap.php'));
    }

    /**
     * @testdox A file that can be neither renamed nor copied into place stays where it was
     *
     * The copy for a workspace on another file system cannot be brought about here; a directory as
     * target makes the rename and the copy fail.
     */
    public function testFailedMoveKeepsTheFile(): void
    {
        $this->write(array('source.txt' => 'CONTENT'));
        mkdir($this->root . '/occupied');
        try {
            U\moveFile($this->root . '/source.txt', $this->root . '/occupied', 'failed', 'occupied');
            $this->fail('a directory was replaced');
        } catch (UpdaterException $exception) {
            $this->assertSame('SYS_CORE_UPDATE_FILE_FAILED', $exception->getMessage());
        }
        $this->assertSame('CONTENT', $this->read('source.txt'), 'the original stays when the copy fails');

        U\moveFile($this->root . '/source.txt', $this->root . '/target.txt', 'failed', 'target.txt');
        $this->assertSame('CONTENT', $this->read('target.txt'));
        $this->assertFileDoesNotExist($this->root . '/source.txt');
    }

    /**
     * @testdox A plan with an error cannot be confirmed, and cancelling removes the workspace
     */
    public function testReviewAndCancel(): void
    {
        [$context, $updateId] = $this->prepared();
        $this->runToDecision($context, $updateId);
        U\updateState($this->root, $updateId, static function (array $s): array {
            $s['planChecks'][] = array('check' => 'D3', 'status' => 'error', 'text' => 'SYS_CORE_UPDATE_CHECK_SPACE_MISSING', 'params' => array());

            return $s;
        });

        try {
            U\phaseBConfirm($context, $updateId, 'own');
            $this->fail('a plan with an error was confirmed');
        } catch (UpdaterException $exception) {
            $this->assertSame('SYS_CORE_UPDATE_REQUEST_INVALID', $exception->getMessage());
        }

        U\cancelUpdate($context, $updateId);
        $this->assertNull(U\activeUpdateId($this->root));
        $this->assertDirectoryDoesNotExist(U\workspace($this->root, $updateId));
        $this->assertSame('OLD UPDATER', $this->read('install/core-update/index.php'), 'the installed updater is untouched');
    }

    /**
     * @testdox After install/update.php completed the update, the workspace is removed
     */
    public function testFinish(): void
    {
        [$context, $updateId] = $this->prepared();
        $this->runToDecision($context, $updateId);
        U\phaseBConfirm($context, $updateId, 'own');
        $this->runToDecision($context, $updateId);
        U\updateState($this->root, $updateId, static fn(array $s): array => array_merge($s, array('state' => 'completed')));

        U\phaseBFinish($context, $updateId);

        $this->assertDirectoryDoesNotExist(U\workspace($this->root, $updateId));
        $this->assertNull(U\activeUpdateId($this->root));
        $logs = glob($this->root . '/adm_my_files/logs/core-update_*_5.0.14_to_5.1.0.log');
        $this->assertCount(1, $logs, 'update.log is kept with the logs of Admidio');
        $this->assertStringContainsString('completed, workspace removed', (string)file_get_contents($logs[0]));
    }

    /**
     * @testdox With an inventory only changed and unknown files go into the kept-files archive
     */
    public function testKeptFilesArchive(): void
    {
        // The manifest of the installed 5.0.14: index.php and Gone.php are original, bootstrap.php
        // was changed afterwards, Unknown.php was never part of the release.
        $this->write(array('install/update-manifest.json' => json_encode(array('version' => '5.0.14', 'files' => array(
            'index.php' => hash('sha256', 'OLD INDEX'),
            'system/bootstrap/bootstrap.php' => hash('sha256', 'ORIGINAL BOOTSTRAP'),
            'src/Old/Gone.php' => hash('sha256', 'REMOVED BY THE RELEASE'),
            'src/Same.php' => hash('sha256', 'SAME'),
            'install/core-update/index.php' => hash('sha256', 'OLD UPDATER')
        )))));
        [$context, $updateId] = $this->prepared();
        $this->runToDecision($context, $updateId);

        $state = U\readState($this->root, $updateId);
        $this->assertSame(2, $state['plan']['kept']);
        $this->assertTrue($state['plan']['inventory']);
        $keep = array_column(U\readPlan(U\workspace($this->root, $updateId)), 'keep', 'path');
        $this->assertSame(array('system/bootstrap/bootstrap.php' => 'modified', 'src/Unknown.php' => 'unknown'), $keep);

        U\phaseBConfirm($context, $updateId, 'own');
        $this->assertSame('reload', $this->runToDecision($context, $updateId)['status']);

        $archive = U\updateBackupFile($this->root, U\readState($this->root, $updateId), U\readState($this->root, $updateId)['keptArchive']);
        $this->assertMatchesRegularExpression('#/adm_my_files/backups/files_\d{4}-\d{2}-\d{2}_\d{6}_5\.0\.14_to_5\.1\.0_[a-f0-9]{32}\.zip$#', $archive);
        $zip = new ZipArchive();
        $zip->open($archive);
        $this->assertSame('OLD BOOTSTRAP', $zip->getFromName('system/bootstrap/bootstrap.php'), 'the file as it was before the update');
        $this->assertSame('UNKNOWN', $zip->getFromName('src/Unknown.php'));
        $this->assertFalse($zip->getFromName('index.php'), 'an original file is not kept');
        $meta = json_decode((string)$zip->getFromName('meta.json'), true);
        $zip->close();
        $this->assertSame('5.0.14', $meta['installedVersion']);
        $this->assertContains(array('path' => 'src/Unknown.php', 'reason' => 'unknown', 'action' => 'removed'), $meta['files']);

        U\phaseBRollback($context, $updateId);
        $this->runToDecision($context, $updateId);
        $this->assertFileDoesNotExist($archive, 'after a rollback the files are back, the archive is not needed');
    }

    /**
     * @testdox A directory of the backups that cannot be written stops the update at the review (D5)
     */
    public function testUnwritableBackupsDirectory(): void
    {
        $this->write(array('adm_my_files/backups' => 'A FILE, NOT A DIRECTORY'));
        [$context, $updateId] = $this->prepared();
        $this->runToDecision($context, $updateId);

        $checks = array_column(U\readState($this->root, $updateId)['planChecks'], null, 'check');
        $this->assertSame('error', $checks['D5']['status']);
        $this->assertSame(array('adm_my_files/backups'), $checks['D5']['params'], 'shown relative to the installation');
        $this->expectException(UpdaterException::class);
        U\phaseBConfirm($context, $updateId, 'own');
    }

    /**
     * @testdox The review warns about templates of an own theme whose standard template the update changes, adds or removes (D6)
     */
    public function testChangedThemeTemplatesAreReported(): void
    {
        $this->write(array(
            'themes/simple/templates/index.tpl' => 'INDEX',
            'themes/simple/templates/system/overview.tpl' => 'OLD OVERVIEW',
            'themes/simple/templates/old.tpl' => 'OLD PART',
            'themes/club/templates/index.tpl' => 'CLUB INDEX',
            'themes/club/templates/system/overview.tpl' => 'CLUB OVERVIEW',
            'themes/club/templates/old.tpl' => 'CLUB OLD PART',
            'themes/club/templates/new.tpl' => 'CLUB NEW PART',
            'themes/club/templates/club-banner.tpl' => 'OWN PART',
            'themes/club/css/club.css' => 'body { color: red; }'
        ));
        [$context, $updateId] = $this->prepared(array(), array(
            'themes/simple/templates/index.tpl' => 'INDEX',
            'themes/simple/templates/system/overview.tpl' => 'NEW OVERVIEW',
            'themes/simple/templates/new.tpl' => 'NEW PART'
        ));
        $this->assertSame('review', $this->runToDecision($context, $updateId)['status']);

        $checks = array_column(U\readState($this->root, $updateId)['planChecks'], null, 'check');
        $this->assertSame('warning', $checks['D6']['status'], 'a warning, the update can go on');
        $this->assertSame(array('themes/club/templates/new.tpl', 'themes/club/templates/old.tpl', 'themes/club/templates/system/overview.tpl'),
            $checks['D6']['items'], 'changed, added and removed standard templates; not the unchanged one, not the theme\'s own part');
        $this->assertSame('CLUB OVERVIEW', $this->read('themes/club/templates/system/overview.tpl'), 'the theme is not touched');
    }

    /**
     * @testdox Without an own theme, or when the release has no standard theme, the review shows no D6
     */
    public function testNoThemeTemplateWarningWithoutOwnTheme(): void
    {
        $this->write(array('themes/simple/templates/index.tpl' => 'OLD INDEX'));
        [$context, $updateId] = $this->prepared(array(), array('themes/simple/templates/index.tpl' => 'NEW INDEX'));
        $this->runToDecision($context, $updateId);
        $this->assertNotContains('D6', array_column(U\readState($this->root, $updateId)['planChecks'], 'check'));

        $this->assertSame(array(), U\changedThemeOverrides($this->root, array('files' => array()), array()),
            'a package without the standard theme says nothing about its templates');
    }

    /**
     * @testdox The backups of an update go to the directory its plan recorded
     */
    public function testBackupsGoToTheRecordedDirectory(): void
    {
        $this->write(array('install/update-manifest.json' => json_encode(array('version' => '5.0.14', 'files' => array(
            'index.php' => hash('sha256', 'OLD INDEX')
        )))));
        [$context, $updateId] = $this->prepared();
        $this->runToDecision($context, $updateId);
        $directory = $this->root . '/elsewhere/backups';
        mkdir($directory, 0777, true);
        U\updateState($this->root, $updateId, static fn(array $state): array => array_merge($state, array('backupsDirectory' => $directory)));

        U\phaseBConfirm($context, $updateId, 'own');
        $this->assertSame('reload', $this->runToDecision($context, $updateId)['status']);

        $state = U\readState($this->root, $updateId);
        $this->assertFileExists($directory . '/' . $state['keptArchive']);
        $this->assertSame('elsewhere/backups/' . $state['keptArchive'], U\updateBackupDisplayPath($this->root, $state, $state['keptArchive']));
        $this->assertSame(array(), glob($this->root . '/adm_my_files/backups/*.zip'));
    }

    /**
     * @testdox A backup by the updater can only be chosen where the database can be backed up
     */
    public function testBackupChoice(): void
    {
        [$context, $updateId] = $this->prepared();
        $this->runToDecision($context, $updateId);
        $this->assertSame('', U\readState($this->root, $updateId)['dumpMethod'], 'no mysqldump-php in the test installation');

        foreach (array('dump', '', 'later') as $choice) {
            try {
                U\phaseBConfirm($context, $updateId, $choice);
                $this->fail('accepted: ' . $choice);
            } catch (UpdaterException $exception) {
                $this->assertSame('SYS_CORE_UPDATE_REQUEST_INVALID', $exception->getMessage(), $choice);
            }
        }

        $this->assertSame('own', U\phaseBConfirm($context, $updateId, 'own')['backup']);
        U\runStep($context, $updateId);
        $this->assertSame('installing', U\readState($this->root, $updateId)['state'], 'without a backup by the updater no dumping state');
    }

    /**
     * @testdox After a failed database update the files come back once the administrator restored the database
     *
     * Without a backup of the updater the database cannot be restored by it, and the old files on a
     * half-migrated database would not work, so the administrator confirms an own restore first.
     */
    public function testRestoreWithOwnBackup(): void
    {
        [$context, $updateId] = $this->prepared();
        $this->runToDecision($context, $updateId);
        U\phaseBConfirm($context, $updateId, 'own');
        $this->runToDecision($context, $updateId);
        // The database update of the release moved what its manifest names in migrationPaths.
        U\deleteDirectory($this->root . '/old_plugins');
        U\updateState($this->root, $updateId, static fn(array $s): array => array_merge($s, array('state' => 'database_failed', 'databaseStarted' => true)));

        $this->assertSame('', U\restoreMethod($context, U\readState($this->root, $updateId)));
        try {
            U\phaseBRestore($context, $updateId, false);
            $this->fail('the files were restored without a restored database');
        } catch (UpdaterException $exception) {
            $this->assertSame('SYS_CORE_UPDATE_REQUEST_INVALID', $exception->getMessage());
        }

        $this->assertSame('rolling_back', U\phaseBRestore($context, $updateId, true)['state']);
        $result = $this->runToDecision($context, $updateId);

        $this->assertSame('rolled_back', $result['status']);
        $this->assertSame('SYS_CORE_UPDATE_VERSION_RESTORED', $result['message']);
        $this->assertSame('OLD INDEX', $this->read('index.php'));
        $this->assertSame('REMOVED BY THE RELEASE', $this->read('src/Old/Gone.php'));
        $this->assertSame('OLD PLUGIN', $this->read('old_plugins/birthday/index.php'), 'what the database update moved comes back');
        $this->assertFileDoesNotExist($this->root . '/adm_my_files/maintenance.json');
        $this->assertNull(U\activeUpdateId($this->root));
    }

    /**
     * @testdox The code of Admidio 4.x is removed and kept in the archive, themes of an own stay, and a rollback brings it all back
     */
    public function testLegacyCodeIsRemoved(): void
    {
        $this->write(array(
            'adm_program/system/bootstrap/constants.php' => '<?php // 4.x',
            'adm_program/modules/contacts/contacts.php' => 'OLD CONTACTS',
            'adm_program/index.php' => 'OLD START',
            'adm_themes/index.html' => '',
            'adm_themes/simple/theme.css' => 'OLD STANDARD THEME',
            'adm_themes/club/theme.css' => 'MY THEME'
        ));
        [$context, $updateId] = $this->prepared();

        $this->assertSame('review', $this->runToDecision($context, $updateId)['status']);
        $deleted = array_column(array_filter(U\readPlan(U\workspace($this->root, $updateId)), static fn(array $operation): bool => $operation['action'] === 'delete'), 'path');
        foreach (array('adm_program/system/bootstrap/constants.php', 'adm_program/modules/contacts/contacts.php', 'adm_program/index.php',
            'adm_themes/simple/theme.css', 'adm_themes/index.html') as $path) {
            $this->assertContains($path, $deleted, $path);
        }
        $this->assertNotContains('adm_themes/club/theme.css', $deleted, 'a theme of an own is not touched');

        U\phaseBConfirm($context, $updateId, 'own');
        $this->assertSame('reload', $this->runToDecision($context, $updateId)['status']);

        $this->assertDirectoryDoesNotExist($this->root . '/adm_program', 'the old code and its folders are gone');
        $this->assertDirectoryDoesNotExist($this->root . '/adm_themes/simple');
        $this->assertSame('MY THEME', $this->read('adm_themes/club/theme.css'));
        $this->assertSame('NEW INDEX', $this->read('index.php'));

        $archive = new ZipArchive();
        $archive->open(U\updateBackupFile($this->root, U\readState($this->root, $updateId), U\readState($this->root, $updateId)['keptArchive']));
        $this->assertSame('OLD CONTACTS', $archive->getFromName('adm_program/modules/contacts/contacts.php'));
        $this->assertSame('OLD STANDARD THEME', $archive->getFromName('adm_themes/simple/theme.css'));
        $archive->close();

        U\phaseBRollback($context, $updateId);
        $this->assertSame('rolled_back', $this->runToDecision($context, $updateId)['status']);
        $this->assertSame('OLD CONTACTS', $this->read('adm_program/modules/contacts/contacts.php'));
        $this->assertSame('OLD STANDARD THEME', $this->read('adm_themes/simple/theme.css'));
        $this->assertSame('MY THEME', $this->read('adm_themes/club/theme.css'));
    }

    /**
     * @testdox A folder that is called adm_program but does not hold the code of Admidio 4.x is not touched
     */
    public function testOtherFolderNamedLikeTheOldCodeStays(): void
    {
        $this->write(array('adm_program/my-script.php' => 'MINE', 'adm_themes/simple/theme.css' => 'MINE TOO'));
        [$context, $updateId] = $this->prepared();

        $this->runToDecision($context, $updateId);
        U\phaseBConfirm($context, $updateId, 'own');
        $this->assertSame('reload', $this->runToDecision($context, $updateId)['status']);

        $this->assertSame('MINE', $this->read('adm_program/my-script.php'));
        $this->assertSame('MINE TOO', $this->read('adm_themes/simple/theme.css'));
    }

    /**
     * @testdox Restoring can be followed by a new update, which then looks for a corrected release
     *
     * The page starts the new update once the previous version is back; here it is created as the
     * page does.
     */
    public function testRestoreThenUpdate(): void
    {
        [$context, $updateId] = $this->prepared();
        $this->runToDecision($context, $updateId);
        U\phaseBConfirm($context, $updateId, 'own');
        $this->runToDecision($context, $updateId);
        U\updateState($this->root, $updateId, static fn(array $s): array => array_merge($s, array('state' => 'database_failed', 'databaseStarted' => true)));

        $this->assertTrue(U\phaseBRestore($context, $updateId, true, true)['updateAfterRestore']);
        $this->assertSame('rolled_back', $this->runToDecision($context, $updateId)['status']);
        $this->assertTrue(U\readState($this->root, $updateId)['updateAfterRestore'], 'the page knows to start a new update');
        $this->assertStringContainsString('then the files, then a new update', (string)file_get_contents(U\workspace($this->root, $updateId) . '/update.log'));

        U\phaseBRolledBack($context, $updateId);
        $next = U\createUpdate($this->root, array('installedVersion' => '5.0.14', 'afterRestore' => true));
        $this->assertSame($next['updateId'], U\activeUpdateId($this->root), 'nothing of the restored update stands in the way');
        $this->assertSame('new', $next['state']);
    }
}
