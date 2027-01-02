<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use App\Services\DeliveredOrderReconciliationService;
use App\Services\UserFacingMessage;
use DomainException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

#[Signature('orders:reconcile-delivered {--dry-run} {--apply} {--confirm-collections} {--batch=} {--actor=} {--evidence=} {--order=*} {--limit=500} {--output=}')]
#[Description('مراجعة الطلبات المسلّمة دون تعديل افتراضي؛ التطبيق يتطلب إثباتات تحصيل وموافقة دفعة صريحة')]
class ReconcileDeliveredOrders extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(DeliveredOrderReconciliationService $reconciliation): int
    {
        if (! in_array(config('kokshoping.installation'), ['branch1', 'branch2'], true)) {
            $this->error('التسوية متاحة في تثبيت الفرع فقط.');

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 500]]);
        $batch = (string) $this->option('batch');
        if ($limit === false || ($apply && ($this->option('dry-run') || ! $this->option('confirm-collections') || ! Str::isUuid($batch)))) {
            $this->error('حدد حداً بين 1 و500. التطبيق يحتاج معرّف دفعة وموافقة صريحة على إثباتات التحصيل، ولا يجتمع مع المعاينة.');

            return self::FAILURE;
        }
        $evidence = [];
        $actor = null;
        if ($apply) {
            $actor = User::query()->find($this->option('actor'));
            $path = (string) $this->option('evidence');
            $privateRoot = realpath(storage_path('app/private/reconciliation'));
            $resolved = realpath($path);
            if ($actor === null || ! $actor->can('orders.reconcile') || $privateRoot === false || $resolved === false
                || ! str_starts_with(str_replace('\\', '/', $resolved), str_replace('\\', '/', $privateRoot).'/')
                || ! is_file($resolved) || filesize($resolved) > 5 * 1024 * 1024) {
                $this->error('حدد مسؤولاً مفوضاً وملف إثباتات خاصاً داخل مجلد التسويات الخاص بالفرع.');

                return self::FAILURE;
            }
            try {
                $rows = json_decode(file_get_contents($resolved), true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($rows) || ! array_is_list($rows) || count($rows) < 1 || count($rows) > $limit) {
                    throw new DomainException('ملف الإثباتات يجب أن يحتوي قائمة محدودة غير فارغة من الطلبات.');
                }
                foreach ($rows as $row) {
                    if (! is_array($row) || ! isset($row['order_id']) || ! is_int($row['order_id']) || isset($evidence[$row['order_id']])) {
                        throw new DomainException('يوجد رقم طلب مفقود أو مكرر في الإثباتات.');
                    }
                    $evidence[$row['order_id']] = $row;
                }
            } catch (\JsonException|DomainException $exception) {
                $this->error('تعذر قراءة ملف الإثباتات؛ راجع بنية القائمة وأرقام الطلبات.');

                return self::FAILURE;
            }
        }
        $output = (string) $this->option('output');
        if ($output !== '' && ! preg_match('/^reconciliation\/[a-zA-Z0-9_-]+\.json$/', $output)) {
            $this->error('اختر اسم تقرير خاص داخل مجلد التسويات دون مسارات خارجية.');

            return self::FAILURE;
        }
        if ($output !== '' && Storage::disk('local')->exists($output)) {
            $this->error('ملف التقرير موجود مسبقاً؛ اختر اسماً جديداً للحفاظ على الأدلة.');

            return self::FAILURE;
        }
        $ids = $apply ? array_keys($evidence) : $this->option('order');
        if (array_filter($ids, fn ($id): bool => filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false)) {
            $this->error('رقم الطلب غير صالح.');

            return self::FAILURE;
        }
        $orders = Order::query()->where('status', OrderStatus::Delivered)->when($ids !== [], fn ($query) => $query->whereKey($ids))->orderBy('id')->limit($limit)->get();
        if ($apply && $orders->count() !== count($evidence)) {
            $this->error('بعض الطلبات غير موجودة أو ليست مسلّمة؛ لم يطبق شيء.');

            return self::FAILURE;
        }
        $reports = [];
        $summary = [];
        $failed = 0;
        foreach ($orders as $order) {
            try {
                $report = $apply ? $reconciliation->apply($order, $evidence[$order->id], $actor, $batch) : $reconciliation->inspect($order);
                $reports[] = $report;
                if (! $apply && $report['outstanding_normalized'] !== null) {
                    $summary[$order->currency] = bcadd($summary[$order->currency] ?? '0.0000', $report['outstanding_normalized'], 4);
                }
                $this->line($order->order_number.' | '.($apply ? ($report['result'] === 'already_processed' ? 'عولج سابقاً — دون تكرار' : 'تمت التسوية')
                    : implode(',', $report['categories']).' | '.($report['outstanding_normalized'] ?? 'رصيد غير متحقق').' '.$order->currency.' | '.$report['proposed_operation']));
            } catch (DomainException|ValidationException $exception) {
                $failed++;
                $reason = $exception instanceof ValidationException ? 'بيانات الإثبات غير مكتملة أو غير صحيحة؛ راجع العملة والمبلغ والتاريخ والمرجع.' : UserFacingMessage::fromException($exception);
                $reports[] = ['order_id' => $order->id, 'result' => 'requires_review', 'reason' => $reason];
                $this->error($order->order_number.': '.$reason);
            } catch (\Throwable $exception) {
                report($exception);
                $failed++;
                $reports[] = ['order_id' => $order->id, 'result' => 'failed', 'reason' => 'تعذر إكمال المراجعة؛ لم تعتمد عملية هذا الطلب.'];
                $this->error($order->order_number.': تعذر إكمال المراجعة؛ راجع السجل الآمن.');
            }
        }
        if ($output !== '') {
            Storage::disk('local')->put($output, json_encode(['apply' => $apply, 'batch' => $batch, 'reports' => $reports, 'outstanding_by_currency' => $summary], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        }
        foreach ($summary as $currency => $amount) {
            $this->line('إجمالي المتبقي المتحقق: '.$amount.' '.$currency);
        }
        $this->info(($apply ? 'انتهت دفعة المراجعة' : 'معاينة دون تعديل').': '.$orders->count().' طلب، '.$failed.' يحتاج مراجعة.');

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
