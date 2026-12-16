// Live "will scan" preview on the site edit page: when a scan template is
// selected, show exactly which checks it will run. For the Custom template the
// list reflects the ticked checkboxes live. Degrades to the server-rendered
// list when JS is unavailable.
function initScanProfilePreview() {
    const root = document.querySelector('[data-scan-profile]');
    if (!root) return;

    const select = root.querySelector('[data-template-select]');
    const list = root.querySelector('[data-preview-list]');
    const count = root.querySelector('[data-preview-count]');
    const desc = root.querySelector('[data-preview-desc]');
    if (!select || !list || !count) return;

    let templateChecks = {};
    let checkMeta = {};
    try {
        templateChecks = JSON.parse(root.dataset.templateChecks || '{}');
        checkMeta = JSON.parse(root.dataset.checkMeta || '{}');
    } catch (e) {
        return; // keep the server-rendered fallback
    }

    const boxes = Array.from(root.querySelectorAll('input[name="checks[]"]'));
    const fieldsets = Array.from(root.querySelectorAll('[data-check-fieldset]'));

    const repoInput = document.querySelector('[data-repo-url]');
    const codeNote = root.querySelector('[data-code-note]');
    let codeKeys = [];
    try {
        codeKeys = JSON.parse(root.dataset.codeKeys || '[]');
    } catch (e) {
        codeKeys = [];
    }

    const checkedKeys = () => boxes.filter((b) => b.checked).map((b) => b.value);

    const keysFor = (template) => {
        // null entry (Custom) → derive from the ticked boxes.
        const preset = templateChecks[template];
        return preset == null ? checkedKeys() : preset;
    };

    const render = () => {
        const template = select.value;
        const isCustom = templateChecks[template] == null;

        // Presets own the check list; dim the checkboxes but keep them enabled
        // so the form still posts them.
        fieldsets.forEach((fs) => {
            fs.classList.toggle('opacity-40', !isCustom);
            fs.classList.toggle('pointer-events-none', !isCustom);
        });

        const option = select.options[select.selectedIndex];
        if (desc) desc.textContent = option ? option.dataset.desc || '' : '';

        const keys = keysFor(template);
        list.innerHTML = '';

        if (keys.length === 0) {
            const li = document.createElement('li');
            li.className = 'py-1.5 text-sm text-zinc-500';
            li.textContent = 'No checks selected.';
            list.appendChild(li);
        }

        keys.forEach((key) => {
            const meta = checkMeta[key];
            if (!meta) return;
            const li = document.createElement('li');
            li.className = 'flex items-center justify-between gap-2 py-1.5 text-sm text-zinc-300';

            const name = document.createElement('span');
            name.textContent = meta.label;
            li.appendChild(name);

            if (meta.active) {
                const badge = document.createElement('span');
                badge.className = 'rounded bg-amber-500/15 px-1.5 py-0.5 text-[10px] font-medium uppercase tracking-wide text-amber-300 ring-1 ring-amber-500/30';
                badge.textContent = 'active';
                li.appendChild(badge);
            }
            list.appendChild(li);
        });

        if (codeNote) {
            const hasRepo = !!(repoInput && repoInput.value.trim() !== '');
            codeNote.classList.toggle('hidden', hasRepo || !keys.some((k) => codeKeys.includes(k)));
        }

        count.textContent = keys.length + (keys.length === 1 ? ' check' : ' checks');
    };

    select.addEventListener('change', render);
    boxes.forEach((b) => b.addEventListener('change', () => {
        if (templateChecks[select.value] == null) render();
    }));

    if (repoInput) repoInput.addEventListener('input', render);

    render();
}

document.addEventListener('DOMContentLoaded', initScanProfilePreview);

// Live auto-refresh for the scans table: poll the rows endpoint and swap the
// tbody when it changes, so Status / Started / Ended / Findings update as scans
// run. Polls faster while anything is queued or running, slower when idle, and
// pauses while the tab is hidden.
function initScansLive() {
    const root = document.querySelector('[data-scans-live]');
    if (!root) return;

    const body = root.querySelector('[data-scans-body]');
    const badge = root.querySelector('[data-scans-live-badge]');
    const url = root.dataset.scansUrl;
    if (!body || !url) return;

    const FAST = 3000; // something is running
    const SLOW = 12000; // everything is terminal
    let timer = null;
    let lastHtml = body.innerHTML;

    const isActive = (html) => html.includes('animate-pulse') || html.includes('>Queued<');

    const schedule = (delay) => {
        clearTimeout(timer);
        timer = setTimeout(tick, delay);
    };

    async function tick() {
        if (document.hidden) {
            schedule(FAST);
            return;
        }
        try {
            const res = await fetch(url, {
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            if (res.ok) {
                const html = await res.text();
                // Same-origin, authenticated, server-escaped markup.
                if (html !== lastHtml) {
                    body.innerHTML = html;
                    lastHtml = html;
                }
                if (badge) badge.classList.remove('hidden');
                schedule(isActive(html) ? FAST : SLOW);
                return;
            }
        } catch (e) {
            // transient — just retry
        }
        schedule(SLOW);
    }

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) schedule(500);
    });

    if (badge) badge.classList.remove('hidden');
    schedule(isActive(lastHtml) ? FAST : SLOW);
}

document.addEventListener('DOMContentLoaded', initScansLive);

// Make scan rows clickable to open the scan. Delegated so it keeps working after
// the live refresh swaps the rows. Clicks on real controls (links, the delete
// button/form, inputs) fall through to their own behaviour, and
// ctrl/cmd/middle-click opens in a new tab.
function initRowLinks() {
    const container = document.querySelector('[data-scans-body]');
    if (!container) return;

    container.addEventListener('click', (e) => {
        if (e.target.closest('a, button, form, input, label, select')) return;
        const row = e.target.closest('[data-row-href]');
        if (!row || !container.contains(row)) return;

        const href = row.dataset.rowHref;
        if (e.metaKey || e.ctrlKey || e.button === 1) {
            window.open(href, '_blank', 'noopener');
        } else {
            window.location.href = href;
        }
    });
}

document.addEventListener('DOMContentLoaded', initRowLinks);

// Print / export the scan report. Expand every advisory bulletin first so the
// printed PDF is complete, then restore.
function initPrint() {
    document.addEventListener('click', (e) => {
        if (! e.target.closest('[data-print]')) return;
        document.querySelectorAll('[data-report] details').forEach((d) => { d.open = true; });
        window.print();
    });
}

document.addEventListener('DOMContentLoaded', initPrint);

// Scan report: tabbed category sections. Only the active section shows; the top
// scorecards and the tab bar switch sections. Print reveals everything.
function initReportTabs() {
    const bar = document.querySelector('[data-report-tabs]');
    if (! bar) return;

    const tabs = Array.from(document.querySelectorAll('[data-tab]'));
    const links = Array.from(document.querySelectorAll('[data-tab-link]'));
    const sections = Array.from(document.querySelectorAll('[data-section]'));
    const keys = sections.map((s) => s.dataset.section);

    const activate = (key, scroll) => {
        if (! keys.includes(key)) return;
        sections.forEach((s) => s.classList.toggle('hidden', s.dataset.section !== key));
        tabs.forEach((t) => t.classList.toggle('tab-active', t.dataset.tab === key));
        if (window.history && history.replaceState) history.replaceState(null, '', '#' + key);
        if (scroll) bar.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    tabs.forEach((t) => t.addEventListener('click', () => activate(t.dataset.tab, false)));
    links.forEach((l) => l.addEventListener('click', () => activate(l.dataset.tabLink, true)));

    const hash = location.hash.replace('#', '');
    if (hash) activate(hash, false);

    // Expand every section + hidden findings for printing, then restore after.
    const revealAll = () => {
        sections.forEach((s) => s.classList.remove('hidden'));
        document.querySelectorAll('[data-more]').forEach((m) => m.classList.remove('hidden'));
    };
    const restore = () => {
        const active = tabs.find((t) => t.classList.contains('tab-active'));
        if (active) activate(active.dataset.tab, false);
    };
    window.addEventListener('beforeprint', revealAll);
    window.addEventListener('afterprint', restore);
}

document.addEventListener('DOMContentLoaded', initReportTabs);

// "Show all N findings" expanders inside report sections.
function initShowAll() {
    document.addEventListener('click', (e) => {
        const btn = e.target.closest('[data-show-all]');
        if (! btn) return;
        const wrap = document.getElementById(btn.dataset.showAll);
        if (wrap) wrap.classList.remove('hidden');
        btn.remove();
    });
}

document.addEventListener('DOMContentLoaded', initShowAll);
