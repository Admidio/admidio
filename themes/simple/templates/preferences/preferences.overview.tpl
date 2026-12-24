<form {foreach $attributes as $attribute}
        {$attribute@key}="{$attribute}"
    {/foreach}>

    {include 'sys-template-parts/form.input.tpl' data=$elements['adm_csrf_token']}
    {* include the hidden inputs of all widgets: their position and their width *}
    {foreach $elements as $key => $element}
        {if {string_contains haystack=$key needle="_overview_sequence"}}
            {include 'sys-template-parts/form.input.tpl' data=$element}
        {/if}
        {if {string_contains haystack=$key needle="_overview_width"}}
            {include 'sys-template-parts/form.input.tpl' data=$element}
        {/if}
    {/foreach}

    {* show the description *}
    {include 'sys-template-parts/form.description.tpl' data=$elements['adm_overview_description']}
    {include 'sys-template-parts/form.select.tpl' data=$elements['overview_columns']}

    {* Below lg the overview page itself shows one or two columns, so the editor cannot preview the rows there. *}
    <div class="alert alert-info d-lg-none" role="note">
        <i class="bi bi-info-circle-fill"></i>{$l10n->get('SYS_OVERVIEW_WIDE_SCREEN_PREVIEW')}
    </div>

    {* The widgets in the same grid as on the overview page; the classes are kept up to date by the script below.
       The texts with placeholders are filled in by the script for the announcements to screen readers. *}
    <div class="admidio-overview-editor admidio-overview-grid admidio-overview-columns-{$overviewColumns} bg-body rounded p-3 mb-5"
        data-text-width="{$l10n->get('SYS_EXTENSION_COLUMNS_WIDE')|escape:'html'}"
        data-text-position="{$l10n->get('SYS_EXTENSION_POSITION')|escape:'html'}">
    {foreach $overviewPlugins as $overviewPlugin}
        <div class="admidio-overview-plugin admidio-overview-width-{$overviewPlugin.width.value}"
            data-sequence-key="{$overviewPlugin.sequence.key|escape:'html'}" data-width-key="{$overviewPlugin.width.key|escape:'html'}"
            data-width="{$overviewPlugin.width.value}" data-plugin-id="{$overviewPlugin.id|escape:'html'}"
            data-plugin-name="{$overviewPlugin.name|escape:'html'}">
            {* Grip on the right edge to drag the width; the buttons below do the same for keyboard and small screens. *}
            <span class="admidio-overview-resize-handle" aria-hidden="true" title="{$l10n->get('SYS_DRAG_TO_CHANGE_WIDTH')|escape:'html'}"></span>
            <div class="card admidio-card h-100 m-0">
                <div class="card-body d-flex flex-column justify-content-center align-items-center gap-2 text-center">
                    <div>
                        {if isset($overviewPlugin.icon)}<i class="bi {$overviewPlugin.icon|escape:'html'}"></i>{/if} {$overviewPlugin.name|escape:'html'}
                        {if !$overviewPlugin.enabled}
                            <span class="badge bg-secondary">{$l10n->get('SYS_DISABLED')}</span>
                        {/if}
                    </div>
                    <div class="d-flex flex-wrap justify-content-center align-items-center gap-3">
                        <div class="d-flex align-items-center gap-1">
                            {include 'sys-template-parts/list.move.tpl' moveActions=[
                                ['direction' => 'UP', 'label' => $l10n->get('SYS_MOVE_UP', array($overviewPlugin.name)), 'class' => 'admidio-plugin-move', 'attributes' => ['data-plugin-id' => "`$overviewPlugin.id`", 'role' => 'button']],
                                ['direction' => 'DOWN', 'label' => $l10n->get('SYS_MOVE_DOWN', array($overviewPlugin.name)), 'class' => 'admidio-plugin-move', 'attributes' => ['data-plugin-id' => "`$overviewPlugin.id`", 'role' => 'button']]
                            ]}
                        </div>
                        <div class="admidio-overview-width-control d-flex align-items-center gap-1" role="group"
                            aria-label="{$l10n->get('SYS_WIDTH_IN_COLUMNS')}: {$overviewPlugin.name|escape:'html'}">
                            <button type="button" class="admidio-icon-link border-0 bg-transparent admidio-overview-narrower"
                                aria-label="{$l10n->get('SYS_MAKE_NARROWER', array($overviewPlugin.name))|escape:'html'}"
                                title="{$l10n->get('SYS_MAKE_NARROWER', array($overviewPlugin.name))|escape:'html'}">
                                <i class="bi bi-dash-circle-fill"></i>
                            </button>
                            <span class="admidio-overview-width-value" title="{$l10n->get('SYS_WIDTH_IN_COLUMNS')}">{$overviewPlugin.width.value}</span>
                            <button type="button" class="admidio-icon-link border-0 bg-transparent admidio-overview-wider"
                                aria-label="{$l10n->get('SYS_MAKE_WIDER', array($overviewPlugin.name))|escape:'html'}"
                                title="{$l10n->get('SYS_MAKE_WIDER', array($overviewPlugin.name))|escape:'html'}">
                                <i class="bi bi-plus-circle-fill"></i>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    {/foreach}
    </div>
    {* Screen readers announce what a button or a drag changed. *}
    <div class="admidio-overview-announcement visually-hidden" aria-live="polite"></div>

    {* Include the save button *}
    {include 'sys-template-parts/form.button.tpl' data=$elements['adm_button_save_overview']}
    <div class="form-alert" style="display: none;">&nbsp;</div>
</form>

<script>
    (function () {
        // The panel can be loaded into the desktop and into the mobile container. Set up only the
        // editor that was just loaded, not one that is left over in the other container.
        var $editor = $(".admidio-overview-editor").filter(function () {
            return !$(this).data("initialized");
        }).last();
        if (!$editor.length) {
            return;
        }
        $editor.data("initialized", true);

        var $form = $editor.closest("form");
        var $columns = $form.find("select[name='overview_columns']");
        var $announcement = $form.find(".admidio-overview-announcement");

        // Fill the placeholders #VAR1#, #VAR2#, ... of a translated text.
        function formatText(text, values) {
            return String(text).replace(/#VAR(\d+)#/g, function (match, number) {
                var value = values[parseInt(number, 10) - 1];
                return value === undefined ? match : String(value);
            });
        }

        // Tell screen readers what changed. The text is set after a short pause, so the same text
        // is announced again when it is repeated.
        function announce(text) {
            $announcement.text("");
            window.setTimeout(function () {
                $announcement.text(text);
            }, 50);
        }

        // Announce the width of a widget.
        function announceWidth($item) {
            announce(formatText($editor.data("text-width"), [$item.data("plugin-name"), $item.data("width"), getColumns()]));
        }

        // Announce the position of a widget in the order of the overview.
        function announcePosition($item) {
            var $items = $editor.find(".admidio-overview-plugin");
            announce(formatText($editor.data("text-position"), [$item.data("plugin-name"), $items.index($item) + 1, $items.length]));
        }

        // A button that cannot be used at the moment stays focusable, so the keyboard focus is not lost.
        function setUnavailable($button, unavailable) {
            $button.attr("aria-disabled", unavailable ? "true" : "false");
        }

        // Number of columns the administrator chose in the select box.
        function getColumns() {
            return Math.max(1, parseInt($columns.val(), 10) || 1);
        }

        // Replace the class of an element that starts with the given prefix and ends with a number.
        function setNumberClass($element, prefix, number) {
            var pattern = new RegExp("(^|\\s)" + prefix + "\\d+(?=\\s|$)", "g");
            $element.attr("class", $element.attr("class").replace(pattern, " ").trim());
            $element.addClass(prefix + number);
        }

        // Write the order and the width of every widget into the hidden inputs of the form.
        function writeValues() {
            $editor.find(".admidio-overview-plugin").each(function (index) {
                var $item = $(this);
                $form.find("input[name='" + $item.data("sequence-key") + "']").val(index + 1);
                $form.find("input[name='" + $item.data("width-key") + "']").val($item.data("width"));
            });
        }

        // Show every widget with its width, limited to the columns, and update the buttons.
        function updateWidgets() {
            var columns = getColumns();
            var $items = $editor.find(".admidio-overview-plugin");

            setNumberClass($editor, "admidio-overview-columns-", columns);

            $items.each(function (index) {
                var $item = $(this);
                var width = Math.min(Math.max(1, parseInt($item.data("width"), 10) || 1), columns);

                $item.data("width", width);
                setNumberClass($item, "admidio-overview-width-", width);
                $item.find(".admidio-overview-width-value").text(width);
                $item.find(".admidio-overview-width-control").toggleClass("d-none", columns === 1);
                $item.find(".admidio-overview-resize-handle").toggleClass("invisible", columns === 1);
                setUnavailable($item.find(".admidio-overview-narrower"), width <= 1);
                setUnavailable($item.find(".admidio-overview-wider"), width >= columns);

                // the first widget cannot move up, the last one cannot move down
                setUnavailable($item.find('.admidio-plugin-move[data-direction="UP"]'), index === 0);
                setUnavailable($item.find('.admidio-plugin-move[data-direction="DOWN"]'), index === $items.length - 1);
            });

            writeValues();
        }

        // Narrower and wider buttons
        $editor.on("click", ".admidio-overview-narrower, .admidio-overview-wider", function (event) {
            event.preventDefault();
            if ($(this).attr("aria-disabled") === "true") {
                return;
            }
            var $item = $(this).closest(".admidio-overview-plugin");
            var step = $(this).hasClass("admidio-overview-wider") ? 1 : -1;
            $item.data("width", (parseInt($item.data("width"), 10) || 1) + step);
            updateWidgets();
            announceWidth($item);
        });

        // Move buttons: the keyboard way to change the order, and the touch way on small screens
        $editor.on("click", ".admidio-plugin-move", function (event) {
            event.preventDefault();
            if ($(this).attr("aria-disabled") === "true") {
                return;
            }
            var $item = $(this).closest(".admidio-overview-plugin");
            var direction = String($(this).data("direction") || "").toUpperCase();

            if (direction === "UP") {
                $item.insertBefore($item.prevAll(".admidio-overview-plugin").first());
            } else if (direction === "DOWN") {
                $item.insertAfter($item.nextAll(".admidio-overview-plugin").first());
            }
            updateWidgets();
            // moving the widget in the page takes the focus away from the button that was used
            this.focus();
            announcePosition($item);
        });

        // The move buttons are links; like real buttons they also react to the space key.
        $editor.on("keydown", ".admidio-plugin-move", function (event) {
            if (event.key === " ") {
                event.preventDefault();
                $(this).trigger("click");
            }
        });

        $columns.on("change", updateWidgets);

        // Drag the right edge of a widget to change its width. The width snaps to whole columns and
        // is counted from where the drag started, so a widget that wraps into the next row while it
        // grows does not jump back and forth. The moves are followed on the whole document, so the
        // drag goes on when the pointer leaves the narrow grip.
        var resize = null;

        // The column width and the gap of the grid as it is shown at the moment.
        function getGridMetrics() {
            var style = window.getComputedStyle($editor[0]);
            var gap = parseFloat(style.columnGap) || 0;
            var shownColumns = style.gridTemplateColumns.split(" ").length;
            var contentWidth = $editor[0].clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight);
            return { shownColumns: shownColumns, step: (contentWidth - (shownColumns - 1) * gap) / shownColumns + gap };
        }

        // Follow the pointer and give the widget the width it reaches.
        function moveResize(event) {
            var width = resize.startWidth + Math.round((event.clientX - resize.startX) / resize.step);
            width = Math.min(Math.max(1, width), getColumns());
            if (width !== resize.$item.data("width")) {
                resize.$item.data("width", width);
                updateWidgets();
            }
        }

        // End a drag; with restore the widget gets back the width it had before.
        function endResize(restore) {
            if (resize === null) {
                return;
            }
            if (restore) {
                resize.$item.data("width", resize.startWidth);
            }
            var $item = resize.$item;
            var changed = $item.data("width") !== resize.startWidth;
            resize.$handle.removeClass("admidio-overview-resizing");
            $("body").removeClass("user-select-none");
            $(document).off(".admidioOverviewResize");
            resize = null;
            updateWidgets();
            if (changed) {
                announceWidth($item);
            }
        }

        $editor.on("pointerdown", ".admidio-overview-resize-handle", function (event) {
            var metrics = getGridMetrics();
            // only where the configured columns are shown; smaller screens use the buttons
            if (resize !== null || event.button !== 0 || metrics.shownColumns !== getColumns() || getColumns() === 1) {
                return;
            }
            event.preventDefault();
            event.stopPropagation();

            var $item = $(this).closest(".admidio-overview-plugin");
            resize = {
                $item: $item,
                $handle: $(this),
                startX: event.clientX,
                startWidth: parseInt($item.data("width"), 10) || 1,
                step: metrics.step
            };
            resize.$handle.addClass("admidio-overview-resizing");
            $("body").addClass("user-select-none");

            $(document)
                .on("pointermove.admidioOverviewResize", moveResize)
                .on("pointerup.admidioOverviewResize", function () {
                    endResize(false);
                })
                .on("pointercancel.admidioOverviewResize", function () {
                    endResize(true);
                })
                .on("keydown.admidioOverviewResize", function (keyEvent) {
                    if (keyEvent.key === "Escape") {
                        endResize(true);
                    }
                });
        });

        // Drag and drop on larger screens
        $editor.sortable({
            items: ".admidio-overview-plugin",
            handle: ".card",
            cancel: "a, button, input, select, .admidio-overview-resize-handle",
            placeholder: "admidio-overview-placeholder",
            tolerance: "pointer",
            distance: 5,
            start: function (event, ui) {
                // the placeholder takes as many columns and as much height as the dragged widget
                setNumberClass(ui.placeholder, "admidio-overview-width-", ui.item.data("width"));
                ui.placeholder.css("height", ui.item.outerHeight());
            },
            update: function (event, ui) {
                updateWidgets();
                announcePosition(ui.item);
            }
        });

        updateWidgets();
    })();
</script>
