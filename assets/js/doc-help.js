/*
 * doc-help.js — behaviour helper for the "get help" (?) icons rendered by
 * docInfoIcon() (see includes/helpers.php).
 *
 * The icons use the native HTML Popover API (<button popovertarget> + a
 * <span popover>), so opening, Escape/click-away dismissal, one-open-at-a-time
 * and top-layer rendering are all handled by the platform with no JS.
 *
 * This script adds two things on top:
 *   1. Positioning — places the preview directly beneath its ? icon (flipping
 *      above / clamping to the viewport as needed). We do this in JS rather than
 *      with CSS anchor positioning because anchor positioning is not yet
 *      supported everywhere (e.g. Firefox); this works in every browser that has
 *      the Popover API. With JS off, the popover still opens, just centred.
 *   2. Fallback — on the rare browser with no Popover API at all, the <button>
 *      would be inert, so we turn it back into a plain link to the docs.
 */
(function () {
  'use strict';

  var GAP = 6;   // px between the icon and the preview
  var EDGE = 8;  // min px from the viewport edge

  /* ---------- No Popover API: degrade each button to a plain doc link ---------- */
  if (!('popover' in HTMLElement.prototype)) {
    var toLink = function (btn) {
      if (btn.__docHelpFallback) { return; }
      btn.__docHelpFallback = true;
      var a = document.createElement('a');
      a.href = btn.getAttribute('data-doc-help-url') || '#';
      a.target = '_blank';
      a.rel = 'noopener';
      a.className = btn.className + ' text-decoration-none';
      a.setAttribute('aria-label', btn.getAttribute('aria-label') || 'Get help');
      if (btn.title) { a.title = btn.title; }
      a.innerHTML = btn.innerHTML;
      var pop = document.getElementById(btn.getAttribute('popovertarget') || '');
      if (pop) { pop.remove(); }
      btn.replaceWith(a);
    };
    var convert = function (root) {
      (root && root.querySelectorAll ? root : document)
        .querySelectorAll('button[data-doc-help-url]').forEach(toLink);
    };
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', function () { convert(document); });
    } else {
      convert(document);
    }
    document.addEventListener('htmx:load', function (e) { convert(e.target); });
    return;
  }

  /* ---------- Popover API present: position each preview beside its icon ---------- */
  function invokerOf(pop) {
    var sel = '[popovertarget="' + (window.CSS && CSS.escape ? CSS.escape(pop.id) : pop.id) + '"]';
    return document.querySelector(sel);
  }

  function place(pop) {
    var btn = invokerOf(pop);
    if (!btn) { return; }
    var r = btn.getBoundingClientRect();
    var vw = document.documentElement.clientWidth;
    var vh = document.documentElement.clientHeight;
    var pw = pop.offsetWidth;   // 0 before first layout (beforetoggle) — clamp skipped then
    var ph = pop.offsetHeight;

    var left = r.left;
    var top = r.bottom + GAP;

    if (pw) {
      if (left + pw > vw - EDGE) { left = Math.max(EDGE, vw - EDGE - pw); }
      if (left < EDGE) { left = EDGE; }
    }
    // Flip above the icon if it would overflow the bottom and there is room above.
    if (ph && top + ph > vh - EDGE && r.top - GAP - ph > EDGE) {
      top = r.top - GAP - ph;
    }

    pop.style.position = 'fixed';
    pop.style.margin = '0';
    pop.style.inset = 'auto';
    pop.style.left = Math.round(left) + 'px';
    pop.style.top = Math.round(top) + 'px';
  }

  function wire(pop) {
    if (pop.__docHelpWired) { return; }
    pop.__docHelpWired = true;
    // beforetoggle positions it before paint (no flash); toggle re-clamps once
    // the real size is known.
    pop.addEventListener('beforetoggle', function (e) { if (e.newState === 'open') { place(pop); } });
    pop.addEventListener('toggle', function (e) { if (e.newState === 'open') { place(pop); } });
  }

  function initWithin(root) {
    (root && root.querySelectorAll ? root : document)
      .querySelectorAll('.doc-help-pop').forEach(wire);
  }

  function repositionOpen() {
    document.querySelectorAll('.doc-help-pop:popover-open').forEach(place);
  }

  function boot() {
    initWithin(document);
    // Keep an open preview attached to its icon while scrolling/resizing.
    window.addEventListener('scroll', repositionOpen, true);
    window.addEventListener('resize', repositionOpen);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }

  // Wire previews that arrive via htmx partial swaps (e.g. tab switches).
  document.addEventListener('htmx:load', function (e) { initWithin(e.target); });
})();
