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
document.addEventListener('DOMContentLoaded', function () {
    if (typeof EasyMDE === 'undefined') return;

    var textareas = document.querySelectorAll('textarea[data-easymde]');

    textareas.forEach(function (textarea) {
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
    });
});
