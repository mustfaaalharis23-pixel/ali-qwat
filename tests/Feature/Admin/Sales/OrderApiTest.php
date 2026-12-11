<?php

namespace Tests\Feature\Admin\Sales;

use App\Enums\OrderPaymentType;
use App\Models\Color;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\Order;
use App\Orders\PayCustomerDebt;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

class OrderApiTest extends SalesTestCase
{
    /**
     * EN: The orders list is searched by the customer's name, filtered by the payment type, newest first, with the count of lines
     *     and what the user may do; the cost and the profit stay hidden from a user who cannot see the cost.
     * AR: قائمة الأوردرات تنبحث باسم الزبون، وتنفلتر بنوع الدفع، الأحدث أول، ويا عدد البنود والشي اللي يگدر اليوزر يسويه؛
     *     والكلفة والربح مخفية عن اليوزر اللي ما يگدر يشوف الكلفة.
     */
    public function test_the_list_is_searched_filtered_and_hides_the_cost(): void
    {
        $ali = Customer::factory()->create(['name' => 'Ali']);
        $older = $this->order($ali, 1000, OrderPaymentType::Postpaid, '2026-08-01');
        $newer = $this->order($ali, 2000, OrderPaymentType::Postpaid, '2026-09-01');
        $this->order($ali, 3000, OrderPaymentType::Cash, '2026-09-02');
        $this->order(Customer::factory()->create(['name' => 'Omar']), 500, OrderPaymentType::Postpaid);

        $response = $this->actingAs($this->userWith('order.view'))
            ->getJson('/admin-api/orders?search=ali&filter[payment_type]=postpaid')
            ->assertOk();

        $this->assertSame([$newer->id, $older->id], array_column($response->json('data'), 'id'));
        $this->assertSame('Ali', $response->json('data.0.customer.name'));
        $this->assertSame(1, $response->json('data.0.items_count'));
        $this->assertNull($response->json('data.0.total_cost'));
        $this->assertNull($response->json('data.0.profit'));
        $this->assertFalse($response->json('can.see_cost'));
        $this->assertFalse($response->json('can.create'));
        $this->assertTrue($response->json('data.0.can.view'));
    }

    /**
     * EN: A user who can see the cost gets the cost and the profit of each order.
     * AR: اليوزر اللي يگدر يشوف الكلفة ياخذ كلفة وربح كل أوردر.
     */
    public function test_the_cost_shows_to_a_user_who_can_see_it(): void
    {
        $this->order(Customer::factory()->create(), 1000);

        $response = $this->actingAs($this->userWith('order.view', 'item.view_cost_price'))->getJson('/admin-api/orders')->assertOk();

        $this->assertTrue($response->json('can.see_cost'));
        $this->assertNotNull($response->json('data.0.total_cost'));
        $this->getJson('/admin-api/sales/abilities')->assertOk()->assertJsonPath('see_cost', true)->assertJsonPath('create_order', false);
        $this->assertNotNull($response->json('data.0.profit'));
    }

    /**
     * EN: Without the view permission the orders cannot be listed or opened.
     * AR: بدون صلاحية العرض ما تنعرض الأوردرات ولا تنفتح.
     */
    public function test_viewing_needs_the_permission(): void
    {
        $order = $this->order(Customer::factory()->create());

        $this->actingAs($this->userWith())->getJson('/admin-api/orders')->assertForbidden();
        $this->getJson("/admin-api/orders/{$order->id}")->assertForbidden();
    }

    /**
     * EN: An order's page has its details, amounts, lines, its payments oldest first with their receipts, and its print links
     *     for a user who can open the invoice printing; the pay action shows while something is left on it.
     * AR: صفحة الأوردر بيها تفاصيله ومبالغه وبنوده وتسديداته من الأقدم ويا وصولاتها، وروابط طباعته
     *     لليوزر اللي يگدر يفتح طباعة الفواتير؛ وزر التسديد يطلع ما دام عليه باقي.
     */
    public function test_an_order_page_has_its_lines_payments_and_print_links(): void
    {
        $customer = Customer::factory()->create(['name' => 'Ali']);
        $order = $this->order($customer, 1000, attributes: ['weekly_payment' => 100]);
        $payment = (new PayCustomerDebt)->payOrders($this->superUser(), $customer, [$order->id => 300], '2026-09-05');

        $response = $this->actingAs($this->userWith('order.view', 'invoice_printing.view', 'customer_payment.create', 'invoice.create'))
            ->getJson("/admin-api/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.customer.name', 'Ali')
            ->assertJsonPath('data.payment_type.value', 'postpaid')
            ->assertJsonPath('data.paid_amount', 300)
            ->assertJsonPath('data.remaining', 700)
            ->assertJsonPath('data.payments.0.amount', 300)
            ->assertJsonPath('data.payments.0.receipt_url', route('customer-payments.receipt', $payment))
            ->assertJsonPath('data.print.a4', route('invoices.print', ['order' => $order, 'format' => 'a4']))
            ->assertJsonPath('data.print.pos', route('invoices.print', ['order' => $order, 'format' => 'pos']))
            ->assertJsonPath('data.can.pay', true)
            ->assertJsonPath('data.weekly.amount', 100);

        $this->assertCount(1, $response->json('data.lines'));
        $this->assertNull($response->json('data.lines.0.cost_price'));
    }

    /**
     * EN: Without the invoice printing permission the order has no print links.
     * AR: بدون صلاحية طباعة الفواتير الأوردر ما بيه روابط طباعة.
     */
    public function test_print_links_need_the_invoice_printing_permission(): void
    {
        $order = $this->order(Customer::factory()->create());

        $this->actingAs($this->userWith('order.view'))
            ->getJson("/admin-api/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.print', null)
            ->assertJsonPath('data.can.pay', false);
    }

    /**
     * EN: A sale is made from the cart through the checkout: the price comes from the item, the percent discount comes off the
     *     total, and a down payment is recorded on a postpaid sale.
     * AR: البيع ينسوى من السلة عن طريق الـ checkout: السعر من المادة، وخصم النسبة ينطرح من المجموع،
     *     والعربون ينسجل ويا البيع الآجل.
     */
    public function test_a_sale_is_made_through_the_checkout(): void
    {
        $item = $this->stockedItem(salePrice: 1000);
        $customer = Customer::factory()->create();

        $id = $this->actingAs($this->superUser())->postJson('/admin-api/orders', [
            'customer_id' => $customer->id,
            'payment_type' => 'postpaid',
            'date' => '2026-09-10',
            'notes' => 'At the shop',
            'down_payment' => 500,
            'weekly_payment' => 1000,
            'discount_percent' => 10,
            'lines' => [['item_id' => $item->id, 'lens_power_id' => null, 'colors' => [], 'packets' => 5]],
        ])->assertCreated()->json('data.id');

        $order = Order::query()->findOrFail($id);
        $this->assertEquals(5000, $order->amount);
        $this->assertEquals(4500, $order->total_amount);
        $this->assertEquals(500, $order->paid_amount);
        $this->assertEquals(1000, $order->weekly_payment);
        $this->assertSame('At the shop', $order->notes);
    }

    /**
     * EN: An empty cart, or a rule the checkout refuses (a down payment on a cash sale), comes back as a field error and nothing is saved.
     * AR: السلة الفارغة، أو قاعدة يرفضها الـ checkout (عربون على بيع كاش)، ترجع خطأ على الحقل وما ينحفظ شي.
     */
    public function test_checkout_errors_reach_the_form(): void
    {
        $item = $this->stockedItem();
        $customer = Customer::factory()->create();
        $this->actingAs($this->superUser());

        $this->postJson('/admin-api/orders', ['customer_id' => $customer->id, 'payment_type' => 'cash', 'date' => '2026-09-10', 'lines' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('lines');

        $this->postJson('/admin-api/orders', [
            'customer_id' => $customer->id,
            'payment_type' => 'cash',
            'date' => '2026-09-10',
            'down_payment' => 100,
            'lines' => [['item_id' => $item->id, 'packets' => 1]],
        ])->assertUnprocessable()->assertJsonValidationErrors('down_payment');

        $this->assertSame(0, Order::query()->count());
    }

    public function test_a_zero_exchange_rate_returns_422_for_preview_and_save(): void
    {
        $item = $this->stockedItem();
        $lines = [['item_id' => $item->id, 'pieces' => 2]];
        $this->actingAs($this->superUser());

        foreach ([[], $lines] as $cart) {
            $this->postJson('/admin-api/orders/checkout', [
                'sale_type' => 'retail',
                'dinar_rate' => 0,
                'cart' => $cart,
            ])->assertUnprocessable()->assertJsonValidationErrors('dinar_rate');
        }

        $this->postJson('/admin-api/orders', [
            'customer_id' => Customer::factory()->create()->id,
            'payment_type' => 'cash',
            'date' => '2026-09-10',
            'sale_type' => 'retail',
            'dinar_rate' => 0,
            'lines' => $lines,
        ])->assertUnprocessable()->assertJsonValidationErrors('dinar_rate');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertSame(120.0, $item->availablePieces());
    }

    /**
     * @param  array{pieces?: int, packets?: int}  $invalidQuantity
     */
    #[DataProvider('invalidSaleQuantities')]
    public function test_an_invalid_line_rejects_the_whole_order_and_its_preview(
        ?string $saleType,
        string $validUnit,
        array $invalidQuantity,
        string $errorField,
    ): void {
        $item = $this->stockedItem();
        $sale = [
            'customer_id' => Customer::factory()->create()->id,
            'payment_type' => 'cash',
            'date' => '2026-09-10',
            'lines' => [
                ['item_id' => $item->id, $validUnit => 1],
                ['item_id' => $item->id, ...$invalidQuantity],
            ],
        ];
        if ($saleType !== null) {
            $sale['sale_type'] = $saleType;
        }
        $this->actingAs($this->superUser());

        $this->postJson('/admin-api/orders/checkout', $sale)
            ->assertUnprocessable()->assertJsonValidationErrors("lines.1.{$errorField}");
        $this->postJson('/admin-api/orders', $sale)
            ->assertUnprocessable()->assertJsonValidationErrors("lines.1.{$errorField}");

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertSame(120.0, $item->availablePieces());
    }

    /**
     * @return array<string, array{?string, string, array{pieces?: int, packets?: int}, string}>
     */
    public static function invalidSaleQuantities(): array
    {
        return [
            'packets on a retail order' => ['retail', 'pieces', ['packets' => 1], 'packets'],
            'pieces on a wholesale order' => ['wholesale', 'packets', ['pieces' => 1], 'pieces'],
            'pieces with the default wholesale type' => [null, 'packets', ['pieces' => 1], 'pieces'],
            'both units on a retail line' => ['retail', 'pieces', ['pieces' => 1, 'packets' => 1], 'packets'],
            'both units on a wholesale line' => ['wholesale', 'packets', ['pieces' => 1, 'packets' => 1], 'pieces'],
            'no quantity on a retail line' => ['retail', 'pieces', [], 'pieces'],
            'no quantity on a wholesale line' => ['wholesale', 'packets', [], 'packets'],
        ];
    }

    public function test_an_invalid_edit_preserves_the_retail_order_and_its_stock(): void
    {
        $first = $this->stockedItem();
        $second = $this->stockedItem('Frames');
        $this->actingAs($this->superUser());
        $id = $this->postJson('/admin-api/orders', [
            'customer_id' => Customer::factory()->create()->id,
            'payment_type' => 'cash',
            'date' => '2026-09-10',
            'sale_type' => 'retail',
            'notes' => 'Original',
            'lines' => [
                ['item_id' => $first->id, 'pieces' => 1],
                ['item_id' => $second->id, 'pieces' => 3],
            ],
        ])->assertCreated()->json('data.id');

        $edit = [
            'date' => '2026-09-11',
            'notes' => 'Changed',
            'lines' => [
                ['item_id' => $first->id, 'pieces' => 5],
                ['item_id' => $second->id, 'packets' => 1],
            ],
        ];
        $this->putJson("/admin-api/orders/{$id}", $edit)
            ->assertUnprocessable()->assertInvalid([
                'lines.1.packets' => __('orders.validation.retail_line_unit', ['position' => 2]),
            ]);
        $edit['sale_type'] = 'wholesale';
        $edit['lines'] = [['item_id' => $first->id, 'packets' => 2]];
        $this->putJson("/admin-api/orders/{$id}", $edit)
            ->assertUnprocessable()->assertJsonValidationErrors('sale_type');

        $this->assertDatabaseHas('orders', ['id' => $id, 'sale_type' => 'retail', 'notes' => 'Original']);
        $this->assertDatabaseCount('order_items', 2);
        $this->assertDatabaseHas('order_items', ['order_id' => $id, 'item_id' => $first->id, 'pieces' => 1]);
        $this->assertDatabaseHas('order_items', ['order_id' => $id, 'item_id' => $second->id, 'pieces' => 3]);
        $this->assertSame(119.0, $first->availablePieces());
        $this->assertSame(117.0, $second->availablePieces());
    }

    /**
     * EN: Adding an order is for super users only, as in the panel.
     * AR: إضافة أوردر بس للسوبر يوزر، مثل اللوحة.
     */
    public function test_adding_an_order_needs_a_super_user(): void
    {
        $this->actingAs($this->userWith('order.view', 'order.update'))
            ->postJson('/admin-api/orders', ['lines' => []])
            ->assertForbidden();
    }

    public function test_retail_rounds_the_piece_price_before_pricing_and_printing_the_line(): void
    {
        [$item, $mix] = $this->mixedPackets();
        $sale = $this->retailSale($item, $mix);
        $sale['dinar_rate'] = 170;
        $sale['lines'][0]['pieces'] = 2;
        $this->actingAs($this->superUser());

        $this->postJson('/admin-api/orders/checkout', $sale)
            ->assertOk()
            ->assertJsonPath('items.0.piecePriceDinars', '3,500')
            ->assertJsonPath('summary.lines.0.piecePriceDinars', '3,500')
            ->assertJsonPath('summary.lines.0.totalDinars', 7000);

        $sale['lines'][0]['pieces'] = 3;
        $sale['payment_type'] = 'postpaid';
        $sale['weekly_payment'] = 6.18;
        $id = $this->postJson('/admin-api/orders', $sale)->assertCreated()->json('data.id');
        $this->assertDatabaseHas('order_items', ['order_id' => $id, 'total_dinars' => 10500]);
        $this->assertDatabaseHas('orders', ['id' => $id, 'total_dinars' => 10500]);

        foreach (['a4', 'pos'] as $format) {
            $this->get("/invoices/{$id}/print/{$format}")
                ->assertSeeText(__('invoices.print.unit_price_piece'))
                ->assertSeeText('3,500')
                ->assertSeeText('10,500');
        }
    }

    public function test_a_price_on_a_duplicate_retail_line_returns_422_before_preview_create_or_edit(): void
    {
        [$item, $mix] = $this->mixedPackets();
        $sale = $this->retailSale($item, $mix);
        $sale['lines'][0]['piece_price'] = null;
        $this->actingAs($this->superUser());
        $id = $this->postJson('/admin-api/orders', $sale)->assertCreated()->json('data.id');

        $sale['lines'][] = [...$sale['lines'][0], 'piece_price' => 3];
        $errors = ['lines.1.piece_price' => __('orders.validation.price_from_item', ['position' => 2])];
        $this->postJson('/admin-api/orders/checkout', ['sale_type' => 'retail', 'cart' => $sale['lines']])
            ->assertUnprocessable()->assertInvalid($errors);
        $this->postJson('/admin-api/orders', $sale)->assertUnprocessable()->assertInvalid($errors);

        $sale['lines'][1]['piece_price'] = 0;
        $this->putJson("/admin-api/orders/{$id}", $sale)->assertUnprocessable()->assertInvalid($errors);

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_items', 1);
        $this->assertDatabaseHas('order_items', ['order_id' => $id, 'price' => 24, 'pieces' => 1]);
        $this->assertSame(9.0, $item->availablePiecesOfColor(null, $mix[0]['color_id']));
    }

    public function test_a_sale_returns_422_until_the_new_item_price_is_previewed_and_confirmed(): void
    {
        [$item, $mix] = $this->mixedPackets();
        $sale = $this->retailSale($item, $mix);
        $sale['dinar_rate'] = 170;
        $this->actingAs($this->superUser());
        $originalQuote = $this->previewQuote($sale, 3500);

        $item->update(['piece_sale_price' => 3]);
        $this->postJson('/admin-api/orders', [...$sale, 'quote_token' => $originalQuote])
            ->assertUnprocessable()->assertJsonValidationErrors('quote_token');
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertSame(10.0, $item->availablePiecesOfColor(null, $mix[0]['color_id']));

        $newQuote = $this->previewQuote($sale, 5250);
        $id = $this->postJson('/admin-api/orders', [...$sale, 'quote_token' => $newQuote])
            ->assertCreated()->json('data.id');
        $this->assertDatabaseHas('orders', ['id' => $id, 'total_dinars' => 5250]);
        $this->assertDatabaseHas('order_items', ['order_id' => $id, 'piece_price_dinars' => 5250, 'pieces' => 1]);
    }

    public function test_an_edit_returns_422_if_a_new_line_changes_price_and_keeps_the_saved_lines_price(): void
    {
        [$item, $mix] = $this->mixedPackets();
        $sale = $this->retailSale($item, $mix);
        $sale['dinar_rate'] = 170;
        $this->actingAs($this->superUser());
        $id = $this->postJson('/admin-api/orders', $sale)->assertCreated()->json('data.id');
        $sale['lines'][] = [...$sale['lines'][0], 'sold_color_id' => $mix[1]['color_id']];
        $originalQuote = $this->previewQuote($sale, 7000, $id);

        $item->update(['piece_sale_price' => 3]);
        $this->putJson("/admin-api/orders/{$id}", [...$sale, 'quote_token' => $originalQuote])
            ->assertUnprocessable()->assertJsonValidationErrors('quote_token');
        $this->assertDatabaseCount('order_items', 1);
        $this->assertDatabaseHas('orders', ['id' => $id, 'total_dinars' => 3500]);
        $this->assertSame(10.0, $item->availablePiecesOfColor(null, $mix[1]['color_id']));

        $newQuote = $this->previewQuote($sale, 8750, $id);
        $this->putJson("/admin-api/orders/{$id}", [...$sale, 'quote_token' => $newQuote])->assertOk();
        $this->assertDatabaseHas('orders', ['id' => $id, 'total_dinars' => 8750]);
        $this->assertDatabaseHas('order_items', ['order_id' => $id, 'sold_color_id' => $mix[0]['color_id'], 'piece_price_dinars' => 3500]);
        $this->assertDatabaseHas('order_items', ['order_id' => $id, 'sold_color_id' => $mix[1]['color_id'], 'piece_price_dinars' => 5250]);
    }

    public function test_changing_the_quoted_quantities_returns_422_even_when_the_total_is_the_same(): void
    {
        [$item, $mix] = $this->mixedPackets();
        $sale = $this->retailSale($item, $mix);
        $sale['dinar_rate'] = 170;
        $sale['lines'][] = [...$sale['lines'][0], 'sold_color_id' => $mix[1]['color_id'], 'pieces' => 2];
        $this->actingAs($this->superUser());
        $quote = $this->previewQuote($sale, 10500);

        $sale['lines'][0]['pieces'] = 2;
        $sale['lines'][1]['pieces'] = 1;
        $this->postJson('/admin-api/orders', [...$sale, 'quote_token' => $quote])
            ->assertUnprocessable()->assertJsonValidationErrors('quote_token');
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_editing_the_item_price_affects_new_sales_and_the_saved_order_uses_its_original_price_at_the_new_rate(): void
    {
        [$item, $mix] = $this->mixedPackets();
        $item->update(['sale_price' => 10.59]);
        $sale = $this->retailSale($item, $mix);
        $sale['dinar_rate'] = 170;
        $sale['lines'][0]['pieces'] = 2;
        $this->actingAs($this->superUser());

        $id = $this->postJson('/admin-api/orders', $sale)->assertCreated()->json('data.id');
        $this->assertDatabaseHas('order_items', ['order_id' => $id, 'total_dinars' => 3500]);

        $this->putJson("/admin-api/items/{$item->id}", [
            'name' => $item->name, 'pieces_per_packet' => 20, 'sale_price' => 10.59, 'piece_sale_price' => 1.21,
        ])->assertOk();

        $newId = $this->postJson('/admin-api/orders', $sale)->assertCreated()->json('data.id');
        $this->assertDatabaseHas('order_items', ['order_id' => $newId, 'price' => 14.52, 'piece_price_dinars' => 2250, 'total_dinars' => 4500]);

        $edit = $this->getJson("/admin-api/orders/{$id}/edit")->assertOk()->json('data');
        $edit['dinar_rate'] = 150;
        $edit['lines'][] = [...$edit['lines'][0], 'pieces' => 1, 'sold_color_id' => $mix[1]['color_id']];
        $this->postJson('/admin-api/orders/checkout', ['order_id' => $id, ...$edit])
            ->assertOk()
            ->assertJsonPath('summary.lines.0.piecePriceDinars', '1,500')
            ->assertJsonPath('summary.lines.1.piecePriceDinars', '2,000')
            ->assertJsonPath('summary.totalDinars', 5000);
        $this->putJson("/admin-api/orders/{$id}", $edit)->assertOk();
        $this->assertDatabaseHas('order_items', ['order_id' => $id, 'price' => 10.59, 'piece_price_dinars' => 1500, 'total_dinars' => 3000]);
        $this->assertDatabaseHas('order_items', ['order_id' => $id, 'price' => 14.52, 'piece_price_dinars' => 2000, 'total_dinars' => 2000]);
        $this->assertDatabaseHas('orders', ['id' => $id, 'total_dinars' => 5000]);
    }

    public function test_a_historical_retail_total_is_kept_until_its_line_changes(): void
    {
        [$item, $mix] = $this->mixedPackets();
        $sale = $this->retailSale($item, $mix);
        $sale['dinar_rate'] = 170;
        $sale['lines'][0]['pieces'] = 3;
        $this->actingAs($this->superUser());
        $id = $this->postJson('/admin-api/orders', $sale)->assertCreated()->json('data.id');

        DB::table('order_items')->where('order_id', $id)->update([
            'piece_price_dinars' => null,
            'total_dinars' => 10250,
            'total_price' => 6.03,
        ]);
        Order::findOrFail($id)->recalculateAmounts();

        $this->get("/invoices/{$id}/print/pos")->assertSeeText('10,250');
        $edit = $this->getJson("/admin-api/orders/{$id}/edit")->assertOk()->json('data');
        $this->postJson('/admin-api/orders/checkout', ['order_id' => $id, ...$edit])
            ->assertOk()->assertJsonPath('summary.totalDinars', 10250);
        $this->putJson("/admin-api/orders/{$id}", [...$edit, 'notes' => 'Collected'])
            ->assertOk();
        $this->assertDatabaseHas('orders', ['id' => $id, 'notes' => 'Collected', 'total_dinars' => 10250]);
        $this->assertDatabaseHas('order_items', ['order_id' => $id, 'total_dinars' => 10250, 'total_price' => 6.03]);

        $edit['lines'][0]['pieces'] = 4;
        $this->postJson('/admin-api/orders/checkout', ['order_id' => $id, ...$edit])
            ->assertOk()
            ->assertJsonPath('summary.lines.0.piecePriceDinars', '3,500')
            ->assertJsonPath('summary.totalDinars', 14000);
        $this->putJson("/admin-api/orders/{$id}", $edit)->assertOk();
        $this->assertDatabaseHas('orders', ['id' => $id, 'total_dinars' => 14000]);
    }

    public function test_retail_colors_are_saved_separately_and_only_the_selected_color_changes(): void
    {
        [$item, $mix] = $this->mixedPackets();
        [$red, $blue] = array_column($mix, 'color_id');
        $sale = $this->retailSale($item, $mix);
        $this->actingAs($this->superUser());

        $id = $this->postJson('/admin-api/orders', $sale)->assertCreated()->json('data.id');

        $this->assertDatabaseHas('order_items', ['order_id' => $id, 'sold_color_id' => $red, 'pieces' => 1]);
        $this->assertSame(9.0, $item->availablePiecesOfColor(null, $red));
        $this->assertSame(10.0, $item->availablePiecesOfColor(null, $blue));
        $this->getJson("/admin-api/orders/{$id}")
            ->assertOk()
            ->assertJsonPath('data.lines.0.colors', [['name' => 'Red', 'pieces' => 1]]);
        $this->get("/invoices/{$id}/print/pos")->assertOk()->assertSee('Red')->assertDontSee('Blue');

        $edit = $this->getJson("/admin-api/orders/{$id}/edit")->assertOk()->json('data');
        $this->assertSame($red, $edit['lines'][0]['sold_color_id']);
        $edit['lines'][0]['pieces'] = 3;
        $edit['lines'][] = [...$edit['lines'][0], 'sold_color_id' => $blue, 'pieces' => 2];

        $this->putJson("/admin-api/orders/{$id}", $edit)->assertOk();

        $this->assertSame(['Blue' => 8.0, 'Red' => 7.0], $item->quantitiesByColor()->pluck('remaining_pieces', 'color')->all());
        $this->assertDatabaseHas('order_items', ['order_id' => $id, 'sold_color_id' => $blue, 'pieces' => 2]);
    }

    public function test_retail_sale_requires_a_color_from_the_selected_packet(): void
    {
        [$item, $mix] = $this->mixedPackets();
        $otherColor = Color::factory()->create(['name' => 'Green']);
        $sale = $this->retailSale($item, $mix);
        $this->actingAs($this->superUser());

        $sale['lines'][0]['sold_color_id'] = null;
        $this->postJson('/admin-api/orders', $sale)->assertUnprocessable()->assertInvalid([
            'sold_color_id' => __('orders.validation.choose_retail_color'),
        ]);

        $sale['lines'][0]['sold_color_id'] = $otherColor->id;
        $this->postJson('/admin-api/orders', $sale)->assertUnprocessable()->assertInvalid([
            'sold_color_id' => __('orders.validation.retail_color_not_in_packet'),
        ]);

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
    }

    public function test_loose_pieces_offer_each_color_and_cannot_be_sold_as_a_full_packet(): void
    {
        [$item, $mix] = $this->mixedPackets(packets: 2);
        [$red, $blue] = array_column($mix, 'color_id');
        $sale = $this->retailSale($item, $mix);
        $sale['lines'][0]['pieces'] = 11;
        $this->actingAs($this->superUser())->postJson('/admin-api/orders', $sale)->assertCreated();

        $this->postJson('/admin-api/orders/checkout', ['sale_type' => 'retail'])
            ->assertOk()
            ->assertJsonPath('items.0.packetsLeft', 0)
            ->assertJsonPath('items.0.loosePieces', 29)
            ->assertJsonPath('items.0.retailColors', [
                ['id' => $red, 'name' => 'Red', 'piecesLeft' => 9],
                ['id' => $blue, 'name' => 'Blue', 'piecesLeft' => 20],
            ]);

        $sale['lines'][0]['pieces'] = 10;
        $this->postJson('/admin-api/orders', $sale)->assertUnprocessable()->assertJsonValidationErrors('quantity');

        $sale['sale_type'] = 'wholesale';
        $sale['lines'] = [['item_id' => $item->id, 'colors' => $mix, 'packets' => 1]];
        $this->postJson('/admin-api/orders', $sale)->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $this->assertDatabaseCount('orders', 1);
    }

    /**
     * EN: The edit form starts with the order's lines and discount, and saving it goes through UpdateOrder; an order with payments
     *     keeps its customer, and changing it is refused with an error on the customer.
     * AR: فورم التعديل يبدي ببنود الأوردر وخصمه، وحفظه يمر من UpdateOrder؛ والأوردر اللي عليه تسديدات يبقى على زبونه،
     *     وتغييره ينرفض بخطأ على الزبون.
     */
    public function test_the_edit_form_and_its_save(): void
    {
        $item = $this->stockedItem(salePrice: 1000);
        $customer = Customer::factory()->create(['name' => 'Ali']);
        $this->actingAs($this->superUser());
        $id = $this->postJson('/admin-api/orders', [
            'customer_id' => $customer->id,
            'payment_type' => 'postpaid',
            'date' => '2026-09-10',
            'down_payment' => 500,
            'discount' => 200,
            'lines' => [['item_id' => $item->id, 'packets' => 3]],
        ])->assertCreated()->json('data.id');

        $form = $this->getJson("/admin-api/orders/{$id}/edit")
            ->assertOk()
            ->assertJsonPath('data.customer_id', $customer->id)
            ->assertJsonPath('data.customer_name', 'Ali')
            ->assertJsonPath('data.has_payments', true)
            ->assertJsonPath('data.discount', 200)
            ->assertJsonPath('data.lines.0.packets', 3)
            ->json('data');

        $this->putJson("/admin-api/orders/{$id}", [
            ...$form,
            'lines' => [['item_id' => $item->id, 'lens_power_id' => null, 'colors' => [], 'packets' => 4]],
        ])->assertOk();
        $this->assertEquals(3800, Order::query()->findOrFail($id)->total_amount);

        $this->putJson("/admin-api/orders/{$id}", [
            ...$form,
            'customer_id' => Customer::factory()->create()->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('customer_id');
    }

    /**
     * EN: An order with payments on it cannot be deleted; one without payments is deleted and shows only with the deleted filter.
     * AR: الأوردر اللي عليه تسديدات ما ينحذف؛ واللي ما عليه ينحذف ويطلع بس ويا فلتر المحذوفات.
     */
    public function test_delete_an_order(): void
    {
        $customer = Customer::factory()->create();
        $paid = $this->order($customer, 1000);
        (new PayCustomerDebt)->payOrders($this->superUser(), $customer, [$paid->id => 100], '2026-09-05');
        $unpaid = $this->order($customer, 500);
        $this->actingAs($this->superUser());

        $this->deleteJson("/admin-api/orders/{$paid->id}")->assertUnprocessable()->assertJsonValidationErrors('order');
        $this->deleteJson("/admin-api/orders/{$unpaid->id}")->assertNoContent();

        $this->getJson('/admin-api/orders?trashed=only')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $unpaid->id);
        $this->getJson("/admin-api/orders/{$unpaid->id}")->assertOk()->assertJsonPath('data.print', null)->assertJsonPath('data.can.update', false);
    }

    /**
     * EN: The orders, customers, and payments lists read the same number of queries for many rows as for a few.
     * AR: قوائم الأوردرات والزبائن والتسديدات تقرا نفس عدد الاستعلامات للصفوف الهواية مثل القليلة.
     */
    public function test_the_lists_do_not_query_once_per_row(): void
    {
        $this->actingAs($this->userWith('order.view', 'customer.view', 'customer_payment.view', 'customer_payment.create', 'item.view_cost_price', 'invoice_printing.view'));
        $counts = [];

        foreach ([2, 6] as $rows) {
            for ($index = 0; $index < $rows; $index++) {
                $customer = Customer::factory()->create();
                $order = $this->order($customer, 1000);
                (new PayCustomerDebt)->payOrders($this->superUser(), $customer, [$order->id => 100], '2026-09-05');
            }

            foreach (['/admin-api/orders', '/admin-api/customers', '/admin-api/customer-payments', '/admin-api/invoice-printing'] as $endpoint) {
                DB::flushQueryLog();
                DB::enableQueryLog();
                $this->getJson($endpoint)->assertOk();
                $counts[$endpoint][] = count(DB::getQueryLog());
                DB::disableQueryLog();
            }
        }

        foreach ($counts as $endpoint => [$few, $many]) {
            $this->assertSame($few, $many, $endpoint);
        }
    }

    /**
     * @return array{Item, list<array{color_id: int, pieces: int}>}
     */
    private function mixedPackets(int $packets = 1): array
    {
        $item = Item::factory()->create(['sale_price' => 24, 'pieces_per_packet' => 20]);
        $mix = [
            ['color_id' => Color::factory()->create(['name' => 'Red'])->id, 'pieces' => 10],
            ['color_id' => Color::factory()->create(['name' => 'Blue'])->id, 'pieces' => 10],
        ];
        $purchase = InvoiceItem::factory()->create([
            'invoice_id' => Invoice::factory()->purchase()->confirmed()->create()->id,
            'specific_description_id' => $item->specificDescription->id,
            'boxes_count' => $packets,
            'pieces_per_packet' => 20,
            'price' => $packets * 10,
        ]);
        $purchase->colors()->createMany($mix);

        return [$item, $mix];
    }

    /**
     * @param  list<array{color_id: int, pieces: int}>  $mix
     * @return array{customer_id: int, payment_type: string, date: string, sale_type: string, lines: list<array{item_id: int, colors: list<array{color_id: int, pieces: int}>, pieces: int, sold_color_id: int}>}
     */
    private function retailSale(Item $item, array $mix): array
    {
        return [
            'customer_id' => Customer::factory()->create()->id,
            'payment_type' => 'cash',
            'date' => '2026-12-09',
            'sale_type' => 'retail',
            'lines' => [['item_id' => $item->id, 'colors' => $mix, 'pieces' => 1, 'sold_color_id' => $mix[0]['color_id']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $sale
     */
    private function previewQuote(array $sale, int $expectedDinars, ?int $orderId = null): string
    {
        return $this->postJson('/admin-api/orders/checkout', [
            'order_id' => $orderId,
            'sale_type' => $sale['sale_type'],
            'dinar_rate' => $sale['dinar_rate'],
            'cart' => $sale['lines'],
        ])->assertOk()->assertJsonPath('summary.totalDinars', $expectedDinars)->json('summary.quoteToken');
    }
}
