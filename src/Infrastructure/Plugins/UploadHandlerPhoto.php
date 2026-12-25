<?php

namespace Admidio\Infrastructure\Plugins;

use Admidio\Infrastructure\Exception;
use Admidio\Infrastructure\Utils\FileSystemUtils;
use Admidio\Photos\Service\PhotoService;
use Admidio\Infrastructure\Utils\SecurityUtils;
use Admidio\Infrastructure\Utils\StringUtils;
use stdClass;
use UploadHandler;

/**
 * Improved checks and update of database after upload of photos.
 *
 * This class extends the UploadHandler of the jquery-file-upload library. After
 * the upload of a photo we do some checks on the file and if no check fails then
 * the Admidio database will be updated. If you want to upload photos for the photos
 * module just create an instance of this class.
 *
 * **Code example**
 * ```
 * // create object and do upload
 * $uploadHandler = new UploadHandlerPhoto(array('upload_dir' => $uploadDir,
 *                                               'upload_url' => $uploadUrl,
 *                                               'image_versions' => array(),
 *                                               'accept_file_types' => '/\.(jpe?g|png)$/i'), true,
 *                                               'array('accept_file_types' => $gL10n->get('SYS_PHOTO_FORMAT_INVALID')));
 * ```
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class UploadHandlerPhoto extends UploadHandler
{
    /**
     * Override the default method to handle the specific things of the photo module and
     * update the database after file was successfully uploaded.
     * This method has the same parameters as the default.
     * @param string|null $uploaded_file Temporary upload path, if provided by PHP.
     * @param string $name Filename supplied by the client.
     * @param int $size Size reported for the upload, in bytes.
     * @param string $type Media type reported by the client.
     * @param int|null $error PHP upload error code, if available.
     * @param int|null $index File index in a multipart request.
     * @param array|null $content_range Byte range for a chunked upload.
     * @return stdClass
     */
    protected function handle_file_upload($uploaded_file, $name, $size, $type, $error, $index = null, $content_range = null): stdClass
    {
        global $photoAlbum, $gDb, $gLogger, $gDisableFileUpload;

        $file = new stdClass();
        $file->name = $name;
        $writtenFile = null;

        try {
            SecurityUtils::validateCsrfToken($_REQUEST['adm_csrf_token'] ?? '');
            if ($gDisableFileUpload) {
                throw new Exception('File upload disabled in global config file!');
            }
            StringUtils::strIsValidFileName($name, false);

            $file = parent::handle_file_upload($uploaded_file, $name, $size, $type, $error, $index, $content_range);
            if (isset($file->error)) {
                throw new Exception($file->error);
            }

            // If a chunked upload is still in progress, return without processing the photo yet
            if ($content_range && empty($file->url)) {
                return $file;
            }

            $writtenFile = $this->get_upload_path($file->name);
            $file->name = FileSystemUtils::removeInvalidCharsInFilename($file->name);

            (new PhotoService($gDb, $photoAlbum))->uploadFromFile($writtenFile);
        } catch (\Throwable $e) {
            // remove XSS from filename before the name will be shown in the error message
            $file->name = SecurityUtils::encodeHTML(StringUtils::strStripTags($file->name));
            $file->error = $e->getMessage();
            // Tell the client to stop a failed chunked upload.
            $file->size = 0;
        } finally {
            if ($writtenFile !== null && is_file($writtenFile) && !unlink($writtenFile)) {
                $gLogger->error('Could not delete file!', array('filePath' => $writtenFile));
            }
        }

        return $file;
    }
}
