<?php

namespace App\Livewire\Courier;

use App\Enums\PaymentMethod;
use App\Models\BackgroundTask;
use App\Models\Courier as CourierModel;
use App\Models\DeliveryAssignment;
use App\Models\SalesInvoice;
use App\Services\DeliveryOperationsService;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Throwable;

class Index extends Component
{
    use WithFileUploads;
    use WithPagination;

    public string $search = '';

    public string $outcome = '';

    public string $amount = '';

    public string $denomination = 'new';

    public bool $requiresCollection = false;

    public bool $requiresSypDenomination = false;

    public string $notes = '';

    public string $rescheduledFor = '';

    public $proof = null;

    public ?int $assignmentId = null;

    public function select(int $assignmentId): void
    {
        $courier = CourierModel::query()->where('user_id', auth()->id())->firstOrFail();
        $assignment = $courier->assignments()->with('order')->whereKey($assignmentId)->findOrFail($assignmentId);
        abort_unless($assignment->status === 'dispatched', 403);
        $this->assignmentId = $assignment->id;
        $this->requiresCollection = $assignment->order->payment_method === PaymentMethod::CashOnDelivery;
        $this->requiresSypDenomination = $this->requiresCollection && $assignment->order->currency === 'SYP';
        $this->reset('outcome', 'amount', 'notes', 'rescheduledFor', 'proof');
        $this->denomination = 'new';
    }

    public function submit(DeliveryOperationsService $operations): void
    {
        abort_unless(auth()->user()->can('delivery.report'), 403);
        $data = $this->validate([
            'assignmentId' => ['required', 'integer', 'exists:delivery_assignments,id'],
            'outcome' => ['required', 'in:delivered,customer_unavailable,customer_refused,incorrect_address,rescheduled,returned_to_store,other'],
            'amount' => ['nullable', 'numeric', 'min:0', 'decimal:0,4'],
            'denomination' => ['nullable', 'in:new,old'],
            'notes' => ['required', 'string', 'min:4', 'max:1000'],
            'rescheduledFor' => ['nullable', 'required_if:outcome,rescheduled', 'date'],
            'proof' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:5120'],
        ]);
        $assignment = DeliveryAssignment::query()->findOrFail($data['assignmentId']);
        $storedPath = null;
        try {
            DB::transaction(function () use ($operations, $assignment, $data, &$storedPath): void {
                if ($this->proof !== null) {
                    $storedPath = $this->proof->store('private/delivery-proofs', 'local');
                    if ($storedPath === false) {
                        throw new DomainException('تعذّر حفظ إثبات التوصيل.');
                    }
                }
                $operations->report($assignment, auth()->user(), $data['outcome'], null, null, $data['notes'], $data['rescheduledFor'] ?: null, $storedPath);
            });
            $this->reset('assignmentId', 'outcome', 'amount', 'notes', 'rescheduledFor', 'proof', 'requiresCollection', 'requiresSypDenomination');
            $this->dispatch('kok-toast', type: 'success', message: 'تم إرسال النتيجة للمراجعة الإدارية.');
        } catch (DomainException $exception) {
            if ($storedPath !== null) {
                Storage::disk('local')->delete($storedPath);
            }
            $this->addError('delivery', UserFacingMessage::fromException($exception));
        } catch (Throwable $exception) {
            if ($storedPath !== null) {
                Storage::disk('local')->delete($storedPath);
            }
            throw $exception;
        }
    }

    public function render(): View
    {
        abort_unless(auth()->user()?->can('delivery.view'), 403);

        $courier = CourierModel::query()->where('user_id', auth()->id())->firstOrFail();
        $day = now(config('app.business_timezone'));
        $start = $day->copy()->startOfDay()->utc()->toDateTimeString();
        $end = $day->copy()->addDay()->startOfDay()->utc()->toDateTimeString();
        $deliveredToday = $courier->assignments()->where('status', 'confirmed')->where('confirmed_at', '>=', $start)->where('confirmed_at', '<', $end)->count();
        $collectionsToday = DB::table('delivery_assignments as assignments')
            ->join('sales_invoices as invoices', 'invoices.order_id', '=', 'assignments.order_id')
            ->join('payments', function ($join): void {
                $join->on('payments.payable_id', '=', 'invoices.id')->where('payments.payable_type', '=', (new SalesInvoice)->getMorphClass());
            })
            ->join('settlement_payments as settlements', 'settlements.id', '=', 'payments.settlement_payment_id')
            ->where('assignments.courier_id', $courier->id)->where('assignments.status', 'confirmed')
            ->where('assignments.confirmed_at', '>=', $start)->where('assignments.confirmed_at', '<', $end)
            ->where('payments.method', 'cash_on_delivery')
            ->selectRaw('settlements.currency_code, SUM(settlements.normalized_amount) total')
            ->groupBy('settlements.currency_code')->pluck('total', 'currency_code');
        $assignments = $courier->assignments()->with(['batch', 'order:id,order_number,customer_name,customer_phone,shipping_address,shipping_area,grand_total,currency,payment_method,status,notes'])
            ->when($this->search !== '', fn ($query) => $query->whereHas('order', fn ($query) => $query->where('order_number', 'like', '%'.$this->search.'%')->orWhere('customer_name', 'like', '%'.$this->search.'%')))
            ->latest('id')->paginate(20);

        return view('livewire.courier.index', [
            'courier' => $courier, 'assignments' => $assignments,
            'deliveredToday' => $deliveredToday, 'collectionsToday' => $collectionsToday,
            'manifestTasks' => BackgroundTask::query()->where('user_id', auth()->id())->where('kind', 'delivery_manifest')->latest('id')->limit(10)->get(),
        ])
            ->layout('layouts.courier', ['title' => 'بوابة المندوب']);
    }
}
