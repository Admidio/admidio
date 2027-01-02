<?php
namespace Admidio\UI\Presenter;

use Admidio\Categories\Service\CategoryService;
use Admidio\Events\Entity\CalendarFeed;
use Admidio\Events\Service\CalendarFeedService;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Language;
use Admidio\Infrastructure\Utils\DateTimeUtils;
use Admidio\Infrastructure\Utils\SecurityUtils;

/**
 * Presenter for the token based calendar feed dialog in the user profile and event view.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class CalendarFeedPresenter extends PagePresenter
{
    /**
     * Build the feed list, create form and one-time token display.
     *
     * @param array{name: string, token: string, url: string}|null $newFeed Newly created feed whose token must be shown once.
     * @param string $selectedCategoryUuid Optional calendar UUID preselected in the create form.
     * @param bool $contentOnly Return only the modal body content instead of the complete dialog template.
     * @return string Returns the rendered HTML.
     * @throws Exception
     */
    public function createContent(?array $newFeed, string $selectedCategoryUuid = '', bool $contentOnly = false): string
    {
        global $gDb, $gL10n, $gSettingsManager, $gCurrentUser, $gCurrentSession;
        global $gCurrentOrganization, $gCurrentOrgId, $gCurrentUserId;

        $feedService = new CalendarFeedService($gDb);
        $pageUrl = SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/profile/calendar_feeds.php');
        $pageParams = $selectedCategoryUuid !== '' ? array('cat_uuid' => $selectedCategoryUuid) : array();

        // Read visible calendars through the category service so ordering, translation and
        // organization handling stay consistent with the other category selectors.
        $calendarValues = array();
        $categoryService = new CategoryService($gDb, 'EVT');
        foreach ($categoryService->getVisibleCategories() as $category) {
            $categoryName = (string)$category['cat_name'];
            if (Language::isTranslationStringId($categoryName)) {
                $categoryName = $gL10n->get($categoryName);
            }
            $calendarValues[(string)$category['cat_uuid']] = $categoryName;
        }

        $defaultCategoryUuid = $selectedCategoryUuid !== '' && array_key_exists($selectedCategoryUuid, $calendarValues)
            ? $selectedCategoryUuid
            : '';

        $feeds = $feedService->listFeeds((int)$gCurrentOrgId, (int)$gCurrentUserId);
        $dateFormat = $gSettingsManager->getString('system_date');
        $timeFormat = $gSettingsManager->getString('system_time');
        foreach ($feeds as &$feed) {
            $feed['cfd_active'] = CalendarFeed::normalizeActiveValue($feed['cfd_active']);
            if ($feed['cat_name'] !== null && Language::isTranslationStringId((string)$feed['cat_name'])) {
                $feed['cat_name'] = $gL10n->get((string)$feed['cat_name']);
            }
            $feed['calendar_missing'] = (string)$feed['cfd_cat_uuid'] !== '' && $feed['cat_name'] === null;
            $expiresTimestamp = empty($feed['cfd_timestamp_expires']) ? false : strtotime((string)$feed['cfd_timestamp_expires']);
            $feed['is_expired'] = $expiresTimestamp !== false && $expiresTimestamp <= time();
            $feed['url'] = $feedService->buildFeedUrl($gCurrentOrganization, (string)$feed['cfd_cat_uuid']);
            $feed['create_display'] = $this->formatTimestamp($feed['cfd_timestamp_create'], $dateFormat, $timeFormat);
            $feed['last_used_display'] = $this->formatTimestamp($feed['cfd_timestamp_last_used'], $dateFormat, $timeFormat);
            $feed['expires_display'] = $this->formatTimestamp($feed['cfd_timestamp_expires'], $dateFormat, $timeFormat);
        }
        unset($feed);

        $template = 'modules/profile.calendar-feeds.tpl';
        $createForm = new FormPresenter(
            'adm_calendar_feed_create_form',
            $template,
            SecurityUtils::encodeUrl($pageUrl, array_merge($pageParams, array('mode' => 'create'))),
            options: array('type' => 'vertical')
        );
        $createForm->addInput(
            'cfd_name',
            $gL10n->get('SYS_NAME'),
            '',
            array('property' => FormPresenter::FIELD_REQUIRED, 'maxLength' => 255)
        );
        $createForm->addSelectBox(
            'cfd_cat_uuid',
            $gL10n->get('SYS_CALENDAR'),
            $calendarValues,
            array(
                'defaultValue' => $defaultCategoryUuid,
                'showContextDependentFirstEntry' => true,
                'firstEntry' => $gL10n->get('SYS_ALL_CALENDARS')
            )
        );
        $createForm->addInput(
            'cfd_expires',
            $gL10n->get('SYS_CALENDAR_FEED_EXPIRES'),
            '',
            array('type' => 'date', 'maxLength' => 10, 'helpTextId' => 'SYS_CALENDAR_FEED_EXPIRES_DESC')
        );
        $createForm->addSubmitButton(
            'adm_button_create_feed',
            $gL10n->get('SYS_CALENDAR_FEED_ADD'),
            array('icon' => 'bi-plus-circle-fill')
        );

        $smarty = $this->createSmartyObject();
        $createForm->addToSmarty($smarty);
        $gCurrentSession->addFormObject($createForm);

        $smarty->assign('feeds', $feeds);
        $smarty->assign('newFeed', $newFeed);
        $smarty->assign('loginName', $gCurrentUser->getValue('usr_login_name'));
        $smarty->assign('urlRevoke', SecurityUtils::encodeUrl($pageUrl, array_merge($pageParams, array('mode' => 'revoke'))));
        $smarty->assign('csrfToken', $gCurrentSession->getCsrfToken());

        return $smarty->fetch($contentOnly ? 'modules/profile.calendar-feeds.content.tpl' : $template);
    }

    /**
     * Format a database timestamp for display. Empty or invalid values are shown as an empty
     * string so the template can choose the placeholder.
     * @param mixed $timestamp Database timestamp that should be formatted.
     * @param string $dateFormat Date format configured by the organization.
     * @param string $timeFormat Time format configured by the organization.
     * @return string Returns the formatted timestamp or an empty string.
     */
    private function formatTimestamp(mixed $timestamp, string $dateFormat, string $timeFormat): string
    {
        if ($timestamp === null || $timestamp === '' || $timestamp === false) {
            return '';
        }

        $dateTime = DateTimeUtils::parseDateTime((string)$timestamp);
        if ($dateTime === null) {
            return '';
        }

        return $dateTime->format($dateFormat . ' ' . $timeFormat);
    }
}
