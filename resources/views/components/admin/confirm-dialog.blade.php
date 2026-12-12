<div x-data="{ open: false, message: '', proceed: null, trigger: null, ask(event) { this.message = event.detail.message; this.proceed = event.detail.proceed; this.trigger = event.detail.trigger; this.open = true; this.$nextTick(() => this.$refs.confirmButton.focus()) }, close() { this.open = false; this.proceed = null; this.$nextTick(() => this.trigger?.focus()) }, accept() { const action = this.proceed; this.open = false; this.proceed = null; action?.() } }" x-on:kok:confirm.window="ask($event)" x-on:keydown.escape.window="if (open) close()" x-cloak x-show="open" class="admin-confirm-layer" role="presentation">
    <div class="admin-confirm-backdrop" x-on:click="close()"></div>
    <section class="admin-confirm-dialog" role="alertdialog" aria-modal="true" aria-labelledby="admin-confirm-title" aria-describedby="admin-confirm-message" x-trap.noscroll="open" x-transition.opacity.duration.180ms>
        <h2 id="admin-confirm-title">تأكيد الإجراء</h2>
        <p id="admin-confirm-message" x-text="message"></p>
        <div class="admin-confirm-actions">
            <button type="button" class="kok-btn kok-btn-secondary" x-on:click="close()">إلغاء</button>
            <button type="button" class="kok-btn kok-btn-primary" x-ref="confirmButton" x-on:click="accept()">تأكيد</button>
        </div>
    </section>
</div>
