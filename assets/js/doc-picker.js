/**
 * <doc-picker> — progressive-enhancement combobox for choosing a documentation
 * page to attach to a function (#328).
 *
 * WHY JS (per CLAUDE.md's "hard justification + graceful degradation" rule):
 * the docs mirror is large (100+ pages), so picking one wants type-ahead search,
 * which HTML/CSS alone can't offer. Modeled on assets/js/people-picker.js and
 * outcome-picker.js: a light-DOM custom element upgrades a server-rendered native
 * <select> into a filterable ARIA combobox. Unlike those, it has no create-new or
 * external path — you only ever pick an existing page.
 *
 * GRACEFUL DEGRADATION: with JS off (or without requestSubmit) the native
 * <select> + "Add" button pick a page and submit the same `doc_path` field. The
 * component only hides those controls; it never removes them. Re-enhances after
 * htmx swaps (custom elements upgrade on insert).
 */
(function () {
    'use strict';

    if (typeof window.customElements === 'undefined'
        || typeof HTMLFormElement.prototype.requestSubmit !== 'function') {
        return;
    }

    const REFOCUS_KEY = 'lsapp.docPicker.refocus';
    let uid = 0;

    class DocPicker extends HTMLElement {
        connectedCallback() {
            if (this.dataset.enhanced === '1') {
                return;
            }
            const select = this.querySelector('select');
            if (!select || !select.form) {
                return;
            }
            this.dataset.enhanced = '1';
            this.select = select;
            this.form = select.form;
            uid += 1;
            const ns = 'dp-cb-' + uid;
            this.listboxId = ns + '-list';

            this.buildCombobox(ns);
            this.hideNativeControls();
            this.wireEvents();
            this.restoreFocusAfterSwap();
        }

        buildCombobox(ns) {
            const placeholder = this.dataset.placeholder || 'Search documentation…';

            const input = document.createElement('input');
            input.type = 'text';
            input.className = 'form-control form-control-sm';
            input.id = ns + '-input';
            input.setAttribute('role', 'combobox');
            input.setAttribute('aria-expanded', 'false');
            input.setAttribute('aria-controls', this.listboxId);
            input.setAttribute('aria-autocomplete', 'list');
            input.setAttribute('autocomplete', 'off');
            input.maxLength = 300;
            input.placeholder = placeholder;

            const label = this.querySelector('label[for="' + cssEscape(this.select.id) + '"]')
                || this.querySelector('label');
            const labelText = label ? label.textContent.trim() : placeholder;
            if (label) {
                label.htmlFor = input.id;
            } else {
                input.setAttribute('aria-label', placeholder);
            }

            const listbox = document.createElement('ul');
            listbox.className = 'list-group people-picker-results';
            listbox.id = this.listboxId;
            listbox.setAttribute('role', 'listbox');
            listbox.setAttribute('aria-label', labelText + ' results');
            listbox.hidden = true;

            const wrap = document.createElement('div');
            wrap.className = 'position-relative';
            wrap.appendChild(input);
            wrap.appendChild(listbox);

            const anchor = this.select.closest('.input-group') || this.select;
            anchor.parentNode.insertBefore(wrap, anchor);

            this.input = input;
            this.listbox = listbox;

            // Option model from the native <select> — filtering is client-side,
            // no search endpoint, same as the people and outcome pickers.
            this.optionModel = Array.from(this.select.options)
                .filter(function (o) { return o.value !== ''; })
                .map(function (o, i) {
                    const text = o.textContent.trim();
                    return { value: o.value, label: text, lower: text.toLowerCase(), id: ns + '-opt-' + i };
                });
            this.activeIndex = -1;
        }

        hideNativeControls() {
            const group = this.select.closest('.input-group');
            (group || this.select).classList.add('d-none');
            this.select.setAttribute('aria-hidden', 'true');
            this.select.tabIndex = -1;
        }

        wireEvents() {
            const self = this;
            this.input.addEventListener('input', function () { self.render(self.input.value); });
            this.input.addEventListener('focus', function () { self.render(self.input.value); });
            this.input.addEventListener('keydown', function (e) { self.onKeydown(e); });
            this.input.addEventListener('blur', function () {
                window.setTimeout(function () { self.close(); }, 150);
            });
            this.listbox.addEventListener('mousedown', function (e) {
                const li = e.target.closest('[role="option"]');
                if (li && li.dataset.value) {
                    e.preventDefault();
                    self.choose(li.dataset.value);
                }
            });
        }

        render(query) {
            const q = (query || '').trim().toLowerCase();
            const matches = q === ''
                ? this.optionModel.slice(0, 50)
                : this.optionModel.filter(function (o) { return o.lower.indexOf(q) !== -1; }).slice(0, 50);

            this.activeIndex = -1;
            this.input.removeAttribute('aria-activedescendant');
            this.listbox.innerHTML = '';

            const self = this;
            matches.forEach(function (o) {
                const li = document.createElement('li');
                li.className = 'list-group-item list-group-item-action py-1';
                li.id = o.id;
                li.dataset.value = o.value;
                li.setAttribute('role', 'option');
                li.setAttribute('aria-selected', 'false');
                li.style.cursor = 'pointer';
                li.textContent = o.label;
                self.listbox.appendChild(li);
            });

            if (matches.length === 0) {
                const li = document.createElement('li');
                li.className = 'list-group-item small text-body-secondary';
                li.textContent = 'No matching documentation pages.';
                this.listbox.appendChild(li);
            }

            this.listbox.hidden = false;
            this.input.setAttribute('aria-expanded', 'true');
        }

        onKeydown(e) {
            const items = this.listbox.querySelectorAll('[role="option"]');
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                if (this.listbox.hidden) { this.render(this.input.value); }
                this.move(1, items);
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                if (this.listbox.hidden) { this.render(this.input.value); }
                this.move(-1, this.listbox.querySelectorAll('[role="option"]'));
            } else if (e.key === 'Enter') {
                // Swallow Enter while the list is open so a stray native submit
                // (empty doc_path) can never fire. Pick the highlighted option, or
                // the sole option if nothing is highlighted.
                if (!this.listbox.hidden) {
                    e.preventDefault();
                    const target = this.activeIndex >= 0
                        ? items[this.activeIndex]
                        : (items.length === 1 ? items[0] : null);
                    if (target && target.dataset.value) {
                        this.choose(target.dataset.value);
                    }
                }
            } else if (e.key === 'Escape') {
                if (!this.listbox.hidden) {
                    e.preventDefault();
                    e.stopPropagation();
                    this.close();
                }
            }
        }

        move(delta, items) {
            if (!items.length) { return; }
            this.activeIndex = (this.activeIndex + delta + items.length) % items.length;
            const self = this;
            items.forEach(function (li, i) {
                const on = i === self.activeIndex;
                li.classList.toggle('active', on);
                li.setAttribute('aria-selected', on ? 'true' : 'false');
                if (on) {
                    self.input.setAttribute('aria-activedescendant', li.id);
                    li.scrollIntoView({ block: 'nearest' });
                }
            });
        }

        choose(value) {
            this.select.value = value;
            this.close();
            this.submit();
        }

        submit() {
            try { window.sessionStorage.setItem(REFOCUS_KEY, this.select.name); } catch (err) { /* ignore */ }
            this.form.requestSubmit();
        }

        restoreFocusAfterSwap() {
            let pending = null;
            try { pending = window.sessionStorage.getItem(REFOCUS_KEY); } catch (err) { /* ignore */ }
            if (pending && pending === this.select.name) {
                try { window.sessionStorage.removeItem(REFOCUS_KEY); } catch (err) { /* ignore */ }
                const self = this;
                window.setTimeout(function () { self.input.focus(); }, 0);
            }
        }

        close() {
            this.listbox.hidden = true;
            this.input.setAttribute('aria-expanded', 'false');
            this.input.removeAttribute('aria-activedescendant');
            this.activeIndex = -1;
        }
    }

    function cssEscape(s) {
        if (window.CSS && CSS.escape) { return CSS.escape(s); }
        return String(s).replace(/[^a-zA-Z0-9_-]/g, '\\$&');
    }

    customElements.define('doc-picker', DocPicker);
}());
