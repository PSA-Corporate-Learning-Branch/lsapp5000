(function () {
    function initPageFeedback() {
        const root = document.getElementById('pageFeedbackRoot');
        if (!root) {
            return;
        }

        const config = {
            apiUrl: root.dataset.apiUrl,
            pageTitle: root.dataset.pageTitle || document.title,
            canCreate: root.dataset.canCreate === '1',
            currentUser: root.dataset.currentUser || ''
        };

        // Drawer filter prefs persist across pages so the user only has to
        // set them once per session. Read with a defensive try/catch in case
        // localStorage is unavailable (private mode, quota, etc).
        // Threads in these statuses are considered "active" — they're the
        // default visible set. Resolved/closed/archived are hidden unless
        // the drawer's "Include resolved/closed" toggle is on.
        const ACTIVE_STATUSES = ['new', 'backlog', 'in_progress'];

        const PREFS_KEY = 'lsapp.pageFeedback.prefs.v1';
        function readPrefs() {
            const defaults = { hidePins: false, mineOnly: false, showResolved: false };
            try {
                const raw = window.localStorage.getItem(PREFS_KEY);
                if (!raw) {
                    return defaults;
                }
                const parsed = JSON.parse(raw);
                return {
                    hidePins: !!parsed.hidePins,
                    mineOnly: !!parsed.mineOnly,
                    showResolved: !!parsed.showResolved
                };
            } catch (e) {
                return { hidePins: false, mineOnly: false, showResolved: false };
            }
        }
        function writePrefs(prefs) {
            try {
                window.localStorage.setItem(PREFS_KEY, JSON.stringify(prefs));
            } catch (e) {
                /* ignore */
            }
        }
        const prefs = readPrefs();

        function currentPagePath() {
            const pathname = window.location.pathname || '/';
            const params = new URLSearchParams(window.location.search || '');
            if (pathname.endsWith('/documentation/github-doc.php')) {
                const docPath = params.get('path') || '';
                if (/^docs\/[A-Za-z0-9._/-]{1,200}\.md$/.test(docPath)) {
                    return pathname + '?path=' + docPath;
                }
                return pathname;
            }
            const extras = [];
            const tab = params.get('tab') || '';
            if (/^[A-Za-z0-9_-]{1,40}$/.test(tab)) {
                extras.push('tab=' + tab);
            }
            const step = params.get('step') || '';
            if (/^[A-Za-z0-9_-]{1,40}$/.test(step)) {
                extras.push('step=' + step);
            }
            return extras.length ? pathname + '?' + extras.join('&') : pathname;
        }

        function currentPageUrl() {
            return window.location.href;
        }

        const state = {
            createMode: false,
            threads: [],
            pinLayer: null,
            modal: null,
            pendingAnchor: null
        };

        const listEl = document.getElementById('pageFeedbackList');
        const countEl = document.getElementById('pageFeedbackCount');
        const toggleEl = document.getElementById('pageFeedbackToggleMode');
        const hintEl = document.getElementById('pageFeedbackModeHint');
        const bannerEl = document.getElementById('pageFeedbackReviewBanner');
        const bannerCancelEl = document.getElementById('pageFeedbackReviewBannerCancel');
        const offcanvasEl = document.getElementById('pageFeedbackPanel');
        const formEl = document.getElementById('pageFeedbackCreateForm');
        const hidePinsEl = document.getElementById('pageFeedbackHidePins');
        const mineOnlyEl = document.getElementById('pageFeedbackMineOnly');
        const showResolvedEl = document.getElementById('pageFeedbackShowResolved');
        const leaveBtnEl = document.getElementById('pageFeedbackLeave');
        const noteBodyEl = document.getElementById('pageFeedbackNoteBody');
        const noteErrorEl = formEl ? formEl.querySelector('.page-feedback-note-error') : null;
        const modalTitleEl = document.getElementById('pageFeedbackCreateModalLabel');
        const scopeWrapEl = formEl ? formEl.querySelector('.page-feedback-scope') : null;
        const scopeCheckboxEl = document.getElementById('pageFeedbackScopeGeneral');
        const scopePathEl = formEl ? formEl.querySelector('.page-feedback-scope-path') : null;
        const scopeHintEl = formEl ? formEl.querySelector('.page-feedback-scope-hint') : null;

        if (hidePinsEl) {
            hidePinsEl.checked = prefs.hidePins;
            hidePinsEl.addEventListener('change', function () {
                prefs.hidePins = hidePinsEl.checked;
                writePrefs(prefs);
                renderPins();
            });
        }
        if (mineOnlyEl) {
            mineOnlyEl.checked = prefs.mineOnly;
            mineOnlyEl.addEventListener('change', function () {
                prefs.mineOnly = mineOnlyEl.checked;
                writePrefs(prefs);
                renderPins();
                renderList();
            });
        }
        if (showResolvedEl) {
            showResolvedEl.checked = prefs.showResolved;
            showResolvedEl.addEventListener('change', function () {
                prefs.showResolved = showResolvedEl.checked;
                writePrefs(prefs);
                renderPins();
                renderList();
            });
        }

        function visibleThreads() {
            return state.threads.filter(function (t) {
                if (!prefs.showResolved && ACTIVE_STATUSES.indexOf(t.status || 'new') === -1) {
                    return false;
                }
                if (prefs.mineOnly && config.currentUser && (t.created_by || '') !== config.currentUser) {
                    return false;
                }
                return true;
            });
        }

        let offcanvasInstance = null;
        if (offcanvasEl && window.bootstrap) {
            offcanvasInstance = window.bootstrap.Offcanvas.getOrCreateInstance(offcanvasEl);
        }

        state.pinLayer = document.createElement('div');
        state.pinLayer.className = 'page-feedback-pin-layer';
        // The pin overlay is a mouse-targeted visual affordance — every
        // pin is also reachable from the drawer list, which is the
        // keyboard/screen-reader path. Hide the layer from AT and
        // attach it inside the page's <main> landmark so axe's `region`
        // rule isn't tripped by content sitting at the body root.
        state.pinLayer.setAttribute('aria-hidden', 'true');
        const pinLayerHost = document.querySelector('main') || document.body;
        pinLayerHost.appendChild(state.pinLayer);

        const modalEl = document.getElementById('pageFeedbackCreateModal');
        if (window.bootstrap && modalEl) {
            state.modal = new window.bootstrap.Modal(modalEl);
            modalEl.addEventListener('show.bs.modal', function () {
                modalEl.removeAttribute('inert');
            });
            modalEl.addEventListener('hidden.bs.modal', function () {
                modalEl.setAttribute('inert', '');
            });
            // EasyMDE/CodeMirror paints with a collapsed height while its
            // container is hidden; refresh once the modal is fully shown so
            // the editor sizes correctly.
            modalEl.addEventListener('shown.bs.modal', function () {
                refreshNoteEditor();
            });
        }

        // The "Suggest edit" floating button. Created lazily on first
        // selection — keeps the DOM clean when the feature isn't used.
        // Lives at body root so its absolute positioning isn't trapped
        // inside scroll containers; aria-hidden because the same action
        // is reachable from the standard pin-creation flow.
        let suggestBtn = null;
        function ensureSuggestButton() {
            if (suggestBtn) {
                return suggestBtn;
            }
            suggestBtn = document.createElement('button');
            suggestBtn.type = 'button';
            suggestBtn.className = 'page-feedback-suggest-btn btn btn-sm btn-primary shadow';
            suggestBtn.innerHTML = '<i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Suggest edit';
            suggestBtn.hidden = true;
            suggestBtn.setAttribute('aria-hidden', 'true');
            suggestBtn.setAttribute('tabindex', '-1');
            // Mousedown (capture) instead of click: the browser collapses
            // the selection on mousedown outside it, so by click time
            // window.getSelection() is empty. Capture phase + preventDefault
            // also stops the focus shift that would clear the selection.
            suggestBtn.addEventListener('mousedown', function (event) {
                event.preventDefault();
                event.stopPropagation();
                openSuggestEditFromSelection();
            }, true);
            document.body.appendChild(suggestBtn);
            return suggestBtn;
        }

        function hideSuggestButton() {
            if (suggestBtn) {
                suggestBtn.hidden = true;
            }
        }

        function captureSelectionPayload() {
            const sel = window.getSelection();
            if (!sel || sel.isCollapsed || sel.rangeCount === 0) {
                return null;
            }
            const text = sel.toString();
            // Collapse internal whitespace runs but preserve user newlines —
            // markdown blockquotes in the GitHub body need them.
            const trimmed = text.replace(/[ \t]+/g, ' ').trim();
            if (trimmed.length === 0) {
                return null;
            }
            const range = sel.getRangeAt(0);
            // Walk up to the nearest Element — selections often start in a
            // text node, which doesn't have getBoundingClientRect or work
            // with our anchor-selector machinery.
            let anchorEl = range.startContainer;
            if (anchorEl && anchorEl.nodeType === 3) {
                anchorEl = anchorEl.parentElement;
            }
            if (!(anchorEl instanceof Element)) {
                return null;
            }
            // Reject selections that overlap the feedback chrome itself.
            if (root.contains(anchorEl) || anchorEl.closest('.page-feedback-suggest-btn')
                || anchorEl.closest('#pageFeedbackCreateModal')) {
                return null;
            }
            // Use the selection's bounding rect (covers multi-line spans),
            // falling back to the start-element rect if the range yields
            // an empty rect (rare, e.g. fully-collapsed inline element).
            const rangeRect = range.getBoundingClientRect();
            const usableRect = rangeRect.width > 0 || rangeRect.height > 0
                ? rangeRect
                : anchorEl.getBoundingClientRect();

            const elText = (anchorEl.textContent || '').trim().replace(/\s+/g, ' ');
            const offsetX = usableRect.width > 0
                ? Math.min(1, Math.max(0, ((usableRect.left + usableRect.right) / 2 - anchorEl.getBoundingClientRect().left) / Math.max(1, anchorEl.getBoundingClientRect().width)))
                : 0;
            const offsetY = usableRect.height > 0
                ? Math.min(1, Math.max(0, ((usableRect.top + usableRect.bottom) / 2 - anchorEl.getBoundingClientRect().top) / Math.max(1, anchorEl.getBoundingClientRect().height)))
                : 0;

            const clickX = usableRect.left + usableRect.width / 2;
            const clickY = usableRect.top + usableRect.height / 2;
            return {
                anchor: {
                    selector: buildSelector(anchorEl),
                    selector_text: elText.slice(0, 200),
                    selector_hash: hashString(elText + '|' + anchorEl.tagName),
                    anchor_text_before: elText.slice(0, 80),
                    anchor_text_after: elText.slice(-80),
                    anchor_strategies: serializeStrategies(buildStrategies(anchorEl, clickX, clickY)),
                    x: Math.round(usableRect.left + window.scrollX + usableRect.width / 2),
                    y: Math.round(usableRect.top + window.scrollY + usableRect.height / 2),
                    anchor_offset_x: Number(offsetX.toFixed(4)),
                    anchor_offset_y: Number(offsetY.toFixed(4)),
                    viewport_width: window.innerWidth,
                    viewport_height: window.innerHeight,
                    scroll_x: Math.round(window.scrollX),
                    scroll_y: Math.round(window.scrollY)
                },
                text: trimmed,
                rangeRect: {
                    top: usableRect.top + window.scrollY,
                    left: usableRect.left + window.scrollX,
                    bottom: usableRect.bottom + window.scrollY,
                    right: usableRect.right + window.scrollX
                }
            };
        }

        function positionSuggestButton(rangeRect) {
            const btn = ensureSuggestButton();
            // Render once with hidden=false so getBoundingClientRect is accurate,
            // then offset above the selection by the button's own height.
            btn.hidden = false;
            btn.style.left = '0px';
            btn.style.top = '-9999px';
            const btnRect = btn.getBoundingClientRect();
            const left = Math.max(8, rangeRect.left);
            const top = Math.max(window.scrollY + 8, rangeRect.top - btnRect.height - 8);
            btn.style.left = String(left) + 'px';
            btn.style.top = String(top) + 'px';
        }

        let lastSelectionPayload = null;
        function handleSelectionChange() {
            if (!config.canCreate) {
                return;
            }
            // Don't compete with review-mode click anchoring or the offcanvas drawer.
            if (state.createMode) {
                hideSuggestButton();
                lastSelectionPayload = null;
                return;
            }
            const payload = captureSelectionPayload();
            if (!payload) {
                hideSuggestButton();
                lastSelectionPayload = null;
                return;
            }
            lastSelectionPayload = payload;
            positionSuggestButton(payload.rangeRect);
        }

        // selectionchange fires on every keystroke during a drag — debounce so
        // we only reposition the button once the user has settled.
        let selectionTimer = null;
        document.addEventListener('selectionchange', function () {
            if (selectionTimer) {
                window.clearTimeout(selectionTimer);
            }
            selectionTimer = window.setTimeout(handleSelectionChange, 80);
        });
        // Hide the button when the user clicks outside any selection — except
        // on the button itself (mousedown handler runs first via capture).
        document.addEventListener('mousedown', function (event) {
            if (event.target instanceof Element && event.target.closest('.page-feedback-suggest-btn')) {
                return;
            }
            // Defer: the click that *creates* a selection fires mousedown
            // before selectionchange, and we'd hide the button before it
            // ever shows. Wait a tick for selectionchange to repaint.
            window.setTimeout(function () {
                const sel = window.getSelection();
                if (!sel || sel.isCollapsed) {
                    hideSuggestButton();
                }
            }, 100);
        });

        function openSuggestEditFromSelection() {
            if (!state.modal || !lastSelectionPayload) {
                return;
            }
            state.pendingAnchor = lastSelectionPayload.anchor;
            populateForm(formEl, config, lastSelectionPayload.anchor);
            applySuggestEditChrome(formEl, lastSelectionPayload.text);
            setScopeControl(false);
            resetNoteEditor();
            setModalTitle('Suggest an edit');
            hideSuggestButton();
            state.modal.show();
        }

        // Toggle the suggested-edit-only fields and labels on the create modal.
        // When `selectedText` is null/empty the modal returns to plain-pin mode
        // and the suggested-edit fields are cleared so a previous selection
        // doesn't leak across opens.
        function applySuggestEditChrome(form, selectedText) {
            const wrap = form.querySelector('.page-feedback-suggest-edit');
            const quote = form.querySelector('#pageFeedbackOriginalQuote');
            const proposed = form.elements.proposed_text;
            const original = form.elements.original_text;
            const labelDefault = form.querySelector('.page-feedback-note-label-default');
            const labelSuggest = form.querySelector('.page-feedback-note-label-suggest');
            const submitBtn = form.querySelector('button[type="submit"]');

            if (selectedText) {
                if (quote) {
                    quote.textContent = selectedText;
                }
                if (original) {
                    original.value = selectedText;
                }
                if (proposed) {
                    proposed.value = selectedText;
                }
                if (wrap) {
                    wrap.hidden = false;
                }
                if (labelDefault) {
                    labelDefault.hidden = true;
                }
                if (labelSuggest) {
                    labelSuggest.hidden = false;
                }
                // The proposed change carries the substance — explaining why is
                // optional in suggest-edit mode. (Note-body presence for plain
                // pins is enforced in the submit handler, not via native
                // `required`, which can't be used on the EasyMDE-backed field.)
                // Block submit until the user actually changes the text
                // (or clears it for a deletion suggestion). Same rule the
                // server enforces — surface it as a disabled button so
                // the validation arrives before the round-trip.
                updateSuggestSubmitState(form);
                if (proposed) {
                    proposed.addEventListener('input', function () {
                        updateSuggestSubmitState(form);
                    });
                }
            } else {
                if (wrap) {
                    wrap.hidden = true;
                }
                if (quote) {
                    quote.textContent = '';
                }
                if (original) {
                    original.value = '';
                }
                if (proposed) {
                    proposed.value = '';
                }
                if (labelDefault) {
                    labelDefault.hidden = false;
                }
                if (labelSuggest) {
                    labelSuggest.hidden = true;
                }
                if (submitBtn) {
                    submitBtn.disabled = false;
                }
            }
        }

        function updateSuggestSubmitState(form) {
            const original = form.elements.original_text;
            const proposed = form.elements.proposed_text;
            const submitBtn = form.querySelector('button[type="submit"]');
            if (!submitBtn || !original) {
                return;
            }
            // Empty proposed = "delete this text" suggestion → allowed.
            // Identical (after trim) to original = no-op → blocked.
            const origVal = (original.value || '').trim();
            const propVal = (proposed.value || '').trim();
            if (!origVal) {
                submitBtn.disabled = false;
                return;
            }
            submitBtn.disabled = (propVal !== '' && propVal === origVal);
        }

        function noteEditor() {
            return noteBodyEl && noteBodyEl._easymde ? noteBodyEl._easymde : null;
        }

        // Clear the note field between opens. form.reset() empties the
        // underlying <textarea>, but EasyMDE keeps its own CodeMirror state, so
        // a previous draft would linger without an explicit clear.
        function resetNoteEditor() {
            const editor = noteEditor();
            if (editor) {
                editor.value('');
            } else if (noteBodyEl) {
                noteBodyEl.value = '';
            }
            hideNoteError();
        }

        function refreshNoteEditor() {
            const editor = noteEditor();
            if (editor) {
                editor.codemirror.refresh();
            }
        }

        function focusNoteEditor() {
            const editor = noteEditor();
            if (editor) {
                editor.codemirror.focus();
            } else if (noteBodyEl) {
                noteBodyEl.focus();
            }
        }

        function showNoteError() {
            if (noteErrorEl) {
                noteErrorEl.hidden = false;
            }
        }

        function hideNoteError() {
            if (noteErrorEl) {
                noteErrorEl.hidden = true;
            }
        }

        // The "not about a specific page" control is only meaningful for the
        // drawer's "Leave feedback" entry. Pin-drop and suggest-edit are
        // inherently page-anchored, so they hide it (and, by unchecking, never
        // send scope=general). Resets to unchecked every time so a stale check
        // can't leak into a page-anchored submit.
        function setScopeControl(visible) {
            if (scopeCheckboxEl) {
                scopeCheckboxEl.checked = false;
            }
            if (scopeHintEl) {
                scopeHintEl.hidden = false;
            }
            if (scopeWrapEl) {
                scopeWrapEl.hidden = !visible;
            }
            if (visible && scopePathEl) {
                scopePathEl.textContent = currentPagePath();
            }
        }

        function setModalTitle(text) {
            if (modalTitleEl) {
                modalTitleEl.textContent = text;
            }
        }

        // Drawer "Leave feedback" → open the shared modal with no pin anchor,
        // scoped to the current page by default but with the "not about this
        // page" toggle available for general/site-wide feedback.
        function openGeneralFeedback() {
            if (!state.modal || !config.canCreate) {
                return;
            }
            state.pendingAnchor = null;
            formEl.reset();
            populateForm(formEl, config, {});
            applySuggestEditChrome(formEl, null);
            resetNoteEditor();
            setScopeControl(true);
            setModalTitle('Leave feedback');
            if (offcanvasInstance) {
                offcanvasInstance.hide();
            }
            state.modal.show();
        }

        if (leaveBtnEl) {
            leaveBtnEl.addEventListener('click', openGeneralFeedback);
        }

        // Hide the "filed under <page>" hint once the user opts into general
        // feedback — the page is no longer where it lands.
        if (scopeCheckboxEl && scopeHintEl) {
            scopeCheckboxEl.addEventListener('change', function () {
                scopeHintEl.hidden = scopeCheckboxEl.checked;
            });
        }

        loadThreads();

        function setReviewMode(active) {
            state.createMode = !!active;
            document.body.classList.toggle('page-feedback-mode-active', state.createMode);
            if (hintEl) {
                hintEl.hidden = !state.createMode;
            }
            if (bannerEl) {
                bannerEl.hidden = !state.createMode;
            }
            if (toggleEl) {
                toggleEl.innerHTML = state.createMode
                    ? '<i class="bi bi-x-circle me-1" aria-hidden="true"></i>Exit review mode'
                    : '<i class="bi bi-pin-map me-1" aria-hidden="true"></i>Pin the exact spot';
            }
            if (state.createMode && offcanvasInstance) {
                offcanvasInstance.hide();
            }
        }

        if (toggleEl) {
            toggleEl.addEventListener('click', function () {
                setReviewMode(!state.createMode);
            });
        }

        if (bannerCancelEl) {
            bannerCancelEl.addEventListener('click', function () {
                setReviewMode(false);
            });
        }

        document.addEventListener('click', function (event) {
            if (!state.createMode || !config.canCreate) {
                return;
            }
            if (root.contains(event.target) || event.target.closest('.page-feedback-pin')) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();

            const anchor = captureAnchor(event);
            if (!anchor || !state.modal) {
                return;
            }

            state.pendingAnchor = anchor;
            populateForm(formEl, config, anchor);
            applySuggestEditChrome(formEl, null);
            setScopeControl(false);
            resetNoteEditor();
            setModalTitle('New page feedback');
            state.modal.show();
            setReviewMode(false);
        }, true);

        formEl.addEventListener('submit', function (event) {
            event.preventDefault();
            // easymde-init.js syncs the EasyMDE value into the underlying
            // <textarea> on submit (document capture phase, before this
            // bubble-phase handler), so the FormData below is current.
            const formData = new FormData(formEl);
            const payload = Object.fromEntries(formData.entries());
            // Native `required` can't guard the EasyMDE-backed note field (its
            // real <textarea> is display:none → the browser reports it as "not
            // focusable"), so enforce presence here. Suggested edits carry
            // their substance in proposed_text, so the reason is optional there.
            const isSuggest = (payload.original_text || '').trim() !== '';
            if (!isSuggest && (payload.note_body || '').trim() === '') {
                // Surface a visible, screen-reader-announced (role="alert")
                // error — the removed native `required` used to announce this.
                showNoteError();
                focusNoteEditor();
                return;
            }
            hideNoteError();
            window.fetchWithCSRF(config.apiUrl + '?action=create', {
                method: 'POST',
                body: payload
            })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (!data.ok) {
                        throw new Error(data.error || 'Could not save feedback.');
                    }
                    formEl.reset();
                    applySuggestEditChrome(formEl, null);
                    resetNoteEditor();
                    setScopeControl(false);
                    state.modal.hide();
                    loadThreads();
                })
                .catch(function (error) {
                    window.alert(error.message || 'Could not save feedback.');
                });
        });

        function loadThreads() {
            const url = config.apiUrl + '?action=list&page_path=' + encodeURIComponent(currentPagePath());
            fetch(url, { credentials: 'same-origin' })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    state.threads = Array.isArray(data.threads) ? data.threads : [];
                    renderPins();
                    renderList();
                })
                .catch(function () {
                    state.threads = [];
                    renderPins();
                    renderList();
                });
        }

        // Re-fetch when the URL changes for any reason: htmx history pushes,
        // browser back/forward, or in-page pushState calls. Without this the
        // overlay shows stale pins after a tab swap.
        let lastSeenHref = window.location.href;
        function refreshIfHrefChanged() {
            if (window.location.href !== lastSeenHref) {
                lastSeenHref = window.location.href;
                loadThreads();
            }
        }
        document.body.addEventListener('htmx:pushedIntoHistory', refreshIfHrefChanged);
        document.body.addEventListener('htmx:afterSwap', refreshIfHrefChanged);
        window.addEventListener('popstate', refreshIfHrefChanged);

        function renderPins() {
            state.pinLayer.innerHTML = '';
            state.pinLayer.style.width = Math.max(document.documentElement.scrollWidth, document.body.scrollWidth) + 'px';
            state.pinLayer.style.height = Math.max(document.documentElement.scrollHeight, document.body.scrollHeight) + 'px';

            // The "Hide pins on page" drawer toggle clears the overlay so
            // the user is forced to read the list rather than rely on
            // visual pins. The list itself is unaffected.
            if (prefs.hidePins) {
                return;
            }

            visibleThreads().forEach(function (thread) {
                const position = computePinPosition(thread);
                if (position === null) {
                    return;
                }
                const pin = document.createElement('a');
                pin.href = buildThreadUrl(thread.id);
                pin.className = 'page-feedback-pin';
                pin.dataset.priority = thread.priority || 'normal';
                pin.dataset.threadId = String(thread.id);
                pin.style.left = String(position.x) + 'px';
                pin.style.top = String(position.y) + 'px';
                pin.title = thread.note_title || thread.note_body || 'Page feedback';
                // Pins are mouse-targeted: the drawer list is the
                // keyboard/AT entry point. Removing them from the focus
                // order also keeps axe's aria-hidden-focus rule happy
                // since the parent layer is aria-hidden.
                pin.setAttribute('tabindex', '-1');
                pin.setAttribute('aria-hidden', 'true');
                pin.addEventListener('click', handlePinClick);
                state.pinLayer.appendChild(pin);
            });
        }

        // Resolve a pin's screen position via a layered set of anchors,
        // tried in order:
        //   1. Stable selector ([data-pf-anchor=…], #id) — fast path on
        //      pages we control.
        //   2. Label-relative — find the nearest matching heading and
        //      position within its containing block at the stored offset.
        //      Works on arbitrary HTML where we can't add markup.
        //   3. Text-fragment — locate a unique snippet near the click via
        //      TreeWalker and pin to its bounding rect.
        //   4. Structural selector with text-match guard — legacy fallback
        //      that handled pre-data-pf-anchor pins.
        // Returns null (pin hidden on this page) when nothing resolves.
        // We deliberately do NOT fall back to absolute pageX/pageY: on a
        // different render where the widget moved or disappeared, frozen
        // page coords land the pin somewhere meaningless.
        function computePinPosition(thread) {
            const stable = resolveStableSelector(thread);
            if (stable) {
                return stable;
            }
            const strategies = parseStrategies(thread.anchor_strategies);
            const label = resolveLabelStrategy(strategies);
            if (label) {
                return label;
            }
            const fragment = resolveFragmentStrategy(strategies);
            if (fragment) {
                return fragment;
            }
            return resolveStructuralFallback(thread);
        }

        function parseStrategies(raw) {
            if (!raw) {
                return null;
            }
            if (typeof raw === 'object') {
                return raw;
            }
            try {
                const parsed = JSON.parse(String(raw));
                return parsed && typeof parsed === 'object' ? parsed : null;
            } catch (e) {
                return null;
            }
        }

        function resolveStableSelector(thread) {
            const selector = thread.selector || '';
            if (!selector) {
                return null;
            }
            const stable = selector.indexOf('[data-pf-anchor=') === 0
                || selector.charAt(0) === '#';
            if (!stable) {
                return null;
            }
            let element = null;
            try {
                element = document.querySelector(selector);
            } catch (e) {
                return null;
            }
            if (!element) {
                return null;
            }
            return positionWithinRect(element, thread.anchor_offset_x, thread.anchor_offset_y);
        }

        function resolveLabelStrategy(strategies) {
            if (!strategies || !strategies.label || !strategies.label.text) {
                return null;
            }
            const wanted = String(strategies.label.text).trim();
            if (!wanted) {
                return null;
            }
            const heading = findHeadingByText(wanted);
            if (!heading) {
                return null;
            }
            const block = nearestBlockAncestor(heading) || heading;
            const offset = Array.isArray(strategies.label.offset) ? strategies.label.offset : [0.5, 0.5];
            return positionWithinRect(block, offset[0], offset[1]);
        }

        function resolveFragmentStrategy(strategies) {
            if (!strategies || !strategies.fragment || !strategies.fragment.text) {
                return null;
            }
            const needle = String(strategies.fragment.text);
            const range = findTextRange(needle);
            if (!range) {
                return null;
            }
            const rect = range.getBoundingClientRect();
            if (rect.width <= 0 && rect.height <= 0) {
                return null;
            }
            return {
                x: Math.round(rect.left + window.scrollX + rect.width / 2),
                y: Math.round(rect.top + window.scrollY + rect.height / 2)
            };
        }

        function resolveStructuralFallback(thread) {
            const selector = thread.selector || '';
            if (!selector || selector.indexOf('nth-of-type') === -1) {
                return null;
            }
            let element = null;
            try {
                element = document.querySelector(selector);
            } catch (e) {
                return null;
            }
            if (!element || !elementMatchesAnchor(element, thread)) {
                return null;
            }
            return positionWithinRect(element, thread.anchor_offset_x, thread.anchor_offset_y);
        }

        function positionWithinRect(element, rawOffsetX, rawOffsetY) {
            const offsetX = parseFloat(rawOffsetX);
            const offsetY = parseFloat(rawOffsetY);
            const ox = Number.isFinite(offsetX) ? Math.min(1, Math.max(0, offsetX)) : 0.5;
            const oy = Number.isFinite(offsetY) ? Math.min(1, Math.max(0, offsetY)) : 0.5;
            const rect = element.getBoundingClientRect();
            if (rect.width <= 0 || rect.height <= 0) {
                return null;
            }
            return {
                x: Math.round(rect.left + window.scrollX + rect.width * ox),
                y: Math.round(rect.top + window.scrollY + rect.height * oy)
            };
        }

        // Find a heading-like element whose trimmed text matches the
        // captured label. First exact match in document order wins —
        // non-unique labels still resolve, just to whichever section
        // appears first. That's good enough as a layered fallback; the
        // primary selector handles the disambiguated case.
        function findHeadingByText(wanted) {
            const headings = document.querySelectorAll(
                'h1, h2, h3, h4, h5, h6, dt, legend, summary, [role="heading"]'
            );
            for (let i = 0; i < headings.length; i += 1) {
                const text = (headings[i].textContent || '').trim().replace(/\s+/g, ' ');
                if (text === wanted) {
                    return headings[i];
                }
            }
            return null;
        }

        function nearestBlockAncestor(element) {
            let cursor = element.parentElement;
            while (cursor && cursor !== document.body && cursor !== document.documentElement) {
                const tag = cursor.tagName;
                if (tag === 'SECTION' || tag === 'ARTICLE' || tag === 'ASIDE'
                    || tag === 'MAIN' || tag === 'DIV' || tag === 'LI'
                    || tag === 'FIELDSET' || tag === 'FORM' || tag === 'DETAILS'
                    || tag === 'TD' || tag === 'TH' || tag === 'BLOCKQUOTE'
                    || tag === 'NAV' || tag === 'HEADER' || tag === 'FOOTER') {
                    return cursor;
                }
                cursor = cursor.parentElement;
            }
            return null;
        }

        // Locate the first text node containing the snippet and return
        // a Range spanning the matched run, so callers can take its
        // bounding rect for positioning. We deliberately match against
        // a normalized text body — collapsing whitespace runs the same
        // way the capture did — to survive minor reflow / wrap diffs.
        function findTextRange(needle) {
            if (!needle || needle.length < 8 || !document.body) {
                return null;
            }
            const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, {
                acceptNode: function (node) {
                    if (!node.parentElement) {
                        return NodeFilter.FILTER_REJECT;
                    }
                    if (root.contains(node) || node.parentElement.closest('.page-feedback-pin-layer')) {
                        return NodeFilter.FILTER_REJECT;
                    }
                    return NodeFilter.FILTER_ACCEPT;
                }
            });
            // Walk text nodes and look for the needle either inside one
            // node or spanning sibling text nodes within the same parent.
            let node = walker.nextNode();
            const head = needle.slice(0, 20);
            while (node) {
                const text = node.nodeValue || '';
                const idx = text.replace(/\s+/g, ' ').indexOf(head);
                if (idx !== -1) {
                    // Re-compute the index against the raw text to keep
                    // the Range offset accurate when normalization shifted
                    // characters around.
                    const rawIdx = text.indexOf(head);
                    if (rawIdx !== -1) {
                        const end = Math.min(text.length, rawIdx + needle.length);
                        try {
                            const range = document.createRange();
                            range.setStart(node, rawIdx);
                            range.setEnd(node, end);
                            return range;
                        } catch (e) {
                            // Bad offset (text mutated underneath us) —
                            // fall through and keep searching.
                        }
                    }
                }
                node = walker.nextNode();
            }
            return null;
        }

        // Verify the element the selector resolved to is actually the one
        // we anchored against at click time. Non-unique selectors (e.g.
        // `body > main > div > p` on a page with many paragraphs) can
        // collide; comparing the captured leading text against the
        // resolved element's current text catches the mismatch and lets
        // the caller fall back to absolute coords.
        function elementMatchesAnchor(element, thread) {
            const before = (thread.anchor_text_before || '').trim();
            if (!before) {
                return true;
            }
            const elText = (element.textContent || '').trim().replace(/\s+/g, ' ');
            if (!elText) {
                return false;
            }
            return elText.slice(0, before.length) === before;
        }

        // Reflow can move anchored elements; re-render so pins stay glued.
        let resizeTimer = null;
        window.addEventListener('resize', function () {
            if (resizeTimer) {
                window.clearTimeout(resizeTimer);
            }
            resizeTimer = window.setTimeout(function () {
                renderPins();
            }, 100);
        });

        function handlePinClick(event) {
            // Only intercept plain left clicks; let middle-click and modifier
            // combos open the permalink in a new tab/window as the <a> href.
            if (event.defaultPrevented || event.button !== 0
                || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                return;
            }
            event.preventDefault();
            event.stopPropagation();
            const pin = event.currentTarget;
            const threadId = pin.dataset.threadId;
            if (!threadId) {
                return;
            }
            dismissAllPinPopovers(pin);
            showPinPopover(pin, threadId);
        }

        function dismissAllPinPopovers(except) {
            state.pinLayer.querySelectorAll('.page-feedback-pin').forEach(function (other) {
                if (other === except) {
                    return;
                }
                const inst = window.bootstrap && window.bootstrap.Popover.getInstance(other);
                if (inst) {
                    inst.hide();
                }
            });
        }

        function showPinPopover(pin, threadId) {
            if (!window.bootstrap) {
                window.location.href = pin.href;
                return;
            }
            const existing = window.bootstrap.Popover.getInstance(pin);
            if (existing) {
                existing.toggle();
                return;
            }

            // Mark the pin as "fetching" so a rapid second click won't queue a
            // duplicate request while we're still on the way back from the
            // server. Build the popover once, with the final content — calling
            // setContent() after show() makes Bootstrap rebuild the DOM and
            // can cancel the fade animation, which read as "popover blinks".
            if (pin.dataset.fetching === '1') {
                return;
            }
            pin.dataset.fetching = '1';

            fetch(config.apiUrl + '?action=preview&id=' + encodeURIComponent(threadId), {
                credentials: 'same-origin'
            })
                .then(function (response) { return response.json(); })
                .then(function (data) {
                    if (!data.ok || !data.preview) {
                        throw new Error('Could not load preview.');
                    }
                    return buildPreviewMarkup(data.preview, pin.href);
                })
                .catch(function () {
                    return '<div class="text-danger small">Could not load preview.</div>';
                })
                .then(function (html) {
                    pin.dataset.fetching = '';
                    const popover = new window.bootstrap.Popover(pin, {
                        html: true,
                        sanitize: false,
                        trigger: 'manual',
                        placement: 'auto',
                        customClass: 'page-feedback-popover',
                        content: html,
                        // sanitize:false lets the pre-escaped `content` render, but it
                        // also means Bootstrap injects `title` as raw HTML. pin.title is
                        // the user-supplied note title/body, so escape it here or a
                        // crafted title (e.g. <img onerror=…>) is stored XSS.
                        title: escapeHtml(pin.title || 'Page feedback')
                    });
                    popover.show();
                });
        }

        function buildPreviewMarkup(preview, permalink) {
            const title = preview.note_title || (preview.has_suggested_edit ? 'Suggested edit' : 'Untitled feedback');
            const status = preview.status || 'new';
            const priority = preview.priority || 'normal';
            const excerpt = preview.note_body_excerpt || '';
            const commentCount = Number(preview.comment_count || 0);
            const attachmentCount = Number(preview.attachment_count || 0);
            const image = preview.first_image_attachment;

            let html = '';
            html += '<div class="page-feedback-popover-meta mb-2">';
            html += '<span class="badge text-bg-secondary me-1">' + escapeHtml(status) + '</span>';
            html += '<span class="badge ' + priorityBadgeClass(priority) + '">' + escapeHtml(priority) + '</span>';
            html += '</div>';

            html += '<strong class="d-block mb-1">' + escapeHtml(title) + '</strong>';

            if (excerpt) {
                html += '<p class="page-feedback-popover-body small mb-2">' + escapeHtml(excerpt) + '</p>';
            }

            if (image) {
                const imgUrl = config.apiUrl.replace('/api.php', '/attachments.php?id=' + encodeURIComponent(image.id));
                html += '<a href="' + imgUrl + '" target="_blank" rel="noopener" class="d-block mb-2">';
                html += '<img src="' + imgUrl + '" alt="' + escapeHtml(image.filename) + '" class="page-feedback-popover-image">';
                html += '</a>';
            }

            const counts = [];
            if (commentCount > 0) {
                counts.push(commentCount + (commentCount === 1 ? ' comment' : ' comments'));
            }
            if (attachmentCount > 0) {
                counts.push(attachmentCount + (attachmentCount === 1 ? ' attachment' : ' attachments'));
            }
            if (counts.length) {
                html += '<div class="text-body-secondary small mb-2">' + counts.join(' · ') + '</div>';
            }

            html += '<div class="d-flex justify-content-between align-items-center small">';
            html += '<span class="text-body-secondary">' + escapeHtml(preview.created_by || '') + '</span>';
            html += '<a href="' + escapeHtml(permalink) + '">Open thread &rarr;</a>';
            html += '</div>';

            return html;
        }

        function priorityBadgeClass(priority) {
            switch (priority) {
                case 'critical': return 'text-bg-danger';
                case 'high': return 'text-bg-warning';
                case 'low': return 'text-bg-light';
                default: return 'text-bg-secondary';
            }
        }

        // Click outside any pin or popover dismisses open popovers.
        document.addEventListener('click', function (event) {
            if (state.createMode) {
                return;
            }
            const target = event.target;
            if (!(target instanceof Element)) {
                return;
            }
            if (target.closest('.page-feedback-pin') || target.closest('.popover.page-feedback-popover')) {
                return;
            }
            dismissAllPinPopovers(null);
        });

        function renderList() {
            listEl.innerHTML = '';
            const threads = visibleThreads();
            countEl.textContent = String(threads.length);
            if (!threads.length) {
                const empty = document.createElement('div');
                empty.className = 'text-body-secondary small';
                if (state.threads.length) {
                    if (prefs.mineOnly && prefs.showResolved) {
                        empty.textContent = 'None of your feedback on this page.';
                    } else if (prefs.mineOnly) {
                        empty.textContent = 'None of your active feedback on this page.';
                    } else if (!prefs.showResolved) {
                        empty.textContent = 'No active feedback on this page. Toggle "Include resolved/closed" to see archived notes.';
                    } else {
                        empty.textContent = 'No feedback pins yet for this page.';
                    }
                } else {
                    empty.textContent = 'No feedback pins yet for this page.';
                }
                listEl.appendChild(empty);
                return;
            }

            threads.forEach(function (thread) {
                const item = document.createElement('button');
                item.type = 'button';
                item.className = 'list-group-item list-group-item-action page-feedback-list-item';
                item.innerHTML =
                    '<div class="d-flex w-100 justify-content-between gap-2">' +
                    '<strong class="mb-1">' + escapeHtml(thread.note_title || (thread.original_text ? 'Suggested edit' : 'Untitled feedback')) + '</strong>' +
                    '<span class="badge text-bg-light">' + escapeHtml(thread.priority || 'normal') + '</span>' +
                    '</div>' +
                    '<div class="text-body-secondary">' + escapeHtml(truncate(thread.note_body || '', 100)) + '</div>';
                item.addEventListener('click', function () {
                    window.location.href = buildThreadUrl(thread.id);
                });
                listEl.appendChild(item);
            });
        }

        function captureAnchor(event) {
            const target = event.target;
            if (!target || !(target instanceof Element)) {
                return null;
            }

            const text = (target.textContent || '').trim().replace(/\s+/g, ' ');
            const rect = target.getBoundingClientRect();
            const offsetX = rect.width > 0
                ? Math.min(1, Math.max(0, (event.clientX - rect.left) / rect.width))
                : 0;
            const offsetY = rect.height > 0
                ? Math.min(1, Math.max(0, (event.clientY - rect.top) / rect.height))
                : 0;

            return {
                selector: buildSelector(target),
                selector_text: text.slice(0, 200),
                selector_hash: hashString(text + '|' + target.tagName),
                anchor_text_before: text.slice(0, 80),
                anchor_text_after: text.slice(-80),
                anchor_strategies: serializeStrategies(buildStrategies(target, event.clientX, event.clientY)),
                x: Math.round(event.pageX),
                y: Math.round(event.pageY),
                anchor_offset_x: Number(offsetX.toFixed(4)),
                anchor_offset_y: Number(offsetY.toFixed(4)),
                viewport_width: window.innerWidth,
                viewport_height: window.innerHeight,
                scroll_x: Math.round(window.scrollX),
                scroll_y: Math.round(window.scrollY)
            };
        }

        // Markup-free fallback anchors captured alongside the primary
        // selector. Strategies are tried in order at render time when
        // the selector can't be trusted: a label/heading near the click
        // (positioned within its containing block), and a uniqueish
        // text-fragment snippet. Pages we control still get the fast
        // path via [data-pf-anchor]/#id selectors — this layer is for
        // arbitrary HTML (course content) where we can't add markup.
        function buildStrategies(target, clientX, clientY) {
            const strategies = {};

            const label = findLabelAnchor(target);
            if (label) {
                const blockRect = label.block.getBoundingClientRect();
                let ox = 0.5;
                let oy = 0.5;
                if (blockRect.width > 0 && blockRect.height > 0
                    && typeof clientX === 'number' && typeof clientY === 'number') {
                    ox = Math.min(1, Math.max(0, (clientX - blockRect.left) / blockRect.width));
                    oy = Math.min(1, Math.max(0, (clientY - blockRect.top) / blockRect.height));
                }
                strategies.label = {
                    text: label.text.slice(0, 200),
                    offset: [Number(ox.toFixed(4)), Number(oy.toFixed(4))]
                };
            }

            const fragment = findFragmentAnchor(target);
            if (fragment) {
                strategies.fragment = { text: fragment.slice(0, 200) };
            }

            return strategies;
        }

        function serializeStrategies(strategies) {
            if (!strategies || Object.keys(strategies).length === 0) {
                return '';
            }
            try {
                return JSON.stringify(strategies);
            } catch (e) {
                return '';
            }
        }

        // Walk up from the click to find the nearest heading-like
        // element (h1–h6, dt, legend, summary, or role="heading"). Pair
        // it with the heading's containing block — typically the parent
        // section/article/div — so the pin can land within that block
        // at the click's relative offset rather than dot-on-the-heading.
        function findLabelAnchor(target) {
            const HEADING_SELECTOR = 'h1, h2, h3, h4, h5, h6, dt, legend, summary, [role="heading"]';
            let cursor = target;
            let block = null;
            while (cursor && cursor.nodeType === 1) {
                if (cursor === document.body || cursor === document.documentElement) {
                    break;
                }
                if (!block && isBlockLike(cursor)) {
                    block = cursor;
                }
                const heading = cursor.matches(HEADING_SELECTOR)
                    ? cursor
                    : cursor.querySelector(':scope > ' + HEADING_SELECTOR);
                if (heading) {
                    const text = (heading.textContent || '').trim().replace(/\s+/g, ' ');
                    if (text && text.length >= 2 && text.length <= 120) {
                        return { text: text, block: block || cursor };
                    }
                }
                cursor = cursor.parentElement;
            }
            return null;
        }

        // Picks a 30-100 character snippet of text near the click that
        // is unique enough to relocate the pin via TreeWalker on render.
        // Falls back to expanding the window when shorter slices match
        // many places; returns null when nothing unique is in reach.
        function findFragmentAnchor(target) {
            const raw = (target.textContent || '').replace(/\s+/g, ' ').trim();
            if (!raw) {
                return null;
            }
            const lengths = [60, 100, 140];
            for (let i = 0; i < lengths.length; i += 1) {
                const slice = raw.slice(0, lengths[i]).trim();
                if (slice.length < 20) {
                    continue;
                }
                if (countTextOccurrences(slice) === 1) {
                    return slice;
                }
            }
            return null;
        }

        function countTextOccurrences(needle) {
            if (!needle) {
                return 0;
            }
            const haystack = (document.body.innerText || document.body.textContent || '')
                .replace(/\s+/g, ' ');
            let count = 0;
            let from = 0;
            while (count < 3) {
                const idx = haystack.indexOf(needle, from);
                if (idx === -1) {
                    break;
                }
                count += 1;
                from = idx + needle.length;
            }
            return count;
        }

        function isBlockLike(element) {
            if (!(element instanceof Element)) {
                return false;
            }
            const tag = element.tagName;
            // Common containing-block elements. Bootstrap cards/widgets
            // are usually <div class="card">, sections in course content
            // are <section>/<article>. We don't trust computed style
            // here because at click-time it forces layout and the cost
            // isn't worth it — tag-based is good enough.
            return tag === 'SECTION' || tag === 'ARTICLE' || tag === 'ASIDE'
                || tag === 'MAIN' || tag === 'DIV' || tag === 'LI'
                || tag === 'FIELDSET' || tag === 'FORM' || tag === 'DETAILS'
                || tag === 'TD' || tag === 'TH' || tag === 'BLOCKQUOTE'
                || tag === 'NAV' || tag === 'HEADER' || tag === 'FOOTER';
        }

        function populateForm(form, configData, anchor) {
            form.elements.page_url.value = currentPageUrl();
            form.elements.page_path.value = currentPagePath();
            form.elements.page_title.value = configData.pageTitle;
            Object.keys(anchor).forEach(function (key) {
                if (form.elements[key]) {
                    form.elements[key].value = anchor[key];
                }
            });
        }

        // Build a structurally-unique selector by walking up the DOM. Prefers
        // stable hooks — first `data-pf-anchor`, then element `id` — and falls
        // back to `:nth-of-type()` when neither is in reach. Stable hooks are
        // why a pin made on one course's "Open Access" widget can re-resolve
        // on another course where the same widget appears in a different
        // sidebar slot. Class names are deliberately not used: dynamic
        // frameworks rewrite them, and same-tag siblings on markdown-rendered
        // pages share classes anyway.
        function buildSelector(element) {
            const selfAnchor = anchorSelectorFor(element);
            if (selfAnchor) {
                return selfAnchor;
            }
            if (element.id) {
                return '#' + cssEscape(element.id);
            }
            const parts = [];
            let current = element;
            while (current && current.nodeType === 1 && parts.length < 8) {
                if (current !== element) {
                    const ancestorAnchor = anchorSelectorFor(current);
                    if (ancestorAnchor) {
                        parts.unshift(ancestorAnchor);
                        break;
                    }
                    if (current.id) {
                        parts.unshift('#' + cssEscape(current.id));
                        break;
                    }
                }
                let selector = current.tagName.toLowerCase();
                const parent = current.parentElement;
                if (parent) {
                    const sameTagSiblings = Array.from(parent.children).filter(function (c) {
                        return c.tagName === current.tagName;
                    });
                    if (sameTagSiblings.length > 1) {
                        selector += ':nth-of-type(' + (sameTagSiblings.indexOf(current) + 1) + ')';
                    }
                }
                parts.unshift(selector);
                if (!parent || parent === document.documentElement) {
                    break;
                }
                current = parent;
            }
            return parts.join(' > ');
        }

        // Restrict anchor names to a slug pattern so we can drop them straight
        // into an attribute selector without escaping. Anything outside the
        // pattern is ignored (selector falls back to the structural walk).
        function anchorSelectorFor(element) {
            if (!element || !element.dataset) {
                return null;
            }
            const value = element.dataset.pfAnchor;
            if (!value || !/^[A-Za-z0-9_-]+$/.test(value)) {
                return null;
            }
            return '[data-pf-anchor="' + value + '"]';
        }

        function cssEscape(value) {
            if (window.CSS && typeof window.CSS.escape === 'function') {
                return window.CSS.escape(value);
            }
            return String(value).replace(/[^a-zA-Z0-9_-]/g, '\\$&');
        }

        function buildThreadUrl(threadId) {
            return config.apiUrl.replace('/api.php', '/thread.php?id=' + encodeURIComponent(threadId));
        }

        function truncate(value, limit) {
            return value.length > limit ? value.slice(0, limit - 1) + '…' : value;
        }

        function escapeHtml(value) {
            return value
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#039;');
        }

        function hashString(value) {
            let hash = 0;
            for (let i = 0; i < value.length; i += 1) {
                hash = ((hash << 5) - hash) + value.charCodeAt(i);
                hash |= 0;
            }
            return String(hash);
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initPageFeedback);
    } else {
        initPageFeedback();
    }
})();
