(function () {
    function initPageFeedback() {
        const root = document.getElementById('pageFeedbackRoot');
        if (!root) {
            return;
        }

        const config = {
            apiUrl: root.dataset.apiUrl,
            pagePath: root.dataset.pagePath,
            pageUrl: root.dataset.pageUrl,
            pageTitle: root.dataset.pageTitle || document.title,
            canCreate: root.dataset.canCreate === '1'
        };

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
        const formEl = document.getElementById('pageFeedbackCreateForm');

        state.pinLayer = document.createElement('div');
        state.pinLayer.className = 'page-feedback-pin-layer';
        document.body.appendChild(state.pinLayer);

        if (window.bootstrap && document.getElementById('pageFeedbackCreateModal')) {
            state.modal = new window.bootstrap.Modal(document.getElementById('pageFeedbackCreateModal'));
        }

        loadThreads();

        if (toggleEl) {
            toggleEl.addEventListener('click', function () {
                state.createMode = !state.createMode;
                document.body.classList.toggle('page-feedback-mode-active', state.createMode);
                hintEl.hidden = !state.createMode;
                toggleEl.innerHTML = state.createMode
                    ? '<i class="bi bi-x-circle me-1" aria-hidden="true"></i>Exit Review Mode'
                    : '<i class="bi bi-pin-map me-1" aria-hidden="true"></i>Start Review Mode';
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
            state.modal.show();
            state.createMode = false;
            document.body.classList.remove('page-feedback-mode-active');
            hintEl.hidden = true;
            if (toggleEl) {
                toggleEl.innerHTML = '<i class="bi bi-pin-map me-1" aria-hidden="true"></i>Start Review Mode';
            }
        }, true);

        formEl.addEventListener('submit', function (event) {
            event.preventDefault();
            const formData = new FormData(formEl);
            const payload = Object.fromEntries(formData.entries());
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
                    state.modal.hide();
                    loadThreads();
                })
                .catch(function (error) {
                    window.alert(error.message || 'Could not save feedback.');
                });
        });

        function loadThreads() {
            const url = config.apiUrl + '?action=list&page_path=' + encodeURIComponent(config.pagePath);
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

        function renderPins() {
            state.pinLayer.innerHTML = '';
            state.pinLayer.style.width = Math.max(document.documentElement.scrollWidth, document.body.scrollWidth) + 'px';
            state.pinLayer.style.height = Math.max(document.documentElement.scrollHeight, document.body.scrollHeight) + 'px';

            state.threads.forEach(function (thread) {
                if (thread.x === null || thread.y === null) {
                    return;
                }
                const pin = document.createElement('button');
                pin.type = 'button';
                pin.className = 'page-feedback-pin';
                pin.dataset.priority = thread.priority || 'normal';
                pin.style.left = String(thread.x) + 'px';
                pin.style.top = String(thread.y) + 'px';
                pin.title = thread.note_title || thread.note_body || 'Page feedback';
                pin.addEventListener('click', function () {
                    window.location.href = buildThreadUrl(thread.id);
                });
                state.pinLayer.appendChild(pin);
            });
        }

        function renderList() {
            listEl.innerHTML = '';
            countEl.textContent = String(state.threads.length);
            if (!state.threads.length) {
                const empty = document.createElement('div');
                empty.className = 'text-body-secondary small';
                empty.textContent = 'No feedback pins yet for this page.';
                listEl.appendChild(empty);
                return;
            }

            state.threads.forEach(function (thread) {
                const item = document.createElement('button');
                item.type = 'button';
                item.className = 'list-group-item list-group-item-action page-feedback-list-item';
                item.innerHTML =
                    '<div class="d-flex w-100 justify-content-between gap-2">' +
                    '<strong class="mb-1">' + escapeHtml(thread.note_title || 'Untitled feedback') + '</strong>' +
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
            return {
                selector: buildSelector(target),
                selector_text: text.slice(0, 200),
                selector_hash: hashString(text + '|' + target.tagName),
                anchor_text_before: text.slice(0, 80),
                anchor_text_after: text.slice(-80),
                x: Math.round(event.pageX),
                y: Math.round(event.pageY),
                viewport_width: window.innerWidth,
                viewport_height: window.innerHeight,
                scroll_x: Math.round(window.scrollX),
                scroll_y: Math.round(window.scrollY)
            };
        }

        function populateForm(form, configData, anchor) {
            form.elements.page_url.value = configData.pageUrl;
            form.elements.page_path.value = configData.pagePath;
            form.elements.page_title.value = configData.pageTitle;
            Object.keys(anchor).forEach(function (key) {
                if (form.elements[key]) {
                    form.elements[key].value = anchor[key];
                }
            });
        }

        function buildSelector(element) {
            if (element.id) {
                return '#' + element.id;
            }
            const parts = [];
            let current = element;
            while (current && current.nodeType === 1 && parts.length < 4) {
                let selector = current.tagName.toLowerCase();
                if (current.classList.length) {
                    selector += '.' + Array.from(current.classList).slice(0, 2).join('.');
                }
                parts.unshift(selector);
                current = current.parentElement;
            }
            return parts.join(' > ');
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
