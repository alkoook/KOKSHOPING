<?php

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

class OrderShippingManifestService
{
    /** @param array<string, mixed> $filters
     * @param  list<int>  $selectedIds
     */
    public function query(array $filters, array $selectedIds = []): Builder
    {
        $query = Order::query()
            ->when(filled($filters['search'] ?? null), fn (Builder $builder) => $builder->where(fn (Builder $search) => $search
                ->where('order_number', 'like', '%'.$filters['search'].'%')
                ->orWhere('customer_name', 'like', '%'.$filters['search'].'%')
                ->orWhere('customer_phone', 'like', '%'.$filters['search'].'%')))
            ->when(filled($filters['status'] ?? null), fn (Builder $builder) => $builder->where('status', $filters['status']))
            ->when(filled($filters['payment_status'] ?? null), fn (Builder $builder) => $builder->where('payment_status', $filters['payment_status']))
            ->when(filled($filters['order_source'] ?? null), fn (Builder $builder) => $builder->where('order_source', $filters['order_source']))
            ->when(filled($filters['area_id'] ?? null), fn (Builder $builder) => $builder->where('shipping_area_id', $filters['area_id']))
            ->when(filled($filters['shipping_method_id'] ?? null), fn (Builder $builder) => $builder->where('shipping_method_id', $filters['shipping_method_id']));

        foreach (['from' => '>=', 'to' => '<'] as $field => $operator) {
            if ($this->validDate($filters[$field] ?? null)) {
                $businessDate = CarbonImmutable::parse($filters[$field], config('app.business_timezone'))->startOfDay();
                $boundary = $field === 'to' ? $businessDate->addDay() : $businessDate;
                $query->where('created_at', $operator, $boundary->utc()->toDateTimeString());
            }
        }

        if ($selectedIds !== []) {
            $query->whereKey($selectedIds);
        }

        return $query;
    }

    public function amountToCollect(Order $order): string
    {
        if ($order->payment_method !== PaymentMethod::CashOnDelivery || $order->payment_status === PaymentStatus::Paid) {
            return '0.0000';
        }

        $invoice = $order->salesInvoice;
        $due = $invoice === null
            ? (string) $order->grand_total
            : bcsub((string) $invoice->grand_total, (string) $invoice->paid_total, 4);

        return bccomp($due, '0', 4) > 0 ? $due : '0.0000';
    }

    /** @param array<string, mixed> $filters
     * @param  list<int>  $selectedIds
     * @return array{count:int,totals:array<string,array{orders:string,collect:string}>}
     */
    public function summary(array $filters, array $selectedIds = []): array
    {
        $count = 0;
        $totals = [];
        foreach ($this->query($filters, $selectedIds)->with('salesInvoice')->lazyById(250) as $order) {
            $count++;
            $currency = $order->currency;
            $totals[$currency] ??= ['orders' => '0.0000', 'collect' => '0.0000'];
            $totals[$currency]['orders'] = bcadd($totals[$currency]['orders'], (string) $order->grand_total, 4);
            $totals[$currency]['collect'] = bcadd($totals[$currency]['collect'], $this->amountToCollect($order), 4);
        }

        return compact('count', 'totals');
    }

    /** @param array<string, mixed> $filters
     * @param  list<int>  $selectedIds
     * @return iterable<list<string>>
     */
    public function rows(array $filters, array $selectedIds = []): iterable
    {
        foreach ($this->query($filters, $selectedIds)->with(['items', 'salesInvoice', 'shippingArea'])->lazyById(250) as $order) {
            $normalizedPhone = app(PhoneNormalizer::class)->normalize((string) $order->customer_phone);
            $syrianPhone = preg_replace('/^\+9630?/', '', $normalizedPhone);
            yield [
                $order->order_number,
                $order->created_at->timezone(config('app.business_timezone'))->format('Y-m-d H:i'),
                $order->customer_name,
                '+963',
                (string) $syrianPhone,
                (string) ($order->shippingArea?->name ?? ''),
                (string) $order->shipping_address,
                '',
                '',
                $order->items->map(fn ($item): string => $item->fulfillmentLabel().' × '.$item->quantity)->implode('، '),
                (string) $order->notes,
                (string) $order->shipping_method_name,
                $order->payment_method?->label() ?? '',
                (string) $order->grand_total,
                $this->amountToCollect($order),
                $order->currency,
                $order->status->label(),
                $order->sourceLabel(),
            ];
        }
    }

    private function validDate(mixed $value): bool
    {
        if (! is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) !== 1) {
            return false;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }
}
