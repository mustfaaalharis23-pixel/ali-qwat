<?php

return [
    'section' => 'Permissions',

    'abilities' => [
        'view' => 'View',
        'create' => 'Create',
        'update' => 'Edit',
        'delete' => 'Delete',
        'restore' => 'Restore',
        'transfer_cashier_money' => 'Transfer cashier money',
        'transfer_to_china' => 'Transfer to China',
        'edit_exchange_rate' => 'Edit the yuan exchange rate',
    ],

    'app' => [
        'group' => 'Sales application',
        'orders' => 'Orders screen',
        'checkout' => 'Selling (checkout)',
        'receiving' => 'Receiving goods (barcode scan)',
    ],

    'copy' => [
        'label' => 'Copy from user',
        'user' => 'User',
        'copied' => 'Permissions copied. Click Save to apply them.',
    ],
];
