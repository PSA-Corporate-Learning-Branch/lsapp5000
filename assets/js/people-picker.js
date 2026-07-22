/**
 * <people-picker> — progressive-enhancement combobox for assigning people (#108).
 *
 * WHY JS (per CLAUDE.md's "hard justification + graceful degradation" rule):
 * an accessible, searchable, one-click person picker cannot be built in HTML/CSS
 * alone, and the htmx-only alternative costs a network round-trip per keystroke
 * plus per-page commit plumbing. This light-DOM custom element upgrades a
 * server-rendered native <select> into a filterable ARIA combobox and adds the
 * person in one click by submitting the surrounding form (htmx handles the
 * partial swap where the form is hx-post; otherwise a normal submit).
 *
 * GRACEFUL DEGRADATION: with JS off — OR on a browser without requestSubmit() —
 * the untouched <select> + "Add" button is a fully working picker. The component
 * never removes the select; it hides it and mirrors the chosen value back into
 * it, so the form submits the same `people.id` either way.
 *
 * Re-enhances automatically after htmx swaps (custom elements upgrade on insert).
 */
(function () {
    'use strict';

    // Need both custom elements AND requestSubmit() — the latter shipped later
    // (Safari/iOS 16). Without it, leave the native <select>+Add fallback intact.
    if (typeof window.customElements === 'undefined'
        || typeof HTMLFormElement.prototype.requestSubmit !== 'function') {
        return;
    }

    const REFOCUS_KEY = 'lsapp.peoplePicker.refocus';
    let uid = 0;

    class PeoplePicker extends HTMLElement {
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
            this._onChange = null;
            // A not-required picker (data-clearable) can be emptied back to
            // "unassigned" — the native <select> allows it, so the combobox must
            // too (#293).
            this.clearable = this.dataset.clearable === '1';
            this.clearBtn = null;
            uid += 1;
            const ns = 'pp-cb-' + uid;
            this.listboxId = ns + '-list';

            this.buildCombobox(ns);
            this.hideNativeControls();
            this.wireEvents();
            this.restoreFocusAfterSwap();
        }

        buildCombobox(ns) {
            const placeholder = this.dataset.placeholder || 'Type a name…';

            const input = document.createElement('input');
            input.type = 'text';
            input.className = 'form-control form-control-sm';
            input.id = ns + '-input';
            input.setAttribute('role', 'combobox');
            input.setAttribute('aria-expanded', 'false');
            input.setAttribute('aria-controls', this.listboxId);
            input.setAttribute('aria-autocomplete', 'list');
            input.setAttribute('autocomplete', 'off');
            input.placeholder = placeholder;

            // Carry the native <select>'s accessible name onto the combobox.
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

            // Clear ("×") affordance for a not-required picker so the field can be
            // emptied back to "unassigned" (#293). mousedown (not click) so it
            // fires before the input's blur and keeps focus on the field.
            if (this.clearable) {
                const self = this;
                input.style.paddingRight = '1.75rem';
                const clearBtn = document.createElement('button');
                clearBtn.type = 'button';
                clearBtn.className = 'people-picker-clear btn btn-sm border-0 text-body-secondary';
                clearBtn.style.cssText = 'position:absolute;right:0;top:0;height:100%;padding:0 .5rem;line-height:1;z-index:5;';
                clearBtn.tabIndex = -1;
                clearBtn.setAttribute('aria-label', 'Clear ' + labelText);
                clearBtn.innerHTML = '&times;';
                clearBtn.addEventListener('mousedown', function (e) {
                    e.preventDefault();
                    self.clearSelection();
                });
                wrap.appendChild(clearBtn);
                this.clearBtn = clearBtn;
            }

            // Insert the combobox where the select's input-group sits.
            const anchor = this.select.closest('.input-group') || this.select;
            anchor.parentNode.insertBefore(wrap, anchor);

            this.input = input;
            this.listbox = listbox;

            // Option model from the native <select> (skip the empty placeholder).
            // Filtering is entirely client-side — no search endpoint.
            this.optionModel = Array.from(this.select.options)
                .filter(function (o) { return o.value !== ''; })
                .map(function (o, i) {
                    const text = o.textContent.trim();
                    return { value: o.value, label: text, lower: text.toLowerCase(), id: ns + '-opt-' + i };
                });

            // Reflect a server-side pre-selected option (e.g. the current assignee
            // on an edit form) into the combobox input so it shows on load.
            const preselected = this.select.options[this.select.selectedIndex];
            if (preselected && preselected.value !== '') {
                this.input.value = preselected.textContent.trim();
            }
            this.activeIndex = -1;
            this.updateClearVisibility();
        }

        hideNativeControls() {
            const group = this.select.closest('.input-group');
            (group || this.select).classList.add('d-none');
            this.select.setAttribute('aria-hidden', 'true');
            this.select.tabIndex = -1;
            // A hidden required control triggers "invalid form control is not
            // focusable" on submit. choose() always sets a value before submitting,
            // so enforcement is no longer needed here; do not reintroduce it.
            this.select.required = false;
            const addBtn = this.querySelector('[data-pp-add]');
            if (addBtn) {
                addBtn.classList.add('d-none');
            }
        }

        wireEvents() {
            const self = this;
            this.input.addEventListener('input', function () {
                self.render(self.input.value);
                self.updateClearVisibility();
            });
            this.input.addEventListener('focus', function () { self.render(self.input.value); });
            this.input.addEventListener('keydown', function (e) { self.onKeydown(e); });
            this.input.addEventListener('blur', function () {
                // Delay so a click on an option registers before we close.
                window.setTimeout(function () { self.close(); }, 150);
                // A cleared not-required field means "unassigned": reflect the empty
                // input into the native <select> so submitting clears it (#293).
                if (self.clearable && self.input.value.trim() === '') {
                    self.select.value = '';
                }
            });
            this.listbox.addEventListener('mousedown', function (e) {
                const li = e.target.closest('[role="option"]');
                if (li) {
                    e.preventDefault();
                    self.choose(li.dataset.value, li.dataset.label);
                }
            });
            // Belt-and-braces: on submit, an empty clearable picker unassigns even
            // if blur never fired (e.g. Enter right after deleting the text).
            if (this.form) {
                this.form.addEventListener('submit', function () {
                    if (self.clearable && self.input.value.trim() === '') {
                        self.select.value = '';
                    }
                });
            }
        }

        render(query) {
            const q = (query || '').trim().toLowerCase();
            const matches = q === ''
                ? this.optionModel.slice(0, 50)
                : this.optionModel.filter(function (o) { return o.lower.indexOf(q) !== -1; }).slice(0, 50);

            this.activeIndex = -1;
            this.input.removeAttribute('aria-activedescendant');
            this.listbox.innerHTML = '';

            if (matches.length === 0) {
                const li = document.createElement('li');
                li.className = 'list-group-item small text-body-secondary';
                li.textContent = 'No matching people.';
                this.listbox.appendChild(li);
            } else {
                const self = this;
                matches.forEach(function (o) {
                    const li = document.createElement('li');
                    li.className = 'list-group-item list-group-item-action py-1';
                    li.id = o.id;
                    li.dataset.value = o.value;
                    li.dataset.label = o.label;
                    li.setAttribute('role', 'option');
                    li.setAttribute('aria-selected', 'false');
                    li.style.cursor = 'pointer';
                    li.textContent = o.label;
                    self.listbox.appendChild(li);
                });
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
            } else if (e.key === 'Home') {
                if (!this.listbox.hidden && items.length) {
                    e.preventDefault();
                    this.activeIndex = -1;
                    this.move(1, items);
                }
            } else if (e.key === 'End') {
                if (!this.listbox.hidden && items.length) {
                    e.preventDefault();
                    this.activeIndex = 0;
                    this.move(-1, items);
                }
            } else if (e.key === 'Enter') {
                // Always swallow Enter while the list is open so a stray native
                // submit (with an empty hidden <select>) can never fire. Pick the
                // highlighted option, or the sole match if nothing is highlighted.
                if (!this.listbox.hidden) {
                    e.preventDefault();
                    const target = this.activeIndex >= 0
                        ? items[this.activeIndex]
                        : (items.length === 1 ? items[0] : null);
                    if (target && target.dataset.value) {
                        this.choose(target.dataset.value, target.dataset.label);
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

        choose(value, label) {
            this.select.value = value;
            this.input.value = label;
            this.updateClearVisibility();
            this.close();
            // Embedded pickers (data-autosubmit="off") just set the value and let
            // the surrounding form's own button submit (wizard step / edit form).
            if (this.dataset.autosubmit === 'off') {
                return;
            }
            this.autoSubmit();
        }

        // Empty the picker back to "unassigned": clear the native <select> and the
        // combobox input, then keep focus so the user can pick someone else (#293).
        clearSelection() {
            this.select.value = '';
            this.input.value = '';
            this.updateClearVisibility();
            this.close();
            this.input.focus();
        }

        // Show the clear button only when there is a value to clear.
        updateClearVisibility() {
            if (this.clearBtn) {
                this.clearBtn.hidden = this.input.value.trim() === '';
            }
        }

        autoSubmit() {
            // Refocus this picker's input after the form re-renders (htmx swap or
            // full reload), so adding several people in a row stays on the field.
            try { window.sessionStorage.setItem(REFOCUS_KEY, this.select.name); } catch (err) { /* ignore */ }

            if (this.form.checkValidity()) {
                this.form.requestSubmit();
                return;
            }
            // Another required field (e.g. a Role select) is empty — focus it and
            // submit automatically once the form becomes valid, so the person the
            // user just chose is not lost. Keep a single listener (no accumulation).
            this.form.reportValidity();
            const self = this;
            if (this._onChange) {
                this.form.removeEventListener('change', this._onChange);
            }
            this._onChange = function () {
                if (self.form.checkValidity()) {
                    self.form.removeEventListener('change', self._onChange);
                    self._onChange = null;
                    self.form.requestSubmit();
                }
            };
            this.form.addEventListener('change', this._onChange);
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

    // Minimal CSS.escape fallback for older engines.
    function cssEscape(s) {
        if (window.CSS && CSS.escape) { return CSS.escape(s); }
        return String(s).replace(/[^a-zA-Z0-9_-]/g, '\\$&');
    }

    /**
     * <people-multi> — manage a set of <people-picker> rows for assigning several
     * people to one thing (e.g. class facilitators). Wires "Add" (clone the pristine
     * row template; each cloned <people-picker> enhances itself on insert) and
     * "Remove" (drop a row). With JS off, the server-rendered rows are working
     * native selects and Add/Remove are simply inert.
     */
    class PeopleMulti extends HTMLElement {
        connectedCallback() {
            if (this.dataset.enhanced === '1') { return; }
            const rows = this.querySelector('.pm-rows');
            const tpl = this.querySelector('template.pm-template');
            const addBtn = this.querySelector('[data-pm-add]');
            if (!rows || !tpl || !addBtn) { return; }
            this.dataset.enhanced = '1';

            let counter = rows.querySelectorAll('.pm-row').length;
            addBtn.addEventListener('click', function () {
                counter += 1;
                const frag = tpl.content.cloneNode(true);
                // Make this row's element ids unique so labels bind correctly.
                frag.querySelectorAll('[id]').forEach(function (el) { el.id = el.id + '-add' + counter; });
                frag.querySelectorAll('label[for]').forEach(function (l) { l.htmlFor = l.htmlFor + '-add' + counter; });
                rows.appendChild(frag);
            });
            rows.addEventListener('click', function (e) {
                const rm = e.target.closest('[data-pm-remove]');
                if (rm) {
                    const row = rm.closest('.pm-row');
                    if (row) { row.remove(); }
                }
            });
        }
    }

    customElements.define('people-picker', PeoplePicker);
    customElements.define('people-multi', PeopleMulti);
}());
