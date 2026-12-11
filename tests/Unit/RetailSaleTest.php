<?php

namespace Tests\Unit;

use App\Enums\OrderPaymentType;
use App\Enums\OrderSaleType;
use App\Enums\Package;
use App\Models\Customer;
use App\Models\Item;
use App\Models\Order;
use App\Models\User;
use App\Orders\Checkout\Checkout;
use App\Orders\Checkout\CheckoutData;
use App\Orders\Checkout\CheckoutLine;
use App\Orders\UpdateOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The retail sale: an order sold by the piece instead of by the whole packet. Every test sells one item in packets of 20 pieces,
 * 3 packets (60 pieces) in stock, a dozen sold at 24 $ and bought at 12 $ (one piece costs 1 $), at a rate of 150 (100 $ = 150,000 dinars),
 * so every amount comes out whole.
 */
class RetailSaleTest extends TestCase
{
    use RefreshDatabase;

    /**
     * EN: A retail order sells 5 pieces of an item without a piece price. A piece is the dozen's price ÷ 12 (24 ÷ 12 = 2 $), so the line
     *     is 5 pieces sold as pieces, for 10 $, with a cost of 5 $ and a profit of 5 $. The order is a retail order, and the 5 pieces
     *     leave the stock (55 left).
     * AR: أوردر مفرد يبيع 5 قطع من مادة ما بيها سعر قطعة. القطعة = سعر الدرزن ÷ 12 (24 ÷ 12 = 2 $)، فالسطر 5 قطع منباعة بالقطعة
     *     بـ 10 $، كلفتها 5 $ وربحها 5 $. الأوردر نوعه مفرد، والـ 5 قطع تطلع من المخزن (يبقى 55).
     */
    public function test_a_retail_order_sells_pieces_at_the_dozen_price_divided_by_twelve(): void
    {
        $item = $this->item();

        $order = $this->sellRetail([new CheckoutLine($item->id, pieces: 5)]);
        $line = $order->items()->sole();

        $this->assertSame(OrderSaleType::Retail, $order->sale_type);
        $this->assertSame(Package::Piece, $line->package);
        $this->assertSame(5, $line->pieces);
        $this->assertEquals(10, $line->total_price);
        $this->assertEquals(5, $line->total_cost);
        $this->assertEquals(5, $line->profit);
        $this->assertEquals(10, $order->fresh()->total_amount);
        $this->assertEqualsWithDelta(55 / 12, $item->fresh()->available_quantity, 0.0001);
    }

    /**
     * EN: The item's own piece price takes precedence over its dozen price divided by twelve.
     * AR: البيع بالمفرد يستخدم سعر القطعة المسجّل بالمادة إذا موجود.
     */
    public function test_the_items_piece_price_takes_precedence_over_its_dozen_price(): void
    {
        $item = $this->item(piecePrice: 2.5);

        $order = $this->sellRetail([new CheckoutLine($item->id, pieces: 5)]);

        $this->assertSame(12.5, $order->items()->sole()->total_price);
    }

    /**
     * EN: The item's piece price must be more than zero and not below what one piece cost (1 $).
     *     Otherwise the whole order is rejected and nothing is saved.
     * AR: سعر القطعة المسجّل بالمادة لازم يكون أكثر من صفر وما ينزل عن كلفة القطعة (1 $).
     *     غير هيج الأوردر كله ينرفض وما ينحفظ شي.
     */
    #[DataProvider('rejectedPiecePrices')]
    public function test_a_piece_price_of_zero_or_below_the_piece_cost_is_rejected(float $piecePrice): void
    {
        $item = $this->item(piecePrice: $piecePrice);

        try {
            $this->sellRetail([new CheckoutLine($item->id, pieces: 5)]);

            $this->fail('The order was not rejected.');
        } catch (ValidationException) {
            $this->assertDatabaseCount('orders', 0);
            $this->assertDatabaseCount('order_items', 0);
        }
    }

    /**
     * @return array<string, array{float}>
     */
    public static function rejectedPiecePrices(): array
    {
        return [
            'zero' => [0],
            'below the piece cost' => [0.5],
        ];
    }

    public function test_a_retail_line_with_both_units_rejects_the_entire_checkout(): void
    {
        $item = $this->item();

        try {
            $this->sellRetail([
                new CheckoutLine($item->id, pieces: 2),
                new CheckoutLine($item->id, packets: 1, pieces: 1),
            ]);
            $this->fail('The mixed-unit line was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('lines.1.packets', $exception->errors());
        }

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
    }

    /**
     * EN: Selling 5 pieces opens a packet: of the 60 pieces, 55 are left, which are 2 whole packets and 15 loose pieces.
     *     A wholesale order sells whole packets only, so 3 packets are rejected and 2 are sold. The 15 loose pieces are then sold
     *     only by retail, and after them nothing is left.
     * AR: بيع 5 قطع يفتح باكيت: من الـ 60 قطعة يبقى 55، يعني باكيتين كاملات و15 قطعة مفتوحة.
     *     أوردر الجملة يبيع باكيتات كاملة بس، فـ 3 باكيتات تنرفض والباكيتين ينباعن. بعدها الـ 15 قطعة المفتوحة تنباع
     *     بالمفرد بس، وبعدها ما يبقى شي.
     */
    public function test_the_loose_pieces_of_an_opened_packet_are_sold_only_by_retail(): void
    {
        $item = $this->item();
        $this->sellRetail([new CheckoutLine($item->id, pieces: 5)]);

        $type = $item->fresh()->packetTypesLeft()[0];
        $this->assertSame(2, $type['available_packets']);
        $this->assertSame(15, $type['loose_pieces']);

        $this->assertRejected(fn () => $this->sellWholesale([new CheckoutLine($item->id, packets: 3)]));
        $this->sellWholesale([new CheckoutLine($item->id, packets: 2)]);
        $this->sellRetail([new CheckoutLine($item->id, pieces: 15)]);

        $this->assertEqualsWithDelta(0, $item->fresh()->available_quantity, 0.0001);
    }

    /**
     * EN: Changing the quantity keeps the original sale price even after the item's piece price changes.
     * AR: تعديل كمية البند يخلي سعره الأصلي حتى إذا تغيّر سعر القطعة بالمادة.
     */
    public function test_editing_retail_quantity_keeps_the_price_at_which_the_line_was_sold(): void
    {
        $item = $this->item();
        $order = $this->sellRetail([new CheckoutLine($item->id, pieces: 5)]);
        $item->update(['piece_sale_price' => 2.5]);

        app(UpdateOrder::class)->handle($order, $this->data(OrderSaleType::Retail, [new CheckoutLine($item->id, pieces: 8)], $order->customer_id));

        $line = $order->items()->sole();
        $this->assertSame(8, $line->pieces);
        $this->assertSame(16.0, $line->total_price);
        $this->assertSame(OrderSaleType::Retail, $order->fresh()->sale_type);
        $this->assertEqualsWithDelta(52 / 12, $item->fresh()->available_quantity, 0.0001);
    }

    /**
     * EN: Creates the item every test sells: packets of 20 pieces, a dozen sold at 24 $ and bought at 12 $, 3 packets in stock,
     *     with the given piece price, or none.
     * AR: ينشئ المادة اللي تبيعها كل التستات: باكيتها 20 قطعة، الدرزن ينباع بـ 24 $ وانشرى بـ 12 $، وبالمخزن 3 باكيتات،
     *     وبسعر القطعة المعطى، أو بدونه.
     */
    private function item(?float $piecePrice = null): Item
    {
        return Item::factory()->stocked(dozens: 5, dozenCost: 12)->create([
            'pieces_per_packet' => 20,
            'sale_price' => 24,
            'piece_sale_price' => $piecePrice,
        ]);
    }

    /**
     * EN: Sells the lines in a retail order, paid in cash, at a rate of 150.
     * AR: يبيع السطور بأوردر مفرد، كاش، بسعر صرف 150.
     *
     * @param  list<CheckoutLine>  $lines
     */
    private function sellRetail(array $lines): Order
    {
        return (new Checkout)->handle(User::factory()->create(), $this->data(OrderSaleType::Retail, $lines));
    }

    /**
     * EN: Sells the lines in a wholesale order, paid in cash, at a rate of 150.
     * AR: يبيع السطور بأوردر جملة، كاش، بسعر صرف 150.
     *
     * @param  list<CheckoutLine>  $lines
     */
    private function sellWholesale(array $lines): Order
    {
        return (new Checkout)->handle(User::factory()->create(), $this->data(OrderSaleType::Wholesale, $lines));
    }

    /**
     * @param  list<CheckoutLine>  $lines
     */
    private function data(OrderSaleType $saleType, array $lines, ?int $customerId = null): CheckoutData
    {
        return new CheckoutData(
            customerId: $customerId ?? Customer::factory()->create()->id,
            paymentType: OrderPaymentType::Cash,
            date: '2026-12-09',
            lines: $lines,
            dinarRate: 150,
            saleType: $saleType,
        );
    }

    /**
     * EN: Asserts that the sale is rejected with a validation error.
     * AR: يتأكد إن البيعة تنرفض بخطأ تحقق.
     */
    private function assertRejected(callable $sale): void
    {
        try {
            $sale();

            $this->fail('The sale was not rejected.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }
}
