<?php

namespace Admidio\Documents\Service;

use Admidio\Documents\Entity\File;
use Admidio\Documents\Entity\Folder;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Database;
use Admidio\Infrastructure\Utils\FileSystemUtils;
use Admidio\Infrastructure\Utils\SecurityUtils;
use Admidio\Infrastructure\Utils\StringUtils;
use Admidio\Roles\Entity\RolesRights;
use DateTime;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * @brief Class with methods to display the module pages.
 *
 * This class adds some functions that are used in the menu module to keep the
 * code easy to read and short
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class DocumentsService
{
    /**
     * @var Database An object of the class Database for communication with the database
     */
    protected Database $db;
    /**
     * @var string UUID of the folder for which the topics should be filtered.
     */
    protected string $folderUUID = '';
    /**
     * @var Folder Object of the current folder
     */
    protected Folder $folder;
    /**
     * @var array Array with the folders and files of the current folder
     */
    protected array $folderContent = array();

    /**
     * @param Database $database Object of the class Database. This should be the default global object **$gDb**.
     * @param string $folderUUID UUID of the folder for which the documents should be filtered.
     * @throws Exception
     */
    public function __construct(Database $database, string $folderUUID = '')
    {
        $this->db = $database;
        $this->folderUUID = $folderUUID;

        if ($folderUUID !== '') {
            $this->folder = new Folder($this->db);
            $this->folder->readDataByUuid($this->folderUUID);
        }
    }

    /**
     * Send the file to the browser. Browsers request audio and video files in parts (HTTP range requests),
     * e.g. if the user jumps to another position of a video. If only a part of the file is requested,
     * then only this part is sent, otherwise the whole file.
     * @param string $fileUUID The UUID of the file that should be sent.
     * @param bool $inline If set to true the file will be shown in the browser if the browser can display it.
     * @return void
     * @throws Exception
     */
    public function downloadFile(string $fileUUID, bool $inline = false): void
    {
        $file = $this->prepareFileDownload($fileUUID);

        // Open the file before the session is released and before any header is sent. Then a file that is
        // renamed or deleted in the meantime leads to an error message and not to a broken download.
        $handle = @fopen($file->getFullFilePath(), 'rb');
        if ($handle === false) {
            throw new Exception('SYS_FILE_NOT_EXIST');
        }
        $fileStat = fstat($handle);
        if ($fileStat === false) {
            fclose($handle);
            throw new Exception('SYS_FILE_NOT_EXIST');
        }
        $fileSize = (int)$fileStat['size'];

        // Only explicitly viewable types may be rendered on the Admidio origin.
        // Other types, such as SVG, can contain active content and must be downloaded.
        if ($inline && $file->isViewableInBrowser()) {
            $content = 'inline';
        } else {
            $content = 'attachment';
        }

        // Only a GET request gets a part of the file. The response has no validator (ETag, Last-Modified),
        // so a request with If-Range can't be checked and gets the whole file (RFC 9110 13.1.5).
        // Otherwise a resumed download could combine parts of different versions of the file.
        $range = array(0, $fileSize - 1, false);
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && !isset($_SERVER['HTTP_IF_RANGE'])) {
            $range = $this->getRequestedRange($_SERVER['HTTP_RANGE'] ?? '', $fileSize);
        }

        if ($range !== null && $range[0] > 0 && fseek($handle, $range[0]) !== 0) {
            fclose($handle);
            throw new Exception('SYS_FILE_NOT_EXIST');
        }

        // Release the session, otherwise all other requests of the user wait until the file is sent.
        // A media player sends a new request while the previous one is still running.
        session_write_close();

        // Create appropriate header information of the file
        header('Content-Type: ' . $file->getMimeType());
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: ' . FileSystemUtils::getContentDisposition($content, (string)$file->getValue('fil_name', 'database')));
        header('Accept-Ranges: bytes');

        // necessary for IE, because without it the download with SSL has problems
        header('Cache-Control: private');
        header('Pragma: public');

        if ($range === null) {
            fclose($handle);
            http_response_code(416);
            header('Content-Range: bytes */' . $fileSize);
            return;
        }

        list($start, $end, $partial) = $range;
        if ($partial) {
            http_response_code(206);
            header('Content-Range: bytes ' . $start . '-' . $end . '/' . $fileSize);
        }
        $length = $end - $start + 1;
        header('Content-Length: ' . $length);

        // file output in chunks, large parts (> 10MB) are sent to the browser chunk by chunk
        $sendChunks = $length > 10 * 1024 * 1024;
        $remaining = $length;
        while ($remaining > 0 && !feof($handle) && connection_status() === CONNECTION_NORMAL) {
            $buffer = fread($handle, min(1024 * 1024, $remaining));
            if ($buffer === false || $buffer === '') {
                break;
            }
            echo $buffer;
            if ($sendChunks) {
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            }
            $remaining -= strlen($buffer);
        }
        fclose($handle);
    }

    /**
     * Get the part of the file that the browser requests with the HTTP header **Range**.
     * Only a single range is supported, the unit **bytes** is case-insensitive. Other or multiple ranges
     * are answered with the whole file, which is allowed by RFC 9110.
     * @param string $rangeHeader The value of the HTTP header **Range** e.g. **bytes=0-1023** or **bytes=-500**.
     * @param int $fileSize The size of the file in bytes.
     * @return array{0:int,1:int,2:bool}|null Returns the first and the last byte and whether only a part of
     *                                       the file is sent, or null if the range can't be satisfied.
     */
    private function getRequestedRange(string $rangeHeader, int $fileSize): ?array
    {
        // for an empty file the last byte is -1, so the content length is 0
        $wholeFile = array(0, $fileSize - 1, false);

        if (preg_match('/^bytes=(\d*)-(\d*)$/i', trim($rangeHeader), $matches) !== 1
            || ($matches[1] === '' && $matches[2] === '')) {
            return $wholeFile;
        }

        if ($matches[1] === '') {
            // suffix range: the last n bytes of the file
            $length = min((int)$matches[2], $fileSize);
            if ($length === 0) {
                return null;
            }
            return array($fileSize - $length, $fileSize - 1, true);
        }

        $start = (int)$matches[1];
        $end = $fileSize - 1;
        if ($matches[2] !== '') {
            $end = min((int)$matches[2], $fileSize - 1);
        }
        if ($start >= $fileSize || $start > $end) {
            return null;
        }
        return array($start, $end, true);
    }

    /**
     * Check download permissions, verify the file and increment its download counter.
     *
     * @throws Exception
     */
    public function prepareFileDownload(string $fileUUID): File
    {
        // get recordset of current file from database
        $file = new File($this->db);
        $file->getFileForDownload($fileUUID);

        // get complete path with filename of the file
        $completePath = $file->getFullFilePath();

        // check if the file already exists
        if (!is_file($completePath)) {
            throw new Exception('SYS_FILE_NOT_EXIST');
        }

        // Increment download counter only once per file and session, so a preview followed by a download
        // or the repeated requests of a media player are not counted several times
        $hasSession = session_status() === PHP_SESSION_ACTIVE;
        if (!$hasSession || !in_array($fileUUID, $_SESSION['documents_files_counted'] ?? array(), true)) {
            $file->setValue('fil_counter', (int)$file->getValue('fil_counter') + 1);
            $file->save();

            if ($hasSession) {
                $_SESSION['documents_files_counted'][] = $fileUUID;
            }
        }

        return $file;
    }

    /**
     * Copy a local file into a managed documents folder and register it in the database.
     *
     * @param string $sourcePath Path to a readable local source file.
     * @param string $filename Optional target filename. The source basename is used if omitted.
     * @return File The newly registered file entity.
     * @throws Exception
     */
    public function uploadFile(string $sourcePath, string $filename = ''): File
    {
        global $gSettingsManager;

        if ($this->folderUUID === '') {
            throw new Exception('SYS_INVALID_PAGE_VIEW');
        }

        $targetFolder = new Folder($this->db);
        $targetFolder->getFolderForDownload($this->folderUUID);

        if (!$targetFolder->hasUploadRight()) {
            throw new Exception('SYS_NO_RIGHTS');
        }

        $maxUploadSize = $gSettingsManager->getInt('documents_files_max_upload_size');
        if ($maxUploadSize === 0) {
            throw new Exception('SYS_INVALID_PAGE_VIEW');
        }

        if (!is_file($sourcePath) || !is_readable($sourcePath)) {
            throw new Exception('SYS_FILE_NOT_EXIST');
        }

        $fileSize = filesize($sourcePath);
        if ($fileSize === false) {
            throw new Exception('SYS_FILE_NOT_EXIST');
        }
        if ($fileSize > $maxUploadSize * 1024 * 1024) {
            throw new Exception('SYS_FILE_TO_LARGE_SERVER', array($maxUploadSize));
        }

        if ($filename === '') {
            $filename = basename($sourcePath);
        }

        StringUtils::strIsValidFileName($filename, false);
        if (!FileSystemUtils::allowedFileExtension($filename)) {
            throw new Exception('SYS_FILE_EXTENSION_INVALID');
        }

        $filename = FileSystemUtils::removeInvalidCharsInFilename($filename);
        $targetPath = $targetFolder->getFullFolderPath() . '/' . $filename;

        if (is_file($targetPath)) {
            throw new Exception('SYS_FILE_EXIST', array($filename));
        }

        try {
            FileSystemUtils::copyFile($sourcePath, $targetPath);
        } catch (RuntimeException $exception) {
            throw new Exception('SYS_FOLDER_NOT_WRITABLE', array($targetFolder->getFullFolderPath()));
        }

        $newFile = new File($this->db);
        $newFile->setValue('fil_fol_id', (int)$targetFolder->getValue('fol_id'));
        $newFile->setValue('fil_name', $filename);
        $newFile->setValue('fil_locked', $targetFolder->getValue('fol_locked'));
        $newFile->setValue('fil_counter', 0);

        try {
            if ($newFile->save()) {
                $newFile->sendNotification();
            }
        } catch (\Throwable $exception) {
            try {
                FileSystemUtils::deleteFileIfExists($targetPath);
            } catch (RuntimeException) {
            }
            throw $exception;
        }

        return $newFile;
    }

    /**
     * Read the data of the folder in an array.
     * The returned array contains arrays with the following information:
     * folder, uuid, name, description, timestamp, size, counter, existsInFileSystem
     * @return array{array{}} Returns an array with an array for each missing folder or file.
     * @throws Exception
     */
    public function findAll(): array
    {
        global $gSettingsManager;

        $data = array();
        $this->folderContent = array(
            'folders' => $this->folder->getSubfoldersWithProperties(),
            'files' => $this->folder->getFilesWithProperties()
        );

        foreach ($this->folderContent['folders'] as $folder) {
            $data[] = array(
                'folder' => true,
                'uuid' => $folder['fol_uuid'],
                'name' => $folder['fol_name'],
                'description' => (string)$folder['fol_description'],
                'timestamp' => DateTime::createFromFormat('Y-m-d H:i:s', $folder['fol_timestamp'])
                    ->format($gSettingsManager->getString('system_date') . ' ' . $gSettingsManager->getString('system_time')),
                'size' => null,
                'counter' => null,
                'existsInFileSystem' => $folder['fol_exists']
            );
        }

        foreach ($this->folderContent['files'] as $file) {
            $data[] = array(
                'folder' => false,
                'uuid' => $file['fil_uuid'],
                'name' => $file['fil_name'],
                'description' => (string)$file['fil_description'],
                'timestamp' => DateTime::createFromFormat('Y-m-d H:i:s', $file['fil_timestamp'])
                    ->format($gSettingsManager->getString('system_date') . ' ' . $gSettingsManager->getString('system_time')),
                'size' => round($file['fil_size'] / 1024) . ' kB&nbsp;',
                'counter' => $file['fil_counter'],
                'existsInFileSystem' => $file['fil_exists']
            );
        }

        return $data;
    }

    /**
     * Read the subfolders of the current folder that the current user is allowed to open. The result is used for the
     * nodes of the folder tree. A locked folder is only shown to administrators of the module, as only they can open
     * it. Each node knows whether it has visible subfolders itself, so the tree can show an expand button without
     * loading the whole structure at once.
     * @return array<int,array{id: string, name: string, url: string, hasChildren: bool, selectable: bool}> Returns an
     *         array with an array for each visible subfolder in the format of the tree view. A folder is selectable if
     *         the user may upload to it.
     * @throws Exception
     */
    public function findFolderTreeNodes(): array
    {
        $subfolders = array_values(array_filter($this->folder->getSubfoldersWithProperties(), function (array $subfolder) {
            return Folder::isViewable($this->db, $subfolder);
        }));
        $foldersWithChildren = $this->findFoldersWithVisibleSubfolders(array_map('intval', array_column($subfolders, 'fol_id')));

        $nodes = array();
        foreach ($subfolders as $subfolder) {
            $folder = new Folder($this->db, (int)$subfolder['fol_id']);
            $nodes[] = array(
                'id' => $subfolder['fol_uuid'],
                'name' => html_entity_decode($subfolder['fol_name'], ENT_QUOTES, 'UTF-8'),
                'url' => SecurityUtils::encodeUrl(ADMIDIO_URL . FOLDER_MODULES . '/documents-files.php', array('folder_uuid' => $subfolder['fol_uuid'])),
                'hasChildren' => in_array((int)$subfolder['fol_id'], $foldersWithChildren, true),
                'selectable' => $folder->hasUploadRight()
            );
        }

        return $nodes;
    }

    /**
     * Return the current organization's Documents & Files tree, including only folders the user can open.
     * @return list<array{uuid: string, name: string, children: array}> A tree rooted at the organization's documents folder.
     * @throws Exception If the folders or their access rights cannot be read.
     */
    public function findViewableFolderTree(): array
    {
        global $gCurrentOrgId, $gSettingsManager, $gValidLogin;

        $enabled = $gSettingsManager->getInt('documents_files_module_enabled');
        if ($enabled === 0 || ($enabled === 2 && !$gValidLogin)) {
            return array();
        }

        $statement = $this->db->queryPrepared(
            'SELECT fol_id, fol_uuid, fol_name, fol_path, fol_fol_id_parent, fol_public, fol_locked
               FROM ' . TBL_FOLDERS . '
              WHERE fol_org_id = ? AND fol_type = ?
           ORDER BY fol_name, fol_id',
            array($gCurrentOrgId, 'DOCUMENTS')
        );
        $children = array();
        while ($row = $statement->fetch()) {
            $children[(int)$row['fol_fol_id_parent']][] = $row;
        }

        return $this->buildViewableFolderTree($children, 0);
    }

    /**
     * Find an existing documents folder by UUID for the current organization and user.
     * @param string $uuid The UUID of the Documents & Files folder to check.
     * @return Folder|null The folder when the current user can read it and the folder exists on disk.
     * @throws Exception If database access fails.
     */
    public function findViewableFolder(string $uuid): ?Folder
    {
        global $gCurrentOrgId, $gSettingsManager, $gValidLogin;

        $enabled = $gSettingsManager->getInt('documents_files_module_enabled');
        if ($enabled === 0 || ($enabled === 2 && !$gValidLogin) || !Uuid::isValid($uuid)) {
            return null;
        }

        $folder = new Folder($this->db);
        if (!$folder->readDataByColumns(array('fol_uuid' => $uuid, 'fol_org_id' => $gCurrentOrgId, 'fol_type' => 'DOCUMENTS'))
            || !$folder->canViewFolder() || !is_dir($folder->getFullFolderPath())) {
            return null;
        }

        return $folder;
    }

    /**
     * Build one level of the tree and descend into accessible folders.
     * @param array<int,list<array<string,mixed>>> $children Folder records grouped by parent ID.
     * @param int $parentId The parent of the folders at this level, or zero for the root.
     * @return list<array{uuid: string, name: string, children: array}> The accessible children with their subtrees.
     * @throws Exception If folder access rights cannot be read.
     */
    private function buildViewableFolderTree(array $children, int $parentId): array
    {
        $tree = array();
        foreach ($children[$parentId] ?? array() as $row) {
            $name = html_entity_decode($row['fol_name'], ENT_QUOTES, 'UTF-8');
            if (is_dir(ADMIDIO_PATH . $row['fol_path'] . '/' . $name) && Folder::isViewable($this->db, $row)) {
                $tree[] = array(
                    'uuid' => $row['fol_uuid'],
                    'name' => $name,
                    'children' => $this->buildViewableFolderTree($children, (int)$row['fol_id'])
                );
            }
        }
        return $tree;
    }

    /**
     * Find the folders that have at least one subfolder which the current user may open. All subfolders of the given
     * folders are read with one query, and the check of a folder stops at its first visible subfolder. A subfolder is
     * visible if the user may open it (Folder::isViewable()) and, for users who are not administrators of the
     * module, if it exists in the file system like in the folder list.
     * @param array<int,int> $folderIds IDs of the folders.
     * @return array<int,int> Returns the IDs of the folders with a visible subfolder.
     * @throws Exception
     */
    private function findFoldersWithVisibleSubfolders(array $folderIds): array
    {
        global $gCurrentUser;

        if (count($folderIds) === 0) {
            return array();
        }

        $sql = 'SELECT fol_id, fol_fol_id_parent, fol_name, fol_path, fol_public, fol_locked
                  FROM ' . TBL_FOLDERS . '
                 WHERE fol_type = \'DOCUMENTS\'
                   AND fol_fol_id_parent IN (' . Database::getQmForValues($folderIds) . ')
                   AND fol_org_id = ? -- $GLOBALS[\'gCurrentOrgId\']';
        $statement = $this->db->queryPrepared($sql, array_merge($folderIds, array($GLOBALS['gCurrentOrgId'])));

        $isAdministrator = $gCurrentUser->isAdministratorDocumentsFiles();
        $foldersWithChildren = array();
        while ($row = $statement->fetch()) {
            $parentId = (int)$row['fol_fol_id_parent'];
            if (isset($foldersWithChildren[$parentId])) {
                continue;
            }
            if (!$isAdministrator && !is_dir(ADMIDIO_PATH . $row['fol_path'] . '/' . $row['fol_name'])) {
                continue;
            }
            if (Folder::isViewable($this->db, $row)) {
                $foldersWithChildren[$parentId] = true;
            }
        }

        return array_keys($foldersWithChildren);
    }

    /**
     * Returns the UUIDs of the folders from the root folder to the current folder, including the current folder.
     * The folder tree opens these folders to show the current folder.
     * @return array<int,string> Returns the folder UUIDs, the first is the root folder.
     * @throws Exception
     */
    public function findFolderPath(): array
    {
        $path = array($this->folder->getValue('fol_uuid'));
        $parentFolderId = (int)$this->folder->getValue('fol_fol_id_parent');

        while ($parentFolderId > 0) {
            $parentFolder = new Folder($this->db, $parentFolderId);
            array_unshift($path, $parentFolder->getValue('fol_uuid'));
            $parentFolderId = (int)$parentFolder->getValue('fol_fol_id_parent');
        }

        return $path;
    }

    /**
     * Read the data of the folder in an array. Only folders and files that are currently not registered in the
     * database are returned.
     * @return array{array{folder: bool, name: string, size: int}} Returns an array with an array for each missing folder or file.
     * @throws Exception
     */
    public function findUnregisteredFoldersFiles(): array
    {
        if (!isset($this->folder)) {
            $this->folder = new Folder($this->db);
            $this->folder->readDataByUuid($this->folderUUID);
        }

        $unregisteredFoldersFiles = array();
        if (count($this->folderContent) === 0) {
            $this->folderContent = $this->findAll();
        }
        $additionalFolderContent = $this->folder->addAdditionalToFolderContents($this->folderContent);

        if (array_key_exists('additionalFolders', $additionalFolderContent)) {
            foreach ($additionalFolderContent['additionalFolders'] as $folder) {
                $unregisteredFoldersFiles[] = array(
                    'folder' => true,
                    'name' => $folder['fol_name'],
                    'size' => null
                );
            }
        }

        if (array_key_exists('additionalFiles', $additionalFolderContent)) {
            foreach ($additionalFolderContent['additionalFiles'] as $file) {
                $unregisteredFoldersFiles[] = array(
                    'folder' => false,
                    'name' => $file['fil_name'],
                    'size' => round($file['fil_size'] / 1024) . ' kB&nbsp;'
                );
            }
        }

        return $unregisteredFoldersFiles;
    }

    /**
     * Reads recursively all folders where the current user has the right to upload files. The array will represent the
     * nested structure of the folder with an indentation in the folder name.
     * @param string $folderID ID if the folder where the upload rights should be checked.
     * @param array<string,string> $arrAllUploadableFolders Array with all currently read uploadable folders. That
     *                         array will be supplemented with new folders of this method and then returned.
     * @param string $indent The current indent for the visualisation of the folder structure.
     * @return array<string,string> Returns an array with the folder UUID as key and the folder name as value.
     * @throws Exception
     */
    private function findFoldersWithUploadRights(string $folderID, array $arrAllUploadableFolders, string $indent = ''): array
    {
        // read all folders
        $sqlFiles = 'SELECT fol_id
                       FROM ' . TBL_FOLDERS . '
                      WHERE  fol_fol_id_parent = ? -- $folderID ';
        $filesStatement = $this->db->queryPrepared($sqlFiles, array($folderID));

        while ($row = $filesStatement->fetch()) {
            $folder = new Folder($this->db, $row['fol_id']);

            $hasUploadRight = $folder->hasUploadRight();

            if ($hasUploadRight) {
                $arrAllUploadableFolders[$folder->getValue('fol_uuid')] = $indent . '- ' . $folder->getValue('fol_name');
            }

            $isVisible = $folder->hasViewRight()
                || ($folder->getValue('fol_public') && !$folder->getValue('fol_locked'));

            if ($hasUploadRight || $isVisible) {
                $arrAllUploadableFolders = $this->findFoldersWithUploadRights($row['fol_id'], $arrAllUploadableFolders, $indent . '&nbsp;&nbsp;&nbsp;');
            }
        }
        return $arrAllUploadableFolders;
    }

    /**
     * Reads recursively all folders where the current user has the right to upload files. The method will start at the
     * top documents and files folder of the current organization. The returned array will represent the
     * nested structure of the folder with an indentation in the folder name.
     * @return array<string,string> Returns an array with the folder UUID as key and the folder name as value.
     * @throws Exception
     */
    public function getUploadableFolderStructure(): array
    {
        global $gCurrentOrgId, $gDb, $gL10n;

        // read main documents folder
        $sqlFiles = 'SELECT fol_uuid, fol_id
                       FROM ' . TBL_FOLDERS . '
                      WHERE fol_fol_id_parent IS NULL
                        AND fol_org_id = ? -- $gCurrentOrgId
                        AND fol_type   = \'DOCUMENTS\' ';
        $filesStatement = $gDb->queryPrepared($sqlFiles, array($gCurrentOrgId));

        $row = $filesStatement->fetch();

        $arrAllUploadableFolders = array();
        $folder = new Folder($this->db, $row['fol_id']);

        if ($folder->hasUploadRight()) {
            $arrAllUploadableFolders[$row['fol_uuid']] = $gL10n->get('SYS_DOCUMENTS_FILES');
        }

        return $this->findFoldersWithUploadRights($row['fol_id'], $arrAllUploadableFolders);
    }

    /**
     * Save data from the topic form into the database.
     * @throws Exception
     */
    public function renameFile(string $fileUUID): void
    {
        global $gCurrentSession, $gL10n;

        try {
            // check form field input and sanitized it from malicious content
            $documentsFilesRenameForm = $gCurrentSession->getFormObject($_POST['adm_csrf_token']);
            $formValues = $documentsFilesRenameForm->validate($_POST);

            // Validate the base name before constructing the destination path.
            StringUtils::strIsValidFileName($formValues['adm_new_name'], false);

            // get recordset of current file from database and throw exception if necessary
            $file = new File($this->db);
            $file->getFileForDownload($fileUUID);

            $oldFile = $file->getFullFilePath();
            $newPath = $file->getFullFolderPath() . '/';
            $newFile = $formValues['adm_new_name'] . '.' . pathinfo($oldFile, PATHINFO_EXTENSION);

            // check if file already exists in filesystem
            if ($newFile !== $file->getValue('fil_name') && is_file($newPath . $newFile)) {
                throw new Exception('SYS_FILE_EXIST', array($newFile));
            } else {
                $oldName = $file->getValue('fil_name');

                if ($newFile !== $file->getValue('fil_name')) {
                    // rename file in filesystem and database
                    try {
                        FileSystemUtils::moveFile($oldFile, $newPath . $newFile, array('createDirectoryStructure' => false));
                    } catch (RuntimeException $exception) {
                        throw new Exception('SYS_FILE_RENAME_ERROR', array($oldName));
                    }
                }

                $file->setValue('fil_name', $newFile);
                $file->setValue('fil_description', $formValues['adm_new_description']);
                $file->save();
            }
        } // exception handling; replace some exception strings with better descriptions
        catch (Exception $e) {
            if ($e->getMessage() === 'SYS_FILENAME_EMPTY') {
                throw new Exception('SYS_FIELD_EMPTY', array($gL10n->get('SYS_NEW_NAME')));
            }
            throw new Exception($e->getMessage());
        }
    }

    /**
     * Save data from the topic form into the database.
     * @throws Exception
     */
    public function renameFolder(): void
    {
        global $gCurrentSession, $gL10n;

        if (!$this->folderUUID) {
            // file UUID and/or folder UUID must be set
            throw new Exception('SYS_INVALID_PAGE_VIEW');
        }

        try {
            // check form field input and sanitized it from malicious content
            $documentsFilesRenameForm = $gCurrentSession->getFormObject($_POST['adm_csrf_token']);
            $formValues = $documentsFilesRenameForm->validate($_POST);

            // main folder could not be renamed
            if ($this->folder->getValue('fol_fol_id_parent') === '') {
                throw new Exception('SYS_INVALID_PAGE_VIEW');
            }

            $oldFolder = $this->folder->getFullFolderPath();

            // check if the folder name is valid
            StringUtils::strIsValidFolderName($formValues['adm_new_name']);

            // check if folder already exists in filesystem
            if ($formValues['adm_new_name'] !== $this->folder->getValue('fol_name')
                && is_dir(ADMIDIO_PATH . $this->folder->getValue('fol_path') . '/' . $formValues['adm_new_name'])) {
                throw new Exception('SYS_FOLDER_EXISTS', array($formValues['adm_new_name']));
            } else {
                $oldName = $this->folder->getValue('fol_name');

                if ($formValues['adm_new_name'] !== $this->folder->getValue('fol_name')) {
                    // rename folder in filesystem and database
                    try {
                        FileSystemUtils::moveDirectory($oldFolder, ADMIDIO_PATH . $this->folder->getValue('fol_path') . '/' . $formValues['adm_new_name']);

                        $this->folder->rename($formValues['adm_new_name'], $this->folder->getValue('fol_path'));
                    } catch (RuntimeException $exception) {
                        throw new Exception('SYS_FOLDER_RENAME_ERROR', array($oldName));
                    }
                }

                $this->folder->setValue('fol_description', $formValues['adm_new_description']);
                $this->folder->save();
            }
        } // exception handling; replace some exception strings with better descriptions
        catch (Exception $e) {
            if ($e->getMessage() === 'SYS_FILENAME_EMPTY') {
                throw new Exception('SYS_FIELD_EMPTY', array($gL10n->get('SYS_NEW_NAME')));
            }
            throw new Exception($e->getMessage());
        }
    }

    /**
     * Save data from the topic form into the database.
     * @return string UUID of the created folder.
     * @throws Exception
     */
    public function saveNewFolder(): string
    {
        global $gCurrentSession, $gL10n, $gCurrentOrganization;

        try {
            // check form field input and sanitized it from malicious content
            $documentsFilesFolderNewForm = $gCurrentSession->getFormObject($_POST['adm_csrf_token']);
            $formValues = $documentsFilesFolderNewForm->validate($_POST);

            // check if the folder name is valid
            StringUtils::strIsValidFolderName($formValues['adm_folder_name']);

            // Test if the folder already exists in the file system
            if (is_dir($this->folder->getFullFolderPath() . '/' . $formValues['adm_folder_name'])) {
                throw new Exception('SYS_FOLDER_EXISTS', array($formValues['adm_folder_name']));
            } else {
                // create folder
                $error = $this->folder->createFolder($formValues['adm_folder_name']);

                if ($error === null) {
                    $folId = (int)$this->folder->getValue('fol_id');

                    // add folder to database
                    $newFolder = new Folder($this->db);

                    $newFolder->setValue('fol_fol_id_parent', $folId);
                    $newFolder->setValue('fol_type', 'DOCUMENTS');
                    $newFolder->setValue('fol_name', $formValues['adm_folder_name']);
                    $newFolder->setValue('fol_description', $formValues['adm_folder_description']);
                    $newFolder->setValue('fol_path', $this->folder->getFolderPath());
                    $newFolder->setValue('fol_locked', $this->folder->getValue('fol_locked'));
                    $newFolder->setValue('fol_public', $this->folder->getValue('fol_public'));
                    $newFolder->save();

                    // get roles rights of parent folder
                    $rightParentFolderView = new RolesRights($this->db, 'folder_view', $folId);
                    $newFolder->addRolesOnFolder('folder_view', $rightParentFolderView->getRolesIds());
                    $rightParentFolderUpload = new RolesRights($this->db, 'folder_upload', $folId);
                    $newFolder->addRolesOnFolder('folder_upload', $rightParentFolderUpload->getRolesIds());

                    return $newFolder->getValue('fol_uuid');
                } else {
                    // the corresponding folder could not be created
                    throw new Exception($gL10n->get($error['text'], array($error['path'], '<a href="mailto:' . $gCurrentOrganization->getValue('org_email_administrator') . '">', '</a>')));
                }
            }
        } catch (Exception $e) {
            if ($e->getMessage() === 'SYS_FILENAME_EMPTY') {
                throw new Exception('SYS_FIELD_EMPTY', array($gL10n->get('SYS_NAME')));
            }
            throw new Exception($e->getMessage());
        }
    }

    /**
     * Save permissions of the folder into the database.
     * @throws Exception
     */
    public function savePermissions(): void
    {
        global $gCurrentSession, $gCurrentUser;

        // only users with documents & files administration rights should set new roles rights
        if (!$gCurrentUser->isAdministratorDocumentsFiles()) {
            throw new Exception('SYS_NO_RIGHTS');
        }

        // check form field input and sanitized it from malicious content
        $documentsFilesFolderPermissionsForm = $gCurrentSession->getFormObject($_POST['adm_csrf_token']);
        $formValues = $documentsFilesFolderPermissionsForm->validate($_POST);

        $postIntRolesViewRight   = array_map('intval', $formValues['adm_roles_view_right']);
        $postIntRolesUploadRight = array_map('intval', $formValues['adm_roles_upload_right']);

        // Read current view roles rights of the folder
        $rightFolderView = new RolesRights($this->db, 'folder_view', $this->folder->getValue('fol_id'));
        $rolesFolderView = $rightFolderView->getRolesIds();

        // Read current upload roles rights of the folder
        $rightFolderUpload = new RolesRights($this->db, 'folder_upload', $this->folder->getValue('fol_id'));
        $rolesFolderUpload = $rightFolderUpload->getRolesIds();

        // get new roles and removed roles
        $addUploadRoles = array_diff($postIntRolesUploadRight, $rolesFolderUpload);
        $removeUploadRoles = array_diff($rolesFolderUpload, $postIntRolesUploadRight);

        if (in_array(0, $postIntRolesViewRight, true)) {
            // set flag public for this folder and all child folders
            $this->folder->editPublicFlagOnFolder(true);
            // if all users have access then delete all existing roles
            $this->folder->removeRolesOnFolder('folder_view', $rolesFolderView);
        } else {
            // set flag public for this folder and all child folders
            $this->folder->editPublicFlagOnFolder(false);

            // get new roles and removed roles
            $addViewRoles = array_unique(array_merge(array_diff($postIntRolesViewRight, $rolesFolderView), $postIntRolesUploadRight, $rolesFolderUpload));
            $removeViewRoles = array_diff($rolesFolderView, $postIntRolesViewRight);

            $this->folder->addRolesOnFolder('folder_view', $addViewRoles);
            $this->folder->removeRolesOnFolder('folder_view', $removeViewRoles);

            // upload right should not contain removed view roles
            $removeUploadRoles = array_merge($removeUploadRoles, $removeViewRoles);
        }

        $this->folder->addRolesOnFolder('folder_upload', $addUploadRoles);
        $this->folder->removeRolesOnFolder('folder_upload', $removeUploadRoles);
        $this->folder->save();
    }
}
