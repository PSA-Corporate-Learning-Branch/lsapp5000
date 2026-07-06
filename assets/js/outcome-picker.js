/**
 * <outcome-picker> — progressive-enhancement combobox for course learning outcomes.
 *
 * WHY JS (per CLAUDE.md's "hard justification + graceful degradation" rule):
 * the outcomes taxonomy is shared and open-ended (85+ entries and growing), so
 * picking one needs type-ahead search, and the create-on-add flow ("type a new
 * outcome, it's created and attached in one step") needs the typed text routed
 * to the create field — neither is possible in HTML/CSS alone. Modeled on
 * assets/js/people-picker.js: a light-DOM custom element upgrades the
 * server-rendered native <select> + free-text <details> fallback into a single
 * filterable ARIA combobox whose last option offers to create the typed text
 * as a new outcome.
 *
 * GRACEFUL DEGRADATION: with JS off — or without requestSubmit() — the native
 * <select> + "Add" button picks existing outcomes and the <details> free-text
 * input creates new ones. The component never removes those controls; it hides
 * them and mirrors the chosen value back into them, so the form submits the
 * same fields (outcome_id / outcome_new) either way.
 *
 * Re-enhances automatically after htmx swaps (custom elements upgrade on insert).
 */
(function () {
    'use strict';

    if (typeof window.customElements === 'undefined'
        || typeof HTMLFormElement.prototype.requestSubmit !== 'function') {
        return;
    }

    const REFOCUS_KEY = 'lsapp.outcomePicker.refocus';
    let uid = 0;

    class OutcomePicker extends HTMLElement {
        connectedCallback() {
            if (this.dataset.enhanced === '1') {
                return;
            }
            const select = this.querySelector('select');
            const details = this.querySelector('details[data-op-new]');
            const newInput = details ? details.querySelector('input[type="text"]') : null;
            if (!select || !select.form || !newInput) {
                return;
            }
            this.dataset.enhanced = '1';
            this.select = select;
            this.newInput = newInput;
            this.details = details;
            this.form = select.form;
            uid += 1;
            const ns = 'op-cb-' + uid;
            this.listboxId = ns + '-list';

            this.buildCombobox(ns);
            this.hideNativeControls();
            this.wireEvents();
            this.restoreFocusAfterSwap();
        }

        buildCombobox(ns) {
            const placeholder = this.dataset.placeholder || 'Type an outcome…';

            const input = document.createElement('input');
            input.type = 'text';
            input.className = 'form-control form-control-sm';
            input.id = ns + '-input';
            input.setAttribute('role', 'combobox');
            input.setAttribute('aria-expanded', 'false');
            input.setAttribute('aria-controls', this.listboxId);
            input.setAttribute('aria-autocomplete', 'list');
            input.setAttribute('autocomplete', 'off');
            input.maxLength = 500;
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

            // Option model from the native <select> — filtering is entirely
            // client-side (no search endpoint), same as the people picker.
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
            this.details.classList.add('d-none');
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
                if (li) {
                    e.preventDefault();
                    if (li.dataset.create) {
                        self.chooseCreate(li.dataset.create);
                    } else {
                        self.choose(li.dataset.value);
                    }
                }
            });
        }

        render(query) {
            const raw = (query || '').trim();
            const q = raw.toLowerCase();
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

            // Offer create-on-add when the typed text matches no outcome exactly —
            // this is the picker's whole point: no pre-creation step needed.
            const exact = this.optionModel.some(function (o) { return o.lower === q; });
            if (raw !== '' && !exact) {
                const li = document.createElement('li');
                li.className = 'list-group-item list-group-item-action py-1';
                li.id = this.listboxId + '-create';
                li.dataset.create = raw;
                li.setAttribute('role', 'option');
                li.setAttribute('aria-selected', 'false');
                li.style.cursor = 'pointer';
                const em = document.createElement('span');
                em.className = 'fw-semibold';
                em.textContent = 'Create new outcome: ';
                li.appendChild(em);
                li.appendChild(document.createTextNode('“' + raw + '”'));
                this.listbox.appendChild(li);
            } else if (matches.length === 0) {
                const li = document.createElement('li');
                li.className = 'list-group-item small text-body-secondary';
                li.textContent = 'No outcomes yet — type to create one.';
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
                // (with empty hidden fields) can never fire. Pick the highlighted
                // option, or the sole option if nothing is highlighted.
                if (!this.listbox.hidden) {
                    e.preventDefault();
                    const target = this.activeIndex >= 0
                        ? items[this.activeIndex]
                        : (items.length === 1 ? items[0] : null);
                    if (target) {
                        if (target.dataset.create) {
                            this.chooseCreate(target.dataset.create);
                        } else if (target.dataset.value) {
                            this.choose(target.dataset.value);
                        }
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
            this.newInput.value = '';
            this.close();
            this.submit();
        }

        chooseCreate(text) {
            // Route the typed text into the no-JS "new outcome" field; the server
            // treats a non-empty outcome_new as create-or-attach.
            this.select.value = '';
            this.newInput.value = text;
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

    customElements.define('outcome-picker', OutcomePicker);
}());
