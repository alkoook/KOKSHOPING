<style>
    @font-face { font-family: 'Store Cairo'; src: url('{{ Vite::asset('resources/css/fonts/cairo-arabic.woff2') }}') format('woff2'); font-style: normal; font-weight: 400 800; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+0870-0891, U+0897-08E1, U+08E3-08FF, U+200C-200E, U+2010-2011, U+204F, U+2E41, U+FB50-FDFF, U+FE70-FEFC; }
    @font-face { font-family: 'Store Cairo'; src: url('{{ Vite::asset('resources/css/fonts/cairo-latin.woff2') }}') format('woff2'); font-style: normal; font-weight: 400 800; font-display: swap; unicode-range: U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6-02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD; }
    * { box-sizing: border-box; }
    html, body { margin: 0; padding: 0; }
    body { background: #e8e8e8; color: #000; font: 700 var(--thermal-font, 9pt)/1.38 'Store Cairo', Tahoma, sans-serif; }
    .thermal-controls { width: min(96vw, 450px); margin: 14px auto; padding: 12px; background: #fff; display: flex; align-items: center; gap: 12px; }
    .thermal-controls button { border: 2px solid #000; padding: 8px 14px; background: #000; color: #fff; font: inherit; cursor: pointer; }
    .thermal-controls span { font-size: 11pt; }
    .thermal-sheet { width: var(--thermal-paper); max-width: 100%; margin: 0 auto; padding: 10mm calc((var(--thermal-paper) - var(--thermal-content)) / 2) 2mm; background: #fff; }
    .thermal-receipt { width: 100%; overflow-wrap: anywhere; color: #000; }
    .thermal-receipt :is(h1,h2,p,dl,dd) { margin: 0; }
    .thermal-head { text-align: center; border-bottom: .35mm solid #000; padding-bottom: 2mm; }
    .thermal-head h1 { font-size: 11pt; font-weight: 900; margin-top: 1mm; }
    .thermal-reference { font-size: 9pt; font-weight: 800; }
    .thermal-logo { display: block; width: auto; max-width: 25mm; max-height: 8mm; margin: 0 auto; object-fit: contain; }
    .thermal-meta { padding: 1.5mm 0; border-bottom: .25mm solid #000; }
    .thermal-meta > div, .thermal-totals > div, .thermal-line { display: flex; justify-content: space-between; align-items: baseline; gap: 2mm; padding-block: .4mm; }
    .thermal-meta dt { flex: 0 0 31%; }
    .thermal-meta dd { min-width: 0; text-align: start; overflow-wrap: anywhere; }
    .thermal-meta dd[dir=ltr] { text-align: left; }
    .thermal-items h2 { font-size: 9pt; font-weight: 900; margin: 1.5mm 0 .4mm; }
    .thermal-item { border-top: .2mm dashed #000; padding: 1.1mm 0; break-inside: avoid; }
    .thermal-item > strong, .thermal-item > small { display: block; }
    .thermal-item > small { font-size: 7.5pt; font-weight: 700; }
    .thermal-item > small[dir=ltr] { text-align: right; }
    .thermal-line { font-size: 8.5pt; font-weight: 800; }
    .thermal-totals { border-top: .35mm solid #000; padding-top: 1mm; }
    .thermal-totals > div > :last-child, .thermal-line > :last-child { min-width: 0; max-width: 60%; text-align: left; overflow-wrap: anywhere; }
    .thermal-grand { border-block: .45mm solid #000; margin-block: 1mm; padding-block: 1mm !important; font-size: 11pt; font-weight: 900; }
    .thermal-paid, .thermal-balance { font-size: 9.5pt; font-weight: 900; }
    .thermal-footer { border-top: .25mm solid #000; margin-top: 2mm; padding-top: 1mm; text-align: center; font-size: 7.5pt; }
    bdi[dir=ltr], [dir=ltr] { unicode-bidi: isolate; font-variant-numeric: tabular-nums; }
    @page { size: var(--thermal-paper) auto; margin: 0; }
    @media print {
        html, body { width: var(--thermal-paper); min-height: 0; margin: 0; padding: 0; background: #fff !important; print-color-adjust: exact; }
        .thermal-controls { display: none !important; }
        .thermal-sheet { width: var(--thermal-paper); max-width: none; margin: 0; padding: 2mm calc((var(--thermal-paper) - var(--thermal-content)) / 2) 2mm; box-shadow: none; break-after: page; page-break-after: always; }
        .thermal-sheet:last-child { break-after: auto; page-break-after: auto; }
        .thermal-receipt { margin: 0; }
    }
</style>
