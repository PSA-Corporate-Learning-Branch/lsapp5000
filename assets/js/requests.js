/*
 * Detect real overflow: row wrapping, viewport size and font size determine
 * how many offerings fit, so CSS or a server-side row count cannot reliably
 * tell whether more dates remain below. The native table, count and scrolling
 * remain usable without JavaScript; long lists get a static hint as fallback.
 * A custom element also initializes and cleans up correctly across htmx swaps.
 */
(function () {
    'use strict';

    // htmx's show modifier always aligns the form with the viewport edge.
    // Keep the list's scroll position across replacement and move only the
    // window, only as far as needed to reveal the new form. JavaScript is
    // needed here to measure its actual position after the fragment settles.
    const selectionPositions = new WeakMap();
    document.addEventListener('htmx:beforeSwap', (event) => {
        const detail = event.detail;
        if (!detail.requestConfig?.elt.matches('form[data-class-selection]')) return;
        selectionPositions.set(detail.xhr, {
            listTop: detail.target.querySelector('.class-offerings-scroll')?.scrollTop || 0,
            x: window.scrollX,
            y: window.scrollY
        });
    });
    document.addEventListener('htmx:afterSwap', (event) => {
        const position = selectionPositions.get(event.detail.xhr);
        if (!position) return;
        const scrollbox = document.querySelector('#class-change-flow .class-offerings-scroll');
        if (scrollbox) scrollbox.scrollTop = position.listTop;
        window.scrollTo({ left: position.x, top: position.y, behavior: 'instant' });
    });
    document.addEventListener('htmx:afterSettle', (event) => {
        if (!selectionPositions.has(event.detail.xhr)) return;
        selectionPositions.delete(event.detail.xhr);
        const form = document.getElementById('class-request-form');
        if (!form) return;
        const bounds = form.getBoundingClientRect();
        const adjustment = Math.min(bounds.top - 80, bounds.bottom - window.innerHeight + 24);
        if (adjustment <= 0) return;
        window.scrollTo({
            top: window.scrollY + adjustment,
            behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth'
        });
    });

    if (!window.customElements || customElements.get('class-offerings-list')) return;

    class ClassOfferingsList extends HTMLElement {
        connectedCallback() {
            this.scrollbox = this.querySelector('.class-offerings-scroll');
            this.hint = this.querySelector('.class-offerings-hint');
            if (!this.scrollbox || !this.hint) return;

            this.updateHint = () => {
                const moreBelow = this.scrollbox.scrollHeight - this.scrollbox.clientHeight
                    - this.scrollbox.scrollTop > 1;
                this.classList.toggle('has-more-below', moreBelow);
                this.hint.hidden = !moreBelow;
            };
            this.scrollbox.addEventListener('scroll', this.updateHint, { passive: true });
            window.addEventListener('resize', this.updateHint);
            if (window.ResizeObserver) {
                this.observer = new ResizeObserver(this.updateHint);
                this.observer.observe(this.scrollbox);
                this.observer.observe(this.scrollbox.querySelector('table'));
            }
            this.updateHint();
        }

        disconnectedCallback() {
            if (this.scrollbox && this.updateHint) {
                this.scrollbox.removeEventListener('scroll', this.updateHint);
                window.removeEventListener('resize', this.updateHint);
            }
            if (this.observer) this.observer.disconnect();
        }
    }

    customElements.define('class-offerings-list', ClassOfferingsList);
})();
