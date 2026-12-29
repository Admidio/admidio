<?php

namespace Admidio\Announcements\Service;

use Admidio\Announcements\Entity\Announcement;
use Admidio\Categories\Entity\Category;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\RssFeed;
use Admidio\Infrastructure\RssFeedAccess;
use Admidio\Infrastructure\Utils\SecurityUtils;
use DateTime;

/**
 * @brief Class with various methods around the announcements module.
 *
 * This class adds some functions that are used in the announcements module to keep the
 * code easy to read and short
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class AnnouncementsService
{
    /**
     * @var Database An object of the class Database for communication with the database
     */
    protected Database $db;
    /**
     * @var string UUID of the category for which the announcements should be filtered.
     */
    protected string $categoryUUID = '';
    /**
     * @var string UUID of the announcement that should be filtered.
     */
    protected string $announcementUUID = '';

    /**
     * @param Database $database Object of the class Database. This should be the default global object **$gDb**.
     * @param string $categoryUUID UUID of the category for which the announcements should be filtered.
     * @param string $announcementUUID UUID of the announcement that should be filtered.
     */
    public function __construct(Database $database, string $categoryUUID = '', string $announcementUUID = '')
    {
        $this->db = $database;
        $this->categoryUUID = $categoryUUID;
        $this->announcementUUID = $announcementUUID;
    }

    /**
     * Get number of available announcements from visible categories of the current organization.
     * @Return int Returns the total count of announcements.
     * @throws Exception
     */
    public function count(): int
    {
        global $gCurrentUser;

        $visibleCategoryIDs = array_merge(array(0), $gCurrentUser->getAllVisibleCategories('ANN'));

        $sqlConditions = '';
        $queryParameters = $visibleCategoryIDs;

        if ($this->announcementUUID !== '') {
            $sqlConditions .= ' AND ann_uuid = ?';
            $queryParameters[] = $this->announcementUUID;
        }

        $sql = 'SELECT COUNT(*) AS count
                  FROM ' . TBL_ANNOUNCEMENTS . '
            INNER JOIN ' . TBL_CATEGORIES . '
                    ON cat_id = ann_cat_id
                 WHERE cat_id IN (' . Database::getQmForValues($visibleCategoryIDs) . ')
                       ' . $sqlConditions;

        $pdoStatement = $this->db->queryPrepared($sql, $queryParameters);

        return (int)$pdoStatement->fetchColumn();
    }

    /**
     * Delete an announcement from the database.
     * @param string $announcementUUID UUID of the announcement that should be deleted.
     * @throws Exception
     */
    public function delete(string $announcementUUID): void
    {
        // check the CSRF token of the form against the session token
        SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);

        $announcement = new Announcement($this->db);
        $announcement->readDataByUuid($announcementUUID);

        // check if the user has the right to edit this announcement
        if (!$announcement->isEditable()) {
            throw new Exception('SYS_NO_RIGHTS');
        }

        // delete current announcements, right checks were done before
        $announcement->delete();
    }

    /**
     * Read the data of the announcements in an array. The returned array contains the following information
     * cat.*, ann.*, create_surname, create_firstname, change_surname, change_firstname,
     * create_uuid, change_uuid, create_login_name, change_login_name,
     * create_timestamp_change, change_timestamp_change
     * @param int $offset Offset of the first record that should be returned.
     * @param int $limit Number of records that should be returned.
     * @return array Returns an array with all announcements
     * @throws Exception
     */
    public function findAll(int $offset = 0, int $limit = 0): array
    {
        global $gProfileFields, $gCurrentUser;

        $sqlConditions = '';
        $sqlLimitOffset = '';
        $sqlQueryParameters = array();
        $visibleCategoryIDs = $gCurrentUser->getAllVisibleCategories('ANN');

        if ($this->categoryUUID !== '') {
            $sqlConditions .= ' AND cat_uuid = ?';
            $sqlQueryParameters[] = $this->categoryUUID;
        }

        if ($this->announcementUUID !== '') {
            $sqlConditions .= ' AND ann_uuid = ?';
            $sqlQueryParameters[] = $this->announcementUUID;
        }

        // Check if limit was set
        if ($limit > 0) {
            $sqlLimitOffset .= ' LIMIT ' . $limit;
        }
        if ($offset > 0) {
            $sqlLimitOffset .= ' OFFSET ' . $offset;
        }

        $sql = 'SELECT cat.*, ann.*,
                       cre_surname.usd_value AS create_surname, cre_firstname.usd_value AS create_firstname,
                       cha_surname.usd_value AS change_surname, cha_firstname.usd_value AS change_firstname,
                       cre_user.usr_uuid AS create_uuid, cha_user.usr_uuid AS change_uuid,
                       cre_user.usr_login_name AS create_login_name, cha_user.usr_login_name AS change_login_name,
                       cre_user.usr_timestamp_change AS create_timestamp_change, cha_user.usr_timestamp_change AS change_timestamp_change
                  FROM '.TBL_ANNOUNCEMENTS.' AS ann
            INNER JOIN '.TBL_CATEGORIES.' AS cat
                    ON cat_id = ann_cat_id
                  LEFT JOIN ' . TBL_USERS . ' AS cre_user
                    ON cre_user.usr_id = ann_usr_id_create
             LEFT JOIN '.TBL_USER_DATA.' AS cre_surname
                    ON cre_surname.usd_usr_id = ann_usr_id_create
                   AND cre_surname.usd_usf_id = ? -- $lastNameUsfId
             LEFT JOIN '.TBL_USER_DATA.' AS cre_firstname
                    ON cre_firstname.usd_usr_id = ann_usr_id_create
                   AND cre_firstname.usd_usf_id = ? -- $firstNameUsfId
             LEFT JOIN ' . TBL_USERS . ' AS cha_user
                    ON cha_user.usr_id = ann_usr_id_change
             LEFT JOIN '.TBL_USER_DATA.' AS cha_surname
                    ON cha_surname.usd_usr_id = ann_usr_id_change
                   AND cha_surname.usd_usf_id = ? -- $lastNameUsfId
             LEFT JOIN '.TBL_USER_DATA.' AS cha_firstname
                    ON cha_firstname.usd_usr_id = ann_usr_id_change
                   AND cha_firstname.usd_usf_id = ? -- $firstNameUsfId
                 WHERE cat_id IN ('.Database::getQmForValues($visibleCategoryIDs).')
                       ' . $sqlConditions . '
                 ORDER BY ann_timestamp_create DESC
                       ' . $sqlLimitOffset;

        $queryParameters = array_merge(array(
            (int)$gProfileFields->getProperty('LAST_NAME', 'usf_id'),
            (int)$gProfileFields->getProperty('FIRST_NAME', 'usf_id'),
            (int)$gProfileFields->getProperty('LAST_NAME', 'usf_id'),
            (int)$gProfileFields->getProperty('FIRST_NAME', 'usf_id')
        ), $visibleCategoryIDs, $sqlQueryParameters);

        return $this->db->getArrayFromSql($sql, $queryParameters);
    }

    /**
     * Send a valid RSS feed of the announcements to the browser. This feed will contain the latest 50 announcements
     * of all categories, that are visible for guests. The feed will be generated in the format of an RSS feed.
     * @param string $organizationShortName The short name of the organization whose topics should be shown in the RSS feed.
     * @return void
     * @throws Exception
     */
    public function rssFeed(string $organizationShortName): void
    {
        header('Content-type: application/xml');
        echo $this->getRssFeedContent($organizationShortName);
    }

    public function getRssFeedContent(string $organizationShortName): string
    {
        global $gCurrentOrganization, $gL10n;

        $organization = RssFeedAccess::resolveOrganization($this->db, $gCurrentOrganization, $organizationShortName);
        RssFeedAccess::assertAccessible($organization, 'announcements_module_enabled');
        $organizationName = $organization->getValue('org_longname');

        // create RSS feed object with channel information
        $rss = new RssFeed(
            $organizationName . ' - ' . $gL10n->get('SYS_ANNOUNCEMENTS'),
            $organization->getValue('org_homepage'),
            $gL10n->get('SYS_LATEST_FORUM_TOPICS_OF_ORGANIZATION', array($organizationName)),
            $organizationName
        );

        $announcements = RssFeedAccess::asGuest(
            $this->db,
            $organization,
            fn () => $this->findAll(0, 50)
        );

        if (count($announcements) > 0) {
            foreach ($announcements as $announcement) {
                // add entry to RSS feed
                $rss->addItem(
                    $announcement['ann_headline'],
                    $announcement['ann_description'],
                    SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/announcements.php', array('mode' => 'cards', 'announcement_uuid' => $announcement['ann_uuid'],)),
                    $announcement['firstname'] . ' ' . $announcement['surname'],
                    DateTime::createFromFormat('Y-m-d H:i:s', $announcement['ann_timestamp_create'])->format('r'),
                    $announcement['cat_name'],
                    $announcement['ann_uuid']
                );
            }
        }

        return $rss->getRssFeedContent();
    }

    /**
     * Save an announcement after checking access to the record and destination category.
     * @param string $announcementUUID UUID of the announcement that should be saved.
     * @throws Exception
     */
    public function save(string $announcementUUID): void
    {
        global $gCurrentSession;

        $announcement = new Announcement($this->db);
        if ($announcementUUID !== '' && (!$announcement->readDataByUuid($announcementUUID) || !$announcement->isEditable())) {
            throw new Exception('SYS_NO_RIGHTS');
        }

        // check form field input and sanitized it from malicious content
        $announcementEditForm = $gCurrentSession->getFormObject($_POST['adm_csrf_token']);
        $formValues = $announcementEditForm->validate($_POST);

        if ($announcement->isNewRecord() || array_key_exists('ann_cat_id', $formValues)) {
            $category = new Category($this->db);
            $category->readDataForAssignment($formValues['ann_cat_id'] ?? null, 'ANN');
            $formValues['ann_cat_id'] = (int)$category->getValue('cat_id');
        }

        // write form values in announcement object
        foreach ($formValues as $key => $value) {
            if (str_starts_with($key, 'ann_')) {
                $announcement->setValue($key, $value);
            }
        }

        if ($announcement->save()) {
            // Notification email for new or changed entries to all members of the notification role
            $announcement->sendNotification();
        }
    }
}
