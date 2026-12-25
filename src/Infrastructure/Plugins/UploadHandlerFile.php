<?php

namespace Admidio\Infrastructure\Plugins;

use Admidio\Documents\Entity\File;
use Admidio\Documents\Entity\Folder;
use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Utils\FileSystemUtils;
use Admidio\Infrastructure\Utils\SecurityUtils;
use Admidio\Infrastructure\Utils\StringUtils;
use stdClass;
use UploadHandler;

/**
 * @brief Improved checks and update of database after upload of files.
 *
 * This class extends the UploadHandler of the jquery-file-upload library. After
 * the upload of the file we do some checks on the file and if no check fails then
 * the Admidio database will be updated. If you want to upload files for the documents & files
 * module just create an instance of this class.
 *
 * **Code example**
 * ```
 * // create object and do upload
 * $uploadHandler = new UploadHandlerDownload(array('upload_dir' => $uploadDir,
 *                                                  'upload_url' => $uploadUrl,
 *                                                  'image_versions' => array()));
 * ```
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class UploadHandlerFile extends UploadHandler
{
    /**
     * Override the default method to handle the specific things of the download module and
     * update the database after file was successfully uploaded.
     * This method has the same parameters as the default.
     * @param string $uploaded_file
     * @param string $name
     * @param int $size
     * @param        $type
     * @param        $error
     * @param null $index
     * @param null $content_range
     * @return stdClass
     */
    protected function handle_file_upload($uploaded_file, $name, $size, $type, $error, $index = null, $content_range = null): stdClass
    {
        global $gSettingsManager, $gDb, $gLogger;

        $writtenFile = null;
        try {
            $file = parent::handle_file_upload($uploaded_file, $name, $size, $type, $error, $index, $content_range);
            if (isset($file->error)) {
                throw new Exception($file->error);
            }

            $writtenFile = $this->get_upload_path($file->name);

            // check filesize against module settings (check total size if content-range is used)
            $totalSize = ($content_range && isset($content_range[3])) ? (int)$content_range[3] : $file->size;
            if ($totalSize > $gSettingsManager->getInt('documents_files_max_upload_size') * 1024 * 1024) {
                throw new Exception('SYS_FILE_TO_LARGE_SERVER', array($gSettingsManager->getInt('documents_files_max_upload_size')));
            }

            // If a chunked upload is still in progress, return without creating a database entry yet
            if ($content_range && empty($file->url)) {
                return $file;
            }

            // replace invalid characters in filename
            $file->name = FileSystemUtils::removeInvalidCharsInFilename($file->name);

            // get recordset of current folder from database and throw exception if necessary
            $targetFolder = new Folder($gDb);
            $targetFolder->getFolderForDownload($GLOBALS['getUuid']);

            // now add new file to database
            $newFile = new File($gDb);
            $newFile->setValue('fil_fol_id', (int)$targetFolder->getValue('fol_id'));
            $newFile->setValue('fil_name', $file->name);
            $newFile->setValue('fil_locked', $targetFolder->getValue('fol_locked'));
            $newFile->setValue('fil_counter', 0);

            if ($newFile->save()) {
                // Notification an email for new or changed entries to all members of the notification role
                $newFile->sendNotification();
            }
        } catch (Exception $e) {
            // Use the exact path used by the upload handler, before any filename changes.
            if ($writtenFile !== null && is_file($writtenFile) && !unlink($writtenFile)) {
                $gLogger->error('Could not delete file!', array('filePath' => $writtenFile));
            }
            // remove XSS from filename before the name will be shown in the error message
            $file->name = SecurityUtils::encodeHTML(StringUtils::strStripTags($file->name));
            $file->error = $e->getMessage();
            // the uploaded part was deleted, so the client must not continue a chunked upload after this size
            $file->size = 0;

            return $file;
        }

        return $file;
    }

    /**
     * Validate the form and filenames before the upload handler writes the file.
     */
    protected function handle_form_data($file, $index, $name)
    {
        global $gDisableFileUpload;

        try {
            SecurityUtils::validateCsrfToken($_REQUEST['adm_csrf_token'] ?? '');
            if ($gDisableFileUpload) {
                throw new Exception('File upload disabled in global config file!');
            }
            StringUtils::strIsValidFileName($name, false);
            StringUtils::strIsValidFileName($file->name, false);
            if (!FileSystemUtils::allowedFileExtension($name) || !FileSystemUtils::allowedFileExtension($file->name)) {
                throw new Exception('SYS_FILE_EXTENSION_INVALID');
            }
        } catch (Exception $exception) {
            $file->error = $exception->getMessage();
        }
    }
}
