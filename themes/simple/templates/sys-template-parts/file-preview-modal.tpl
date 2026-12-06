{*
    In-App Media & Document Preview Modal (Prevents PWA Trapping)
    This template is included once in index.tpl. Every link with the attribute data-adm-file-preview
    and every link to documents-files.php?mode=download within user-written content (announcements,
    events, forum ...) is handled by this modal. The file type is determined by the extension of the
    attribute data-file-name or, if this attribute is not set, of the link text. Previewable files
    (video, audio, image, text, pdf) are opened within this modal, all other files and links whose text has
    no file extension are opened in a new window. The file url must support the parameter view=1 to
    show the file inline.
*}
<div class="modal fade" id="adm_file_preview_modal" tabindex="-1" aria-labelledby="adm_file_preview_title" aria-hidden="true"
    data-mime-types="{$filePreviewMimeTypes|json_encode|escape:'htmlall':'UTF-8'}"
    data-label-share-link="{$l10n->get('SYS_SHARE_LINK')}" data-label-copy-link="{$l10n->get('SYS_COPY_LINK')}"
    data-label-copied="{$l10n->get('SYS_COPIED_CLIPBOARD')}">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title text-truncate me-auto" id="adm_file_preview_title">
                    <i id="adm_file_preview_icon" class="bi bi-file-earmark me-2"></i>
                    <span id="adm_file_preview_filename">{$l10n->get('SYS_PREVIEW')}</span>
                </h5>
                <!-- the actions are icon links in the title bar like in the documents list, so the preview gets the whole space -->
                <div class="d-flex align-items-center flex-shrink-0 ms-2">
                    <a class="admidio-icon-link admidio-file-preview-download ms-1" href="#" download aria-label="{$l10n->get('SYS_DOWNLOAD_FILE')}">
                        <i class="bi bi-download" data-bs-toggle="tooltip" title="{$l10n->get('SYS_DOWNLOAD_FILE')}"></i></a>
                    <a class="admidio-icon-link admidio-file-preview-share ms-1" href="#" role="button" aria-label="{$l10n->get('SYS_COPY_LINK')}">
                        <i class="bi bi-link-45deg" data-bs-toggle="tooltip" title="{$l10n->get('SYS_COPY_LINK')}"></i></a>
                    <a class="admidio-icon-link admidio-file-preview-new-window ms-1 d-none" href="#" target="_blank" rel="noopener noreferrer" aria-label="{$l10n->get('SYS_NEW_WINDOW')}">
                        <i class="bi bi-box-arrow-up-right" data-bs-toggle="tooltip" title="{$l10n->get('SYS_NEW_WINDOW')}"></i></a>
                </div>
                <button type="button" class="btn-close ms-2" data-bs-dismiss="modal" aria-label="{$l10n->get('SYS_CLOSE')}"></button>
            </div>
            <div class="modal-body p-0 text-center bg-black d-flex align-items-center justify-content-center" style="min-height: 200px;">
                <div id="adm_file_preview_body" class="w-100">
                    <!-- Populated dynamically with <video>, <audio>, <img>, or <iframe> -->
                </div>
            </div>
        </div>
    </div>
</div>
<script src="{$urlAdmidio}/system/js/file-preview.js?v={$coreJavascriptVersion}" defer></script>
