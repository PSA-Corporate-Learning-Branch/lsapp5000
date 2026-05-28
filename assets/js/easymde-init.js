/**
 * Auto-initialize EasyMDE on any textarea with data-easymde attribute.
 *
 * Usage: <textarea name="description" data-easymde>...</textarea>
 *
 * Options can be set via data attributes:
 *   data-easymde-min-height="200px"   (default: 150px)
 *   data-easymde-max-height="500px"   (default: none)
 *   data-easymde-placeholder="..."    (default: textarea's placeholder)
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

        var editor = new EasyMDE({
            element: textarea,
            spellChecker: false,
            status: false,
            minHeight: minHeight,
            maxHeight: maxHeight,
            placeholder: textarea.getAttribute('data-easymde-placeholder') || textarea.placeholder || '',
            autoDownloadFontAwesome: false,
            toolbar: [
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
            ],
            renderingConfig: {
                singleLineBreaks: false
            }
        });

        // Mark CodeMirror's internal hidden textareas as aria-hidden
        // so axe-core does not flag them as unlabelled form elements.
        var wrapper = editor.codemirror.getWrapperElement();
        var hiddenTextareas = wrapper.querySelectorAll('textarea[tabindex="0"][style*="position: absolute"]');
        hiddenTextareas.forEach(function (ta) {
            ta.setAttribute('aria-hidden', 'true');
            ta.setAttribute('tabindex', '-1');
        });

        textarea._easymde = editor;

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

document.addEventListener('submit', function (e) {
    syncEasyMDETextareas(e.target);
}, true);

document.addEventListener('htmx:configRequest', function (e) {
    var form = e.detail.elt && e.detail.elt.closest ? e.detail.elt.closest('form') : null;
    syncEasyMDETextareas(form);
    if (form) {
        document.querySelectorAll('textarea[data-easymde]').forEach(function (ta) {
            if (ta.form === form && ta.name) {
                e.detail.parameters[ta.name] = ta.value;
            }
        });
    }
});
