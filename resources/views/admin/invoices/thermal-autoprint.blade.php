<script>
    (() => {
        let opened = false;
        async function printReceipt() {
            if (opened) return;
            opened = true;
            await document.fonts.ready;
            await Promise.all([...document.images].map(image => image.complete ? Promise.resolve() : new Promise(resolve => {
                image.addEventListener('load', resolve, { once: true });
                image.addEventListener('error', resolve, { once: true });
            })));
            const sheets = [...document.querySelectorAll('.thermal-sheet')];
            const paper = getComputedStyle(document.documentElement).getPropertyValue('--thermal-paper').trim();
            const style = document.createElement('style');
            style.textContent = sheets.map((sheet, index) => {
                const name = `kokilo_receipt_${index + 1}`;
                sheet.style.page = name;
                const height = Math.max(Math.ceil(sheet.getBoundingClientRect().height * 25.4 / 96), 30);
                return `@page ${name} { size: ${paper} ${height}mm; margin: 0; }`;
            }).join('\n');
            document.head.append(style);
            requestAnimationFrame(() => requestAnimationFrame(() => window.print()));
        }
        window.kokiloThermalPrint = printReceipt;
        window.addEventListener('afterprint', () => { opened = false; });
        window.addEventListener('load', printReceipt, { once: true });
    })();
</script>
