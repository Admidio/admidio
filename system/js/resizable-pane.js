/**
 ***********************************************************************************************
 * Changes the width of a pane with a handle, e.g. the folder tree sidebar of the documents and files module.
 *
 * The handle is an element with the role "separator" beside the pane. The width can be changed by dragging the
 * handle with the mouse or a finger, or with the keyboard when the handle has the focus: arrow keys (with Shift
 * larger steps), Home (minimum) and End (maximum). A double click restores the default width. The script only
 * sets a CSS custom property at the pane, the stylesheet of the page uses it as width, e.g.
 * width: var(--admidio-pane-width, 18rem). If the stylesheet doesn't use the property, e.g. an older copy of a
 * theme, the handle is hidden. The handle only works while it is visible, so the stylesheet decides when the width
 * can be changed, e.g. not on small screens. The styles of the handle are in css/resizable-pane.css.
 *
 * @copyright The Admidio Team
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 ***********************************************************************************************
 */

/**
 * @param {HTMLElement} handle   The element with the role "separator" that changes the width.
 * @param {HTMLElement} pane     The element whose width is changed.
 * @param {Object}      options
 * @param {number}      options.minWidth      Minimum width in rem. Default 12.
 * @param {number}      options.maxWidth      Maximum width in rem. Default 40.
 * @param {number}      options.maxShare      Maximum share of the width of the container, e.g. 0.5 = half. Default 0.5.
 * @param {number}      options.smallMaxShare Maximum share of the container on small screens. Default 0.6.
 * @param {string}      options.smallScreen   Media query of small screens. Default "(max-width: 1199.98px)".
 * @param {HTMLElement} options.container     Element whose width is the base of the share. Default: parent of the pane.
 * @param {number}      options.step          Pixels of one arrow key. Default 16.
 * @param {number}      options.largeStep     Pixels of one arrow key with Shift. Default 64.
 * @param {string}      options.property      CSS custom property that gets the width. Default "--admidio-pane-width".
 * @param {string}      options.storageKey    Key of the local storage that remembers the width. Default "": not remembered.
 * @param {Function}    options.onResize      Called with the width in pixels while the width changes, at most once
 *                                            per frame, e.g. to adjust a table beside the pane.
 * @param {Function}    options.onResizeEnd   Called with the width in pixels after the width was changed.
 */
class AdmResizablePane {
    constructor(handle, pane, options) {
        this.handle = handle;
        this.pane = pane;
        this.options = Object.assign({
            minWidth: 12,
            maxWidth: 40,
            maxShare: 0.5,
            smallMaxShare: 0.6,
            smallScreen: "(max-width: 1199.98px)",
            container: pane.parentElement,
            step: 16,
            largeStep: 64,
            property: "--admidio-pane-width",
            storageKey: "",
            onResize: null,
            onResizeEnd: null
        }, options || {});

        // the width that the user has chosen, 0 = default width of the stylesheet; the local storage only keeps it
        // for the next page load, so it is also used if the storage can't be read or written
        this.preferredWidth = this.readWidth();
        // null = not checked yet, false = the stylesheet doesn't use the property, e.g. an older theme
        this.supported = null;
        // id of the pointer that drags the handle, null if the handle is not dragged
        this.pointerId = null;
        // two quick drags are also a double click, but must not restore the default width
        this.dragMoved = false;
        this.dragStartX = 0;
        this.dragStartWidth = 0;
        this.frame = 0;

        this.handle.addEventListener("pointerdown", (event) => this.startDrag(event));
        this.handle.addEventListener("pointermove", (event) => this.drag(event));
        this.handle.addEventListener("pointerup", (event) => this.endDrag(event, true));
        this.handle.addEventListener("pointercancel", (event) => this.endDrag(event, false));
        // the capture is also lost after pointerup, then the drag has already ended
        this.handle.addEventListener("lostpointercapture", (event) => this.endDrag(event, false));
        this.handle.addEventListener("keydown", (event) => this.keydown(event));
        this.handle.addEventListener("dblclick", () => {
            if (this.dragMoved) return;
            this.reset();
        });
        // a smaller window may need a smaller pane, the chosen width is used again when there is space
        window.addEventListener("resize", () => this.refresh());

        this.refresh();
    }

    /**
     * Returns the limits of the width in pixels for the current size of the window.
     * @returns {{min: number, max: number}}
     */
    getLimits() {
        const rem = parseFloat(window.getComputedStyle(document.documentElement).fontSize) || 16;
        const min = Math.round(this.options.minWidth * rem);
        let share = this.options.maxShare;
        if (this.options.smallScreen !== "" && window.matchMedia(this.options.smallScreen).matches) {
            share = this.options.smallMaxShare;
        }
        const containerWidth = this.options.container.getBoundingClientRect().width;
        const max = Math.max(min, Math.round(Math.min(this.options.maxWidth * rem, containerWidth * share)));
        return {min: min, max: max};
    }

    /**
     * Returns the current width of the pane in pixels.
     * @returns {number}
     */
    getWidth() {
        return this.pane.getBoundingClientRect().width;
    }

    /**
     * Shows the pane with a width within the limits. The width is not remembered, see refresh() and reset().
     * @param {number} width Width in pixels, 0 shows the default width of the stylesheet, but also within the limits.
     * @returns {number} The width that is used, 0 if the default width of the stylesheet is within the limits.
     */
    setWidth(width) {
        const limits = this.getLimits();
        const clamp = (value) => Math.min(limits.max, Math.max(limits.min, Math.round(value)));
        if (width > 0) {
            width = clamp(width);
            this.pane.style.setProperty(this.options.property, width + "px");
        } else {
            width = 0;
            this.pane.style.removeProperty(this.options.property);
            // the default width of the stylesheet may be larger than the limit, e.g. in a small window
            if (this.isActive()) {
                const defaultWidth = this.getWidth();
                if (defaultWidth > 0 && clamp(defaultWidth) !== Math.round(defaultWidth)) {
                    width = clamp(defaultWidth);
                    this.pane.style.setProperty(this.options.property, width + "px");
                }
            }
        }
        this.handle.setAttribute("aria-valuemin", String(limits.min));
        this.handle.setAttribute("aria-valuemax", String(limits.max));
        this.handle.setAttribute("aria-valuenow", String(Math.round(this.getWidth())));
        return width;
    }

    /**
     * Shows the chosen width again, e.g. after the pane was shown or the window size changed.
     */
    refresh() {
        this.checkSupport();
        this.setWidth(this.preferredWidth);
    }

    /**
     * Restores the default width and forgets the chosen width.
     */
    reset() {
        this.choose(0);
    }

    // remembers the width that the user has chosen and shows it
    choose(width) {
        this.preferredWidth = this.setWidth(width);
        this.saveWidth(this.preferredWidth);
        this.resizeEnd();
    }

    readWidth() {
        if (this.options.storageKey === "") return 0;
        try {
            const width = parseInt(window.localStorage.getItem(this.options.storageKey), 10);
            if (isNaN(width) || width < 0) {
                return 0;
            }
            return width;
        } catch (e) {
            return 0;
        }
    }

    saveWidth(width) {
        if (this.options.storageKey === "") return;
        try {
            if (width > 0) {
                window.localStorage.setItem(this.options.storageKey, String(width));
            } else {
                window.localStorage.removeItem(this.options.storageKey);
            }
        } catch (e) {
            // the width is only not remembered for the next page load
        }
    }

    // the handle only works while the stylesheet shows it
    isActive() {
        return this.handle.getClientRects().length > 0;
    }

    // A theme whose stylesheet doesn't use the property for the width of the pane, e.g. an older copy of a theme,
    // would show a handle that does nothing. The first time the handle is shown, the property is set to a test
    // value; if the pane doesn't follow, the handle is hidden.
    checkSupport() {
        if (this.supported !== null || !this.isActive()) return;
        this.pane.style.removeProperty(this.options.property);
        const before = this.getWidth();
        let test = before - 24;
        if (test < 1) {
            test = before + 24;
        }
        this.pane.style.setProperty(this.options.property, test + "px");
        this.supported = Math.abs(this.getWidth() - test) < 2;
        this.pane.style.removeProperty(this.options.property);
        if (!this.supported) {
            this.handle.hidden = true;
        }
    }

    // in a right-to-left layout the pane becomes wider when the handle is moved to the left
    direction() {
        if (window.getComputedStyle(this.options.container).direction === "rtl") {
            return -1;
        }
        return 1;
    }

    startDrag(event) {
        // a second finger can't take over the drag of the first one
        if (event.button !== 0 || this.pointerId !== null || !this.isActive()) return;
        event.preventDefault();
        this.pointerId = event.pointerId;
        this.dragMoved = false;
        this.dragStartX = event.clientX;
        this.dragStartWidth = this.getWidth();
        try {
            this.handle.setPointerCapture(event.pointerId);
        } catch (e) {
            // without the capture the drag ends when the pointer leaves the handle
        }
        document.body.classList.add("admidio-resizing");
    }

    drag(event) {
        if (event.pointerId !== this.pointerId) return;
        const moved = (event.clientX - this.dragStartX) * this.direction();
        if (Math.abs(moved) > 2) {
            this.dragMoved = true;
        }
        if (!this.dragMoved) return;
        // a width of 0 would restore the default width, so the minimum is used when dragging further
        this.setWidth(Math.max(1, this.dragStartWidth + moved));
        this.resizeSoon();
    }

    // a released pointer keeps the new width, a cancelled drag shows the chosen width again; a click without
    // moving the pointer changes nothing
    endDrag(event, keep) {
        if (this.pointerId === null || event.pointerId !== this.pointerId) return;
        this.pointerId = null;
        document.body.classList.remove("admidio-resizing");
        if (!this.dragMoved) return;
        if (keep) {
            this.choose(this.getWidth());
        } else {
            this.setWidth(this.preferredWidth);
            this.resizeEnd();
        }
    }

    keydown(event) {
        if (!this.isActive()) return;
        const limits = this.getLimits();
        const current = this.getWidth();
        let step = this.options.step;
        if (event.shiftKey) {
            step = this.options.largeStep;
        }
        let width;
        if (event.key === "ArrowLeft") {
            width = current - step * this.direction();
        } else if (event.key === "ArrowRight") {
            width = current + step * this.direction();
        } else if (event.key === "Home") {
            width = limits.min;
        } else if (event.key === "End") {
            width = limits.max;
        } else {
            return;
        }
        event.preventDefault();
        this.choose(Math.max(1, width));
    }

    // calls onResize at most once per frame while the handle is dragged
    resizeSoon() {
        if (this.frame || typeof this.options.onResize !== "function") return;
        this.frame = window.requestAnimationFrame(() => {
            this.frame = 0;
            this.options.onResize(this.getWidth());
        });
    }

    resizeEnd() {
        const width = this.getWidth();
        if (typeof this.options.onResize === "function") {
            this.options.onResize(width);
        }
        if (typeof this.options.onResizeEnd === "function") {
            this.options.onResizeEnd(width);
        }
    }
}
