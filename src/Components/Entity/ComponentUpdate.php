<?php
namespace Admidio\Components\Entity;

use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Plugins\PluginRegistry;
use Admidio\InstallationUpdate\Service\UpdateStepsCode;
use Admidio\Infrastructure\Database;
use SimpleXMLElement;
use Throwable;
use UnexpectedValueException;

/**
 * @brief Manage the update of a component from the actual version to the target version
 *
 * The class is an extension to the component class and will handle the update of a
 * component. It will read the database version from the component and set this as
 * source version. Then you should set the target version. The class will then search
 * for specific update xml files in special directories. For the system this should be
 * **install/db_scripts** and for plugins there should be an installed folder within the
 * plugin directory. The XML files should have the prefix update and then the main und subversion
 * within their filename e.g. **update_3_0.xml**.
 *
 * **Code example**
 * ```
 * // update the system module to the actual filesystem version
 * $componentUpdateHandle = new ComponentUpdate($gDb);
 * $componentUpdateHandle->readDataByColumns(array('com_type' => 'SYSTEM', 'com_name_intern' => 'CORE'));
 * $componentUpdateHandle->update(ADMIDIO_VERSION);
 * ```
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class ComponentUpdate extends Component
{
    public const UPDATE_STEP_STOP = 'stop';

    /**
     * Gets the version parts of a version string
     * @param string $versionString A version string
     * @return array<int,int> Returns an array with the version parts, at least major and minor.
     *                        A missing component counts as 0, so "1" is read as 1.0.
     */
    private static function getVersionArrayFromVersion(string $versionString): array
    {
        // A prerelease suffix does not belong to the migration files.
        $versionArray = array_map('intval', explode('.', explode('-', $versionString)[0]));

        return $versionArray + array(0, 0);
    }

    /**
     * Will open an XML file of a specific version that contains all the update steps that
     * must be passed to successfully update Admidio to this version
     * @param int $mainVersion Contains a string with the main version number e.g. 2 or 3 from 2.x or 3.x.
     * @param int $minorVersion Contains a string with the main version number e.g. 1 or 2 from x.1 or x.2.
     * @return SimpleXMLElement
     * @throws UnexpectedValueException|Exception
     */
    private function getXmlObject(int $mainVersion, int $minorVersion): SimpleXMLElement
    {
        global $gLogger;

        // update of Admidio core has another path for the xml files as plugins
        if ($this->getValue('com_type') === 'SYSTEM') {
            $updateFile = ADMIDIO_PATH . FOLDER_INSTALLATION . '/db_scripts/update_'.$mainVersion.'_'.$minorVersion.'.xml';

            if (is_file($updateFile)) {
                try {
                    return new SimpleXMLElement($updateFile, 0, true);
                } catch (\Exception $e) {
                    throw new Exception($e->getMessage());
                }
            }

            $message = 'XML-Update file not found!';
            $gLogger->warning($message, array('filePath' => $updateFile));

            throw new UnexpectedValueException($message);
        } elseif ($this->getValue('com_type') === 'PLUGIN') {
            $updateFile = PluginRegistry::getPluginsPath() . '/' . $this->getValue('com_name_intern')
                . '/db_scripts/update_'.$mainVersion.'_'.$minorVersion.'.xml';

            if (is_file($updateFile)) {
                try {
                    return new SimpleXMLElement($updateFile, 0, true);
                } catch (\Exception $e) {
                    throw new Exception($e->getMessage());
                }
            }

            $message = 'XML-Update file not found!';
            $gLogger->warning($message, array('filePath' => $updateFile));

            throw new UnexpectedValueException($message);
        }

        throw new UnexpectedValueException('No System or Plugin update!');
    }

    /**
     * Goes step by step through the update xml file of the current database version and search for the maximum step.
     * If the last step is found than the id of this step will be returned.
     * @return int Return the number of the last update step that was found in xml file of the current version.
     * @throws Exception
     */
    public function getMaxUpdateStep(): int
    {
        $maxUpdateStep = 0;
        $currentVersionArray = self::getVersionArrayFromVersion($this->getValue('com_version'));

        // Every version is looked up, plugins start at 0.x or 1.x. A version without an update
        // file has no steps.
        try {
            // open xml file for this version
            $xmlObject = $this->getXmlObject($currentVersionArray[0], $currentVersionArray[1]);
        } catch (UnexpectedValueException $exception) {
            return 0;
        } catch (Exception $exception) {
            throw new Exception($exception->getMessage());
        }

        // go step by step through the SQL statements until the last one is found
        foreach ($xmlObject->children() as $updateStep) {
            if ((string) $updateStep === self::UPDATE_STEP_STOP) {
                break;
            }

            $maxUpdateStep = (int) $updateStep['id'];
        }

        return $maxUpdateStep;
    }

    /**
     * Resolve and invoke an UpdateStepsCode callback with the database for the current operation.
     * @param Database $database
     * @param string $updateStepContent
     * @param string $namespace
     */
    private static function executeUpdateMethod(Database $database, string $updateStepContent, string $namespace): void
    {
        // get the method name (remove "UpdateStepsCode::")
        $className = substr($updateStepContent, 0, strpos($updateStepContent, '::'));
        $methodName = substr($updateStepContent, strrpos($updateStepContent, '::') + 2);

        // add namespace to class name
        $className = $namespace . $className;

        // check if the class exists and the method is defined in this class
        if ($namespace === '' || !class_exists($className) || !method_exists($className, $methodName)) {
            throw new Exception('Update class ' . $className . ' not found!');
        }
        // now call the method
        $className::setDatabase($database);
        $className::{$methodName}();
    }

    /**
     * Prepares and execute a sql statement.
     * @param Database $database
     * @param string $sql The sql statement that should be executed.
     * @param bool $showError If set to **true** the error will be shown and the script will be terminated
     *                        within the Database class.
     * @return bool Return **true** if the sql statement could be successfully executed otherwise **false**
     * @throws Exception
     */
    private static function executeUpdateSql(Database $database, string $sql, bool $showError): bool
    {
        $result = !($database->queryPrepared(Database::prepareSqlAdmidioParameters($sql), array(), $showError) === false);

        // A step that changes the schema invalidates the cached column metadata of the database
        // object. Without this reset an entity that a later code step creates is still built from
        // the structure the table had when the update started, so a column this update added is
        // missing from its metadata while the selected row already contains it.
        if (preg_match('/^\s*(ALTER|CREATE|DROP|RENAME|TRUNCATE)\s/i', $sql) === 1) {
            $database->initializeTableColumnProperties();
        }

        return $result;
    }

    /**
     * Execute an update step and record its checkpoint for the next update attempt.
     */
    private function executeStep(SimpleXMLElement $xmlNode, string $version = '', string $namespace = 'Admidio\\InstallationUpdate\\Service\\'): void
    {
        self::executeScriptStep($this->db, $xmlNode, $version, $namespace);
        $this->setValue('com_update_step', (int)$xmlNode['id']);
        $this->save();
    }

    /**
     * Execute one SQL or UpdateStepsCode step shared by updates and plugin lifecycle scripts.
     * The database attribute selects an engine, and error="ignore" applies to SQL only. The caller
     * owns checkpoint persistence because updates and lifecycle operations store progress separately.
     * @param string $script Version or filename used to identify the script in error messages.
     * @param bool $lifecycle Use a translated lifecycle error and log detailed diagnostics server-side.
     * @throws Exception
     */
    public static function executeScriptStep(Database $database, SimpleXMLElement $xmlNode, string $script, string $namespace,
        bool $lifecycle = false): void
    {
        global $gLogger;

        $updateStepContent = trim((string) $xmlNode);

        $startTime = microtime(true);

        // only execute if sql statement is for all databases or for the used database
        if (!isset($xmlNode['database']) || (string) $xmlNode['database'] === $database->getEngine()) {
            // The web installer renders the message as markup, a run on the command line has
            // nobody who does, so the same information is reported as plain text there.
            $cli = PHP_SAPI === 'cli';

            if ($cli) {
                $errorMessage = 'An error occured within the update script. Please visit our support'
                    . ' forum https://www.admidio.org/forum and provide the following information.' . PHP_EOL
                    . 'VERSION: ' . $script . PHP_EOL
                    . 'STEP: ' . (int) $xmlNode['id'];
            } else {
                $errorMessage = '<p>An error occured within the update script. Please visit our
                support forum <a href="https://www.admidio.org/forum">https://www.admidio.org/forum</a> and
                provide the following information.</p>
                <p><b>VERSION:</b> ' . $script . '<br><b>STEP:</b> ' . (int) $xmlNode['id'] . '</p>';
            }
            $gLogger->info('UPDATE: Execute update step Nr: ' . (int) $xmlNode['id']);

            // if a method of this class was set in the update step
            // then call this function and don't execute a SQL statement
            if (str_starts_with($updateStepContent, 'UpdateStepsCode::')) {
                try {
                    self::executeUpdateMethod($database, $updateStepContent, $namespace);
                } catch (Throwable $e) {
                    if ($lifecycle) {
                        self::failLifecycleStep($script, $xmlNode, $e);
                    }
                    if ($cli) {
                        throw new Exception('SCRIPT ERROR: ' . $errorMessage . PHP_EOL
                            . 'MESSAGE: ' . $e->getMessage() . PHP_EOL
                            . $e->getTraceAsString());
                    }

                    throw new Exception('
                        <div style="font-family: monospace;">
                             <p><strong>S C R I P T - E R R O R</strong></p>
                             ' . $errorMessage . '
                             <p><strong>MESSAGE:</strong> ' . $e->getMessage() . '</p>
                             <p><strong>B A C K T R A C E</strong></p>
                             <p>' . str_replace('#', '<br />', $e->getTraceAsString()) . '</p>
                         </div>');
                }
            } else {
                $showError = true;
                // if the attribute error was set to "ignore" then don't show errors that occurs on SQL execution
                if (isset($xmlNode['error']) && (string) $xmlNode['error'] === 'ignore') {
                    $showError = false;
                }

                try {
                    $success = self::executeUpdateSql($database, $updateStepContent, $showError && !$lifecycle);
                } catch (Throwable $e) {
                    if ($lifecycle) {
                        self::failLifecycleStep($script, $xmlNode, $e);
                    }
                    throw new Exception($errorMessage . ($cli ? PHP_EOL : '<br />') . $e->getMessage());
                }
                if ($lifecycle && $showError && !$success) {
                    self::failLifecycleStep($script, $xmlNode);
                }
            }
            $gLogger->debug('UPDATE: Execution time ' . getExecutionTime($startTime));
        } else {
            $gLogger->info(
                'UPDATE: Update step is for another database!',
                array('database' => (string) $xmlNode['database'], 'step' => (int) $xmlNode['id'])
            );
        }
    }

    /**
     * Log the original failure and expose only the script name and step ID to the caller.
     * @throws Exception The translated lifecycle error without the underlying exception details.
     */
    private static function failLifecycleStep(string $script, SimpleXMLElement $step, ?Throwable $exception = null): never
    {
        global $gLogger;

        $id = (string)(int)$step['id'];
        $gLogger->error('Plugin lifecycle step failed.', array('script' => $script, 'step' => $id, 'exception' => $exception));
        throw new Exception('SYS_PLUGIN_LIFECYCLE_STEP_FAILED', array($id, $script));
    }

    /**
     * Do a loop through all versions start with the last installed version and end with the current version of the
     * file system (**$targetVersion**). Within every subversion the method will search for an update xml file and
     * execute all steps in this file until the end of file is reached. If an error occurred then the update will
     * be stopped and the system will be marked with update not completed so that it's possible to continue the
     * update later if the problem was fixed.
     * @param string $targetVersion The target version to update.
     * @throws Exception
     */
    public function update(string $targetVersion)
    {
        global $gLogger;

        $currentVersionArray = self::getVersionArrayFromVersion($this->getValue('com_version'));
        $targetVersionArray  = self::getVersionArrayFromVersion($targetVersion);
        $initialMinorVersion = $currentVersionArray[1];

        // if the update is from a version lower than 4.2.0 than the field com_update_complete doesn't exist
        // otherwise set the status to incomplete update
        if (version_compare($this->getValue('com_version'), '4.2.0', '>=')) {
            $this->setValue('com_update_completed', false);
            $this->save();
        }

        for ($mainVersion = $currentVersionArray[0]; $mainVersion <= $targetVersionArray[0]; ++$mainVersion) {
            // Set max subversion for iteration. If we are in the loop of the target main version
            // then set target minor-version to the max version
            $maxMinorVersion = 20;
            if ($mainVersion === $targetVersionArray[0]) {
                $maxMinorVersion = $targetVersionArray[1];
            }

            for ($minorVersion = $initialMinorVersion; $minorVersion <= $maxMinorVersion; ++$minorVersion) {
                // if version is not equal to current version then start update step with 0
                if ($mainVersion !== $currentVersionArray[0] || $minorVersion !== $currentVersionArray[1]) {
                    $this->setValue('com_update_step', 0);
                    $this->save();
                }

                // save current version to system component
                $this->setValue('com_version', $mainVersion . '.' . $minorVersion . '.0');
                if ($mainVersion === ADMIDIO_VERSION_MAIN && $minorVersion === ADMIDIO_VERSION_MINOR) {
                    $this->setValue('com_beta', ADMIDIO_VERSION_BETA);
                }
                $this->save();

                // output of the version number for better debugging
                $gLogger->notice('UPDATE: Start executing update steps to version ' . $mainVersion . '.' . $minorVersion);

                // open xml file for this version
                try {
                    $xmlObject = $this->getXmlObject($mainVersion, $minorVersion);

                    // go step by step through the SQL statements and execute them
                    foreach ($xmlObject->children() as $updateStep) {
                        if ((string)$updateStep === self::UPDATE_STEP_STOP) {
                            break;
                        }
                        if ((int)$updateStep['id'] > (int)$this->getValue('com_update_step')) {
                            $this->executeStep($updateStep, $mainVersion . '.' . $minorVersion . '.0');
                        } else {
                            $gLogger->info('UPDATE: Skip update step Nr: ' . (int)$updateStep['id']);
                        }
                    }
                } catch (Exception $exception) {
                    throw new Exception($exception->getMessage());
                } catch (UnexpectedValueException|\Exception $exception) {
                    // TODO
                }

                $gLogger->notice('UPDATE: Finish executing update steps to version '.$mainVersion.'.'.$minorVersion);
            }

            // reset subversion because we want to start update for next main version with subversion 0
            $initialMinorVersion = 0;
        }

        // save current version of file system to all modules
        $sql = 'UPDATE '.TBL_COMPONENTS.'
                           SET com_version = ? -- ADMIDIO_VERSION
                             , com_beta    = ? -- ADMIDIO_VERSION_BETA
                             , com_update_completed = true
                         WHERE com_type IN (\'SYSTEM\', \'MODULE\')';
        $this->db->queryPrepared($sql, array(ADMIDIO_VERSION, ADMIDIO_VERSION_BETA));
    }

    /**
     * Do a loop through all versions start with the last installed version and end with the current version of the
     * file system (**$targetVersion**). Within every subversion the method will search for an update xml file and
     * execute all steps in this file until the end of file is reached. If an error occurred then the update will
     * be stopped and the system will be marked with update not completed so that it's possible to continue the
     * update later if the problem was fixed.
     * @param string $targetVersion The target version to update, e.g. 1.2.0 or 1.2.0-beta.1.
     * @param string $namespace Namespace containing the plugin's UpdateStepsCode class.
     * @throws Exception
     */
    public function updatePlugin(string $targetVersion, string $namespace)
    {
        global $gLogger;

        $installedVersion = $this->getValue('com_version');
        if (empty($installedVersion)) {
            $currentVersionArray = array(0, 0, 0);
        } else {
            $currentVersionArray = self::getVersionArrayFromVersion($installedVersion);
        }
        $installedMigrationVersion = $currentVersionArray[0] . '.' . $currentVersionArray[1] . '.0';
        $targetVersionArray = self::getVersionArrayFromVersion($targetVersion);
        $activeMigrationVersion = $this->getValue('com_update_version');

        if ($activeMigrationVersion === '') {
            // Re-run the migration of the installed minor version. This allows patch releases
            // to add further steps to their existing update file.
            $initialMinorVersion = $currentVersionArray[1];
        } else {
            // The checkpoint belongs to this migration, not necessarily to com_version.
            $activeMigrationVersionArray = self::getVersionArrayFromVersion($activeMigrationVersion);
            $currentVersionArray = $activeMigrationVersionArray;
            $initialMinorVersion = $activeMigrationVersionArray[1];
        }
        $this->setValue('com_update_completed', false);
        $this->save();

        for ($mainVersion = $currentVersionArray[0]; $mainVersion <= $targetVersionArray[0]; ++$mainVersion) {
            // Set max subversion for iteration. If we are in the loop of the target main version
            // then set target minor-version to the max version
            $maxMinorVersion = 20;
            if ($mainVersion === $targetVersionArray[0]) {
                $maxMinorVersion = $targetVersionArray[1];
            }

            for ($minorVersion = $initialMinorVersion; $minorVersion <= $maxMinorVersion; ++$minorVersion) {
                $migrationVersion = $mainVersion . '.' . $minorVersion . '.0';

                // The checkpoint belongs to the active migration. A completed update keeps the
                // checkpoint of its installed minor version so later patch releases can add steps.
                if ($activeMigrationVersion !== $migrationVersion) {
                    if ($activeMigrationVersion !== '' || $migrationVersion !== $installedMigrationVersion) {
                        $this->setValue('com_update_step', 0);
                    }
                    $this->setValue('com_update_version', $migrationVersion);
                    $this->save();
                }
                $activeMigrationVersion = $migrationVersion;

                // output of the version number for better debugging
                $gLogger->notice('UPDATE: Start executing update steps to version ' . $mainVersion . '.' . $minorVersion);

                // open xml file for this version
                try {
                    $xmlObject = $this->getXmlObject($mainVersion, $minorVersion);

                    // go step by step through the SQL statements and execute them
                    foreach ($xmlObject->children() as $updateStep) {
                        if ((string)$updateStep === self::UPDATE_STEP_STOP) {
                            break;
                        }
                        if ((int)$updateStep['id'] > (int)$this->getValue('com_update_step')) {
                            if ($namespace === '') {
                                $namespace = 'Admidio\\InstallationUpdate\\Service\\';
                            }
                            $this->executeStep($updateStep, $migrationVersion, $namespace);
                        } else {
                            $gLogger->info('UPDATE: Skip update step Nr: ' . (int)$updateStep['id']);
                        }
                    }
                } catch (Exception $exception) {
                    throw new Exception($exception->getMessage());
                } catch (UnexpectedValueException|\Exception $exception) {
                    // TODO
                }

                $gLogger->notice('UPDATE: Finish executing update steps to version '.$mainVersion.'.'.$minorVersion);

                // The current minor version may represent a patch update. Keep its exact patch
                // version until the complete update reaches its target version.
                if ($migrationVersion !== $installedMigrationVersion) {
                    $this->setValue('com_version', $migrationVersion);
                    $this->save();
                }
            }

            // reset subversion because we want to start update for next main version with subversion 0
            $initialMinorVersion = 0;
        }

        // save the exact target version, including its patch version
        $this->setValue('com_version', $targetVersion);
        $this->setValue('com_update_version', '', false);
        $this->setValue('com_update_completed', true);
        $this->save();

    }
}
