<?php

namespace App\Livewire\Admin\Orders;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Services\OrderService;
use DomainException;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    public string $search = '';

    public string $status = '';

    public function changeStatus(int $orderId, string $status, OrderService $service): void
    {
        abort_unless(auth()->user()->can('orders.update'), 403);
        try {
            $service->transition(Order::query()->findOrFail($orderId), OrderStatus::from($status), auth()->user());
            session()->flash('success', 'تم تحديث حالة الطلب.');
            $this->dispatch('kok-toast', type: 'success', message: 'تم تحديث حالة الطلب.');
        } catch (DomainException $exception) {
            $this->addError('orderStatus', $exception->getMessage());
            $this->dispatch('kok-toast', type: 'error', message: $exception->getMessage());
        }
    }

    public function render(): View
    {
        $orders = Order::query()->with('customer:id,name')->withCount('items')
            ->when($this->search !== '', fn ($query) => $query->where(fn ($query) => $query->where('order_number', 'like', '%'.$this->search.'%')->orWhere('customer_name', 'like', '%'.$this->search.'%')->orWhere('customer_phone', 'like', '%'.$this->search.'%')))
            ->when($this->status !== '', fn ($query) => $query->where('status', $this->status))
            ->latest('id')->paginate(20);

        return view('livewire.admin.orders.index', ['orders' => $orders, 'statuses' => OrderStatus::cases()])->layout('layouts.app', ['title' => 'الطلبات']);
    }
}
