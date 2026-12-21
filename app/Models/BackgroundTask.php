<?php

namespace App\Models;

use App\Services\ReportCenterService;
use Illuminate\Database\Eloquent\Model;

class BackgroundTask extends Model
{
    public const EXPORT_LAYOUT_VERSION = 'report-details-v2';

    protected $fillable = ['user_id', 'kind', 'format', 'status', 'request_hash', 'parameters', 'progress', 'attempts', 'file_path', 'error_message', 'finished_at'];

    protected function casts(): array
    {
        return ['parameters' => 'array', 'finished_at' => 'datetime'];
    }

    public function displayKind(): string
    {
        if (str_starts_with($this->kind, 'center:')) {
            return ReportCenterService::CATALOG[substr($this->kind, 7)][0] ?? 'تقرير غير معروف';
        }

        return match ($this->kind) {
            'sales' => 'فواتير المبيعات',
            'trial_balance' => 'ميزان المراجعة',
            'income_statement' => 'قائمة الدخل',
            'balance_sheet' => 'الميزانية العمومية',
            'cash_flow' => 'التدفقات النقدية',
            'aging' => 'أعمار الذمم',
            'delivery_manifest' => 'كشف دفعة التوصيل',
            'orders_manifest' => 'كشف شحن الطلبات',
            'shipping_company_import' => 'تصدير لشركة التوصيل',
            'merchant_customer_debts' => 'إلي من العملاء',
            'merchant_supplier_debts' => 'عليي للموردين',
            default => 'مهمة غير معروفة',
        };
    }
}
