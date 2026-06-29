/**
 * Saved-query editor enhancement.
 *
 * Upgrades the #sql_text textarea to a CodeMirror 5 SQL editor with
 * schema-aware autocomplete, and wires the schema-browser sidebar so that
 * clicking a table or column inserts it at the cursor.
 *
 * JavaScript is required here (rather than htmx) because everything this
 * file protects — unsaved editor content, cursor position, undo history —
 * exists only in the client; a server round-trip cannot preserve it.
 * Degradation: without JS the page is a plain textarea + form post, the
 * sidebar is a read-only schema reference, and the server validates input.
 */
(function () {
    'use strict';

    // SQL keywords that are directly followed by an identifier. Used by
    // composeInsertion: "FROM" + click should give "FROM people", while
    // "start_date" + click should give "start_date, enrolled". NULL and END
    // are deliberately absent — they end expressions, so the comma rule
    // applies after them.
    var IDENTIFIER_PRECEDING_KEYWORDS = new Set([
        'SELECT', 'FROM', 'WHERE', 'JOIN', 'LEFT', 'RIGHT', 'INNER', 'OUTER',
        'CROSS', 'NATURAL', 'ON', 'AND', 'OR', 'NOT', 'IN', 'AS', 'BY',
        'GROUP', 'ORDER', 'HAVING', 'LIMIT', 'OFFSET', 'UNION', 'ALL',
        'DISTINCT', 'EXCEPT', 'INTERSECT', 'LIKE', 'GLOB', 'BETWEEN', 'CASE',
        'WHEN', 'THEN', 'ELSE', 'EXISTS', 'IS', 'ASC', 'DESC', 'USING',
        'WITH', 'RECURSIVE', 'COLLATE', 'CAST', 'OVER', 'PARTITION', 'FILTER',
        'ESCAPE', 'COALESCE', 'IFNULL', 'NULLIF',
    ]);

    /**
     * Decide the exact text a sidebar click inserts, from what precedes the
     * cursor. The rule (kept deliberately simple and predictable):
     *
     *   - after another identifier, ')' , '*' or a closing quote -> ", name"
     *     (builds SELECT lists: click, click, click)
     *   - ...except when that identifier is a SQL keyword      -> " name"
     *     ("FROM" + click -> "FROM people", never "FROM, people")
     *   - after '.', '(' or whitespace/start of query          -> "name"
     *     (supports "alias." + click, function args, normal typing flow)
     *   - after anything else (',', '=', '<', ...)             -> " name"
     *
     * Pure function, exposed on window.LSAppQueryEditor for testing.
     */
    function composeInsertion(before, name) {
        if (before === '' || /[\s.(]$/.test(before)) {
            return name;
        }
        var tail = before[before.length - 1];
        if (/[A-Za-z0-9_]/.test(tail)) {
            var word = (before.match(/[A-Za-z0-9_]+$/) || [''])[0];
            return IDENTIFIER_PRECEDING_KEYWORDS.has(word.toUpperCase())
                ? ' ' + name
                : ', ' + name;
        }
        if (/[)'"`*]/.test(tail)) {
            return ', ' + name;
        }
        return ' ' + name;
    }

    /** Insert a multi-line statement block on its own line at the cursor. */
    function composeStatement(before, statement) {
        if (before === '' || /\n\s*$/.test(before)) {
            return statement + '\n';
        }
        return '\n' + statement + '\n';
    }

    function currentTheme() {
        return document.documentElement.getAttribute('data-bs-theme') === 'dark'
            ? 'material-darker'
            : 'default';
    }

    function initEditor() {
        var textarea = document.getElementById('sql_text');
        if (!textarea || typeof CodeMirror === 'undefined') {
            return null;
        }

        var tables = {};
        var schemaEl = document.getElementById('query-editor-schema');
        if (schemaEl) {
            try {
                tables = JSON.parse(schemaEl.textContent);
            } catch (e) {
                tables = {};
            }
        }

        // CodeMirror hides the textarea; a hidden control with `required`
        // makes Chrome refuse to submit the form ("not focusable"). The
        // controller re-validates server-side.
        textarea.removeAttribute('required');

        var label = document.querySelector('label[for="' + textarea.id + '"]');

        var cm = CodeMirror.fromTextArea(textarea, {
            mode: 'text/x-sqlite',
            theme: currentTheme(),
            lineNumbers: true,
            lineWrapping: true,
            matchBrackets: true,
            extraKeys: { 'Ctrl-Space': 'autocomplete' },
            hintOptions: { tables: tables, completeSingle: false },
        });

        // CodeMirror captures keystrokes in its own generated <textarea>, which
        // inherits no label from #sql_text — name it for assistive tech (axe
        // 'label'), reusing the visible field label so the two stay in sync.
        cm.getInputField().setAttribute(
            'aria-label',
            (label && label.textContent.trim()) || 'SQL query editor'
        );

        // Highlight {param} placeholders — they're this tool's own syntax,
        // not SQL, so the mode won't mark them.
        cm.addOverlay({
            token: function (stream) {
                if (stream.match(/\{[A-Za-z_][A-Za-z0-9_]*\}/)) {
                    return 'lsapp-param';
                }
                stream.next();
                stream.skipTo('{') || stream.skipToEnd();
                return null;
            },
        });

        // Live autocomplete while typing (the phpMyAdmin pattern). The token
        // guard keeps the popup from opening after paste or punctuation.
        cm.on('inputRead', function (instance) {
            if (instance.state.completionActive) {
                return;
            }
            var token = instance.getTokenAt(instance.getCursor());
            if (/^[."\w@]\w*$/.test(token.string)) {
                CodeMirror.commands.autocomplete(instance);
            }
        });

        // Follow the site's Bootstrap color mode, including runtime toggles.
        new MutationObserver(function () {
            cm.setOption('theme', currentTheme());
        }).observe(document.documentElement, {
            attributes: true,
            attributeFilter: ['data-bs-theme'],
        });

        return cm;
    }

    function initSchemaBrowser(cm) {
        var browser = document.querySelector('.schema-browser');
        if (!browser || !cm) {
            return;
        }

        // Insert buttons only look (and are) clickable once this runs.
        browser.classList.add('js-insert-enabled');

        // Keep the editor's focus and selection: a mousedown on an insert
        // button must not blur the editor. Keyboard activation (Enter) fires
        // click without mousedown, so it is unaffected.
        browser.addEventListener('mousedown', function (e) {
            if (e.target.closest('button[data-insert], button[data-insert-statement]')) {
                e.preventDefault();
            }
        });

        browser.addEventListener('click', function (e) {
            var btn = e.target.closest('button[data-insert], button[data-insert-statement]');
            if (!btn) {
                return;
            }
            // Suppress the button's default action (it only inserts via JS).
            e.preventDefault();

            var before = cm.getRange({ line: 0, ch: 0 }, cm.getCursor('from'));
            var statement = btn.getAttribute('data-insert-statement');
            var text = statement !== null
                ? composeStatement(before, statement)
                : composeInsertion(before, btn.getAttribute('data-insert'));

            cm.replaceSelection(text);
            cm.focus();
            cm.scrollIntoView(null);
        });
    }

    function boot() {
        initSchemaBrowser(initEditor());
    }

    window.LSAppQueryEditor = { composeInsertion: composeInsertion, composeStatement: composeStatement };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
