<?php

/*
 * The ready sorts, the filters, and the figure columns of the lists.
 */
return [
    'period' => [
        'all' => '期间：全部',
    ],
    'items' => [
        'sorts' => [
            'sold_quantity' => '销量最多',
            'sales_amount' => '销售额最高',
            'sales_profit' => '利润最高',
            'sales_margin' => '利润率最高',
            'stock_value' => '库存价值最高',
            'least_stock' => '库存最少',
        ],
        'columns' => [
            'sold_quantity' => '已售',
            'sales_amount' => '销售额',
            'sales_profit' => '利润',
            'stock_value' => '库存价值',
        ],
        'dozens' => ':count 打',
        'filters' => [
            'stock' => '库存',
            'available' => '有库存',
            'low' => '库存少（不足两包）',
            'out' => '缺货',
            'sales' => '销售',
            'unsold' => '期间内未售出',
        ],
    ],
    'customers' => [
        'sorts' => [
            'purchases_amount' => '购买最多',
            'purchases_profit' => '利润最高',
            'debt' => '欠款最多',
            'orders_count' => '订单最多',
            'last_order_date' => '最近购买',
        ],
        'columns' => [
            'purchases_amount' => '购买额',
            'orders_count' => '订单',
            'purchases_profit' => '利润',
            'last_order_date' => '最近购买',
        ],
        'never' => '从未购买',
        'filters' => [
            'debt' => '欠款',
            'with_debt' => '有欠款',
            'without_debt' => '无欠款',
            'late' => '每周付款',
            'late_only' => '每周付款逾期',
            'inactive' => '最近购买',
            'days' => ':days 天未购买',
        ],
    ],
    'suppliers' => [
        'sorts' => [
            'purchases_amount' => '采购最多',
            'debt' => '应付最多',
            'items_sales_amount' => '商品销售最多',
            'items_profit' => '商品利润最高',
        ],
        'columns' => [
            'purchases_amount' => '采购额',
            'debt' => '应付',
            'items_sales_amount' => '商品销售额',
            'items_profit' => '商品利润',
        ],
        'filters' => [
            'debt' => '应付',
            'with_debt' => '仍有应付',
            'without_debt' => '已付清',
        ],
    ],
    'orders' => [
        'sorts' => [
            'total_amount' => '金额最高',
            'profit' => '利润最高',
            'profit_margin_percentage' => '利润率最高',
            'discount' => '折扣最高',
            'remaining' => '欠款最多',
            'oldest' => '最早',
        ],
        'filters' => [
            'discount' => '折扣',
            'discounted' => '有折扣',
            'payment' => '剩余',
            'unpaid' => '仍有欠款',
            'cashier' => '收银员',
            'from' => '开始日期',
            'until' => '结束日期',
        ],
    ],
    'purchase_invoices' => [
        'filters' => [
            'debt' => '剩余',
            'with_debt' => '仍有应付',
            'without_debt' => '已付清',
        ],
    ],
    'payments' => [
        'filters' => [
            'held' => '资金',
            'held_only' => '在收款人处',
            'transferred' => '已转给会计',
            'holder' => '收款人',
        ],
    ],
];
