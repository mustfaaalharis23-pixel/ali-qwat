<?php

return [
    'title' => '损益报表',

    'picker' => [
        'label' => '月份',
        'last_month' => '上个月',
        'this_month' => '本月',
        'earlier_year' => '上一年',
        'later_year' => '下一年',
        'done' => '完成',
    ],

    'exclusions' => [
        'clear' => '全部恢复',
        'excluded' => '已排除',
        'after' => '排除后',
        'not_checked' => '未核对是否相符',
        'include' => '将 :name 计入合计',
    ],

    'sections' => [
        'revenue' => '收入',
        'expenses' => '费用',
        'summary' => '汇总',
        'customers' => '本月实际收到',
    ],

    'columns' => [
        'section' => '部分',
        'detail' => '项目',
        'note' => '详情',
        'amount' => '金额',
    ],

    'expenses' => [
        'label' => '费用',
        'grouped' => '按科目',
        'detailed' => '逐项列出',
    ],

    'rows' => [
        'invoice' => '单据',
        'sales_profit' => '销售利润',
        'total_revenue' => '收入合计',
        'total_expenses' => '费用合计',
        'net_profit' => '净利润',
        'received_net' => '实际收到现金的净额（其利润 − 费用）',
        'capital_movement' => '资本变动（进账 − 出账）',
        'value_at_start' => '期初公司价值',
        'computed_value' => '计算出的公司价值（期初 + 净利润 + 资本）',
        'value_at_end' => '期末实际公司价值',
        'matching' => '核对',
        'matched' => '✓ 相符',
        'not_matched' => '✗ 不相符',
        'difference' => '差额（实际 − 计算）',
    ],

    'value' => [
        'moment' => ':moment 结束时的公司价值',
        'stock' => '库存（按成本）',
        'unconfirmed_purchases' => '待确认的采购',
        'supplier_balance' => '欠供应商款',
        'accountant_box' => '会计钱箱',
        'yuan_box' => '人民币钱箱（按成本）',
        'cash_sales_box' => '现金销售钱箱',
        'postpaid_sales_box' => '赊账销售钱箱',
        'held_payments_box' => '待转还款',
        'total' => '公司价值',
    ],

    'totals' => [
        'sales' => '销售合计',
        'purchases' => '采购合计',
        'sales_profit' => '销售利润',
        'sales_margin' => '销售利润率（%）',
    ],

    'customers' => [
        'received' => [
            'label' => '实际收到的现金',
            'explanation' => '本月从客户收到的全部款项：现金销售，加上按还款日期计算的赊账还款（包括首付）。尚未还款的赊账销售不计入。',
            'example' => '现金销售 500$，一位客户偿还旧债 300$。实际收到 = 800$。',
        ],
        'received_profit' => [
            'label' => '收到现金中的利润',
            'explanation' => '本月收到的钱中的利润：现金销售的全部利润，加上每笔赊账还款在其所还订单利润中的份额（还款金额 × 订单利润 ÷ 订单总额）。未扣除费用。',
            'example' => '现金销售 500$，利润 100$。一位客户为总额 1,000$、利润 200$ 的赊账订单还款 300$，该还款含利润 60$。收到现金中的利润 = 160$。',
        ],
    ],

    'received_net' => [
        'explanation' => '本月实际收到的现金中的利润，减去本月费用。即收到的钱的净利润，而不是所有已售商品的净利润。',
        'example' => '收到现金中的利润 5,000$，本月费用 1,200$。实际收到现金的净额 = 3,800$。',
    ],
];
