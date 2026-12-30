<?php

return [
    'title' => 'Profit and loss report',

    'picker' => [
        'label' => 'Month',
        'last_month' => 'Last month',
        'this_month' => 'This month',
        'earlier_year' => 'The year before',
        'later_year' => 'The year after',
        'done' => 'Done',
    ],

    'exclusions' => [
        'clear' => 'Put everything back',
        'excluded' => 'Left out',
        'after' => 'After exclusions',
        'not_checked' => 'Matching is not checked',
        'include' => 'Count :name in the totals',
    ],

    'sections' => [
        'revenue' => 'Revenue',
        'expenses' => 'Expenses',
        'summary' => 'Summary',
        'customers' => 'Really received this month',
    ],

    'columns' => [
        'section' => 'Section',
        'detail' => 'Line',
        'note' => 'Details',
        'amount' => 'Amount',
    ],

    'expenses' => [
        'label' => 'Expenses',
        'grouped' => 'By description',
        'detailed' => 'Line by line',
    ],

    'rows' => [
        'invoice' => 'Invoice',
        'sales_profit' => 'Profit of the sales',
        'total_revenue' => 'Total revenue',
        'total_expenses' => 'Total expenses',
        'net_profit' => 'Net profit',
        'received_net' => 'Net of the cash really received (its profit − expenses)',
        'capital_movement' => 'Capital movement (in − out)',
        'value_at_start' => 'Company value at the start of the period',
        'computed_value' => 'Computed company value (start + net profit + capital)',
        'value_at_end' => 'Real company value at the end of the period',
        'matching' => 'Matching',
        'matched' => '✓ Matches',
        'not_matched' => '✗ Does not match',
        'difference' => 'Difference (real − computed)',
    ],

    'value' => [
        'moment' => 'What the company was worth at the end of :moment',
        'stock' => 'Stock at cost',
        'unconfirmed_purchases' => 'Purchases waiting for a confirmation',
        'supplier_balance' => 'Owed to the suppliers',
        'accountant_box' => "Accountant's box",
        'yuan_box' => 'Yuan box (at cost)',
        'cash_sales_box' => 'Cash sales box',
        'postpaid_sales_box' => 'Postpaid sales box',
        'held_payments_box' => 'Held payments',
        'total' => 'Company value',
    ],

    'totals' => [
        'sales' => 'Total sales',
        'purchases' => 'Total purchases',
        'sales_profit' => 'Sales profit',
        'sales_margin' => 'Profit margin on sales (%)',
    ],

    'customers' => [
        'received' => [
            'label' => 'Cash really received',
            'explanation' => 'All the money that came in from the customers this month: the cash sales, and the postpaid payments by the date of the payment (down payments included). A postpaid sale that is not paid yet is not counted.',
            'example' => 'Cash sales of $500, and a customer pays $300 of an old debt. Really received = $800.',
        ],
        'received_profit' => [
            'label' => 'Profit in the cash received',
            'explanation' => 'The profit in the money that came in this month: all the profit of the cash sales, and from each postpaid payment its share of the profit of the order it paid (payment × order profit ÷ order total). The expenses are not taken off.',
            'example' => 'Cash sales of $500 with a $100 profit. A customer pays $300 of a postpaid order of $1,000 with a $200 profit, so the payment carries $60 of profit. Profit in the cash received = $160.',
        ],
    ],

    'received_net' => [
        'explanation' => 'The profit in the cash that really came in this month, minus the expenses of the month: the net profit of the money that came in, not of everything sold.',
        'example' => 'Profit in the cash received $5,000, and expenses of the month $1,200. Net of the cash really received = $3,800.',
    ],
];
