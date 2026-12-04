<div class="admin-indicators" data-order-count="{{ $orderUnread }}" wire:poll.15s.visible x-data="{ open: null, previousOrders: @js($orderUnread), sound: localStorage.getItem('kok-admin-sound') === '1', onCount(count) { window.dispatchEvent(new CustomEvent('kok:order-count', { detail: { count } })); if (count > this.previousOrders) { window.dispatchEvent(new CustomEvent('kok:toast', { detail: { type: 'info', message: 'وصل طلب جديد إلى المتجر.' } })); if (this.sound) { const audio = new AudioContext(); const tone = audio.createOscillator(); const volume = audio.createGain(); tone.connect(volume); volume.connect(audio.destination); tone.frequency.value = 740; volume.gain.value = .045; tone.start(); tone.stop(audio.currentTime + .12) } } this.previousOrders = count } }" x-init="onCount(Number($el.dataset.orderCount)); new MutationObserver(() => onCount(Number($el.dataset.orderCount))).observe($el, { attributes: true, attributeFilter: ['data-order-count'] })" x-on:click.outside="open = null">
    @foreach(['general' => ['title' => 'الإشعارات', 'count' => $generalUnread, 'items' => $generalItems, 'icon' => 'bell'], 'order' => ['title' => 'الطلبات الجديدة', 'count' => $orderUnread, 'items' => $orderItems, 'icon' => 'orders']] as $kind => $group)
        @if($kind !== 'order' || auth()->user()->can('orders.view'))
            <div class="admin-indicator-wrap">
                <button type="button" class="admin-icon-button admin-indicator-trigger" x-on:click="open = open === '{{ $kind }}' ? null : '{{ $kind }}'" x-bind:aria-expanded="open === '{{ $kind }}'" aria-label="{{ $group['title'] }}: {{ $group['count'] }} غير مقروءة">
                    <x-admin.icon :name="$group['icon']" />
                    @if($group['count'] > 0)<span class="admin-indicator-count {{ $kind === 'order' ? 'is-pulsing' : '' }}">{{ $group['count'] > 99 ? '99+' : $group['count'] }}</span>@endif
                </button>
                <div x-cloak x-show="open === '{{ $kind }}'" x-transition.opacity class="admin-notification-popover" role="region" aria-label="{{ $group['title'] }}">
                    <header><strong>{{ $group['title'] }}</strong><button type="button" wire:click="markAllRead('{{ $kind }}')" @disabled($group['count'] === 0)>تحديد الكل كمقروء</button></header>
                    @forelse($group['items'] as $item)
                        <button type="button" wire:click="markRead({{ $item->id }})" @class(['admin-notification-item', 'is-unread' => $item->read_at === null])>
                            <strong>{{ $item->title }}</strong><span>{{ $item->message }}</span><small>{{ $item->created_at->diffForHumans() }}</small>
                        </button>
                    @empty
                        <p class="admin-notification-empty">لا توجد إشعارات حالياً.</p>
                    @endforelse
                    @if($kind === 'order')<label class="admin-sound-setting"><input type="checkbox" x-model="sound" x-on:change="localStorage.setItem('kok-admin-sound', sound ? '1' : '0')"> تشغيل صوت الطلبات الجديدة</label>@endif
                </div>
            </div>
        @endif
    @endforeach
</div>
