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
            const height = Math.max(...sheets.map(sheet => sheet.scrollHeight * 25.4 / 96), 30);
            const paper = getComputedStyle(document.documentElement).getPropertyValue('--thermal-paper').trim();
            const style = document.createElement('style');
            style.textContent = `@page { size: ${paper} ${Math.ceil(height + 1)}mm; margin: 0; }`;
            document.head.append(style);
            requestAnimationFrame(() => requestAnimationFrame(() => window.print()));
        }
        window.kokiloThermalPrint = printReceipt;
        window.addEventListener('afterprint', () => { opened = false; });
        window.addEventListener('load', printReceipt, { once: true });
    })();
</script>
