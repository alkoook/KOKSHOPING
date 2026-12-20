<div class="admin-toast-stack" x-data="{ toasts: [], add(type, message) { if (!message) return; const key = type + ':' + message; if (window.__kokLastToast?.key === key && Date.now() - window.__kokLastToast.at < 1800) return; window.__kokLastToast = { key, at: Date.now() }; const id = Math.random().toString(36).slice(2); this.toasts.push({ id, type, message }); if (this.toasts.length > 5) this.toasts.shift(); setTimeout(() => this.close(id), 5500) }, close(id) { this.toasts = this.toasts.filter(toast => toast.id !== id) } }" x-on:kok:toast.window="add($event.detail.type || 'info', $event.detail.message)" x-on:kok-toast.window="add($event.detail.type || 'info', $event.detail.message)" x-init="@if(session('success'))add('success', @js(session('success')))@endif @if(session('warning'))add('warning', @js(session('warning')))@endif @if(session('error'))add('error', @js(session('error')))@endif" aria-live="polite" aria-relevant="additions">
    <template x-for="toast in toasts" :key="toast.id">
        <div class="admin-toast" x-bind:class="'is-' + toast.type" x-transition:enter="admin-toast-enter" x-transition:leave="admin-toast-leave" role="status">
            <div class="admin-toast-content"><strong x-text="({success:'تم بنجاح',error:'حدث خطأ',warning:'تنبيه',info:'إشعار'})[toast.type] || 'إشعار'"></strong><p x-text="toast.message"></p></div>
            <button type="button" x-on:click="close(toast.id)" aria-label="إغلاق الإشعار">×</button>
            <span class="admin-toast-progress" aria-hidden="true"></span>
        </div>
    </template>
</div>
