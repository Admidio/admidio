<?php
/**
 ***********************************************************************************************
 * Manage token based calendar feeds of the current user
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 *
 * Parameters:
 *
 * mode - html   : (Default) show the list of feeds and the form to create a new feed
 *        create : create a new feed and show the token once
 *        revoke : revoke one of the user's feeds
 * cat_uuid - optional: preselect this visible calendar in the create form
 ***********************************************************************************************
 */

use Admidio\Events\Service\CalendarFeedService;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Utils\DateTimeUtils;
use Admidio\Infrastructure\Utils\SecurityUtils;
use Admidio\UI\Presenter\CalendarFeedPresenter;

try {
    require_once(__DIR__ . '/../../system/common.php');
    require(__DIR__ . '/../../system/login_valid.php');

    if ($gSettingsManager->getInt('events_module_enabled') === 0) {
        throw new Exception('SYS_MODULE_DISABLED');
    }
    if (!$gSettingsManager->getBool('events_ical_export_enabled')) {
        throw new Exception('SYS_ICAL_DISABLED');
    }

    header('Content-type: text/html; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    $getMode = admFuncVariableIsValid($_GET, 'mode', 'string', array(
        'defaultValue' => 'html',
        'validValues' => array('html', 'create', 'revoke')
    ));
    $getCatUuid = admFuncVariableIsValid($_GET, 'cat_uuid', 'uuid');

    $orgId = (int)$gCurrentOrgId;
    $userId = (int)$gCurrentUserId;
    $feedService = new CalendarFeedService($gDb);
    $isAjaxResponse = false;
    $newFeed = null;

    if ($getMode === 'create') {
        $createForm = $gCurrentSession->getFormObject((string)($_POST['adm_csrf_token'] ?? ''));
        $formValues = $createForm->validate($_POST);

        $label = trim((string)($formValues['cfd_name'] ?? ''));
        $categoryUuid = (string)($formValues['cfd_cat_uuid'] ?? '');
        $expires = null;
        $expiresValue = trim((string)($formValues['cfd_expires'] ?? ''));
        if ($expiresValue !== '') {
            $expires = DateTimeUtils::parseDate($expiresValue);
            if ($expires === null) {
                throw new Exception('SYS_DATE_INVALID', array('SYS_CALENDAR_FEED_EXPIRES', 'YYYY-MM-DD'));
            }
            $expires->setTime(23, 59, 59);
        }

        $createdFeed = $feedService->createFeed($orgId, $userId, $label, $expires, $categoryUuid);
        $newFeed = array(
            'name' => $label,
            'token' => $createdFeed['token'],
            'url' => $createdFeed['url']
        );
        $isAjaxResponse = true;
    }

    if ($getMode === 'revoke') {
        SecurityUtils::validateCsrfToken((string)($_POST['adm_csrf_token'] ?? ''));
        $feedId = admFuncVariableIsValid($_POST, 'feed_id', 'int', array('requireValue' => true));
        $feedService->revokeFeed($feedId, $userId, $orgId);

        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array(
            'status' => 'success',
            'message' => $gL10n->get('SYS_CALENDAR_FEED_REVOKED')
        ));
        exit();
    }

    $presenter = new CalendarFeedPresenter();
    echo $presenter->createContent($newFeed, $getCatUuid, $isAjaxResponse);
} catch (Throwable $e) {
    $isAjaxResponse = isset($getMode) && in_array($getMode, array('create', 'revoke'), true);
    if (!$isAjaxResponse) {
        $gMessage->showInModalWindow();
    }
    handleException($e, $isAjaxResponse);
}
