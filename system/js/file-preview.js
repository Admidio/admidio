document.addEventListener('DOMContentLoaded', function () {
    const previewModalEl = document.getElementById('adm_file_preview_modal');
    if (!previewModalEl) return;

    const previewModal = new bootstrap.Modal(previewModalEl);
    const previewTitle = document.getElementById('adm_file_preview_filename');
    const previewIcon = document.getElementById('adm_file_preview_icon');
    const previewBody = document.getElementById('adm_file_preview_body');
    const downloadLink = previewModalEl.querySelector('.admidio-file-preview-download');
    const newWindowLink = previewModalEl.querySelector('.admidio-file-preview-new-window');
    const shareLink = previewModalEl.querySelector('.admidio-file-preview-share');
    const shareIcon = shareLink.querySelector('i');
    const labels = previewModalEl.dataset;
    let previewShareUrl = '';

    // a tooltip is only shown if the element had a title, so the tooltip is created again with the new title
    const setTooltip = function (icon, title, options) {
        const tooltip = bootstrap.Tooltip.getInstance(icon);
        if (tooltip) {
            tooltip.dispose();
        }
        icon.setAttribute('title', title);
        return new bootstrap.Tooltip(icon, options || {});
    };

    // show the icon and the tooltip of the share link
    const setShareLink = function (iconClass, text, tooltipOptions) {
        shareIcon.className = iconClass;
        shareLink.setAttribute('aria-label', text);
        return setTooltip(shareIcon, text, tooltipOptions);
    };

    // share the link with the share dialog of the system, or copy it if the browser can't share links.
    // If the browser still uses an older cached common_functions.js without these functions, the link
    // is hidden, so the preview itself still works.
    if (typeof shareOrCopyLink !== 'function' || typeof canShareLink !== 'function') {
        shareLink.classList.add('d-none');
    } else {
        const shareIconClass = canShareLink() ? 'bi bi-share' : 'bi bi-link-45deg';
        const shareTitle = canShareLink() ? labels.labelShareLink : labels.labelCopyLink;
        setShareLink(shareIconClass, shareTitle);
        shareLink.addEventListener('click', function (e) {
            e.preventDefault();
            shareOrCopyLink(previewShareUrl, previewTitle.textContent, labels.labelCopyLink).then(function (result) {
                if (result === 'copied') {
                    const copiedTooltip = setShareLink('bi bi-clipboard-check', labels.labelCopied, {trigger: 'manual'});
                    copiedTooltip.show();
                    setTimeout(function () {
                        copiedTooltip.dispose();
                        setShareLink(shareIconClass, shareTitle);
                    }, 2000);
                }
            });
        });
    }

    const mimeTypes = JSON.parse(previewModalEl.dataset.mimeTypes);

    // Clean up media when modal is hidden
    previewModalEl.addEventListener('hidden.bs.modal', function () {
        previewModalEl.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function (element) {
            const tooltip = bootstrap.Tooltip.getInstance(element);
            if (tooltip) {
                tooltip.hide();
            }
        });
        const media = previewBody.querySelector('video, audio');
        if (media) {
            media.pause();
            media.removeAttribute('src');
            media.load();
        }
        previewBody.replaceChildren();
    });

    const createElement = function (tag, attributes, style) {
        const element = document.createElement(tag);
        Object.keys(attributes).forEach(function (name) {
            element.setAttribute(name, attributes[name]);
        });
        if (style) {
            element.style.cssText = style;
        }
        return element;
    };

    // Find the clicked file link. Marked links (documents module, overview plugin, message attachments,
    // changelog) are always handled. Unmarked links to the documents module are typically inserted by users
    // within the editor. Ignore the action icons of the documents list and the links within this modal.
    const getFileLink = function (target) {
        const markedLink = target.closest('a[data-adm-file-preview]');
        if (markedLink) {
            return markedLink;
        }

        const documentLink = target.closest('a[href*="documents-files.php?mode=download"]');
        if (documentLink && !documentLink.hasAttribute('download')
            && !documentLink.matches('.admidio-icon-link, .dropdown-item')
            && !documentLink.closest('#adm_file_preview_modal')) {
            return documentLink;
        }
        return null;
    };

    // Intercept clicks on all file links that could be shown in the preview
    document.addEventListener('click', function (e) {
        // let the browser handle clicks that should open a new tab or window
        if (e.defaultPrevented || e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;

        const link = getFileLink(e.target);
        if (!link) return;

        const filename = (link.dataset.fileName || link.textContent).trim();
        const extMatch = filename.match(/\.([0-9a-z]+)$/i);
        const ext = extMatch ? extMatch[1].toLowerCase() : '';

        const mimeType = Object.hasOwn(mimeTypes, ext) ? mimeTypes[ext] : '';
        const isVideo = mimeType.startsWith('video/');
        const isAudio = mimeType.startsWith('audio/');
        const isImage = mimeType.startsWith('image/');
        const isText = mimeType.startsWith('text/');
        // browsers without an own pdf viewer (e.g. Chrome on Android) can't show a pdf within the iframe
        const isPdf = mimeType === 'application/pdf' && navigator.pdfViewerEnabled !== false;

        if (!(isVideo || isAudio || isImage || isText || isPdf)) {
            // Ensure non-previewable files (archives, office docs) open in a separate window so the main PWA stays open
            link.setAttribute('target', '_blank');
            link.setAttribute('rel', 'noopener noreferrer');
            return;
        }

        e.preventDefault();
        e.stopPropagation();

        // hide a tooltip of the link, otherwise it will stay visible above the modal
        const tooltip = bootstrap.Tooltip.getInstance(link);
        if (tooltip) {
            tooltip.hide();
        }

        // the preview needs the inline view of the file, the download link the attachment
        const downloadUrl = link.href.replace(/&view=1/g, '');
        const viewUrl = downloadUrl + '&view=1';

        previewTitle.textContent = filename;
        downloadLink.href = downloadUrl;
        downloadLink.setAttribute('download', filename);
        previewShareUrl = viewUrl;
        newWindowLink.classList.add('d-none');
        previewBody.replaceChildren();

        if (isVideo) {
            previewIcon.className = 'bi bi-file-earmark-play-fill text-primary me-2';
            previewBody.parentElement.className = 'modal-body p-0 text-center bg-black d-flex align-items-center justify-content-center';
            previewBody.append(createElement('video', {controls: '', autoplay: '', playsinline: '', class: 'w-100', src: viewUrl},
                'max-height: 70vh; display: block; background: #000;'));
        } else if (isAudio) {
            previewIcon.className = 'bi bi-file-earmark-music-fill text-primary me-2';
            previewBody.parentElement.className = 'modal-body p-4 text-center bg-light';
            const wrapper = createElement('div', {class: 'my-3'});
            wrapper.append(
                createElement('i', {class: 'bi bi-music-note-beamed fs-1 text-primary d-block mb-3'}),
                createElement('audio', {controls: '', autoplay: '', src: viewUrl}, 'width: 100%; max-width: 500px;')
            );
            previewBody.append(wrapper);
        } else if (isImage) {
            previewIcon.className = 'bi bi-file-earmark-image text-primary me-2';
            previewBody.parentElement.className = 'modal-body p-2 text-center bg-dark d-flex align-items-center justify-content-center';
            previewBody.append(createElement('img', {src: viewUrl, alt: filename, class: 'img-fluid rounded'},
                'max-height: 75vh; object-fit: contain;'));
        } else {
            previewIcon.className = isText
                ? 'bi bi-file-earmark-text-fill text-primary me-2'
                : 'bi bi-file-earmark-pdf-fill text-primary me-2';
            previewBody.parentElement.className = isText ? 'modal-body p-0 bg-white' : 'modal-body p-0 text-center bg-dark';
            const attributes = {src: viewUrl, title: filename};
            if (isText) {
                attributes.sandbox = '';
            } else {
                newWindowLink.href = viewUrl;
                newWindowLink.classList.remove('d-none');
            }
            previewBody.append(createElement('iframe', attributes,
                'width: 100%; height: clamp(320px, 65vh, 760px); border: none; display: block;'));
        }

        previewModal.show();
    });
});
