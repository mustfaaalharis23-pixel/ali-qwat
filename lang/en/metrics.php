<?php

return [
    'range' => 'Range',

    'info' => [
        'open' => 'About this card',
        'explanation' => 'Explanation',
        'example' => 'Example',
    ],

    'currencies' => [
        'IQD' => 'IQD',
        'USD' => '$',
        'CNY' => '¥',
    ],

    'cashier_money_transfer' => [
        'cashier' => 'Cashier',
        'choose_cashier' => 'Choose a cashier',
        'transfer' => 'Transfer',
        'confirm_heading' => 'Confirm the transfer',
        'confirm_description' => 'All the dinars on them move to the accountant\'s box in dollars, at the rate you typed.',
        'confirm_description_both' => 'Everything on them moves to the accountant\'s box: the dinars in dollars at the rate you typed, and the payments\' dollars as they are.',
        'confirm_description_payments' => 'The payments\' dollars on them move to the accountant\'s box as they are.',
        'description' => 'Description',
        'amount' => 'Dinars on the cashier',
        'transferred' => ':dinars were transferred from :cashier to the accountant\'s box as :dollars.',
        'failed' => 'The transfer was not made',
        'dollars' => 'Dollars received',
        'dollars_hint' => 'The dollars the dinars were changed into',
        'sold_for' => 'Worth on the sale day',
        'rate' => 'Exchange rate',
        'difference' => 'Exchange difference',
        'exchanged_at' => 'Changed at',
        'rate_hint' => 'Thousands of dinars for 100 dollars',
        'rate_unit' => 'thousand IQD',
        'rate_out_of_market' => 'The rate must be between 100 and 300',
        'to_accountant' => 'To the accountant',
        'nothing_on' => 'Holds no money.',
        'held_dollars' => 'Payments dollars',
        'payments_line' => 'Payments (:count)',
        'down_payments_line' => 'Down payments (:count)',
        'dollars_as_they_are' => 'The dollars move as they are, with no exchange',
        'dinars_in_dollars' => 'Dinars in dollars',
        'holder' => 'Who holds the money',
        'transferred_payments' => ':payments were transferred from :cashier to the accountant\'s box.',
        'transferred_both' => ':dinars and :payments of payments were transferred from :cashier to the accountant\'s box as :dollars.',
    ],

    'yuan_box' => [
        'cost' => 'Cost :amount',
        'rate' => 'Average 1 $ = :rate ¥',
        'empty' => 'The box is empty',
        'transfer' => 'Transfer to China',
        'dollars' => 'Dollars sent',
        'yuan' => 'Yuan received',
        'notes' => 'Notes',
        'dollars_hint' => 'Everything that left the accountant\'s box, with the transfer fee',
        'yuan_hint' => 'What the box holder in China received after the exchange',
        'rate_preview' => 'Rate: 1 $ = :rate ¥',
        'rate_out_of_market' => 'The rate :rate does not make sense (between :min and :max). Check the amounts.',
        'description' => 'The accountant\'s box goes down by the dollars, and the yuan box goes up by the yuan received.',
        'save' => 'Transfer',
        'transferred' => ':dollars were sent and became :yuan in the yuan box.',
        'available' => 'In the yuan box: :amount',
    ],

    'sources' => [
        'open' => 'Where does it come from?',
        'sides' => [
            'input' => 'Came into the box',
            'output' => 'Went out of the box',
        ],
        'invoices' => 'Invoices',
        'result' => 'In − Out',
        'remaining' => 'Left in the box',
        'empty' => 'Nothing came in or went out.',
        'no_invoices' => 'No invoices.',
        'back' => 'Back',
        'open_details' => 'Click any part to see its details',
        'open_invoice' => 'Open the invoice',
        'summary' => [
            'input' => ':amount came into the box, the largest part from ":name" (:share).',
            'output' => ':amount went out of it, the largest part on ":name" (:share).',
            'total' => 'So the box holds :amount now.',
        ],
        'transfers' => 'Transfers',
        'payoffs' => 'Payments',
        'payoffs_report' => 'Payment details',
        'yuan_summary' => [
            'input' => ':amount came into the yuan box from the transfers to China (:count of them).',
            'output' => ':amount went out of it to pay the suppliers, most of it to ":name" (:share).',
        ],
        'accountant_balance_note' => 'Supplier invoice payments do not come out of here; they come out of the yuan box, because their dollars left with the "transfer to China". Deleted invoices are not counted.',
    ],

    'cards' => [
        'yuan_box' => 'Yuan box',
        'stock_value' => 'Stock value',
        'cashier_money_transfer' => 'Cashier money transfer',
        'cash_sales_box' => 'Cash sales box',
        'postpaid_sales_box' => 'Postpaid sales box',
        'held_payments_box' => 'Held payments',
        'accountant_balance' => 'Accountant\'s box',
        'general_expenses' => 'General expenses',
        'purchase_expenses' => 'Purchase expenses',
        'revenues' => 'Revenues',
        'invoice_count' => 'Invoice count',
        'total_debt' => 'Total debt',
        'item_count' => 'Total items',
        'active_item_count' => 'Active items',
        'inactive_item_count' => 'Inactive items',
        'item_without_supplier_count' => 'Items without a supplier',
    ],

    'cards_info' => [
        'yuan_box' => [
            'explanation' => 'The yuan held in China for paying the suppliers. Yuan come in with every "transfer to China": dollars leave the accountant\'s box and are changed into yuan. Every payoff of a purchase invoice comes out of it, the initial payment included. The box knows what its yuan cost in dollars, at the average of everything in it. At every payoff the system compares what the debt is worth at the invoice\'s exchange rate with what the yuan paid cost, and the difference is saved as an "exchange difference" in the profit and loss: a gain when the yuan were bought cheaper than the invoice\'s rate, a loss when dearer. A payoff above what the box holds is refused.',
            'example' => 'You sent 1,000 $ and they became 7,100 yuan. You paid 7,000 yuan on an invoice whose rate is 7: the debt is worth 1,000 $ and the yuan cost 985.92 $, so an exchange gain of 14.08 $ is saved, and 100 yuan stay in the box.',
        ],
        'stock_value' => [
            'explanation' => 'What the stock is worth right now: for every active item that still has a quantity, its available dozens times what one dozen of it last cost, all added up. An item that ran out adds nothing, and an inactive or deleted item is not counted. A quantity that was bought and did not arrive yet is not counted either, because it is not in the stock. It is the value now, so it has no range.',
            'example' => 'Two items have stock: 108 dozens at a cost of 12 a dozen and 45 dozens at 13. The stock value = 1,296 + 585 = 1,881 $.',
        ],
        'cash_sales_box' => [
            'explanation' => 'The money in the cash sales box now that is not transferred to the accountant\'s box yet: all the cash sales from the orders of every cashier, minus everything transferred from the cash. An order counts with its final amount after any discount. Deleted orders and invoices are not counted. It is the balance as of today, so it has no range.',
            'example' => 'Cashier A sold 800 $ in cash and cashier B sold 500 $, and 900 $ of cash was transferred. Cash sales box = 1,300 − 900 = 400 $.',
        ],
        'postpaid_sales_box' => [
            'explanation' => 'What the customers still owe of the postpaid sales: all the postpaid sales from the orders, minus everything transferred from the postpaid and the payments still held on the ones who took them, so it always equals the customers\' debts. An order counts with its final amount after any discount. Deleted orders and invoices are not counted. It is the balance as of today, so it has no range.',
            'example' => 'Postpaid orders were sold for 1,200 $, 700 $ of postpaid was transferred, and a customer paid 100 $ still held on the cashier. Postpaid sales box = 1,200 − 700 − 100 = 400 $.',
        ],
        'held_payments_box' => [
            'explanation' => 'The money the customers paid (payments and down payments) that is still with the one who took it and not transferred to the accountant\'s box yet. Every payment is held on the user who recorded it, and leaves here when it is transferred from the cashier money transfer card. Payments recorded before this way are not counted, since they already reached the accountant, and neither are deleted payments. It is the balance as of today, so it has no range.',
            'example' => 'Cashier A recorded a 400 $ payment and a 300 $ down payment, and cashier B transferred their 200 $ payment. Held payments = 400 + 300 = 700 $.',
        ],
        'cashier_money_transfer' => [
            'explanation' => 'The list shows every cashier, and anyone else who holds dinars from a cash sale or dollars of a payment, with the dinars on them that were not transferred yet: their cash sales, each order at its own exchange rate, minus everything transferred from them. Choose a cashier and type the rate the dinars were changed at; the system works out the dollars that reach the accountant and the exchange difference before the transfer. The transfer moves all the dinars; part of them cannot be moved. It creates an input invoice with a cash transfer line of what the sales were worth on the sale day and, when there is one, an exchange difference line of the difference (negative for a loss), so nothing is left on the cashier and the accountant\'s box grows by the dollars received. The dollars held on each of them, of the payments and down payments they took, show too and move in the same transfer as they are, with no exchange, on a postpaid transfer line; someone holding only dollars is transferred without typing a rate. Deleted orders, invoices, and payments are not counted.',
            'example' => 'Cashier A sold 100 $ in cash at 170, so they hold 170,000 dinars. They were changed into 103.03 $: a transfer line of 100 $ and an exchange difference line of 3.03 $, and the accountant\'s box grows by 103.03 $.',
        ],
        'accountant_balance' => [
            'explanation' => 'The amount in the accountant\'s box now: everything paid on revenues (Input invoices) minus the general expenses (Output invoices) and what was sent to China. Supplier payoffs are not taken from here but from the yuan box, because their dollars left with the transfer to China. Deleted invoices are not counted. A negative number means more went out than came in.',
            'example' => '1,000 $ came in, and 300 $ of expenses and 400 $ sent to China went out. The box = 1,000 − 300 − 400 = 300 $.',
        ],
        'general_expenses' => [
            'explanation' => 'The total money paid on the Output general invoices dated in the chosen range, without the purchase invoices. A general invoice is always fully paid, so it counts with its full amount. Purchase invoices are not here; they show in the purchase expenses. Deleted invoices are not counted.',
            'example' => 'This month there is an electricity invoice of 150 $ and a rent invoice of 300 $. General expenses = 150 + 300 = 450 $.',
        ],
        'purchase_expenses' => [
            'explanation' => 'The total money paid to the suppliers on the purchase invoices dated in the chosen range. Only what has been paid counts, not the full invoice amount; what is still owed shows in the total debt. A payment counts on the date of its invoice. Deleted invoices are not counted.',
            'example' => 'This month there is a purchase invoice of 1,000,000 ¥ with 400,000 ¥ paid. Purchase expenses = 400,000 ¥, and the remaining 600,000 ¥ is in the total debt.',
        ],
        'revenues' => [
            'explanation' => 'The total money that came in on the Input invoices dated in the chosen range. An Input invoice is always fully paid, so it counts with its full amount. Deleted invoices are not counted.',
            'example' => 'This month there are two Input invoices: 700 $ and 300 $. Revenues = 700 + 300 = 1,000 $.',
        ],
        'invoice_count' => [
            'explanation' => 'How many invoices are dated in the chosen range, of every kind: Input invoices and Output invoices, purchase invoices included, whatever their status. Deleted invoices are not counted.',
            'example' => 'Last month there were 3 Input invoices and 6 Output invoices (2 of them purchase invoices). Invoice count = 3 + 6 = 9.',
        ],
        'total_debt' => [
            'explanation' => 'What is still owed to all the suppliers right now: for every purchase invoice, its amount minus what has been paid on it, all added together. A fully paid invoice adds nothing. It is the debt as of today, so it has no range. Deleted invoices are not counted.',
            'example' => 'Supplier A has an invoice of 1,000,000 ¥ with 600,000 ¥ paid, and supplier B has an invoice of 500,000 ¥ with nothing paid. Total debt = 400,000 + 500,000 = 900,000 ¥.',
        ],
        'item_count' => [
            'explanation' => 'How many items there are, active and inactive together. Deleted items are not counted. It is the count right now, so it has no range.',
            'example' => 'There are 40 active items and 5 inactive items. Total items = 40 + 5 = 45.',
        ],
        'active_item_count' => [
            'explanation' => 'How many items are marked as active. Deleted items are not counted. It is the count right now, so it has no range.',
            'example' => 'Out of 45 items, 5 are inactive. Active items = 45 − 5 = 40.',
        ],
        'inactive_item_count' => [
            'explanation' => 'How many items are marked as inactive. Deleted items are not counted. It is the count right now, so it has no range.',
            'example' => 'Out of 45 items, 40 are active. Inactive items = 45 − 40 = 5.',
        ],
        'item_without_supplier_count' => [
            'explanation' => 'How many active items have no supplier set. It helps find the items that still need a supplier. Inactive and deleted items are not counted. It is the count right now, so it has no range.',
            'example' => 'Out of 45 active items, 42 are linked to suppliers and 3 have no supplier. The card shows 3.',
        ],
    ],

    'ranges' => [
        'all' => 'All time',
        'today' => 'Today',
        'this_month' => 'This month',
        'last_month' => 'Last month',
        'first_quarter' => 'First quarter',
        'second_quarter' => 'Second quarter',
        'third_quarter' => 'Third quarter',
        'fourth_quarter' => 'Fourth quarter',
        'this_year' => 'This year',
        'last_year' => 'Last year',
    ],
];
