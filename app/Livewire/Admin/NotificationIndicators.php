<?php

namespace App\Livewire\Admin;

use App\Models\AdminNotification;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class NotificationIndicators extends Component
{
    public bool $soundEnabled = false;

    public function markRead(int $id): void
    {
        $notification = AdminNotification::query()->where('user_id', auth()->id())->findOrFail($id);
        $this->authorizeKind($notification->kind);
        $notification->update(['read_at' => now()]);

        if ($notification->route_name !== null && $notification->route_id !== null && auth()->user()->can($this->routePermission($notification->route_name))) {
            $this->redirectRoute($notification->route_name, [$notification->route_id], navigate: true);
        }
    }

    public function markAllRead(string $kind): void
    {
        $this->authorizeKind($kind);
        AdminNotification::query()->where('user_id', auth()->id())->where('kind', $kind)->whereNull('read_at')->update(['read_at' => now()]);
    }

    public function render(): View
    {
        abort_unless(auth()->check() && auth()->user()->is_active, 403);
        $kinds = auth()->user()->can('orders.view') ? ['general', 'order'] : ['general'];
        $notifications = AdminNotification::query()->where('user_id', auth()->id())->whereIn('kind', $kinds);

        return view('livewire.admin.notification-indicators', [
            'generalUnread' => (clone $notifications)->where('kind', 'general')->whereNull('read_at')->count(),
            'orderUnread' => in_array('order', $kinds, true) ? (clone $notifications)->where('kind', 'order')->whereNull('read_at')->count() : 0,
            'generalItems' => (clone $notifications)->where('kind', 'general')->latest()->limit(6)->get(),
            'orderItems' => in_array('order', $kinds, true) ? (clone $notifications)->where('kind', 'order')->latest()->limit(6)->get() : collect(),
        ]);
    }

    private function authorizeKind(string $kind): void
    {
        abort_unless(in_array($kind, ['general', 'order'], true) && auth()->user()->can($kind === 'order' ? 'orders.view' : 'dashboard.view'), 403);
    }

    private function routePermission(string $routeName): string
    {
        return match ($routeName) {
            'admin.orders.show' => 'orders.view',
            'admin.sales.show' => 'sales.view',
            'admin.purchases.show' => 'purchases.view',
            default => 'dashboard.view',
        };
    }
}
