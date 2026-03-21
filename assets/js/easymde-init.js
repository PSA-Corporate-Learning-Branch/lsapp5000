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

        new EasyMDE({
            element: textarea,
            spellChecker: false,
            status: false,
            minHeight: minHeight,
            maxHeight: maxHeight,
            placeholder: textarea.getAttribute('data-easymde-placeholder') || textarea.placeholder || '',
            autoDownloadFontAwesome: false,
            toolbar: [
                'bold', 'italic', 'heading', '|',
                'unordered-list', 'ordered-list', '|',
                'link', '|',
                'preview', 'guide'
            ],
            // Respect color mode
            renderingConfig: {
                singleLineBreaks: false
            }
        });
    });
});
