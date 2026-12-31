{{-- Paper documents (invoice, purchase order, supplier bill), in the View window and on the print page: white paper, black ink, black lines. --}}
<style>
    .ab-doc { background: #fff; color: #000; font-family: Arial, Helvetica, sans-serif; font-size: 13px; line-height: 1.45; border: 1px solid #000; padding: 32px 36px; max-width: 860px; margin: 0 auto; position: relative; }
    .ab-doc * { box-sizing: border-box; }
    .ab-doc .ab-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 24px; padding-bottom: 14px; border-bottom: 1px solid #000; }
    .ab-doc .ab-brand { display: flex; gap: 10px; align-items: flex-start; }
    .ab-doc .ab-logo { width: 34px; height: 34px; flex-shrink: 0; }
    .ab-doc .ab-company { font-size: 17px; font-weight: 700; }
    .ab-doc .ab-title { text-align: right; }
    .ab-doc .ab-title h1 { margin: 0; font-size: 20px; font-weight: 700; }
    .ab-doc .ab-title .ab-no { font-weight: 700; }
    .ab-doc .ab-meta { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 20px; margin: 16px 0; }
    .ab-doc .ab-label, .ab-doc .ab-strong { font-weight: 700; }
    .ab-doc .ab-meta .ab-strong { font-weight: 400; }
    .ab-doc table.ab-lines { width: 100%; border-collapse: collapse; }
    .ab-doc table.ab-lines th, .ab-doc table.ab-lines td { border: 1px solid #000; padding: 6px 8px; text-align: left; vertical-align: top; }
    .ab-doc table .ab-r, .ab-doc table.ab-lines .ab-r { text-align: right; white-space: nowrap; }
    .ab-doc table.ab-lines .ab-c { text-align: center; }
    .ab-doc .ab-small { font-size: 12px; }
    .ab-doc .ab-bottom { display: flex; justify-content: space-between; gap: 24px; margin-top: 16px; }
    .ab-doc .ab-notes { flex: 1; }
    .ab-doc table.ab-totals { width: 280px; border-collapse: collapse; align-self: flex-start; }
    .ab-doc table.ab-totals td { padding: 4px 8px; }
    .ab-doc table.ab-totals tr.ab-grand td { border-top: 1px solid #000; border-bottom: 1px solid #000; font-weight: 700; }
    .ab-doc table.ab-totals tr.ab-due td { font-weight: 700; }
    .ab-doc .ab-sign { display: grid; grid-template-columns: 1fr 1fr; gap: 48px; margin-top: 56px; }
    .ab-doc .ab-sign div { border-top: 1px solid #000; padding-top: 6px; }
    .ab-doc .ab-foot { margin-top: 24px; font-size: 12px; }
    .ab-doc .ab-print { position: absolute; top: 32px; left: 50%; transform: translateX(-50%); /* clear of the title and of messages at the top right */ color: #000; background: #fff; border: 1px solid #000; padding: 3px 12px; text-decoration: none; }
    .ab-doc .ab-print:hover { text-decoration: underline; }
    @media (max-width: 700px) { .ab-doc { padding: 20px; overflow-x: auto; } .ab-doc .ab-print { top: 20px; left: auto; right: 20px; transform: none; } .ab-doc .ab-meta { grid-template-columns: 1fr; } .ab-doc .ab-top, .ab-doc .ab-bottom { flex-direction: column; } .ab-doc .ab-title { text-align: left; } .ab-doc table.ab-totals { width: 100%; } }
    @media print { .ab-doc { border: 0; padding: 0; max-width: none; } .ab-doc .ab-print { display: none; } }
</style>
