<?php
/**
 ***********************************************************************************************
 * Show content of the documents module and handle the navigation
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 *
 * Parameters:
 *
 * mode : list          - Show all documents and files of the current folder
 *     new_folder       - Show form to create a new folder
 *     new_folder_save  - Save the data of the new folder form
 *     folder_rename    - Show form to edit the current folder or create a new folder
 *     folder_rename_save - Save the data of the folder edit form
 *     folder_delete    - Delete the selected folder with all files and subfolders
 *     file_rename      - Show form to edit the current folder or create a new folder
 *     file_rename_save - Save the data of the file edit form
 *     move             - Move a file or folder to another folder
 *     move_save        - Move a file or folder to another folder
 *     permissions      - Show form to set the permissions of the current folder
 *     permissions_save - Save the data of the permissions form
 *     add              - Add unmanaged file or folder to database
 *     download         - Download a file
 * folder_uuid        : UUID of the folder that should be shown, edited or saved
 * file_uuid          : UUID of the file that should be edited
 * name               : Name of un unmanaged file or folder that should be added to the database
 * view               : Could be set in **download+* mode. If set to true, then the file output will directly be shown in the browser.
 ***********************************************************************************************
 */

use Admidio\Documents\Entity\File;
use Admidio\Documents\Entity\Folder;
use Admidio\Documents\Service\DocumentsService;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Utils\SecurityUtils;
use Admidio\UI\Presenter\DocumentsPresenter;

try {
    require_once(__DIR__ . '/../system/common.php');

    // Initialize and check the parameters
    $getMode = admFuncVariableIsValid($_GET, 'mode', 'string',
        array(
            'defaultValue' => 'list',
            'validValues' => array(
                'list',
                'new_folder',
                'new_folder_save',
                'folder_rename',
                'folder_rename_save',
                'folder_delete',
                'file_rename',
                'file_rename_save',
                'file_delete',
                'move',
                'move_save',
                'permissions',
                'permissions_save',
                'add',
                'download')
        )
    );
    $getFolderUUID = admFuncVariableIsValid($_GET, 'folder_uuid', 'uuid');
    $getFileUUID = admFuncVariableIsValid($_GET, 'file_uuid', 'uuid');

    // Check if the module is activated
    if ($gSettingsManager->getInt('documents_files_module_enabled') === 0) {
        throw new Exception('SYS_MODULE_DISABLED');
    } elseif ($gSettingsManager->getInt('documents_files_module_enabled') === 2 && !$gValidLogin) {
        throw new Exception('SYS_NO_RIGHTS');
    }

    if ($getMode != 'list' && $getMode != 'download') {
        if ($getFileUUID !== '') {
            // when file UUID is set then read the folder of that file from database and check the rights
            $file = new File($gDb);
            $file->readDataByUuid($getFileUUID);
            $getFolderUUID = $file->getValue('fol_uuid');
        }
        // check the rights of the current folder
        // user must be administrator or must have the right to upload files
        $folder = new Folder($gDb);
        $folder->getFolderForDownload($getFolderUUID);

        if (!$folder->hasUploadRight()) {
            $gMessage->show($gL10n->get('SYS_NO_RIGHTS'));
            // => EXIT
        }
    }

    switch ($getMode) {
        case 'list':
            // create an HTML page object
            $page = new DocumentsPresenter($getFolderUUID);
            $page->createList();
            if ($getFolderUUID !== '') {
                // The breadcrumb should show the path of the folder in the folder hierarchy and not the
                // order in which the user visited the folders, so rebuild it from the parent folders.
                $folder = new Folder($gDb);
                $folder->readDataByUuid($getFolderUUID);
                $parentFolders = array();
                $parentFolderId = (int)$folder->getValue('fol_fol_id_parent');
                while ($parentFolderId > 0) {
                    $parentFolder = new Folder($gDb, $parentFolderId);
                    $parentFolderId = (int)$parentFolder->getValue('fol_fol_id_parent');
                    // the root folder is represented by the start page of the module
                    if ($parentFolderId > 0) {
                        array_unshift($parentFolders, $parentFolder);
                    }
                }
                $gNavigation->addStartUrl(ADMIDIO_URL . FOLDER_MODULES . '/documents-files.php', $gL10n->get('SYS_DOCUMENTS_FILES'), 'bi-file-earmark-arrow-down-fill');
                foreach ($parentFolders as $parentFolder) {
                    $gNavigation->addUrl(
                        SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/documents-files.php', array('folder_uuid' => $parentFolder->getValue('fol_uuid'))),
                        $parentFolder->getValue('fol_name')
                    );
                }
                $gNavigation->addUrl(CURRENT_URL, $page->getHeadline());
            } else {
                $gNavigation->addStartUrl(CURRENT_URL, $page->getHeadline(), 'bi-file-earmark-arrow-down-fill');
            }
            $page->show();
            break;

        case 'new_folder':
            // create an HTML page object
            $page = new DocumentsPresenter($getFolderUUID);
            $page->createFolderNewForm();
            $gNavigation->addUrl(CURRENT_URL, $page->getHeadline());
            $page->show();
            break;

        case 'new_folder_save':
            $documentsService = new DocumentsService($gDb, $getFolderUUID);
            $documentsService->saveNewFolder();

            $gNavigation->deleteLastUrl();
            echo json_encode(array('status' => 'success', 'url' => $gNavigation->getUrl()));
            break;

        case 'folder_rename':
            $page = new DocumentsPresenter($getFolderUUID);
            $page->createFolderRenameForm();
            $gNavigation->addUrl(CURRENT_URL, $page->getHeadline());
            $page->show();
            break;

        case 'folder_rename_save':
            $documentsService = new DocumentsService($gDb, $getFolderUUID);
            $documentsService->renameFolder();

            $gNavigation->deleteLastUrl();
            echo json_encode(array('status' => 'success', 'url' => $gNavigation->getUrl()));
            break;

        case 'folder_delete':
            if ($getFolderUUID === '') {
                // the uuid of the current folder must be set
                throw new Exception('SYS_INVALID_PAGE_VIEW');
            } else {
                SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);

                $folder = new Folder($gDb);
                $folder->getFolderForDownload($getFolderUUID);

                $folder->delete();
                echo json_encode(array('status' => 'success'));
            }
            break;

        case 'file_rename':
            $page = new DocumentsPresenter($getFolderUUID);
            $page->createFileRenameForm($getFileUUID);
            $gNavigation->addUrl(CURRENT_URL, $page->getHeadline());
            $page->show();
            break;

        case 'file_rename_save':
            $documentsService = new DocumentsService($gDb, $getFolderUUID);
            $documentsService->renameFile($getFileUUID);

            $gNavigation->deleteLastUrl();
            echo json_encode(array('status' => 'success', 'url' => $gNavigation->getUrl()));
            break;

        case 'file_delete':
            if ($getFileUUID === '') {
                // if no file id was set then show error
                throw new Exception('SYS_INVALID_PAGE_VIEW');
            } else {
                SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);

                $file = new File($gDb);
                $file->getFileForDownload($getFileUUID);

                $file->delete();
                echo json_encode(array('status' => 'success'));
            }
            break;

        case 'move':
            $page = new DocumentsPresenter($getFolderUUID);
            $page->createFolderFileMoveForm($getFileUUID);
            $gNavigation->addUrl(CURRENT_URL, $page->getHeadline());
            $page->show();
            break;

        case 'move_save':
            // check form field input and sanitized it from malicious content
            $documentsFilesMoveForm = $gCurrentSession->getFormObject($_POST['adm_csrf_token']);
            $formValues = $documentsFilesMoveForm->validate($_POST);

            if ($getFileUUID !== '') {
                $file = new File($gDb);
                $file->readDataByUuid($getFileUUID);
                $file->moveToFolder($formValues['adm_destination_folder_uuid']);
            } else {
                $folder = new Folder($gDb);
                $folder->readDataByUuid($getFolderUUID);

                // Moving a folder adopts the role rights of the destination folder for the moved folder
                // and all its subfolders. Therefore, the user must also have the upload right on the
                // folder that currently contains the moved folder. Otherwise, a user with upload rights
                // only on the moved folder could move it and grant their roles access to subfolders that
                // are restricted to other roles.
                $parentFolderId = (int)$folder->getValue('fol_fol_id_parent');
                if ($parentFolderId > 0) {
                    $parentFolder = new Folder($gDb, $parentFolderId);
                    if (!$parentFolder->hasUploadRight()) {
                        throw new Exception('SYS_NO_RIGHTS');
                    }
                }

                $folder->moveToFolder($formValues['adm_destination_folder_uuid']);
            }

            $gNavigation->deleteLastUrl();
            echo json_encode(array('status' => 'success', 'url' => $gNavigation->getUrl()));
            break;

        case 'permissions':
            $page = new DocumentsPresenter($getFolderUUID);
            $page->createFolderPermissionsForm();
            $gNavigation->addUrl(CURRENT_URL, $page->getHeadline());
            $page->show();
            break;

        case 'permissions_save':
            $documentsService = new DocumentsService($gDb, $getFolderUUID);
            $documentsService->savePermissions();

            $gNavigation->deleteLastUrl();
            echo json_encode(array('status' => 'success', 'url' => $gNavigation->getUrl()));
            break;

        case 'add':
            SecurityUtils::validateCsrfToken($_POST['adm_csrf_token']);
            $getName = admFuncVariableIsValid($_GET, 'name', 'file');

            // only users with download administration rights should set new roles rights
            if (!$gCurrentUser->isAdministratorDocumentsFiles()) {
                throw new Exception('SYS_NO_RIGHTS');
            }

            // add the file or folder recursively to the database
            $folder = new Folder($gDb);
            $folder->readDataByUuid($getFolderUUID);
            $folder->addFolderOrFileToDatabase($getName);

            // back to the previous page
            $gNavigation->addUrl(CURRENT_URL);
            admRedirect(ADMIDIO_URL . FOLDER_SYSTEM . '/back.php');
            // => EXIT
            break;

        case 'download':
            $getView = admFuncVariableIsValid($_GET, 'view', 'bool', array('defaultValue' => false));

            $documentsService = new DocumentsService($gDb);
            try {
                $documentsService->downloadFile($getFileUUID, $getView);
            } catch (Exception $e) {
                // A visitor who isn't logged in should see the login page, like for the link of a folder.
                // After the login the file will be shown if the user has the right to see it.
                if (!$gValidLogin && $e->getMessage() === $gL10n->get('SYS_FOLDER_NO_RIGHTS')) {
                    throw new Exception('LOGIN');
                }
                throw $e;
            }
            break;
    }
} catch (Throwable $e) {
    if ($e->getMessage() === 'LOGIN') {
        require_once(ADMIDIO_PATH . FOLDER_SYSTEM . '/login_valid.php');
    } else {
        handleException($e, in_array($getMode, array('new_folder_save', 'folder_rename_save', 'folder_delete', 'file_rename_save', 'file_delete', 'move_save', 'permissions_save')));
    }
}
