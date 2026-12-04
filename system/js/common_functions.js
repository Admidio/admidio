/**
 ***********************************************************************************************
 * Common JavaScript functions that are used in multiple Admidio scripts.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 ***********************************************************************************************
 */

// Delay tooltip display while hiding immediately when the pointer leaves.
bootstrap.Tooltip.Default.delay = {show: 500, hide: 0};

/**
 * The function can be used to show or hide an element. Therefore, a small
 * caret is used that will change his orientation if the element is hidden.
 * @param {string} element This is the element you must click to show or hide another element.
 *                         The element must have a data-target attribut which contains the id of the
 *                         element to hide.
 */
function showHideBlock(element) {
    var targetElementId = $(element).data("target");
    if($("#" + targetElementId).is(":hidden")) {
        $("#" + targetElementId).show("slow");
        $("#" + $(element).attr("id") + " .bi").attr("class", "bi bi-caret-down-fill")
    } else {
        $("#" + targetElementId).hide("slow");
        $("#" + $(element).attr("id") + " .bi").attr("class", "bi bi-caret-right-fill")
    }
}

/**
 * Add a button behind each of the elements that copies its content to the clipboard: the value of a
 * form control (or its placeholder while it is empty), otherwise the text of the element. An element
 * that already has its button is skipped, so several panels of one page may call this.
 * @param {jQuery} $elements The elements, e.g. $(".copy-container").
 * @param {string} title     The tooltip of the button, e.g. the text of SYS_COPY_CLIPBOARD.
 */
function addCopyButtons($elements, title) {
    $elements.each(function () {
        let $element = $(this);
        if ($element.data("copyButtonAdded")) {
            return;
        }
        $element.data("copyButtonAdded", true);

        // Wrap the element in a flex container to maintain full width
        let $wrapper = $("<div>").css({
            "display": "flex",
            "align-items": "center",
            "width": "100%"
        });

        // Ensure input and textarea elements keep their full width
        if ($element.is("input, textarea, select")) {
            $element.css({
                "flex": "1",
                "width": "100%"
            });
        }

        let $copyButton = $("<div>")
            .addClass("copy-btn")
            .html('<i class="bi bi-copy"></i>')
            .attr("title", title)
            .css({
                "cursor": "pointer",
                "margin-left": "4px",
                "padding": "0px"
            });

        $element.wrap($wrapper);
        $element.after($copyButton);

        $copyButton.on("click", function () {
            let textToCopy = "";

            if ($element.is("input, textarea, select")) {
                textToCopy = $element.val();
                // an empty field with a placeholder copies the placeholder, e.g. a default URL
                if (textToCopy === "" && $element.is("input, textarea")) {
                    textToCopy = $element.attr("placeholder") || "";
                }
            } else {
                textToCopy = $element.text().trim();
            }

            navigator.clipboard.writeText(textToCopy).then(() => {
                $copyButton.html('<i class="bi bi-clipboard-check"></i>');
                setTimeout(() => {
                    $copyButton.html('<i class="bi bi-copy"></i>');
                }, 1500);
            }).catch(err => {
                console.error("Failed to copy:", err);
            });
        });
    });
}

/**
 * This function can be used to consistently show or hide a message block with the given message.
 * The HTML element must exist and will not be created.
 * @param {string} id The HTML id of the message block
 * @param {string} message The message to show (optionally with HTML markup), or empty string to
 *                       hide the message block.
 */
function showMessageDiv(id, message) {
    if (message.trim() !== '') {
        $('#' + id).html(message).show();
    } else {
        $('#' + id).hide();
    }
}

/**
 * The function can be used to show or hide a text block that is longer than the
 * visible area. Therefore, a small caret is used that will change his orientation
 * if the text block is hidden.
 * @param {HTMLElement} element This is the element you must click to show or hide another text block.
 *                              The element must have a data-target attribute which contains the id of the
 *                              element to hide.
 * @param {Array} butonTexts This is an array with two strings that will be used as button texts.
 *                           The first string will be used if the text block is hidden and the second
 *                           string will be used if the text block is shown.
 */
function showHideMoreText(element, butonTexts) {
    var $target  = $("#" + $(element).data("target"));
    var $button = $("#" + $(element).attr("id"));
    $target.toggleClass("expanded");
    if ($target.hasClass("expanded")) {
        $button.html(butonTexts[1]);
    } else {
        $button.html(butonTexts[0]);
    }
}

/**
 * This function checks if a tbody element is empty (i.e., has no visible tr elements).
 * @param   {HTMLElement} tbodyElement  The tbody element to check.
 * @returns {boolean}                   True if the tbody element is empty, false otherwise.
 */
function isTbodyEmpty(tbodyElement) {
    if (!tbodyElement) {
        return false;
    }

    rows = tbodyElement.querySelectorAll("tr");
    count = 0;

    for (let i = 0; i < rows.length; i++) {
        if (rows[i].style.display === "none") {
            continue;
        }
        else {
            count++;
        }
    }

    if (count === 1) {
        return true;   // the tbody element only holds the last visible element
    }
    else {
        return false;
    }
}

/**
 * This function can be used to call a specific url and hide an html element
 * in dependence from the returned data. If the data received is "done" then
 * the element will be hidden otherwise the data will be shown in an error block.
 * @param {string}   elementId  This is the id of a html element that should be hidden.
 * @param {string}   url        This is the url that will be called.
 * @param {string}   csrfToken  If this is set than it will be added to the post request.
 * @param {function} [callback] A name of a function that should be called if the return was positive.
 */
function callUrlHideElement(elementId, url, csrfToken, callback) {
    var entryDeleted = document.getElementById(elementId);
    if (!entryDeleted) {
        entryDeleted = document.getElementById("row_" + elementId);
    }

    // send RequestObject and delete entry
    $.post(url, {
        "adm_csrf_token": csrfToken,
        "uuid": elementId
        }, function(data) {
        const messageText = $("#adm_status_message");
        var returnStatus = "error";
        var returnMessage = "";

        try {
            const returnData = JSON.parse(data);
            returnStatus = returnData.status;
            if (typeof returnData.message !== 'undefined') {
                returnMessage = returnData.message;
            }
        } catch (e) {
            // fallback for old implementation without JSON response
            if (data === "done") {
                returnStatus = "success";
            } else {
                returnMessage = data;
            }
        }

        if (returnStatus === "success") {
            if (returnMessage !== "") {
                messageText.html("<div class=\"alert alert-success\"><i class=\"bi bi-check-lg\"></i>" + returnMessage + "</div>");
                setTimeout(function(){
                        $("#adm_modal").modal("hide");
                        $("#adm_modal_messagebox").modal("hide");
                        if (callback === "callbackRoles") {
                            $(entryDeleted).fadeOut("slow", callbackRoles);
                        } else if (callback === "callbackFormerRoles") {
                            $(entryDeleted).fadeOut("slow", callbackFormerRoles);
                        } else if (callback === "callbackFutureRoles") {
                            $(entryDeleted).fadeOut("slow", callbackFutureRoles);
                        } else if (callback === "callbackProfilePhoto") {
                            callbackProfilePhoto();
                        } else if (callback === "callbackItemPicture") {
                            callbackItemPicture();
                        } else if (callback !== "" && callback !== undefined && typeof window[callback] === "function") {
                            // call the custom callback function
                            window[callback]();
                        } else {
                            $(entryDeleted).fadeOut("slow");
                        }
                    }, 2000);
            } else {
                $("#adm_modal").modal("hide");
                $("#adm_modal_messagebox").modal("hide");
                if (callback === 'callbackRoles') {
                    $(entryDeleted).fadeOut("slow", callbackRoles);
                } else if (callback === 'callbackFormerRoles') {
                    $(entryDeleted).fadeOut("slow", callbackFormerRoles);
                } else if (callback === 'callbackFutureRoles') {
                    $(entryDeleted).fadeOut("slow", callbackFutureRoles);
                } else if (callback === 'callbackProfilePhoto') {
                    callbackProfilePhoto();
                } else if (callback === "callbackItemPicture") {
                    callbackItemPicture();
                } else if (callback !== "" && callback !== undefined && typeof window[callback] === "function") {
                    // call the custom callback function
                    window[callback]();
                } else {
                    $(entryDeleted).fadeOut("slow");
                }
            }

            if (entryDeleted) {
                var tbodyElement = entryDeleted.closest("tbody");
                if (isTbodyEmpty(tbodyElement)) {
                    $(tbodyElement).fadeOut("slow");
                    var tbodyElement2 = tbodyElement.previousElementSibling;
                    if (isTbodyEmpty(tbodyElement2)) {
                        $(tbodyElement2).fadeOut("slow");
                    }
                }
            }
        } else {
            // entry could not be deleted, then show content of data or a common error message
            if (returnMessage.length === 0) {
                returnMessage = "Error: Undefined error occurred!";
            }
            messageText.html("<div class=\"alert alert-danger\"><i class=\"bi bi-exclamation-circle-fill\"></i>" + returnMessage + "</div>");
        }
    });
}

/**
 * This function can be used to call a specific url and hide multiple html elements
 * in dependence from the returned data. If the data received is "done" then
 * the elements will be hidden otherwise the data will be shown in an error block.
 * @param {string}   elementPrefix This is the prefix of the html elements ids that should be hidden.
 * @param {array}   elementId  This is the array of ids of the html elements that should be hidden.
 * @param {string}   url        This is the url that will be called.
 * @param {string}   csrfToken  If this is set than it will be added to the post request.
 * @param {function} [callback] A name of a function that should be called if the return was positive.
 */
function callUrlHideElements(elementPrefix, elementIds, url, csrfToken, callback) {
    // 1) normalize to an array
    var rawIds = Array.isArray(elementIds)
        ? elementIds.slice()         // clone the array if it already is one
        : [ elementIds ];            // wrap single value into array

    // 2) prefix each entry
    var ids = rawIds.map(function(id){
        return elementPrefix + id;
    });
    // helper: fade out one row (and optional callback) by id
    function _fadeOutById(id) {
        var entry = document.getElementById(id) || document.getElementById("row_" + id);
        if (!entry) {
            return;
        }

        // do the fade
        $(entry).fadeOut("slow");

        // then check if its <tbody> is now empty
        var tbodyElement = entry.closest("tbody");
        if (isTbodyEmpty(tbodyElement)) {
            $(tbodyElement).fadeOut("slow");
            var tbodyElement2 = tbodyElement.previousElementSibling;
            if (isTbodyEmpty(tbodyElement2)) {
                $(tbodyElement2).fadeOut("slow");
            }
        }
    }

    // send AJAX
    $.post(url, {
        "adm_csrf_token": csrfToken,
        "uuids[]": ids   // PHP will see $_POST['uuids'] as an array
    }, function(responseData) {
        var status = "error", msg = "";
        try {
            var d = typeof responseData === "object" ? responseData : JSON.parse(responseData);
            status = d.status || status;
            statusData = d.statusData || [];
            msg    = d.message || "";
        } catch (e) {
            if (responseData === "done") {
                status = "success";
            }
            else {
                msg = responseData;
            }
        }

        var $modalMsg = $("#adm_status_message");
        if (status === "success") {
            if (msg) {
                $modalMsg.html('<div class="alert alert-success"><i class="bi bi-check-lg"></i> '+msg+'</div>');
                setTimeout(function(){
                    if (document.activeElement) {
                        document.activeElement.blur();
                    }
                    $("#adm_modal, #adm_modal_messagebox").modal("hide");

                    // fade out each if no custom callback is set
                    if (callback !== "" && callback !== undefined && typeof window[callback] === "function") {
                        // call the custom callback function
                        window[callback]();
                    } else {
                        ids.forEach(_fadeOutById);
                    }
                }, 1500);
            } else {
                if (document.activeElement) {
                    document.activeElement.blur();
                }
                $("#adm_modal, #adm_modal_messagebox").modal("hide");
                // fade out each if no custom callback is set
                if (callback !== "" && callback !== undefined && typeof window[callback] === "function") {
                    // call the custom callback function
                    window[callback]();
                } else {
                    ids.forEach(_fadeOutById);
                }
            }
        } else if(status === "warning") {
            if (msg) {
                $modalMsg.html('<div class="alert alert-warning"><i class="bi bi-exclamation-triangle-fill"></i> '+msg+'</div>');
                setTimeout(function(){
                    $("#adm_modal, #adm_modal_messagebox").modal("hide");
                    // fade out each if no custom callback is set
                    if (callback !== "" && callback !== undefined && typeof window[callback] === "function") {
                        // call the custom callback function
                        window[callback]();
                    } else {
                        ids.forEach(function (id) {
                            var pureId = id.startsWith(elementPrefix) ? id.substring(elementPrefix.length) : id;
                            if (statusData[pureId] === "success") {
                                _fadeOutById(id);
                            }
                        });
                    }
                }, 1500);
            } else {
                $("#adm_modal, #adm_modal_messagebox").modal("hide");
                // fade out each if no custom callback is set
                if (callback !== "" && callback !== undefined && typeof window[callback] === "function") {
                    // call the custom callback function
                    window[callback]();
                } else {
                    ids.forEach(function (id) {
                        var pureId = id.startsWith(elementPrefix) ? id.substring(elementPrefix.length) : id;
                        if (statusData[pureId] === "success") {
                            _fadeOutById(id);
                        }
                    });
                }
            }
        } else {
            if (!msg) {
                msg = "Error: Undefined error occurred!";
            }
            $modalMsg.html('<div class="alert alert-danger"><i class="bi bi-exclamation-circle-fill"></i> '+msg+'</div>');
        }
    });
}

/**
 * The function converts the format of the php date() function
 * to the format that is used of the luxon.js script.
 * @param {string} format A string with the format definition of the php date() function
 * @return {string} Format of moment.js script
 */
function formatPhpToLuxon(format) {
    const formatMap = {
        d: "dd",
        D: "ccc",
        j: "d",
        l: "cccc",
        N: "E",
        S: function() {
            return "[" + this.format("Do").replace(/\d*/g, "") + "]";
        },
        w: "d",
        z: function() {
            return this.format("DDD") - 1;
        },
        W: "W",
        F: "MMMM",
        m: "MM",
        M: "MMM",
        n: "M",
        t: function() {
            return this.daysInMonth();
        },
        L: function() {
            return this.isLeapYear() ? 1 : 0;
        },
        o: "GGGG",
        Y: "yyyy",
        y: "yy",
        a: "a",
        A: "A",
        B: function() {
            var thisUTC = this.clone().utc(),
                // Shamelessly stolen from http://javascript.about.com/library/blswatch.htm
                swatch = ((thisUTC.hours() + 1) % 24) + (thisUTC.minutes() / 60) + (thisUTC.seconds() / 3600);
            return Math.floor(swatch * 1000 / 24);
        },
        g: "h",
        G: "H",
        h: "hh",
        H: "HH",
        i: "mm",
        s: "ss",
        u: "[u]", // not sure if moment has this
        e: "[e]", // moment does not have this
        I: function() {
            return this.isDST() ? 1 : 0;
        },
        O: "ZZ",
        P: "Z",
        T: "[T]", // deprecated in moment
        Z: function() {
            return parseInt(this.format("ZZ"), 10) * 36;
        },
        c: "YYYY-MM-DD[T]HH:mm:ssZ",
        r: "ddd, DD MMM YYYY HH:mm:ss ZZ",
        U: "X"
    },
    formatEx = /[dDjlNSwzWFmMntLoYyaABgGhHisueIOPTZcrU]/g;

    return format.replace(formatEx, function(phpStr) {
        return formatMap[phpStr];
    });
}

/** * This function will redirect the browser to a specific URL with POST data.
 * It creates a form dynamically, appends it to the body, fills it with the data,
 * and submits it to the specified URL.
 * @param {string} url The URL to which the form will be submitted.
 * @param {Object} data An object containing key-value pairs to be sent as POST data.
 */
function redirectPost(url, data) {
    var form = document.createElement("form");
    document.body.appendChild(form);
    form.method = "post";
    form.action = url;
    for (var name in data) {
        if (data.hasOwnProperty(name)) {
            var input = document.createElement("input");
            input.type = "hidden";
            input.name = name;
            input.value = data[name];
            form.appendChild(input);
        }
    }
    form.submit();
}

/**
 * This function updates the visibility of move actions (up, down and move arrows) for table rows.
 * @param {string} $scope the jQuery scope to search for rows (e.g., "tbody.admidio-sortable").
 * @param {string} rowIdPrefix The prefix of the row IDs to target.
 * @param {string} moveActionClass The class of the move action elements (e.g., "admidio-field-move").
 */
function updateMoveActions($scope, rowIdPrefix, moveActionClass) {
    $($scope).each(function() {
        // If the scope is ".card-body", we search for divs with IDs starting with rowIdPrefix.
        // Otherwise, we search for table rows with IDs starting with rowIdPrefix.
        if ($scope === ".card-body" || $scope === ".accordion") {
            var $rows = $(this).find("div[id^=" + rowIdPrefix + "]").has("." + moveActionClass).filter(function() {
                return $(this).css("display") !== "none";
            });
        } else {
            var $rows = $(this).find("tr[id^=" + rowIdPrefix + "]").has("." + moveActionClass).filter(function() {
                return $(this).css("display") !== "none";
            });
        }
        $rows.each(function(index) {
            var $upArrow   = $(this).find("." + moveActionClass + "[data-direction='UP']");
            var $downArrow = $(this).find("." + moveActionClass + "[data-direction='DOWN']");
            var $arrowMove = $(this).find(".handle").closest("a");

            if (index === 0) {
                $upArrow.css("visibility", "hidden");
            } else {
                $upArrow.css("visibility", "visible");
            }

            if (index === $rows.length - 1) {
                $downArrow.css("visibility", "hidden");
            } else {
                $downArrow.css("visibility", "visible");
            }

            if ($arrowMove) {
                if (index === 0 && index === $rows.length - 1) {
                    $arrowMove.css("visibility", "hidden");
                } else {
                    $arrowMove.css("visibility", "visible");
                }
            }
        });
    });
}

/**
 * The function will move a table row one step up or down in the current table.
 * After that an url is called that should update the database with the new sequence of the row object.
 * @param element Element that is clicked. Element should have data-uuid, data-direction and data-target attributes
 * @param {string} updateSequenceUrl Url to update the sequence of the element in the database
 * @param {string} csrfToken  If this is set than it will be added to the post request.
 */
function moveTableRow(element, updateSequenceUrl, csrfToken) {
    var uuid = $(element).data("uuid");
    var direction = $(element).data("direction");
    var target = $(element).data("target");

    $.post(updateSequenceUrl + "?mode=sequence&uuid=" + uuid + "&direction=" + direction, {
            "adm_csrf_token": csrfToken,
            "direction": direction,
            "uuid": uuid,
            "mode": "sequence"
        }, function(data) {
            var returnStatus = "error";
            var returnMessage = "";

            try {
                const returnData = JSON.parse(data);
                returnStatus = returnData.status;
                if (typeof returnData.message !== 'undefined') {
                    returnMessage = returnData.message;
                }
            } catch (e) {
                // fallback for old implementation without JSON response
                if (data === "done") {
                    returnStatus = "success";
                } else {
                    returnMessage = data;
                }
            }

            if (returnStatus === "success") {
                $(".admidio-icon-link .bi").tooltip("hide");

                if (direction === "UP") {
                    $("#"+target).prev().before($("#"+target));
                } else {
                    $("#"+target).next().after($("#"+target));
                }
            } else {
                // entry could not be deleted, then show content of data or a common error message
                if (returnMessage.length === 0) {
                    returnMessage = "Error: Undefined error occurred!";
                }
                alert(returnMessage);
            }
        });
}

/**
 * Copies the text to the clipboard. The clipboard API is only available in secure contexts (https),
 * otherwise the older execCommand is used.
 * @param {string} text The text that should be copied to the clipboard.
 * @returns {Promise<boolean>} Resolves with true if the text was copied.
 */
function copyToClipboard(text) {
    const copyWithExecCommand = function () {
        // within an open modal the textarea must be part of the modal, otherwise the focus trap of the
        // modal doesn't allow to select its text
        const activeElement = document.activeElement;
        const container = (activeElement && activeElement.closest(".modal")) || document.body;
        const textarea = document.createElement("textarea");
        textarea.value = text;
        textarea.setAttribute("readonly", "");
        textarea.style.cssText = "position: fixed; top: 0; left: 0; opacity: 0;";
        container.appendChild(textarea);
        textarea.focus();
        textarea.select();
        let copied = false;
        try {
            copied = document.execCommand("copy");
        } catch (error) {
            copied = false;
        }
        textarea.remove();
        if (activeElement && typeof activeElement.focus === "function") {
            activeElement.focus();
        }
        return copied;
    };

    if (navigator.clipboard && window.isSecureContext) {
        return navigator.clipboard.writeText(text).then(function () {
            return true;
        }, copyWithExecCommand);
    }
    return Promise.resolve(copyWithExecCommand());
}

/**
 * Checks if the browser can share a link with the share dialog of the system (Web Share API).
 * @returns {boolean} Returns true if the share dialog is available.
 */
function canShareLink() {
    return typeof navigator.share === "function";
}

/**
 * Shares a link with the share dialog of the system. If the browser can't share links, the link is
 * copied to the clipboard, and if this also fails, the link is shown in a prompt to copy it manually.
 * @param {string} url         The link that should be shared.
 * @param {string} title       The title of the shared link, e.g. the name of the file.
 * @param {string} promptLabel The text of the prompt that shows the link.
 * @returns {Promise<string>} Resolves with "shared", "cancelled", "copied" or "prompt".
 */
function shareOrCopyLink(url, title, promptLabel) {
    const copyLink = function () {
        return copyToClipboard(url).then(function (copied) {
            if (copied) {
                return "copied";
            }
            window.prompt(promptLabel, url);
            return "prompt";
        });
    };

    if (canShareLink()) {
        return navigator.share({title: title, url: url}).then(function () {
            return "shared";
        }, function (error) {
            // the user closed the share dialog
            if (error && error.name === "AbortError") {
                return "cancelled";
            }
            return copyLink();
        });
    }
    return copyLink();
}

/**
 * The function will show a modal window in bootstrap style with a message.
 * @param {string} message Text of the message that should be shown.
 * @param {string} title   Optional a title for the modal. If not set the default "notice" will be shown.
 * @param {string} type    Optional a type could be set.
 *                         "warning" - A warning icon and the message with alert-warning class will be shown
 *                         "error"   - A warning icon and the message with alert-danger class will be shown
 * @param {string} buttons Optional the setting of the buttons that should be shown.
 *                         "yes-no" - A primary "Yes" button with a secondary "No" button.
 * @param {string} href    Optional a link that will be called by a click of the "Yes" button..
 * @param {Array} buttonTexts Optional confirm and cancel labels; defaults to "Yes" and "No".
 */
function messageBox(message, title, type, buttons, href, buttonTexts) {
    $("#adm_status_message").html('');
    if (typeof title !== 'undefined') {
        $("#adm_modal_messagebox .modal-title").html(title);
    }
    if (typeof type === 'undefined') {
        $("#adm_modal_messagebox .modal-body").html("<p>" + message + "</p>");
    } else if (type === 'warning') {
        $("#adm_modal_messagebox .modal-body").html("<p class=\"alert alert-warning\"><i class=\"bi bi-exclamation-triangle-fill\"  style=\"font-size: 2rem;\"></i>" + message + "</p>");
    } else if (type === 'error') {
        $("#adm_modal_messagebox .modal-body").html("<p class=\"alert alert-danger\"><i class=\"bi bi-exclamation-triangle-fill\"  style=\"font-size: 2rem;\"></i>" + message + "</p>");
    }
    if (typeof buttons === 'undefined') {
        $("#adm_modal_messagebox .modal-footer").hide();
    } else if (buttons === 'yes-no') {
        // A message shown before this one without buttons has hidden the footer, and the buttons
        // are in it, so the dialog would have nothing to confirm with.
        $("#adm_modal_messagebox .modal-footer").show();
        $("#adm_messagebox_button_yes").text(buttonTexts && buttonTexts[0]
            ? buttonTexts[0] : $("#adm_messagebox_button_yes").data("default-label"));
        $("#adm_messagebox_button_no").text(buttonTexts && buttonTexts[1]
            ? buttonTexts[1] : $("#adm_messagebox_button_no").data("default-label"));
        // An action may have hidden them while it ran, e.g. the plugin manager.
        $("#adm_messagebox_button_yes, #adm_messagebox_button_no").show();
        $("#adm_messagebox_button_yes").attr('onClick', href);
    }

    const myModalAlternative = new bootstrap.Modal("#adm_modal_messagebox");
    myModalAlternative.show();
}

/**
 * This function will redirect the user's browser to the given URL. If post data is provided,
 * a hidden form is submitted to achieve a html POST. Also, the target is set to top to load the target
 * url within the complete browser window. Otherwise, self.location.href is set to load the URL.
 */
function redirectToURL(url, args = null) {
    if (!args) {
        self.location.href = url;
    } else {
        // Simulate a POST redirect
        const form = document.createElement("form");
        form.method = "POST";
        form.target = "_top";
        form.action = url;
        form.style.display = "none";

        for (const key in args) {
            if (Object.hasOwn(args, key)) {
                const input = document.createElement("input");
                input.type = "hidden";
                input.name = key;
                input.value = args[key];
                form.appendChild(input);
            }
        }
        document.body.appendChild(form);
        form.submit();
    }
}
/**
 * Returns the message that is shown if an AJAX request failed, e.g. because of a timeout, a lost
 * connection or an error of the server. The HTTP status is added if the server answered.
 * @param {object} jqXHR The jqXHR object of the failed request.
 * @returns {string}
 */
function getRequestFailedMessage(jqXHR) {
    var message = "The request could not be completed. Please check your internet connection and try again.";
    if (typeof gTranslations !== "undefined" && gTranslations.requestFailed) {
        message = gTranslations.requestFailed;
    }
    if (jqXHR && jqXHR.status > 0) {
        message += " (HTTP " + jqXHR.status + ")";
    }
    return message;
}

/**
 * The function will override the submitting of a form. It will call the action url and handle the response
 * of that url. Therefore, a json with status and message key is expected. Also a url key must be provided to
 * which the user will be guided if the form was successfully processed.
 */
function formSubmit(event) {
    var submitButtonID = $("#" + $(this).attr("id") + " button[type=submit]").attr("id");
    var submitButtonIcon = $("#" + submitButtonID + " i");
    var iconClass = submitButtonIcon.attr("class");
    var formAlert = $("#" + $(this).attr("id") + " .form-alert");
    submitButtonIcon.attr("class", "spinner-border spinner-border-sm");
    $("#" + submitButtonID).attr("disabled", true);
    formAlert.hide();

    // disable default form submit
    event.preventDefault();

    $.post({
        url: $(this).attr("action"),
        data: new FormData($(this)[0]),
        processData: false,
        contentType: false,
        success: function(data) {
            try {
                var returnData = typeof data === "object" ? data : JSON.parse(data);
                var returnStatus = returnData.status;
                var returnMessage = returnData.message || "";
                var forwardUrl = returnData.url || "";
                var forwardPost = returnData.url_post || null;
            } catch (e) {
                if ($(".modal-body").length > 0) {
                    $(".modal-body").html(data);
                }
                // no expected JSON response
                returnStatus = "error";
                returnMessage = "Something went wrong while processing your request.<p>" + data + "</p>";
            }

            if (returnStatus === "success") {
                if (returnMessage.length > 0) {
                    formAlert.attr("class", "alert alert-success form-alert");
                    formAlert.html("<i class=\"bi bi-check-lg\"></i><strong>" + returnMessage + "</strong>");
                    formAlert.fadeIn("slow");
                    if (forwardUrl !== "") {
                        setTimeout(function () {
                            redirectToURL(forwardUrl, forwardPost);
                        }, 2500);
                    } else {
                        $("#" + submitButtonID).attr("disabled", false);
                        submitButtonIcon.attr("class", iconClass);
                        setTimeout(function () {
                            $("#adm_modal").modal("hide");
                            $(".form-alert").hide("slow");
                        }, 2500);
                    }
                } else {
                    if (forwardUrl !== "") {
                        redirectToURL(forwardUrl, forwardPost);
                    } else {
                        $("#" + submitButtonID).attr("disabled", false);
                        submitButtonIcon.attr("class", iconClass);
                    }
                }
            } else {
                if ($("#adm_captcha").length > 0) {
                    $("#adm_captcha").attr("src", gRootPath + "/libs/securimage/securimage_show.php?" + Math.random());
                    $("#adm_captcha_code").val("");
                }
                if (returnMessage.length == 0) {
                    returnMessage = "Error: Undefined error occurred!";
                }
                $("#" + submitButtonID).attr("disabled", false);
                submitButtonIcon.attr("class", iconClass);
                formAlert.attr("class", "alert alert-danger form-alert");
                formAlert.html("<i class=\"bi bi-exclamation-circle-fill\"></i>" + returnMessage);
                formAlert.fadeIn();
            }
        },
        error: function(jqXHR) {
            // the request failed or the server didn't answer, so the form could be sent again
            $("#" + submitButtonID).attr("disabled", false);
            submitButtonIcon.attr("class", iconClass);
            formAlert.attr("class", "alert alert-danger form-alert");
            formAlert.html("<i class=\"bi bi-exclamation-circle-fill\"></i>" + getRequestFailedMessage(jqXHR));
            formAlert.fadeIn();
        }
    });
}

/**
 * This function will set the X-AJAX-PREVIOUS-URL header for all AJAX requests.
 * This is useful to know the previous URL when processing AJAX requests on the server side.
 */
$(document).ajaxSend(function(event, jqXHR, settings) {
    jqXHR.setRequestHeader('X-AJAX-PREVIOUS-URL', window.location.href);
});

/**
 * This function will reload the complete page if the X-ADMIDIO-REDIRECT header is set.
 * This is useful for example if a user has been logged out and a AJAX call causes an redirect to show the login page.
 * Then the complete page should be reloaded and not only the AJAX content.
 */
$(document).ajaxComplete(function(event, jqXHR) {
    var redirect = jqXHR.getResponseHeader('X-ADMIDIO-REDIRECT');
    if (redirect) {
        // reload the complete page and not only the AJAX content
        window.location.href = redirect;
    }
});

/**
 * This function will override the dataType for AJAX requests to the datatables language files.
 * It ensures that the response is treated as JSON and sets the correct MIME type.
 */
$.ajaxPrefilter(function(options, originalOptions, jqXHR) {
    if (options.url.indexOf('/datatables/language/') !== -1) {
        options.dataType = 'json';
        jqXHR.overrideMimeType('application/json');
    }
});
