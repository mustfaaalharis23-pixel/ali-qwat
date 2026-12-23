<?php

/*
 * The ready sorts, the filters, and the figure columns of the lists.
 */
return [
    'period' => [
        'all' => 'Period: all time',
    ],
    'items' => [
        'sorts' => [
            'sold_quantity' => 'Most sold',
            'sales_amount' => 'Highest sales',
            'sales_profit' => 'Most profitable',
            'sales_margin' => 'Highest margin',
            'stock_value' => 'Highest stock value',
            'least_stock' => 'Least stock',
        ],
        'columns' => [
            'sold_quantity' => 'Sold',
            'sales_amount' => 'Sales',
            'sales_profit' => 'Profit',
            'stock_value' => 'Stock value',
        ],
        'dozens' => ':count dozens',
        'filters' => [
            'stock' => 'Stock',
            'available' => 'In stock',
            'low' => 'Low (under two packets)',
            'out' => 'Out of stock',
            'sales' => 'Sales',
            'unsold' => 'Not sold in the period',
        ],
    ],
    'customers' => [
        'sorts' => [
            'purchases_amount' => 'Bought the most',
            'purchases_profit' => 'Most profitable',
            'debt' => 'Highest debt',
            'orders_count' => 'Most orders',
            'last_order_date' => 'Last purchase',
        ],
        'columns' => [
            'purchases_amount' => 'Purchases',
            'orders_count' => 'Orders',
            'purchases_profit' => 'Profit',
            'last_order_date' => 'Last purchase',
        ],
        'never' => 'Never bought',
        'filters' => [
            'debt' => 'Debt',
            'with_debt' => 'Owes',
            'without_debt' => 'Owes nothing',
            'late' => 'Weekly payments',
            'late_only' => 'Late on weekly payments',
            'inactive' => 'Last purchase',
            'days' => 'Not bought for :days days',
        ],
    ],
    'suppliers' => [
        'sorts' => [
            'purchases_amount' => 'Bought the most from',
            'debt' => 'Most owed to',
            'items_sales_amount' => 'Items sold the most',
            'items_profit' => 'Items earned the most',
        ],
        'columns' => [
            'purchases_amount' => 'Purchases',
            'debt' => 'Owed',
            'items_sales_amount' => 'Items sales',
            'items_profit' => 'Items profit',
        ],
        'filters' => [
            'debt' => 'Owed',
            'with_debt' => 'Still owed',
            'without_debt' => 'Paid',
        ],
    ],
    'orders' => [
        'sorts' => [
            'total_amount' => 'Highest amount',
            'profit' => 'Most profitable',
            'profit_margin_percentage' => 'Highest margin',
            'discount' => 'Highest discount',
            'remaining' => 'Most owed',
            'oldest' => 'Oldest',
        ],
        'filters' => [
            'discount' => 'Discount',
            'discounted' => 'With a discount',
            'payment' => 'Remaining',
            'unpaid' => 'Still owed',
            'cashier' => 'Cashier',
            'from' => 'From date',
            'until' => 'To date',
        ],
    ],
    'purchase_invoices' => [
        'filters' => [
            'debt' => 'Remaining',
            'with_debt' => 'Still owed',
            'without_debt' => 'Paid',
        ],
    ],
    'payments' => [
        'filters' => [
            'held' => 'Money',
            'held_only' => 'Held on the receiver',
            'transferred' => 'Transferred to the accountant',
            'holder' => 'Receiver',
        ],
    ],
];
