<?php

/*
 * The ready sorts, the filters, and the figure columns of the lists.
 */
return [
    'period' => [
        'all' => 'الفترة: كل الوقت',
    ],
    'items' => [
        'sorts' => [
            'sold_quantity' => 'الأكثر مبيعاً',
            'sales_amount' => 'الأعلى مبيعات',
            'sales_profit' => 'الأكثر ربحاً',
            'sales_margin' => 'الأعلى هامش ربح',
            'stock_value' => 'الأعلى قيمة مخزون',
            'least_stock' => 'الأقل مخزون',
        ],
        'columns' => [
            'sold_quantity' => 'المباع',
            'sales_amount' => 'المبيعات',
            'sales_profit' => 'الربح',
            'stock_value' => 'قيمة المخزون',
        ],
        'dozens' => ':count درزن',
        'filters' => [
            'stock' => 'المخزون',
            'available' => 'متوفر',
            'low' => 'قليل (أقل من باكيتين)',
            'out' => 'نفد',
            'sales' => 'المبيعات',
            'unsold' => 'ما انباعت بالفترة',
        ],
    ],
    'customers' => [
        'sorts' => [
            'purchases_amount' => 'الأكثر شراءً',
            'purchases_profit' => 'الأكثر ربحاً',
            'debt' => 'الأعلى دين',
            'orders_count' => 'الأكثر أوردرات',
            'last_order_date' => 'آخر شراء',
        ],
        'columns' => [
            'purchases_amount' => 'المشتريات',
            'orders_count' => 'الأوردرات',
            'purchases_profit' => 'الربح',
            'last_order_date' => 'آخر شراء',
        ],
        'never' => 'ما اشترى',
        'filters' => [
            'debt' => 'الدين',
            'with_debt' => 'عليه دين',
            'without_debt' => 'ما عليه دين',
            'late' => 'الأقساط',
            'late_only' => 'متأخر بالقسط',
            'inactive' => 'آخر شراء',
            'days' => 'ما اشترى من :days يوم',
        ],
    ],
    'suppliers' => [
        'sorts' => [
            'purchases_amount' => 'الأكثر شراءً منه',
            'debt' => 'الأعلى باقي إله',
            'items_sales_amount' => 'الأكثر مبيعاً من مواده',
            'items_profit' => 'الأكثر ربحاً من مواده',
        ],
        'columns' => [
            'purchases_amount' => 'المشتريات',
            'debt' => 'الباقي إله',
            'items_sales_amount' => 'مبيعات مواده',
            'items_profit' => 'ربح مواده',
        ],
        'filters' => [
            'debt' => 'الباقي',
            'with_debt' => 'إله باقي',
            'without_debt' => 'مسدد',
        ],
    ],
    'orders' => [
        'sorts' => [
            'total_amount' => 'الأعلى مبلغ',
            'profit' => 'الأكثر ربحاً',
            'profit_margin_percentage' => 'الأعلى هامش ربح',
            'discount' => 'الأعلى خصم',
            'remaining' => 'الأعلى متبقي',
            'oldest' => 'الأقدم',
        ],
        'filters' => [
            'discount' => 'الخصم',
            'discounted' => 'بيه خصم',
            'payment' => 'المتبقي',
            'unpaid' => 'باقي عليه',
            'cashier' => 'الكاشير',
            'from' => 'من تاريخ',
            'until' => 'إلى تاريخ',
        ],
    ],
    'purchase_invoices' => [
        'filters' => [
            'debt' => 'الباقي',
            'with_debt' => 'عليها باقي',
            'without_debt' => 'مسددة',
        ],
    ],
    'payments' => [
        'filters' => [
            'held' => 'الفلوس',
            'held_only' => 'معلّقة على المستلم',
            'transferred' => 'محوّلة للمحاسب',
            'holder' => 'المستلم',
        ],
    ],
];
