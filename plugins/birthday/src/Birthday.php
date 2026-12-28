<?php

namespace AdmidioPlugin\Birthday;

use Admidio\Hooks\Hooks;
use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\Plugins\Plugin;
use Admidio\Infrastructure\Plugins\PluginPanel;
use Admidio\Infrastructure\Plugins\PluginRegistry;
use Admidio\Infrastructure\Plugins\PluginWidget;
use Admidio\Infrastructure\Utils\SecurityUtils;
use Admidio\Roles\Service\RolesService;
use Admidio\UI\Presenter\PagePresenter;
use Admidio\Users\Entity\User;
use AdmidioPlugin\Birthday\Presenter\BirthdayPreferencesPresenter;

use Exception;
use DateTime;

/**
 ***********************************************************************************************
 * Birthday
 *
 * The plugin lists all users who have birthday in a defined timespan.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 ***********************************************************************************************
 */
final class Birthday
{
    /**
     * The directory of this plugin, which is its only identity.
     */
    public const PLUGIN_ID = 'birthday';

    /**
     * Where the widget is placed on the overview page as long as nobody moved it.
     */
    public const DEFAULT_SEQUENCE = 2;

    /**
     * The value a role list has as long as nobody narrowed it down: every active role.
     */
    private const ALL_ROLES = array('All');

    /**
     * Announce the widget and the preferences panel. This is what plugin.php calls.
     * @return void
     */
    public static function register(): void
    {
        $plugin = PluginRegistry::get(self::PLUGIN_ID);
        if ($plugin === null) {
            return;
        }

        PluginWidget::register($plugin, array(self::class, 'renderWidget'), array(
            'sequence' => self::DEFAULT_SEQUENCE
        ));

        Hooks::addFilter(
            PluginPanel::HOOK,
            static function (array $panels) use ($plugin): array {
                global $gL10n;

                $panels[] = array(
                    'id' => PluginPanel::normalizeId($plugin->id),
                    'title' => $gL10n->get($plugin->name),
                    'icon' => $plugin->icon,
                    'sequence' => self::DEFAULT_SEQUENCE,
                    'create' => array(BirthdayPreferencesPresenter::class, 'createForm')
                );

                return $panels;
            },
            PluginPanel::DEFAULT_SEQUENCE,
            1,
            $plugin->id
        );
    }

    /**
     * The settings of the plugin, with the two role lists resolved.
     *
     * A role list that nobody narrowed down holds the sentinel "All", which means every active role
     * and is turned into the actual role IDs here.
     * @param Plugin $plugin
     * @return array<string,mixed>
     * @throws Exception
     */
    public static function getConfig(Plugin $plugin): array
    {
        $config = $plugin->getSettingValues();

        foreach (array('birthday_roles_view_plugin', 'birthday_roles_sql') as $key) {
            if (($config[$key] ?? null) === self::ALL_ROLES) {
                $config[$key] = self::getAvailableRoles(1, true);
            }
        }

        return $config;
    }

    /**
     * Get the available roles for the birthday plugin
     * @param int $roleType The type of roles to retrieve (0 for inactive, 1 for active, 2 for only event participation roles)
     * @param bool $onlyIds If true, only the IDs of the roles are returned
     * @return array Returns an array with the available roles
     */
    public static function getAvailableRoles($roleType = 1, bool $onlyIds = false): array {
        global $gDb;

        $allRolesSet = array();
        $rolesService = new RolesService($gDb);
        $data = $rolesService->findAll($roleType);

        foreach ($data as $rowViewRoles) {
            if ($onlyIds) {
                // If only the IDs are requested, return an array with the role IDs
                $allRolesSet[] = $rowViewRoles['rol_id'];
            } else {
                // Each role is now added to this array
                $allRolesSet[] = array(
                    $rowViewRoles['rol_id'], // ID 
                    $rowViewRoles['rol_name']
                );
            }
        }
        return $allRolesSet;
    }

    /**
     * SQL expression that moves a birthday into the year of a reference date.
     *
     * The birthday is shifted by whole years instead of combining the year with month and day of the
     * birthday. A birthday on 29 February therefore falls on 28 February in years without a leap day,
     * where combining would produce the invalid date YYYY-02-29.
     * @param string $dbType Database engine, 'pgsql' or 'mysql'
     * @param string $birthdayColumn Column with the birthday in the format YYYY-MM-DD
     * @param int $yearOffset Number of years added to the year of the reference date
     * @return string SQL expression with one placeholder for the reference date in the format YYYY-MM-DD
     */
    public static function getBirthdayInYearSql(string $dbType, string $birthdayColumn, int $yearOffset = 0): string
    {
        if ($dbType === 'pgsql') {
            return 'CAST(TO_DATE(' . $birthdayColumn . ', \'YYYY-MM-DD\')
                         + (EXTRACT(YEAR FROM TO_DATE(?, \'YYYY-MM-DD\')) + (' . $yearOffset . ') - EXTRACT(YEAR FROM TO_DATE(' . $birthdayColumn . ', \'YYYY-MM-DD\'))) * INTERVAL \'1 year\' AS DATE)';
        }

        return 'DATE_ADD(' . $birthdayColumn . ', INTERVAL YEAR(?) + (' . $yearOffset . ') - YEAR(' . $birthdayColumn . ') YEAR)';
    }

    /**
     * Load the birthdays the current viewer may see within the configured time span.
     * @param array<string,mixed> $config Birthday plugin settings with the candidate roles resolved.
     * @return array<int,array<string,string>>
     * @throws Exception
     */
    private static function getBirthdaysData(array $config) : array
    {
        global $gSettingsManager, $gCurrentUser, $gDb, $gL10n, $gProfileFields, $gDbType, $gCurrentOrgId;

        $roleIds = $config['birthday_roles_sql'];
        $sqlRol = $roleIds === array() ? 'IS NOT NULL' : 'IN (' . Database::getQmForValues($roleIds) . ')';
        $sqlSort = $config['birthday_sort_sql'] === 'ASC' ? 'ASC' : 'DESC';

        $fieldBirthday = $gProfileFields->getProperty('BIRTHDAY', 'usf_id');

        if ($gDbType === 'pgsql') {
                $sql = 'SELECT DISTINCT usr_id, usr_uuid, usr_login_name,
                                last_name.usd_value AS last_name, first_name.usd_value AS first_name,
                                birthday.bday AS birthday, birthday.bdate,
                                EXTRACT(DAY FROM TO_TIMESTAMP(?, \'YYYY-MM-DD\') - birthday.bdate) * (-1) AS days_to_bdate, -- DATE_NOW
                                EXTRACT(YEAR FROM bdate) - EXTRACT(YEAR FROM TO_TIMESTAMP(bday, \'YYYY-MM-DD\')) AS age
                FROM ' . TBL_USERS . ' AS users
            INNER JOIN ( (SELECT usd_usr_id, usd_value AS bday,
                                ' . self::getBirthdayInYearSql($gDbType, 'bd1.usd_value') . ' AS bdate -- DATE_NOW
                            FROM ' . TBL_USER_DATA . ' AS bd1
                        WHERE EXTRACT(DAY FROM TO_TIMESTAMP(?, \'YYYY-MM-DD\') - ' . self::getBirthdayInYearSql($gDbType, 'bd1.usd_value') . ') -- DATE_NOW,DATE_NOW
                        BETWEEN ? AND ? -- -$config[\'birthday_show_past\'] AND $config[\'birthday_show_future\']
                            AND usd_usf_id = ?) -- $fieldBirthday
                    UNION
                        (SELECT usd_usr_id, usd_value AS bday,
                                ' . self::getBirthdayInYearSql($gDbType, 'bd2.usd_value', -1) . ' AS bdate -- DATE_NOW
                            FROM ' . TBL_USER_DATA . ' AS bd2
                        WHERE EXTRACT(DAY FROM TO_TIMESTAMP(?, \'YYYY-MM-DD\') - ' . self::getBirthdayInYearSql($gDbType, 'bd2.usd_value', -1) . ') -- DATE_NOW,DATE_NOW
                        BETWEEN ? AND ? -- -$config[\'birthday_show_past\'] AND $config[\'birthday_show_future\']
                            AND usd_usf_id = ?) -- $fieldBirthday
                    UNION
                        (SELECT usd_usr_id, usd_value AS bday,
                                ' . self::getBirthdayInYearSql($gDbType, 'bd3.usd_value', 1) . ' AS bdate -- DATE_NOW
                            FROM ' . TBL_USER_DATA . ' AS bd3
                        WHERE EXTRACT(DAY FROM TO_TIMESTAMP(?, \'YYYY-MM-DD\') - ' . self::getBirthdayInYearSql($gDbType, 'bd3.usd_value', 1) . ') -- DATE_NOW,DATE_NOW
                        BETWEEN ? AND ? -- -$config[\'birthday_show_past\'] AND $config[\'birthday_show_future\']
                            AND usd_usf_id = ?) -- $fieldBirthday
                    ) AS birthday
                    ON birthday.usd_usr_id = usr_id
            LEFT JOIN ' . TBL_USER_DATA . ' AS last_name
                    ON last_name.usd_usr_id = usr_id
                AND last_name.usd_usf_id = ? -- $gProfileFields->getProperty(\'LAST_NAME\', \'usf_id\')
            LEFT JOIN ' . TBL_USER_DATA . ' AS first_name
                    ON first_name.usd_usr_id = usr_id
                AND first_name.usd_usf_id = ? -- $gProfileFields->getProperty(\'FIRST_NAME\', \'usf_id\')
            LEFT JOIN ' . TBL_MEMBERS . '
                    ON mem_usr_id = usr_id
                AND mem_begin <= ? -- DATE_NOW
                AND mem_end    > ? -- DATE_NOW
            INNER JOIN ' . TBL_ROLES . '
                    ON mem_rol_id = rol_id
                AND rol_valid  = true
            INNER JOIN ' . TBL_CATEGORIES . '
                    ON rol_cat_id = cat_id
                AND cat_org_id = ? -- $gCurrentOrgId
                WHERE usr_valid = true
                AND mem_rol_id ' . $sqlRol . '
            ORDER BY days_to_bdate ' . $sqlSort . ', last_name, first_name';
        } else {
                $sql = 'SELECT DISTINCT usr_id, usr_uuid, usr_login_name,
                                last_name.usd_value AS last_name, first_name.usd_value AS first_name,
                                birthday.bday AS birthday, birthday.bdate,
                                DATEDIFF(birthday.bdate, ?) AS days_to_bdate, -- DATE_NOW
                                YEAR(bdate) - YEAR(bday) AS age
                FROM ' . TBL_USERS . ' AS users
            INNER JOIN ( (SELECT usd_usr_id, usd_value AS bday,
                                ' . self::getBirthdayInYearSql($gDbType, 'bd1.usd_value') . ' AS bdate -- DATE_NOW
                            FROM ' . TBL_USER_DATA . ' AS bd1
                        WHERE DATEDIFF(' . self::getBirthdayInYearSql($gDbType, 'bd1.usd_value') . ', ?) -- DATE_NOW,DATE_NOW
                        BETWEEN ? AND ? -- -$config[\'birthday_show_past\'] AND $config[\'birthday_show_future\']
                            AND usd_usf_id = ?) -- $fieldBirthday
                    UNION
                        (SELECT usd_usr_id, usd_value AS bday,
                                ' . self::getBirthdayInYearSql($gDbType, 'bd2.usd_value', -1) . ' AS bdate -- DATE_NOW
                            FROM ' . TBL_USER_DATA . ' AS bd2
                        WHERE DATEDIFF(' . self::getBirthdayInYearSql($gDbType, 'bd2.usd_value', -1) . ', ?) -- DATE_NOW,DATE_NOW
                        BETWEEN ? AND ? -- -$config[\'birthday_show_past\'] AND $config[\'birthday_show_future\']
                            AND usd_usf_id = ?) -- $fieldBirthday
                    UNION
                        (SELECT usd_usr_id, usd_value AS bday,
                                ' . self::getBirthdayInYearSql($gDbType, 'bd3.usd_value', 1) . ' AS bdate -- DATE_NOW
                            FROM ' . TBL_USER_DATA . ' AS bd3
                        WHERE DATEDIFF(' . self::getBirthdayInYearSql($gDbType, 'bd3.usd_value', 1) . ', ?) -- DATE_NOW,DATE_NOW
                        BETWEEN ? AND ? -- -$config[\'birthday_show_past\'] AND $config[\'birthday_show_future\']
                            AND usd_usf_id = ?) -- $fieldBirthday
                    ) AS birthday
                    ON birthday.usd_usr_id = usr_id
            LEFT JOIN ' . TBL_USER_DATA . ' AS last_name
                    ON last_name.usd_usr_id = usr_id
                AND last_name.usd_usf_id = ? -- $gProfileFields->getProperty(\'LAST_NAME\', \'usf_id\')
            LEFT JOIN ' . TBL_USER_DATA . ' AS first_name
                    ON first_name.usd_usr_id = usr_id
                AND first_name.usd_usf_id = ? -- $gProfileFields->getProperty(\'FIRST_NAME\', \'usf_id\')
            LEFT JOIN ' . TBL_MEMBERS . '
                    ON mem_usr_id = usr_id
                AND mem_begin <= ? -- DATE_NOW
                AND mem_end    > ? -- DATE_NOW
            INNER JOIN ' . TBL_ROLES . '
                    ON mem_rol_id = rol_id
                AND rol_valid  = true
            INNER JOIN ' . TBL_CATEGORIES . '
                    ON rol_cat_id = cat_id
                AND cat_org_id = ? -- $gCurrentOrgId
                WHERE usr_valid = true
                AND mem_rol_id ' . $sqlRol . '
            ORDER BY days_to_bdate ' . $sqlSort . ', last_name, first_name';
        }

        $queryParams = array(
            DATE_NOW,
            DATE_NOW, DATE_NOW, DATE_NOW, -$config['birthday_show_past'], $config['birthday_show_future'], $fieldBirthday,
            DATE_NOW, DATE_NOW, DATE_NOW, -$config['birthday_show_past'], $config['birthday_show_future'], $fieldBirthday,
            DATE_NOW, DATE_NOW, DATE_NOW, -$config['birthday_show_past'], $config['birthday_show_future'], $fieldBirthday,
            $gProfileFields->getProperty('LAST_NAME', 'usf_id'),
            $gProfileFields->getProperty('FIRST_NAME', 'usf_id'),
            DATE_NOW,
            DATE_NOW,
            $gCurrentOrgId,
            ...$roleIds
        );
        $birthdayStatement = $gDb->queryPrepared($sql, $queryParams);

        $birthdayArray = array();

        while (count($birthdayArray) < $config['birthday_show_display_limit'] && ($row = $birthdayStatement->fetch())) {
            $member = new User($gDb, $gProfileFields);
            if (!$member->readDataById((int)$row['usr_id'])
                || !$gCurrentUser->hasRightViewProfile($member)
                || !$gCurrentUser->allowedViewProfileField($member, 'BIRTHDAY')) {
                continue;
            }

            // the display type of the name
            switch ($config['birthday_show_names']) {
                case 1:  // first name, last name
                    $plgShowName = $row['first_name'] . ' ' . $row['last_name'];
                    break;
                case 2:  // last name, first name
                    $plgShowName = $row['last_name'] . ', ' . $row['first_name'];
                    break;
                case 3:  // first name
                    $plgShowName = $row['first_name'];
                    break;
                case 4:  // Loginname
                    $plgShowName = $row['usr_login_name'];
                    break;
                default: // first name, last name
                    $plgShowName = $row['first_name'] . ' ' . $row['last_name'];
            }

            $plgShowName = SecurityUtils::encodeHTML($plgShowName);
            $plgShowName = '<a href="' . SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/profile/profile.php', array('user_uuid' => $row['usr_uuid'])) . '"
                title="' . $gL10n->get('SYS_SHOW_PROFILE') . '">' . $plgShowName . '</a>';

            if ((int)$config['birthday_show_email_extern'] < 2
                && $gCurrentUser->allowedViewProfileField($member, 'EMAIL')
                && (string)$member->getValue('EMAIL', 'database') !== '') {
                $plgShowName .= '
                    <a class="admidio-icon-link" href="' . SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/messages/messages_write.php', array('user_uuid' => $row['usr_uuid'])) . '"
                       aria-label="' . $gL10n->get('SYS_WRITE_EMAIL') . '">' .
                    '<i class="bi bi-envelope-fill" data-bs-toggle="tooltip" title="' . $gL10n->get('SYS_WRITE_EMAIL') . '"></i></a>';
            }

            // set the message for birthday today, in the future or in the past
            $birthdayDate = DateTime::createFromFormat('Y-m-d', $row['birthday']);

            if ($row['days_to_bdate'] < 0) {
                if ($row['days_to_bdate'] == -1) {
                    $birthdayText = 'PLG_BIRTHDAY_YESTERDAY';
                    $plgDays = ' ';
                } else {
                    $birthdayText = 'PLG_BIRTHDAY_PAST';
                    $plgDays = -$row['days_to_bdate'];
                }
            } elseif ($row['days_to_bdate'] > 0) {
                if ($row['days_to_bdate'] == 1) {
                    $birthdayText = 'PLG_BIRTHDAY_TOMORROW';
                    $plgDays = ' ';
                } else {
                    $birthdayText = 'PLG_BIRTHDAY_FUTURE';
                    $plgDays = $row['days_to_bdate'];
                }
            } else {
                $birthdayText = 'PLG_BIRTHDAY_TODAY';
                $plgDays = $row['age'];
            }

            // don't show age of birthday person if preference is set
            if (!$config['birthday_show_age']) {
                $birthdayText .= '_NO_AGE';
            }

            $birthdayArray[] = array(
                'userText' => $gL10n->get($birthdayText, array($plgShowName, $plgDays, $row['age'], $birthdayDate->format($gSettingsManager->getString('system_date'))))
            );
        }

        return $birthdayArray;
    }

    /**
     * Build the empty-state notice for the configured time span.
     * @param array<string,mixed> $config Birthday plugin settings defining the time span.
     * @return string
     * @throws Exception
     */
    private static function getNoBirthdaysMessage(array $config): string
    {
        global $gL10n;

        $pastDays = (int) ($config['birthday_show_past'] ?? 0);
        $futureDays = (int) ($config['birthday_show_future'] ?? 0);

        if ($pastDays <= 0 && $futureDays <= 0) {
            return $gL10n->get('PLG_BIRTHDAY_NO_MEMBERS');
        }

        if ($pastDays > 0 && $futureDays > 0) {
            return $gL10n->get('PLG_BIRTHDAY_NO_MEMBERS_PERIOD', array($pastDays, $futureDays));
        }

        if ($futureDays > 0) {
            return $gL10n->get('PLG_BIRTHDAY_NO_MEMBERS_FUTURE', array($futureDays));
        }

        return $gL10n->get('PLG_BIRTHDAY_NO_MEMBERS_PAST', array($pastDays));
    }

    /**
     * Build the overview widget for signed-in viewers with an allowed role.
     * @param PagePresenter $page Page that renders the birthday template.
     * @param Plugin $plugin Birthday plugin providing the settings and template.
     * @return string
     * @throws Exception|\Smarty\Exception
     */
    public static function renderWidget(PagePresenter $page, Plugin $plugin): string
    {
        global $gCurrentUser, $gValidLogin;

        if (!$gValidLogin) {
            return '';
        }

        $config = self::getConfig($plugin);
        if (array_intersect($config['birthday_roles_view_plugin'], $gCurrentUser->getRoleMemberships()) === array()) {
            return '';
        }

        $birthdays = self::getBirthdaysData($config);
        $variables = array(
            'name' => $plugin->id,
            'birthdays' => $birthdays,
            'message' => $birthdays === array() && $config['birthday_show_notice_none'] ? self::getNoBirthdaysMessage($config) : ''
        );

        return $plugin->renderTemplate($page, 'plugin.birthday.tpl', $variables);
    }
}