{{-- Paper-style documents (invoice, purchase order), shown in the View window and on the print page. --}}
<style>
    .ab-doc { background: #fff; color: #1f2937; font-size: 13px; line-height: 1.45; border: 1px solid #e5e7eb; border-radius: 10px; padding: 32px 36px; max-width: 860px; margin: 0 auto; position: relative; overflow: hidden; }
    .ab-doc * { box-sizing: border-box; }
    .ab-doc .ab-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 24px; padding-bottom: 18px; border-bottom: 3px solid var(--ab-accent, #1f2937); }
    .ab-doc .ab-brand { display: flex; gap: 12px; align-items: center; }
    .ab-doc .ab-logo { width: 44px; height: 44px; border-radius: 10px; background: var(--ab-accent, #1f2937); color: #fff; font-weight: 800; font-size: 18px; display: flex; align-items: center; justify-content: center; }
    .ab-doc .ab-company { font-size: 18px; font-weight: 800; letter-spacing: .2px; }
    .ab-doc .ab-muted { color: #6b7280; }
    .ab-doc .ab-title { text-align: right; }
    .ab-doc .ab-title h1 { margin: 0; font-size: 26px; font-weight: 800; letter-spacing: 2px; color: var(--ab-accent, #1f2937); text-transform: uppercase; }
    .ab-doc .ab-title .ab-no { font-size: 14px; font-weight: 700; margin-top: 2px; }
    .ab-doc .ab-meta { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 20px; margin: 20px 0; }
    .ab-doc .ab-label { font-size: 10.5px; font-weight: 700; letter-spacing: .8px; text-transform: uppercase; color: #9ca3af; margin-bottom: 4px; }
    .ab-doc .ab-strong { font-weight: 700; }
    .ab-doc table.ab-lines { width: 100%; border-collapse: collapse; margin-top: 6px; }
    .ab-doc table.ab-lines th { background: #f3f4f6; text-align: left; font-size: 11px; text-transform: uppercase; letter-spacing: .6px; color: #4b5563; padding: 9px 10px; border-bottom: 1px solid #e5e7eb; }
    .ab-doc table.ab-lines td { padding: 9px 10px; border-bottom: 1px solid #f0f0f0; vertical-align: top; }
    .ab-doc .ab-r { text-align: right; white-space: nowrap; }
    .ab-doc .ab-c { text-align: center; }
    .ab-doc .ab-small { font-size: 11.5px; }
    .ab-doc .ab-bottom { display: flex; justify-content: space-between; gap: 24px; margin-top: 18px; }
    .ab-doc .ab-notes { flex: 1; }
    .ab-doc table.ab-totals { width: 300px; border-collapse: collapse; }
    .ab-doc table.ab-totals td { padding: 6px 10px; }
    .ab-doc table.ab-totals tr.ab-grand td { border-top: 2px solid #1f2937; font-size: 15px; font-weight: 800; padding-top: 9px; }
    .ab-doc table.ab-totals tr.ab-due td { background: #fef2f2; color: #b91c1c; font-weight: 800; }
    .ab-doc table.ab-totals tr.ab-done td { background: #ecfdf5; color: #047857; font-weight: 800; }
    .ab-doc .ab-stamp { position: absolute; bottom: 110px; left: 38%; transform: rotate(-14deg); border: 3px solid currentColor; border-radius: 8px; padding: 4px 14px; font-size: 22px; font-weight: 900; letter-spacing: 3px; opacity: .22; text-transform: uppercase; pointer-events: none; }
    .ab-doc .ab-stamp.ab-green { color: #059669; } .ab-doc .ab-stamp.ab-red { color: #dc2626; } .ab-doc .ab-stamp.ab-gray { color: #6b7280; } .ab-doc .ab-stamp.ab-amber { color: #d97706; } .ab-doc .ab-stamp.ab-blue { color: #2563eb; }
    .ab-doc .ab-sign { display: grid; grid-template-columns: 1fr 1fr; gap: 48px; margin-top: 42px; }
    .ab-doc .ab-sign div { border-top: 1px solid #9ca3af; padding-top: 6px; font-size: 11.5px; color: #6b7280; }
    .ab-doc .ab-foot { margin-top: 26px; padding-top: 12px; border-top: 1px dashed #d1d5db; font-size: 11px; color: #9ca3af; text-align: center; }
    .ab-doc .ab-print { position: absolute; top: 14px; right: 14px; font-size: 12px; font-weight: 600; color: #374151; background: #f9fafb; border: 1px solid #e5e7eb; border-radius: 6px; padding: 4px 10px; text-decoration: none; }
    .ab-doc .ab-print:hover { background: #f3f4f6; }
    .ab-doc .ab-pos { color: #047857; } .ab-doc .ab-neg { color: #b91c1c; }
    @media (max-width: 700px) { .ab-doc { padding: 20px; } .ab-doc .ab-meta { grid-template-columns: 1fr; } .ab-doc .ab-top, .ab-doc .ab-bottom { flex-direction: column; } .ab-doc .ab-title { text-align: left; } .ab-doc table.ab-totals { width: 100%; } }
    @media print { .ab-doc { border: 0; border-radius: 0; padding: 0; max-width: none; } .ab-doc .ab-print { display: none; } .ab-doc .ab-stamp { opacity: .3; } }
</style>
