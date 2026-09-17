/**
 * Auto-initialize EasyMDE on any textarea with data-easymde attribute.
 *
 * Usage: <textarea name="description" data-easymde>...</textarea>
 *
 * Options can be set via data attributes:
 *   data-easymde-min-height="200px"   (default: 150px)
 *   data-easymde-max-height="500px"   (default: none)
 *   data-easymde-placeholder="..."    (default: textarea's placeholder)
 *   data-max="254"                   (optional submission limit; UTF-16 units)
 *   data-min="100"                   (optional advisory minimum)
 *
 * Uses Bootstrap Icons (already loaded globally) instead of Font Awesome.
 * Gracefully degrades: without JS, the plain textarea works fine.
 */
function initEasyMDE(root) {
    if (typeof EasyMDE === 'undefined') return;

    var textareas = (root || document).querySelectorAll('textarea[data-easymde]');

    textareas.forEach(function (textarea) {
        // Don't double-initialize
        if (textarea._easymde) return;
        // Don't initialize on readonly or disabled textareas
        if (textarea.readOnly || textarea.disabled) return;

        var minHeight = textarea.getAttribute('data-easymde-min-height') || '150px';
        var maxHeight = textarea.getAttribute('data-easymde-max-height') || undefined;
        var minLength = textarea.getAttribute('data-min') ? parseInt(textarea.getAttribute('data-min')) : undefined;
        var maxLength = textarea.getAttribute('data-max') ? parseInt(textarea.getAttribute('data-max')) : undefined;
        var platform = textarea.getAttribute('data-platform') ?? undefined;
        var toolbar = [
            {
                name: 'bold',
                action: EasyMDE.toggleBold,
                className: 'bi bi-type-bold',
                title: 'Bold'
            },
            {
                name: 'italic',
                action: EasyMDE.toggleItalic,
                className: 'bi bi-type-italic',
                title: 'Italic'
            },
            {
                name: 'heading',
                action: EasyMDE.toggleHeadingSmaller,
                className: 'bi bi-type-h2',
                title: 'Heading'
            },
            '|',
            {
                name: 'unordered-list',
                action: EasyMDE.toggleUnorderedList,
                className: 'bi bi-list-ul',
                title: 'Bullet List'
            },
            {
                name: 'ordered-list',
                action: EasyMDE.toggleOrderedList,
                className: 'bi bi-list-ol',
                title: 'Numbered List'
            },
            '|',
            {
                name: 'link',
                action: EasyMDE.drawLink,
                className: 'bi bi-link-45deg',
                title: 'Insert Link'
            },
            '|',
            {
                name: 'preview',
                action: EasyMDE.togglePreview,
                className: 'bi bi-eye no-disable',
                title: 'Preview'
            },
            {
                name: 'guide',
                action: 'https://www.markdownguide.org/basic-syntax/',
                className: 'bi bi-question-circle',
                title: 'Markdown Guide'
            }
        ];
        if (platform === 'psa-learning-system') {
            toolbar = [
                {
                    name: 'unordered-list',
                    action: EasyMDE.toggleUnorderedList,
                    className: 'bi bi-list-ul',
                    title: 'Bullet List'
                },
                {
                    name: 'ordered-list',
                    action: EasyMDE.toggleOrderedList,
                    className: 'bi bi-list-ol',
                    title: 'Numbered List'
                },
                '|',
                {
                    name: 'preview',
                    action: EasyMDE.togglePreview,
                    className: 'bi bi-eye no-disable',
                    title: 'Preview'
                },
                {
                    name: 'guide',
                    action: 'https://www.markdownguide.org/basic-syntax/',
                    className: 'bi bi-question-circle',
                    title: 'Markdown Guide'
                }
            ];
        }

        var editor = new EasyMDE({
            element: textarea,
            spellChecker: false,
            status: ['characters'],
            minHeight: minHeight,
            maxHeight: maxHeight,
            minLength: minLength,
            maxLength: maxLength,
            placeholder: textarea.getAttribute('data-easymde-placeholder') || textarea.placeholder || '',
            autoDownloadFontAwesome: false,
            toolbar: toolbar,
            renderingConfig: {
                singleLineBreaks: false
            }
        });

        // CodeMirror's input is an off-screen <textarea tabindex="0"> that
        // carries the editor's keyboard focus. Give it an accessible name so
        // axe-core's label rule passes, but keep it focusable and in the tab
        // order. Hiding it (aria-hidden) or setting tabindex=-1 makes tabbing
        // skip the editor entirely — a serious keyboard-navigation regression.
        var label = textarea.id ? document.querySelector('label[for="' + textarea.id + '"]') : null;
        // Use only the *visible* label text. A label that toggles between
        // alternates (e.g. a hidden "Reason for change" span shown/hidden by
        // JS) would otherwise pollute the editor's accessible name with the
        // hidden alternate's text, since textContent ignores [hidden].
        var labelText = '';
        if (label) {
            var labelClone = label.cloneNode(true);
            labelClone.querySelectorAll('[hidden]').forEach(function (node) { node.remove(); });
            labelText = labelClone.textContent.trim();
        }
        var accessibleName = labelText
            || textarea.getAttribute('aria-label')
            || textarea.getAttribute('placeholder')
            || 'Markdown editor';
        var wrapper = editor.codemirror.getWrapperElement();
        wrapper.querySelectorAll('textarea[tabindex="0"][style*="position: absolute"]').forEach(function (ta) {
            ta.setAttribute('aria-label', accessibleName);
        });

        // Let Tab / Shift-Tab move focus instead of indenting, so the editor
        // doesn't trap keyboard users (WCAG 2.1.2 No Keyboard Trap). Merge to
        // keep EasyMDE's own key handlers (list continuation, etc.).
        var cm = editor.codemirror;
        cm.setOption('extraKeys', Object.assign({}, cm.getOption('extraKeys'), {
            Tab: false,
            'Shift-Tab': false
        }));

        textarea._easymde = editor;

        if (Number.isFinite(maxLength) && maxLength >= 0) {
            var lengthError = document.createElement('div');
            lengthError.className = 'text-danger small mt-1';
            lengthError.id = 'easymde-length-error-' + (++initEasyMDE.validationId);
            lengthError.setAttribute('role', 'alert');
            lengthError.hidden = true;
            wrapper.parentNode.appendChild(lengthError);
            var input = cm.getInputField();
            input.setAttribute('aria-describedby',
                ((input.getAttribute('aria-describedby') || '') + ' ' + lengthError.id).trim());
            textarea._validateEasyMDE = function () {
                var valid = editor.value().length <= maxLength;
                lengthError.hidden = valid;
                lengthError.textContent = valid ? '' : accessibleName + ' must be ' + maxLength
                    + ' characters or fewer, including spaces. Shorten it before continuing.';
                input.setAttribute('aria-invalid', valid ? 'false' : 'true');
                return valid;
            };
            cm.on('change', textarea._validateEasyMDE);
            textarea._validateEasyMDE();
        }

        // Opt-in: convert pasted HTML (copied from a web page) to Markdown via a
        // server endpoint, then insert it at the cursor. Progressive enhancement —
        // only a paste that carries text/html is intercepted; plain-text pastes are
        // left to CodeMirror, and any failure falls back to the clipboard's plain
        // text, so paste always does something sensible.
        var htmlPasteUrl = textarea.getAttribute('data-easymde-html-paste');
        if (htmlPasteUrl) {
            cm.on('paste', function (cmInstance, e) {
                if (!e.clipboardData) return;
                var html = e.clipboardData.getData('text/html');
                if (!html) return; // plain-text paste → let CodeMirror handle it
                e.preventDefault();
                var plain = e.clipboardData.getData('text/plain') || '';
                var htmlPasteCsrf = textarea.getAttribute('data-easymde-csrf') || '';
                fetch(htmlPasteUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    credentials: 'same-origin',
                    body: 'html=' + encodeURIComponent(html)
                        + '&csrf_token=' + encodeURIComponent(htmlPasteCsrf)
                }).then(function (r) {
                    return r.ok ? r.json() : null;
                }).then(function (data) {
                    var md = data && typeof data.markdown === 'string' ? data.markdown : '';
                    cmInstance.replaceSelection(md !== '' ? md : plain);
                }).catch(function () {
                    cmInstance.replaceSelection(plain);
                });
            });
        }

        // When initialized while hidden (e.g. inside a checkbox-toggled or
        // collapsed container), CodeMirror paints with a collapsed height until
        // refreshed. Refresh whenever the editor first becomes visible.
        if (textarea.offsetParent === null && typeof IntersectionObserver !== 'undefined') {
            new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (entry.isIntersecting) {
                        editor.codemirror.refresh();
                    }
                });
            }).observe(editor.codemirror.getWrapperElement());
        }
    });
}

initEasyMDE.validationId = 0;

// Initialize on page load
document.addEventListener('DOMContentLoaded', function () { initEasyMDE(); });

// Re-initialize after htmx swaps in new content
document.addEventListener('htmx:afterSettle', function () { initEasyMDE(); });

// Sync EasyMDE → underlying textarea before the form is serialized.
// Needed because EasyMDE inside a collapsed <details> can fail to mirror
// its value back to the textarea, which leaves htmx/native submits empty.
// Query the whole document and filter by form association (ta.form), so this
// also covers textareas placed outside the <form> and linked via the form=
// attribute — form.querySelectorAll would miss those.
function syncEasyMDETextareas(form) {
    if (!form) return;
    document.querySelectorAll('textarea[data-easymde]').forEach(function (ta) {
        if (ta.form !== form) return;
        if (ta._easymde && typeof ta._easymde.codemirror !== 'undefined') {
            ta.value = ta._easymde.value();
        }
    });
}

// Check the real editor value: CodeMirror hides the original textarea, and
// assigning its value during submit does not trigger native maxlength validation.
function validateEasyMDETextareas(form) {
    if (!form) return true;
    var firstInvalid = null;
    document.querySelectorAll('textarea[data-easymde]').forEach(function (ta) {
        if (ta.form !== form || ta.disabled || !ta._validateEasyMDE) return;
        if (!ta._validateEasyMDE() && !firstInvalid) firstInvalid = ta;
    });
    if (firstInvalid) firstInvalid._easymde.codemirror.focus();
    return firstInvalid === null;
}

document.addEventListener('submit', function (e) {
    syncEasyMDETextareas(e.target);
    if (!validateEasyMDETextareas(e.target)) {
        e.preventDefault();
        e.stopImmediatePropagation();
    }
}, true);

document.addEventListener('htmx:configRequest', function (e) {
    var form = e.detail.elt && e.detail.elt.closest ? e.detail.elt.closest('form') : null;
    syncEasyMDETextareas(form);
    if (!validateEasyMDETextareas(form)) {
        e.preventDefault();
        return;
    }
    if (form) {
        document.querySelectorAll('textarea[data-easymde]').forEach(function (ta) {
            if (ta.form === form && ta.name) {
                e.detail.parameters[ta.name] = ta.value;
            }
        });
    }
});
