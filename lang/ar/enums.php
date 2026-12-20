<?php

return [
    'AccountType' => ['asset' => 'أصل', 'liability' => 'التزام', 'equity' => 'حقوق ملكية', 'revenue' => 'إيراد', 'expense' => 'مصروف'],
    'NormalBalance' => ['debit' => 'مدين', 'credit' => 'دائن'],
    'AttributeType' => ['text' => 'نص', 'number' => 'رقم', 'boolean' => 'نعم أو لا', 'date' => 'تاريخ', 'select' => 'اختيار واحد', 'multi_select' => 'اختيارات متعددة'],
    'ControlAccountPurpose' => [
        'receivables' => 'ذمم العملاء', 'delivery_company_receivables' => 'ذمم شركات التوصيل',
        'payables' => 'ذمم الموردين', 'customer_advances' => 'دفعات العملاء المقدمة',
        'supplier_advances' => 'دفعات الموردين المقدمة', 'realized_fx_gain' => 'أرباح فروق الصرف المحققة',
        'realized_fx_loss' => 'خسائر فروق الصرف المحققة', 'third_party_funds' => 'أموال الأطراف الأخرى',
        'inventory_asset' => 'أصل المخزون', 'quarantined_inventory' => 'مخزون مرتجعات قيد الفحص',
        'goods_received_not_invoiced' => 'بضاعة مستلمة غير مفوترة', 'customer_refunds_payable' => 'مبالغ مستردة مستحقة للعملاء',
        'sales_tax_payable' => 'ضرائب مبيعات مستحقة', 'recoverable_purchase_tax' => 'ضرائب مشتريات قابلة للاسترداد',
    ],
    'DocumentStatus' => ['draft' => 'مسودة', 'posted' => 'مرحّلة', 'cancelled' => 'ملغاة'],
    'FeedbackType' => ['suggestion' => 'اقتراح', 'opinion' => 'رأي', 'complaint' => 'شكوى'],
    'FeedbackStatus' => ['new' => 'جديد', 'under_review' => 'قيد المراجعة', 'resolved' => 'تمت المعالجة', 'archived' => 'مؤرشف'],
    'FinancialAccountPurpose' => [
        'product_sales_revenue' => 'إيراد مبيعات المنتجات', 'shipping_revenue' => 'إيراد الشحن',
        'sales_returns_and_allowances' => 'مردودات ومسموحات المبيعات', 'cost_of_goods_sold' => 'تكلفة البضاعة المباعة',
        'operating_expenses' => 'المصروفات التشغيلية', 'purchase_related_expenses' => 'مصاريف الشراء المؤهلة للرسملة',
        'payment_processing_expenses' => 'رسوم معالجة الدفع', 'inventory_losses_and_adjustments' => 'خسائر وتسويات المخزون',
        'unrealized_fx_gain' => 'أرباح إعادة تقييم العملة غير المحققة', 'unrealized_fx_loss' => 'خسائر إعادة تقييم العملة غير المحققة',
    ],
    'OrderStatus' => [
        'pending' => 'قيد المراجعة', 'confirmed' => 'مؤكد', 'processing' => 'قيد التجهيز',
        'shipped' => 'خرج للتوصيل', 'delivered' => 'تم التسليم',
        'failed_delivery' => 'فشل التسليم — بانتظار استلام الشحنة وفحصها', 'cancelled' => 'ملغى',
        'returned' => 'مرتجع', 'refunded' => 'مسترد',
    ],
    'PartyStatus' => ['active' => 'نشط', 'inactive' => 'متوقف', 'blocked' => 'محظور'],
    'PaymentAttemptStatus' => [
        'pending_verification' => 'بانتظار التحقق', 'verified' => 'تم التحقق',
        'rejected' => 'مرفوض', 'failed' => 'فشل',
    ],
    'PaymentMethod' => [
        'cash' => 'نقداً', 'card' => 'بطاقة', 'bank_transfer' => 'تحويل مصرفي',
        'wallet' => 'محفظة إلكترونية', 'sham_cash' => 'شام كاش',
        'cash_on_delivery' => 'الدفع عند التسليم', 'credit' => 'آجل', 'other' => 'أخرى',
    ],
    'ProductStatus' => ['draft' => 'مسودة', 'scheduled' => 'مجدول', 'active' => 'نشط', 'archived' => 'مؤرشف'],
    'PaymentStatus' => [
        'unpaid' => 'غير مدفوع', 'pending_verification' => 'بانتظار التحقق',
        'partially_paid' => 'مدفوع جزئياً', 'paid' => 'مدفوع', 'completed' => 'مدفوع',
        'reversed' => 'معكوس', 'partially_refunded' => 'مسترد جزئياً',
        'refunded' => 'مسترد', 'failed' => 'فشل الدفع',
    ],
    'ProductType' => [
        'physical' => 'منتج مادي', 'digital' => 'منتج رقمي', 'service' => 'خدمة',
        'real_estate' => 'عقار', 'vehicle' => 'مركبة',
    ],
    'TreasuryAccountType' => [
        'cashbox' => 'صندوق نقدي', 'bank' => 'حساب مصرفي',
        'wallet' => 'محفظة إلكترونية', 'courier' => 'عهدة مندوب',
    ],
];
