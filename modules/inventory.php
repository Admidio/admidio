<?php

// Admidio namespaces
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Utils\SecurityUtils;
use Admidio\Infrastructure\Utils\PhpIniUtils;
use Admidio\Menu\Entity\MenuEntry;
use Admidio\Inventory\Entity\SelectOptions;
use Admidio\Inventory\Service\ExportService;
use Admidio\Inventory\Service\ImportService;
use Admidio\Inventory\Service\ItemFieldService;
use Admidio\Inventory\Service\ItemService;
use Admidio\Inventory\Service\ReservationService;
use Admidio\Inventory\Service\InventoryAccessService;
use Admidio\Inventory\Entity\Reservation;
use Admidio\Infrastructure\Utils\FileSystemUtils;
use Admidio\UI\Presenter\InventoryFieldsPresenter;
use Admidio\UI\Presenter\InventoryImportPresenter;
use Admidio\UI\Presenter\InventoryItemPresenter;
use Admidio\UI\Presenter\InventoryBorrowPresenter;
use Admidio\UI\Presenter\InventoryPresenter;
use Admidio\UI\Presenter\InventoryReservationPresenter;
use Ramsey\Uuid\Uuid;

/**
 ***********************************************************************************************
 * Overview and maintenance of all item fields
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 *
 *  Parameters:
 *
 *  mode : list     - (default) Show page with a list of all item fields
 *         edit     - Show form to create or edit an item field
 *         save     - Save the data of the form
 *         delete   - Delete an item field
 *         sequence - Change sequence for an item field
 * direction : Direction to change the sequence of the item field
 ***********************************************************************************************
 */

try {
    require_once(__DIR__ . '/../system/common.php');

    // Initialize and check the parameters
    $getMode = admFuncVariableIsValid($_GET, 'mode', 'string', ['defaultValue' => 'list', 'validValues' => ['list', 'borrow_list', 'field_list', 'field_edit', 'field_save', 'field_delete', 'check_option_entry_status', 'delete_option_entry', 'sequence', 'item_edit', 'item_edit_borrow', 'item_save', 'reservation_list', 'reservation_request', 'reservation_request_save', 'reservation_approve', 'reservation_reject', 'reservation_cancel', 'reservation_withdraw', 'item_delete_explain_msg', 'item_delete_keeper_explain_msg', 'item_retire', 'item_reinstate', 'item_delete', 'item_picture_show', 'item_picture_show_modal', 'item_picture_choose', 'item_picture_upload', 'item_picture_review', 'item_picture_save', 'item_picture_delete', 'import_file_selection', 'import_read_file', 'import_assign_fields', 'import_items', 'print_preview', 'print_xlsx', 'print_ods', 'print_csv-ms', 'print_csv-oo', 'print_pdf', 'print_pdfl']]);
    $getinfUUID = admFuncVariableIsValid($_GET, 'uuid', 'uuid');
    $getOptionID = admFuncVariableIsValid($_GET, 'option_id', 'int', array('defaultValue' => 0));
    $getFieldName = admFuncVariableIsValid($_GET, 'field_name', 'string', array('defaultValue' => "", 'directOutput' => true));
    $getiniUUID = admFuncVariableIsValid($_GET, 'item_uuid', 'uuid');
    $postCopyNumber = admFuncVariableIsValid($_POST, 'item_copy_number', 'numeric', array('defaultValue' => 1));
    $postCopyField = admFuncVariableIsValid($_POST, 'item_copy_field', 'int', array('defaultValue' => 0));
    $postRedirect = admFuncVariableIsValid($_POST, 'redirect', 'numeric', array('defaultValue' => 1));
    $postImported = admFuncVariableIsValid($_POST, 'imported', 'bool', array('defaultValue' => false));
    $getCopy = admFuncVariableIsValid($_GET, 'copy', 'bool', array('defaultValue' => false));
    $getRetired = admFuncVariableIsValid($_GET, 'item_retired', 'bool', array('defaultValue' => false));
    $getRedirectToImport = admFuncVariableIsValid($_GET, 'redirect_to_import', 'bool', array('defaultValue' => false));
    $getItemUUIDs = admFuncVariableIsValid($_GET, 'item_uuids', 'array', array('defaultValue' => array()));
    if (!is_array($getItemUUIDs)) {
        throw new Exception('SYS_INVALID_PAGE_VIEW');
    }
    if (empty($getItemUUIDs)) {
        $getItemUUIDs = admFuncVariableIsValid($_POST, 'uuids', 'array', array('defaultValue' => array()));
        if (!is_array($getItemUUIDs)) {
            throw new Exception('SYS_INVALID_PAGE_VIEW');
        }
        $getItemUUIDs = array_map(function ($uuid) {
            return is_string($uuid) ? preg_replace('/^adm_inventory_item_/', '', $uuid) : $uuid;
        }, $getItemUUIDs);
    }
    foreach ($getItemUUIDs as $itemUuid) {
        if (!is_string($itemUuid) || !Uuid::isValid($itemUuid)) {
            throw new Exception('SYS_INVALID_PAGE_VIEW');
        }
    }
    $getBorrowed = admFuncVariableIsValid($_GET, 'item_borrowed', 'bool', array('defaultValue' => false));
    $getNewPicture = admFuncVariableIsValid($_GET, 'new_picture', 'bool', array('defaultValue' => false));
    $getReservationUUID = admFuncVariableIsValid($_GET, 'reservation_uuid', 'uuid');

    // check if module is active
    InventoryPresenter::checkModuleAccess();

    // Public inventory access may expose the item list and, if explicitly configured, the guest
    // reservation request. All management pages and their endpoints require an authenticated user.
    $guestAccessibleModes = ['list', 'item_picture_show', 'item_picture_show_modal', 'reservation_request', 'reservation_request_save'];
    if (!$gValidLogin && !in_array($getMode, $guestAccessibleModes, true)) {
        throw new Exception('SYS_NO_RIGHTS');
    }

    $administratorModes = ['import_file_selection', 'import_read_file', 'import_assign_fields', 'import_items'];
    if (in_array($getMode, $administratorModes, true) && !$gCurrentUser->isAdministratorInventory()) {
        throw new Exception('SYS_NO_RIGHTS');
    }

    // when saving folders, check whether the subfolder in adm_my_files exists with the corresponding rights
    if ((int)$gSettingsManager->get('inventory_item_picture_storage') === 1) {
        // Create folder for item pictures in adm_my_files if necessary
        FileSystemUtils::createDirectoryIfNotExists(ADMIDIO_PATH . FOLDER_DATA . '/inventory_item_pictures');
    }

    switch ($getMode) {
        case 'list':
            $headline = $gL10n->get('SYS_INVENTORY');
            $gNavigation->addStartUrl(CURRENT_URL, $headline, 'bi-box-seam-fill');
            $page = new InventoryPresenter();
            $page->setHeadline($headline);
            $page->setContentFullWidth();
            $page->createList();
            $page->show();
            break;
#region fields
        case 'field_list':
            // check if user has admin rights for inventory
            if (!$gCurrentUser->isAdministratorInventory()) {
                throw new Exception('SYS_NO_RIGHTS');
            }

            $headline = $gL10n->get('SYS_INVENTORY_ITEMFIELDS');
            $gNavigation->addUrl(CURRENT_URL, $headline);
            $itemFields = new InventoryFieldsPresenter('adm_inventory_item_fields');
            $itemFields->setHeadline($headline);
            $itemFields->createList();
            $itemFields->show();
            break;

        case 'field_edit':
            // check if user has admin rights for inventory
            if (!$gCurrentUser->isAdministratorInventory()) {
                throw new Exception('SYS_NO_RIGHTS');
            }

            // set headline of the script
            if ($getinfUUID !== '') {
                $headline = $gL10n->get('SYS_INVENTORY_ITEMFIELD_EDIT');
            } else {
                $headline = $gL10n->get('SYS_INVENTORY_ITEMFIELD_CREATE');
            }

            $gNavigation->addUrl(CURRENT_URL, $headline);
            $itemFields = new InventoryFieldsPresenter('adm_item_fields_edit');
            $itemFields->setHeadline($headline);
            $itemFields->createEditForm($getinfUUID, $getFieldName);
            $itemFields->show();
            break;

        case 'field_save':
            // check if user has admin rights for inventory
            if (!$gCurrentUser->isAdministratorInventory()) {
                throw new Exception('SYS_NO_RIGHTS');
            }

            $itemFieldService = new ItemFieldService($gDb, $getinfUUID);
            $itemFieldService->save();

            $gNavigation->deleteLastUrl();
            echo json_encode(array('status' => 'success', 'url' => $gNavigation->getUrl()));
            break;

        case 'field_delete':
            // check if user has admin rights for inventory
            if (!$gCurrentUser->isAdministratorInventory()) {
                throw new Exception('SYS_NO_RIGHTS');
            }

            // check the CSRF token of the form against the session token
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);

            $itemFieldService = new ItemFieldService($gDb, $getinfUUID);
            $itemFieldService->delete();

            echo json_encode(array('status' => 'success', 'message' => $gL10n->get('SYS_INVENTORY_ITEMFIELD_DELETED')));
            break;

        case 'check_option_entry_status':
            // check if user has admin rights for inventory
            if (!$gCurrentUser->isAdministratorInventory()) {
                throw new Exception('SYS_NO_RIGHTS');
            }

            // check the CSRF token of the form against the session token
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);

            $status = 'error';
            // check if the option entry has any dependencies in the database
            if ($getOptionID > 0) {
                $itemFieldService = new ItemFieldService($gDb, $getinfUUID);

                $option = new SelectOptions($gDb, $itemFieldService->getFieldID());
                if ($option->isOptionUsed($getOptionID)) {
                    // if the option is used in a profile field, then it cannot be deleted
                    $status = 'used';
                } else {
                    // option entry can be deleted
                    $status = 'unused';
                }
            }
            echo json_encode(array('status' => $status));
            break;

        case 'delete_option_entry':
            // check if user has admin rights for inventory
            if (!$gCurrentUser->isAdministratorInventory()) {
                throw new Exception('SYS_NO_RIGHTS');
            }

            // check the CSRF token of the form against the session token
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);

            $status = 'error';
            // check if the option entry has any dependencies in the database
            if ($getOptionID > 0) {
                $itemFieldService = new ItemFieldService($gDb, $getinfUUID);

                $option = new SelectOptions($gDb, $itemFieldService->getFieldID());
                // delete the option entry
                $option->deleteOption($getOptionID);
                $status = 'success';
            }
            echo json_encode(array('status' => $status));
            break;

        case 'sequence':
            // check if user has admin rights for inventory
            if (!$gCurrentUser->isAdministratorInventory()) {
                throw new Exception('SYS_NO_RIGHTS');
            }

            // Update menu entry sequence
            $postDirection = admFuncVariableIsValid($_POST, 'direction', 'string', array('validValues' => array(MenuEntry::MOVE_UP, MenuEntry::MOVE_DOWN)));
            $getOrder = admFuncVariableIsValid($_GET, 'order', 'array');

            // check the CSRF token of the form against the session token
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);

            $itemFieldService = new ItemFieldService($gDb, $getinfUUID);

            if (!empty($getOrder)) {
                // set new order (drag and drop)
                $ret = $itemFieldService->setSequence(explode(',', $getOrder));
            } else {
                $ret = $itemFieldService->moveSequence($postDirection);
            }

            echo json_encode(array('status' => ($ret ? 'success' : 'error')));
            break;
#endregion
#region items
        case 'item_edit':
            // set headline of the script
            if ($getiniUUID !== '' && $getCopy) {
                $headline = $gL10n->get('SYS_INVENTORY_ITEM_COPY');
            } elseif (count($getItemUUIDs) > 1) {
                $headline = $gL10n->get('SYS_INVENTORY_ITEMS_EDIT');
            } elseif ($getiniUUID !== '' || count($getItemUUIDs) === 1) {
                $headline = $gL10n->get('SYS_INVENTORY_ITEM_EDIT');
                // set the item uuid to the single selected item
                if (count($getItemUUIDs) === 1) {
                    $getiniUUID = $getItemUUIDs[0];
                }
            } else {
                $headline = $gL10n->get('SYS_INVENTORY_ITEM_CREATE');
            }

            $gNavigation->addUrl(CURRENT_URL, $headline);

            if (count($getItemUUIDs) > 1) {
                $item = new InventoryItemPresenter('adm_items_edit');
                $item->setHeadline($headline);
                $item->createEditItemsForm($getItemUUIDs);
            } else {
                $item = new InventoryItemPresenter('adm_item_edit');
                $item->setHeadline($headline);
                $item->createEditForm($getiniUUID, $getCopy);
            }

            $item->show();
            break;

        case 'item_edit_borrow':
            // set headline of the script
            if ($getBorrowed) {
                $headline = $gL10n->get('SYS_INVENTORY_ITEM_RETURN');
            } else {
                $headline = $gL10n->get('SYS_INVENTORY_ITEM_BORROW');
            }
            $gNavigation->addUrl(CURRENT_URL, $headline);
            $item = new InventoryItemPresenter('adm_item_edit_borrow');
            $item->setHeadline($headline);
            $item->createEditBorrowForm($getiniUUID, $getReservationUUID, $getBorrowed);
            $item->show();
            break;

        case 'borrow_list':
            $headline = $gL10n->get('SYS_BORROWINGS');
            $gNavigation->addUrl(CURRENT_URL, $headline);
            $borrowing = new InventoryBorrowPresenter();
            $borrowing->setHeadline($headline);
            $borrowing->setContentFullWidth();
            $borrowing->createList();
            $borrowing->show();
            break;

        case 'reservation_request':
            $headline = $gL10n->get('SYS_RESERVATION_REQUEST');
            $gNavigation->addUrl(CURRENT_URL, $headline);
            $reservation = new InventoryItemPresenter('adm_inventory_reservation_request');
            $reservation->setHeadline($headline);
            $reservation->createReservationRequestForm($getiniUUID);
            $reservation->show();
            break;

        case 'reservation_list':
            $headline = $gL10n->get('SYS_RESERVATIONS');
            $gNavigation->addUrl(CURRENT_URL, $headline);
            $reservations = new InventoryReservationPresenter();
            $reservations->setHeadline($headline);
            $reservations->setContentFullWidth();
            $reservations->createList();
            $reservations->show();
            break;

        case 'reservation_request_save':
            $reservationForm = $gCurrentSession->getFormObject($_POST['adm_csrf_token']);
            $values = $reservationForm->validate($_POST);
            $reservationItemUUID = $getiniUUID !== '' ? $getiniUUID : ($values['reservation_item_uuid'] ?? '');
            $item = new \Admidio\Inventory\Entity\Item($gDb);
            if ($reservationItemUUID === '' || !$item->readDataByUuid($reservationItemUUID)) {
                throw new Exception('SYS_INVALID_PAGE_VIEW');
            }
            $begin = new DateTime($values['reservation_begin'] . ' ' . $values['reservation_begin_time']);
            $end = new DateTime($values['reservation_end'] . ' ' . $values['reservation_end_time']);
            $service = new ReservationService($gDb);
            $guestName = trim(($values['guest_first_name'] ?? '') . ' ' . ($values['guest_last_name'] ?? ''));
            $reservation = $service->request(
                (int) $item->getValue('ini_id'),
                $begin,
                $end,
                $guestName,
                $values['guest_email'] ?? '',
                null,
                $values['reservation_comment'] ?? '',
            );
            $gNavigation->deleteLastUrl();
            $messageId = $reservation->getValue('ivr_status') === Reservation::STATUS_APPROVED
                ? 'SYS_RESERVATION_REQUEST_APPROVED'
                : 'SYS_RESERVATION_REQUEST_SUBMITTED';
            echo json_encode(['status' => 'success', 'message' => $gL10n->get($messageId), 'url' => $gNavigation->getUrl()]);
            break;

        case 'reservation_approve':
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);
            $reservation = new Reservation($gDb);
            if (!$reservation->readDataByUuid($getReservationUUID)) {
                throw new Exception('SYS_INVALID_PAGE_VIEW');
            }
            (new ReservationService($gDb))->approve($reservation);
            echo json_encode(['status' => 'success', 'message' => $gL10n->get('SYS_SAVE_DATA')]);
            break;

        case 'reservation_reject':
        case 'reservation_cancel':
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);
            $reservation = new Reservation($gDb);
            if (!$reservation->readDataByUuid($getReservationUUID)) {
                throw new Exception('SYS_INVALID_PAGE_VIEW');
            }
            (new ReservationService($gDb))->changeStatus(
                $reservation,
                $getMode === 'reservation_reject' ? Reservation::STATUS_REJECTED : Reservation::STATUS_CANCELLED,
            );
            echo json_encode(['status' => 'success', 'message' => $gL10n->get('SYS_SAVE_DATA')]);
            break;

        case 'reservation_withdraw':
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);
            $reservation = new Reservation($gDb);
            if (!$reservation->readDataByUuid($getReservationUUID)) {
                throw new Exception('SYS_INVALID_PAGE_VIEW');
            }
            (new ReservationService($gDb))->withdraw($reservation);
            echo json_encode(['status' => 'success', 'message' => $gL10n->get('SYS_SAVE_DATA')]);
            break;

        case 'item_save':
            if ($getiniUUID !== '' && $getCopy) {
                $getiniUUID = '';
                $message = $gL10n->get('SYS_INVENTORY_ITEM_COPIED');
            } elseif (count($getItemUUIDs) > 0) {
                $message = $gL10n->get('SYS_INVENTORY_SELECTION_EDITED');
            } elseif ($getiniUUID !== '') {
                $message = $gL10n->get('SYS_INVENTORY_ITEM_EDITED');
            } else {
                $message = $gL10n->get('SYS_INVENTORY_ITEM_CREATED');
            }

            $reservation = null;
            $itemId = 0;
            if ($getReservationUUID !== '') {
                $reservation = new Reservation($gDb);
                $item = new \Admidio\Inventory\Entity\Item($gDb);
                if (!$reservation->readDataByUuid($getReservationUUID)
                    || !$item->readDataByUuid($getiniUUID)
                    || (int) $reservation->getValue('ivr_ini_id') !== (int) $item->getValue('ini_id')) {
                    throw new Exception('SYS_INVALID_PAGE_VIEW');
                }

                $expectedReservationStatus = $getBorrowed ? Reservation::STATUS_BORROWED : Reservation::STATUS_APPROVED;
                if ((!$getBorrowed && !InventoryAccessService::canManageReservationItem((int) $item->getValue('ini_id')))
                    || $reservation->getValue('ivr_status') !== $expectedReservationStatus) {
                    throw new Exception('SYS_NO_RIGHTS');
                }
                $itemId = (int) $item->getValue('ini_id');
            } elseif ($getBorrowed && $getiniUUID !== '') {
                $item = new \Admidio\Inventory\Entity\Item($gDb);
                if (!$item->readDataByUuid($getiniUUID)) {
                    throw new Exception('SYS_INVALID_PAGE_VIEW');
                }
                $itemId = (int) $item->getValue('ini_id');
            }

            $gDb->startTransaction();
            try {
                $reservationService = ($reservation instanceof Reservation || $itemId > 0) ? new ReservationService($gDb) : null;
                if ($reservationService !== null && !$getBorrowed) {
                    $reservationService->assertCanStartBorrowing($reservation);
                }

                if (count($getItemUUIDs) > 0) {
                    foreach ($getItemUUIDs as $itemUuid) {
                        $itemService = new ItemService($gDb, $itemUuid, $postCopyField, $postCopyNumber, $postImported);
                        $itemService->save(true);
                    }
                } else {
                    $itemService = new ItemService($gDb, $getiniUUID, $postCopyField, $postCopyNumber, $postImported);
                    $itemService->save();
                }

                if ($reservationService !== null) {
                    if ($getBorrowed) {
                        if ($reservation instanceof Reservation) {
                            $reservationService->finishBorrowing($reservation);
                        } else {
                            $reservationService->finishBorrowingForItem($itemId);
                        }
                    } else {
                        $reservationService->startBorrowing($reservation, false);
                    }
                }
                $gDb->endTransaction();
            } catch (\Throwable $exception) {
                $gDb->rollback();
                throw $exception;
            }

            $gNavigation->deleteLastUrl();
            echo json_encode(array('status' => 'success', 'message' => $message, 'url' => $gNavigation->getUrl()));
            break;

        case 'item_delete_explain_msg':
            foreach (count($getItemUUIDs) > 0 ? $getItemUUIDs : [$getiniUUID] as $itemUuid) {
                if (!(new ItemService($gDb, $itemUuid))->isEditable()) {
                    throw new Exception('SYS_NO_RIGHTS');
                }
            }

            // check if all items are shown
            $showAll = admFuncVariableIsValid($_GET, 'items_filter_status', 'int', array('defaultValue' => 1)) === 0;
            if (count($getItemUUIDs) > 0) {
                $reinstateOnClick = 'callUrlHideElements(\'adm_inventory_item_\', [\'' . implode('\', \'', $getItemUUIDs) . '\'], \'' . SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/inventory.php', array('mode' => 'item_reinstate')) . '\', \'' . $gCurrentSession->getCsrfToken() . '\'' . ($showAll ? ', \'refreshInventoryTable\'' : '') . ')';
                $retireOnClick = 'callUrlHideElements(\'adm_inventory_item_\', [\'' . implode('\', \'', $getItemUUIDs) . '\'], \'' . SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/inventory.php', array('mode' => 'item_retire')) . '\', \'' . $gCurrentSession->getCsrfToken() . '\'' . ($showAll ? ', \'refreshInventoryTable\'' : '') . ')';
                $deleteOnClick = 'callUrlHideElements(\'adm_inventory_item_\', [\'' . implode('\', \'', $getItemUUIDs) . '\'], \'' . SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/inventory.php', array('mode' => 'item_delete')) . '\', \'' . $gCurrentSession->getCsrfToken() . '\'' . ($showAll ? ', \'refreshInventoryTable\'' : '') . ')';
                $headerMsg = $gL10n->get('SYS_NOTE');
            } else {
                $retireOnClick = 'callUrlHideElement(\'adm_inventory_item_' . $getiniUUID . '\', \'' . SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/inventory.php', array('mode' => 'item_retire', 'item_uuid' => $getiniUUID)) . '\', \'' . $gCurrentSession->getCsrfToken() . '\'' . ($showAll ? ', \'refreshInventoryTable\'' : '') . ')';
                $deleteOnClick = 'callUrlHideElement(\'adm_inventory_item_' . $getiniUUID . '\', \'' . SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/inventory.php', array('mode' => 'item_delete', 'item_uuid' => $getiniUUID)) . '\', \'' . $gCurrentSession->getCsrfToken() . '\')';
                $headerMsg = $gL10n->get('SYS_INVENTORY_ITEM_DELETE');
            }

            $msg = '
                <div class="modal-header">
                    <h3 class="modal-title">' . $headerMsg . '</h3>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">';
            if (count($getItemUUIDs) > 0) {
                $msg .= '<p><i class="bi bi-arrow-counterclockwise"></i>&nbsp;' . $gL10n->get('SYS_INVENTORY_SELECTION_REINSTATE_DESC', array('SYS_INVENTORY_SELECTION_REINSTATE')) . '</p>';
                $msg .= '<p><i class="bi bi-archive"></i>&nbsp;' . $gL10n->get('SYS_INVENTORY_SELECTION_RETIRE_DESC', array('SYS_INVENTORY_SELECTION_RETIRE')) . '</p>';
                if ($gCurrentUser->isAdministratorInventory()) {
                    $msg .= '<p><i class="bi bi-trash-fill"></i>&nbsp;' . $gL10n->get('SYS_INVENTORY_SELECTION_DELETE_DESC', array('SYS_INVENTORY_SELECTION_DELETE')) . '</p>';
                } else {
                    $msg .= '<p><i class="bi bi-trash-fill"></i>&nbsp;' . $gL10n->get('SYS_INVENTORY_KEEPER_ITEM_DELETE_DESC') . '</p>';
                }
            } else {
                if (!$getRetired) {
                    $msg .= '<p><i class="bi bi-archive"></i>&nbsp;' . $gL10n->get('SYS_INVENTORY_ITEM_RETIRE_DESC', array('SYS_INVENTORY_ITEM_RETIRE')) . '</p>';
                }
                if ($gCurrentUser->isAdministratorInventory()) {
                    $msg .= '<p><i class="bi bi-trash-fill"></i>&nbsp;' . $gL10n->get('SYS_INVENTORY_ITEM_DELETE_DESC', array('SYS_INVENTORY_ITEM_DELETE')) . '</p>';
                }
            }
            $msg .= '</div>
                <div class="modal-footer">';
            if (count($getItemUUIDs) > 0) {
                $msg .= '<button id="adm_button_reinstate" type="button" class="btn btn-primary mr-4" onclick="' . SecurityUtils::encodeHTML($reinstateOnClick) . '">
                        <i class="bi bi-arrow-counterclockwise"></i>' . $gL10n->get('SYS_INVENTORY_SELECTION_REINSTATE') . '</button>';
                $msg .= '<button id="adm_button_retire" type="button" class="btn btn-primary mr-4" onclick="' . SecurityUtils::encodeHTML($retireOnClick) . '">
                        <i class="bi bi-archive"></i>' . $gL10n->get('SYS_INVENTORY_SELECTION_RETIRE') . '</button>';
                if ($gCurrentUser->isAdministratorInventory()) {
                    $msg .= '<button id="adm_button_delete" type="button" class="btn btn-primary" onclick="' . SecurityUtils::encodeHTML($deleteOnClick) . '">
                        <i class="bi bi-trash"></i>' . $gL10n->get('SYS_INVENTORY_SELECTION_DELETE') . '</button>';
                }
            } else {
                if (!$getRetired) {
                    $msg .= '<button id="adm_button_retire" type="button" class="btn btn-primary mr-4" onclick="' . SecurityUtils::encodeHTML($retireOnClick) . '">
                            <i class="bi bi-archive"></i>' . $gL10n->get('SYS_INVENTORY_ITEM_RETIRE') . '</button>';
                }
                if ($gCurrentUser->isAdministratorInventory()) {
                    $msg .= '<button id="adm_button_delete" type="button" class="btn btn-primary" onclick="' . SecurityUtils::encodeHTML($deleteOnClick) . '">
                            <i class="bi bi-trash"></i>' . $gL10n->get('SYS_INVENTORY_ITEM_DELETE') . '</button>';
                }
            }
            $msg .= '<div id="adm_status_message" class="mt-4 w-100"></div>
                </div>';

            echo $msg;
            break;

        case 'item_delete_keeper_explain_msg':
            if (!(new ItemService($gDb, $getiniUUID))->isEditable()) {
                throw new Exception('SYS_NO_RIGHTS');
            }

            // check if all items are shown
            $showAll = admFuncVariableIsValid($_GET, 'items_filter_status', 'int', array('defaultValue' => 1)) === 0;
            $retireOnClick = 'callUrlHideElement(\'adm_inventory_item_' . $getiniUUID . '\', \'' . SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/inventory.php', array('mode' => 'item_retire', 'item_uuid' => $getiniUUID)) . '\', \'' . $gCurrentSession->getCsrfToken() . '\', ' . ($showAll ?  '\'refreshInventoryTable\'' : '\'\'') . ')';
            $msg = '
                <div class="modal-header">
                    <h3 class="modal-title">' . $gL10n->get('SYS_INVENTORY_ITEM_RETIRE') . '</h3>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p><i class="bi bi-archive"></i>&nbsp;' . $gL10n->get('SYS_INVENTORY_KEEPER_ITEM_RETIRE_DESC', array('SYS_INVENTORY_KEEPER_ITEM_DELETE_DESC')) . '</p>
                </div>
                <div class="modal-footer">
                <button id="adm_button_retire" type="button" class="btn btn-primary mr-4" onclick="' . $retireOnClick . '">
                        <i class="bi bi-archive"></i>' . $gL10n->get('SYS_INVENTORY_ITEM_RETIRE') . '</button>
                <div id="adm_status_message" class="mt-4 w-100"></div>
                </div>';

            echo $msg;
            break;

        case 'item_retire':
            // check the CSRF token of the form against the session token
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);
            if (count($getItemUUIDs) > 0) {
                foreach ($getItemUUIDs as $itemUuid) {
                    $itemService = new ItemService($gDb, $itemUuid);
                    $itemService->retireItem();
                }
                echo json_encode(array('status' => 'success', 'message' => $gL10n->get('SYS_INVENTORY_SELECTION_RETIRED')));
            } else {
                $itemService = new ItemService($gDb, $getiniUUID);
                $itemService->retireItem();
                echo json_encode(array('status' => 'success', 'message' => $gL10n->get('SYS_INVENTORY_ITEM_RETIRED')));
            }

            break;

        case 'item_reinstate':
            // check the CSRF token of the form against the session token
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);
            if (count($getItemUUIDs) > 0) {
                foreach ($getItemUUIDs as $itemUuid) {
                    $itemService = new ItemService($gDb, $itemUuid);
                    $itemService->reinstateItem();
                }
                echo json_encode(array('status' => 'success', 'message' => $gL10n->get('SYS_INVENTORY_SELECTION_REINSTATED')));
            } else {
                $itemService = new ItemService($gDb, $getiniUUID);
                $itemService->reinstateItem();
                echo json_encode(array('status' => 'success', 'message' => $gL10n->get('SYS_INVENTORY_ITEM_REINSTATED')));
            }

            break;

        case 'item_delete':
            // check the CSRF token of the form against the session token
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);

            // check if user has admin rights for inventory
            if (!$gCurrentUser->isAdministratorInventory()) {
                throw new Exception('SYS_NO_RIGHTS');
            }

            if (count($getItemUUIDs) > 0) {
                foreach ($getItemUUIDs as $itemUuid) {
                    $itemService = new ItemService($gDb, $itemUuid);
                    $itemService->delete();
                }
                echo json_encode(array('status' => 'success', 'message' => $gL10n->get('SYS_INVENTORY_SELECTION_DELETED')));
            } else {
                $itemService = new ItemService($gDb, $getiniUUID);
                $itemService->delete();

                echo json_encode(array('status' => 'success', 'message' => $gL10n->get('SYS_INVENTORY_ITEM_DELETED')));
            }
            break;
#endregion
#region item pictures
        case 'item_picture_show':
            $itemService = new ItemService($gDb, $getiniUUID);
            $itemService->showItemPicture($getNewPicture);
            break;

        case 'item_picture_show_modal':
            $msg = '
                <div class="modal-header">
                    <h3 class="modal-title">' . $gL10n->get('SYS_INVENTORY_ITEM_PICTURE') . '</h3>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body text-center">
                    <img id="adm_inventory_item_picture" class="rounded" src="' . SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/inventory.php', array('mode' => 'item_picture_show', 'item_uuid' => $getiniUUID)) . '" alt="' . $gL10n->get('SYS_INVENTORY_ITEM_PICTURE_CURRENT') . '" />
                </div>';

            echo $msg;
            break;

        case 'item_picture_choose':
            $headline = $gL10n->get('SYS_INVENTORY_ITEM_PICTURE_CHOOSE');
            $gNavigation->addUrl(CURRENT_URL, $headline);

            $item = new InventoryItemPresenter('adm_item_picture_choose');
            $item->setHeadline($headline);
            $item->createPictureChooseForm($getiniUUID);
            $item->show();
            break;

        case 'item_picture_upload':
            $itemService = new ItemService($gDb, $getiniUUID);
            $itemService->uploadItemPicture();

            echo json_encode(array('status' => 'success', 'url' => SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/inventory.php', array('mode' => 'item_picture_review', 'item_uuid' => $getiniUUID))));
            break;

        case 'item_picture_review':
            $headline = $gL10n->get('SYS_INVENTORY_ITEM_PICTURE_REVIEW');
            $gNavigation->addUrl(CURRENT_URL, $headline);

            $item = new InventoryItemPresenter('adm_item_picture_review');
            $item->setHeadline($headline);
            $item->createPictureReviewForm($getiniUUID);
            $item->show();
            break;

        case 'item_picture_save':
            $itemService = new ItemService($gDb, $getiniUUID);
            $itemService->saveItemPicture();

            // back to the home page
            // if url stack is bigger than 2 then delete until the edit page is reached
            while (count($gNavigation->getStack()) > 2) {
                $gNavigation->deleteLastUrl();
            }
            echo json_encode(array('status' => 'success', 'message' => $gL10n->get('SYS_INVENTORY_ITEM_PICTURE_SAVED'), 'url' => $gNavigation->getUrl()));
            break;

        case 'item_picture_delete':
            // check the CSRF token of the form against the session token
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);

            $itemService = new ItemService($gDb, $getiniUUID);
            $itemService->deleteItemPicture();

            echo json_encode(array('status' => 'success', 'message' => $gL10n->get('SYS_INVENTORY_ITEM_PICTURE_DELETED'), 'url' => $gNavigation->getUrl()));
            break;
#endregion
#region import
        case 'import_file_selection':
            // check if file_uploads is set to ON in the current server settings...
            if (!PhpIniUtils::isFileUploadEnabled()) {
                $gMessage->show($gL10n->get('SYS_SERVER_NO_UPLOAD'));
                // => EXIT
                break;
            }

            $headline = $gL10n->get('SYS_IMPORT');
            $gNavigation->addUrl(CURRENT_URL, $headline);

            $import = new InventoryImportPresenter('adm_inventory_import');
            $import->setHeadline($headline);
            $import->createImportFileSelectionForm();
            $import->show();
            break;

        case 'import_read_file':
            $importService = new ImportService();
            $importService->readImportFile();
            echo json_encode(array('status' => 'success', 'url' => SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/inventory.php', array('mode' => 'import_assign_fields'))));
            break;

        case 'import_assign_fields':
            $headline = $gL10n->get('SYS_ASSIGN_FIELDS');
            $gNavigation->addUrl(CURRENT_URL, $headline);

            $import = new InventoryImportPresenter('adm_inventory_import_assign_fields');
            $import->setHeadline($headline);
            $import->createAssignFieldsForm();
            $import->show();
            break;

        case 'import_items':
            $importService = new ImportService();
            $retStr = $importService->importItems();

            $gNavigation->deleteLastUrl();

            // Go back to item view
            if ($gNavigation->count() > 1) {
                $gNavigation->deleteLastUrl();
            }

            // Unset the import request session
            if (isset($_SESSION['import_csv_request'])) {
                unset($_SESSION['import_csv_request']);
            }

            // Unset the import data session
            if (isset($_SESSION['import_data'])) {
                unset($_SESSION['import_data']);
            }

            echo json_encode(array('status' => $retStr['success'], 'message' => $retStr['message'], 'url' => $gNavigation->getUrl()));
            break;
#endregion
#region print
        case 'print_preview':
            $headline = $gL10n->get('SYS_INVENTORY');
            $page = new InventoryPresenter();
            $page->setHeadline($headline);
            $page->setPrintMode();
            $page->createList();
            $page->show();
            break;

        case 'print_xlsx':
        case 'print_ods':
        case 'print_csv-ms':
        case 'print_csv-oo':
        case 'print_pdf':
        case 'print_pdfl':
            $export = new ExportService();
            $exportMode = str_replace('print_', '', $getMode);
            $export->createExport($exportMode);
            break;
#endregion
        default:
            $gMessage->show($gL10n->get('SYS_INVALID_PAGE_VIEW'));
            break;
    }
} catch (Throwable $e) {
    handleException($e, in_array($getMode, ['field_save', 'field_delete', 'check_option_entry_status', 'delete_option_entry', 'sequence', 'item_save', 'reservation_request_save', 'reservation_approve', 'reservation_reject', 'reservation_cancel', 'reservation_withdraw', 'item_delete_explain_msg', 'item_delete_keeper_explain_msg', 'item_retire', 'item_reinstate', 'item_delete', 'item_picture_show', 'item_picture_show_modal', 'item_picture_upload', 'item_picture_save', 'item_picture_delete', 'import_read_file', 'import_items']));
}
