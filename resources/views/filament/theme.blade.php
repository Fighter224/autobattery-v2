<style>
    /* Readable on laptops and big desktop screens alike. */
    html { font-size: clamp(15px, 0.3vw + 11px, 17px); }
    body { background: #f6f7f9; }
    /* A strip in the system's colour, so it is always clear which system is open. */
    .fi-topbar { border-top: 4px solid {{ $colour }}; }
    /* The menu on the left is a white panel, apart from the grey page. */
    .fi-body .fi-sidebar.fi-main-sidebar { background: #fff; border-inline-end: 1px solid #e2e8f0; }
    .fi-sidebar-nav-groups { gap: 1.25rem; }
    .fi-ta-content { font-size: .95rem; }
    .fi-section, .fi-ta-ctn, .fi-wi-stats-overview-stat { border-radius: .9rem; }
    .fi-wi-stats-overview-stat-value { font-size: 1.65rem; }
    .fi-header-heading { font-size: 1.6rem; }
    /* Two choices side by side, as cards (radio buttons with class ab-choice). */
    .ab-choice.fi-fo-radio { gap: .75rem; margin-top: 0; padding-inline: 0; }
    .ab-choice > .fi-fo-radio-label { height: 100%; padding: 1rem; border: 1px solid #cbd5e1; border-radius: .75rem; background: #fff; cursor: pointer; }
    .ab-choice > .fi-fo-radio-label:hover { border-color: #64748b; }
    .ab-choice > .fi-fo-radio-label:has(:checked) { border-color: var(--primary-600); background: var(--primary-50); box-shadow: 0 0 0 1px var(--primary-600); }
    .ab-choice > .fi-fo-radio-label:has(:focus-visible) { outline: 2px solid var(--primary-600); outline-offset: 2px; }
    .ab-choice .fi-fo-radio-label-text > p:first-child { font-size: 1rem; font-weight: 600; }
    .ab-choice .fi-fo-radio-label-description { color: #475569; }
    .ab-choice .fi-fo-radio-label-description strong { display: block; margin: .15rem 0 .5rem; font-weight: 500; color: #1e293b; }
    .ab-choice .fi-fo-radio-label-description span { display: list-item; margin-left: 1.1rem; list-style: disc; }
    /* Battery costs: one line for each supplier. */
    .ab-costs { display: grid; gap: .4rem; padding: .75rem; min-width: 22rem; }
    .ab-cost { display: grid; grid-template-columns: 1fr auto 3.5rem; gap: 1rem; align-items: baseline; font-size: .875rem; }
    .ab-cost strong { font-weight: 600; font-variant-numeric: tabular-nums; }
    .ab-cost small { color: #64748b; margin-inline-start: .35rem; }
    .ab-cost small.ab-cost-best { color: #15803d; font-weight: 600; }

    /* The dropdowns and the search box of a list share one row; on a phone they go under each other. */
    .fi-ta-header-ctn:has(> .fi-ta-filters-above-content-ctn) { display: flex; flex-wrap: wrap; align-items: flex-end; }
    .fi-ta-header-ctn:has(> .fi-ta-filters-above-content-ctn) > * { flex: 1 0 100%; }
    .fi-ta-header-ctn > .fi-ta-filters-above-content-ctn { flex: 1 1 20rem; min-width: 0; padding-block: .75rem; border-bottom: 0; }
    .fi-ta-header-ctn > .fi-ta-filters-above-content-ctn + .fi-ta-header-toolbar { flex: 0 1 auto; margin-inline-start: auto; border-bottom: 0; }
    .fi-ta-filters-above-content-ctn .fi-ta-filters-header { display: none; }
    @media (max-width: 640px) { .fi-ta-header-ctn > .fi-ta-filters-above-content-ctn, .fi-ta-header-ctn > .fi-ta-filters-above-content-ctn + .fi-ta-header-toolbar { flex-basis: 100%; } }
</style>
<script>
    // "Open" in the bell closes the list of messages, so the page it opens is not covered.
    document.addEventListener('click', (event) => {
        if (event.target.closest('.fi-no-database a[href]')) {
            window.dispatchEvent(new CustomEvent('close-modal', { detail: { id: 'database-notifications' } }));
        }
    });
</script>
