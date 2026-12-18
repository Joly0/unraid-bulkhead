/* Bay labels on Unraid's Main page ("HDD3" after a drive's name, or "Q-HDD3" with the prefix of data-prefix, the plugin's
 * ENCLOSURE_BADGE_PREFIX). Visual only: asks kit/enclosures.php (POST, read-only) which
 * bay each drive is in, then adds a label to the first cell of every table row whose cell ends in "(sdX)", the way Unraid
 * describes a device (nchan/device_list device_desc(): "<id> - <size> (sdX)"), or has a text piece of its own that does
 * (Unassigned Devices rows). The tables are redrawn every few seconds, so a
 * MutationObserver puts the labels back before the next paint. If the request fails or nothing matches, nothing is added.
 * The label says what it is and where it comes from: its tooltip (title; on Unraid's pages drawn by tooltipster, see TIP)
 * is "Bay HDD3 of QNAP TL-D1600S 1", a line for a bay whose cabling is not confirmed, and "Shown by the <plugin> plugin"
 * (data-plugin of the script tag, the plugin's TITLE), so a reader who did not install it knows whose label it is.
 * A screen reader is given the same text in place of "HDD3" (a visually hidden copy; the visible text is aria-hidden),
 * since a title on a plain span is at most a description that screen readers do not read in the flow of the table.
 * No tab stop is added: a title tooltip does not open on focus, and neither does tooltipster with these options.
 * When two plugins carry this script, the first one to load does the work. */
(function (window, document) {
  'use strict';
  if (window.encBadges || !window.MutationObserver || !window.fetch) return;
  window.encBadges = true;
  var me = document.currentScript, url = me && me.dataset.endpoint, plugin = (me && me.dataset.plugin) || '',
    prefix = (me && me.dataset.prefix) || '', map = null;
  if (!url) return;
  var RE = /\(([a-z]{2,4}[a-z0-9]{0,12})\)\s*$/;
  /* the "(sdX)" of a cell: at the end of the cell's text (array and pool rows), else at the end of one of its own text pieces
   * outside links. Unassigned Devices writes "<id> (sdX)" and then a "Clear Disk" link with hidden text, so the cell's text
   * does not end in "(sdX)" there (seen on 7.3.4 with Unassigned Devices, 2026-11-09). */
  function dev(td) {
    var m = RE.exec(td.textContent || '');
    if (m) return m;
    for (var n = td.firstChild; n; n = n.nextSibling) if (n.nodeType === 3 && (m = RE.exec(n.nodeValue || ''))) return m;
    return null;
  }
  /* the lines of a label's tooltip: what it is, a bay whose place is not confirmed (the note in brackets at the end of the
   * label, ex. "QNAP TL-D1600S 1, HDD3 (cabling not confirmed)"), and which plugin shows it */
  function what(b) {
    /* a profile's bay may already be called "Bay 3" (Asustor AS6706T): no second "Bay" */
    var l = [(/^bay\b/i.test(b.bay) ? b.bay : 'Bay ' + b.bay) + (b.unit ? ' of ' + b.unit : '')], n = /\(([^()]+)\)\s*$/.exec(String(b.label || ''));
    if (b.confirmed === false || n) l.push(n ? n[1].charAt(0).toUpperCase() + n[1].slice(1) : 'Not confirmed');
    if (plugin) l.push('Shown by the ' + plugin + ' plugin');
    return l;
  }
  /* The tooltip shows wherever the pointer is on the label. Firefox shows a title tooltip once per hover: a move of more than
   * 7 px hides it until the pointer leaves the element (toolkit/components/browser/nsWebBrowser.cpp, kTooltipMouseMoveTolerance,
   * mTooltipShownOnce). So the label gets Unraid's own tooltipster (4.2.8, in webGui/javascript/dynamix.js on every page) with
   * the options Unraid gives it (dynamix ArrayOperation.page .tooltip_diskio, Unassigned Devices .tooltip): open on
   * mouseenter, close on mouseleave. tooltipster takes the title as its content and removes it, so no second, native tooltip.
   * The lines are drawn as text nodes with a <br> between them: nothing of the title is read as HTML. Without jQuery or
   * tooltipster the title stays. A label the table redraw put back is a new element and is bound again in apply();
   * tooltipster destroys the instance of a removed one by itself (selfDestruction). */
  var TIP = { delay: 100, trigger: 'custom', triggerOpen: { mouseenter: true },
    triggerClose: { click: false, scroll: true, mouseleave: true },
    functionFormat: function (i, h, c) {
      var o = [], t = String(c == null ? '' : c).split('\n');
      for (var k = 0; k < t.length; k++) { if (k) o.push(document.createElement('br')); o.push(document.createTextNode(t[k])); }
      return o;
    } };
  function tip(s) {
    var $ = window.jQuery, t = s.title;
    if (!$ || !$.fn || typeof $.fn.tooltipster !== 'function') return;
    try { $(s).tooltipster(TIP); } catch (e) { if (!s.getAttribute('title')) s.title = t; /* the native tooltip, as without it */ }
  }
  function apply() {
    if (!map) return;
    try {
      var cells = document.querySelectorAll('table tbody td');
      for (var i = 0; i < cells.length; i++) {
        var td = cells[i], tr = td.parentNode;
        if (!tr || tr.querySelector('.enc-bay-badge') || td.querySelector('select, input')) continue;
        var m = dev(td);
        if (!m || !Object.prototype.hasOwnProperty.call(map, m[1])) continue;
        var b = map[m[1]];
        if (!b || typeof b.bay !== 'string') continue;
        var s = document.createElement('span');
        var l = what(b), v = document.createElement('span'), h = document.createElement('span');
        s.className = 'enc-bay-badge';
        s.title = l.join('\n');
        v.setAttribute('aria-hidden', 'true');
        v.textContent = prefix + b.bay;
        h.className = 'enc-bay-sr';
        h.textContent = l.join('. ');
        s.appendChild(v); s.appendChild(h);
        var host = tr.cells && tr.cells[0] && tr.cells[0] !== td ? tr.cells[0] : td;
        host.appendChild(s);
        tip(s);
      }
    } catch (e) { /* the Main page changed shape: add nothing */ }
  }
  function own(m) {
    var n = m.addedNodes;
    if (!n || !n.length || m.removedNodes.length) return false;
    for (var i = 0; i < n.length; i++) if (!(n[i].classList && n[i].classList.contains('enc-bay-badge'))) return false;
    return true;
  }
  function load() {
    if (document.hidden) return;
    var body = new URLSearchParams({ action: 'bays' });
    if (typeof window.csrf_token !== 'undefined') body.append('csrf_token', window.csrf_token);
    fetch(url, { method: 'POST', body: body, credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (r) {
      if (r && r.ok === true && r.bays && typeof r.bays === 'object') { map = r.bays; apply(); }
    }).catch(function () {});
  }
  function go() {
    load();
    setInterval(load, 60000);
    new MutationObserver(function (ms) { for (var i = 0; i < ms.length; i++) if (!own(ms[i])) { apply(); return; } })
      .observe(document.body, { childList: true, subtree: true });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', go); else go();
}(window, document));
