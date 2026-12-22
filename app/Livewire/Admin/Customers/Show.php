<?php

namespace App\Livewire\Admin\Customers;

use App\Models\Customer;
use App\Models\OpenItem;
use App\Models\Order;
use App\Models\SalesInvoice;
use App\Models\SettlementPayment;
use App\Services\PartyAccountSummaryService;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Livewire\WithPagination;

class Show extends Component
{
    use WithPagination;

    public int $customerId;

    public string $addressLabel = '';

    public string $recipientName = '';

    public string $phone = '';

    public string $line1 = '';

    public string $line2 = '';

    public string $city = '';

    public string $region = '';

    public string $postalCode = '';

    public string $countryCode = 'SY';

    public function mount(Customer $customer): void
    {
        $this->customerId = $customer->id;
        $this->recipientName = $customer->name;
        $this->phone = $customer->phone ?? '';
    }

    public function addAddress(): void
    {
        abort_unless(auth()->user()->can('customers.manage'), 403);
        $validated = $this->validate([
            'addressLabel' => ['required', 'string', 'max:100'], 'recipientName' => ['required', 'string', 'min:2', 'max:255'],
            'phone' => ['nullable', 'string', 'max:40'], 'line1' => ['required', 'string', 'max:255'], 'line2' => ['nullable', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:100'], 'region' => ['nullable', 'string', 'max:100'], 'postalCode' => ['nullable', 'string', 'max:30'],
            'countryCode' => ['required', 'string', 'size:2'],
        ]);
        $customer = $this->customer();
        $customer->addresses()->create([
            'label' => $validated['addressLabel'], 'contact_name' => $validated['recipientName'], 'phone' => $validated['phone'] ?: null,
            'address_line' => collect([$validated['line1'], $validated['line2']])->filter()->join('، '), 'city' => $validated['city'],
            'area' => $validated['region'] ?: null, 'postal_code' => $validated['postalCode'] ?: null,
            'country' => strtoupper($validated['countryCode']), 'is_default' => ! $customer->addresses()->exists(),
        ]);
        $this->reset(['addressLabel', 'line1', 'line2', 'city', 'region', 'postalCode']);
        session()->flash('success', 'تمت إضافة عنوان العميل.');
        $this->dispatch('kok-toast', type: 'success', message: 'تمت إضافة عنوان العميل.');
    }

    public function render(): View
    {
        $customer = $this->customer()->load('addresses');
        $balances = app(PartyAccountSummaryService::class)->summarize($customer);
        $openItems = OpenItem::query()->where('party_type', $customer->getMorphClass())->where('party_id', $customer->id)
            ->whereNotIn('status', ['draft', 'cancelled'])->latest('recognized_on')->limit(15)->get();
        $settlements = SettlementPayment::query()->where('party_type', $customer->getMorphClass())->where('party_id', $customer->id)
            ->whereIn('status', ['posted', 'partially_applied', 'applied'])->latest('paid_on')->limit(15)->get();
        $invoices = SalesInvoice::query()->whereBelongsTo($customer)->with('warehouse:id,name')->latest('invoice_date')->paginate(10, pageName: 'invoicesPage');
        $orders = Order::query()->whereBelongsTo($customer)->withCount('items')->latest('id')->paginate(10, pageName: 'ordersPage');

        return view('livewire.admin.customers.show', compact('customer', 'balances', 'openItems', 'settlements', 'invoices', 'orders'))
            ->layout('layouts.app', ['title' => $customer->name]);
    }

    private function customer(): Customer
    {
        return Customer::query()->findOrFail($this->customerId);
    }
}
