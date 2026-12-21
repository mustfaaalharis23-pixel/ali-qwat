<?php

namespace Tests\Unit;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use App\Models\SharedCarton;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SharedCartonTest extends TestCase
{
    use RefreshDatabase;

    /**
     * EN: A line that does not share its carton still counts a partly filled carton as a whole one, as before:
     *     5 packets of a carton that holds 25 are 1 carton of 0.1 CBM, so at $200 a CBM its 100 pieces carry $20, $0.20 a piece.
     * AR: البند اللي مو بكارتونة مشتركة يبقى مثل قبل، الكارتونة الناقصة تنحسب كاملة:
     *     5 باكيتات من كارتونة تشيل 25 هي كارتونة وحدة حجمها 0.1 CBM، فبسعر 200 $ للمتر قطعه الـ 100 تتحمل 20 $، يعني 0.20 $ للقطعة.
     */
    public function test_a_line_that_does_not_share_its_carton_still_counts_a_whole_carton(): void
    {
        $line = $this->addLine($this->invoice(), packets: 5);

        $this->assertEqualsWithDelta(1, $line->cartons_count, 0.000001);
        $this->assertEqualsWithDelta(0.1, $line->cbm, 0.000001);
        $this->assertEqualsWithDelta(20, $line->transport_cost_usd, 0.000001);
        $this->assertEqualsWithDelta(0.2, $line->transport_cost_per_piece_usd, 0.000001);
    }

    /**
     * EN: A line takes the space and the capacity of the shared carton it is in, and only the part its packets fill: with 5 packets
     *     of one item and 20 of another in a carton of 0.1 CBM that holds 25, the first is 0.2 of the carton, 0.02 CBM,
     *     so at $200 a CBM its 100 pieces carry $4, $0.04 a piece, and a piece bought at $1 costs $1.04 in the end.
     * AR: البند ياخذ حجم وتعبئة الكارتونة المشتركة اللي هو بيها، وبس الحصة اللي تمليها باكيتاته: 5 باكيتات من مادة و20 من مادة ثانية
     *     بكارتونة حجمها 0.1 CBM تشيل 25، فالأولى 0.2 من الكارتونة، يعني 0.02 CBM، فبسعر 200 $ للمتر قطعها الـ 100 تتحمل 4 $،
     *     يعني 0.04 $ للقطعة، والقطعة المشتراة بـ 1 $ كلفتها النهائية 1.04 $.
     */
    public function test_a_line_takes_its_part_of_the_shared_carton_it_is_in(): void
    {
        $invoice = $this->invoice();
        $carton = $this->sharedCarton($invoice, number: 1, holds: 25, cbm: 0.1);
        $line = $this->addLine($invoice, packets: 5, in: $carton);
        $this->addLine($invoice, packets: 20, in: $carton);

        $line->refresh();
        $this->assertEqualsWithDelta(25, $line->boxes_per_carton, 0.000001);
        $this->assertEqualsWithDelta(0.1, $line->carton_cbm, 0.000001);
        $this->assertEqualsWithDelta(0.2, $line->cartons_count, 0.000001);
        $this->assertEqualsWithDelta(0.02, $line->cbm, 0.000001);
        $this->assertEqualsWithDelta(4, $line->transport_cost_usd, 0.000001);
        $this->assertEqualsWithDelta(1.04, $line->final_unit_cost_usd, 0.000001);
    }

    /**
     * EN: The empty space of a shared carton is divided on the items in it, each by its packets: 7 and 9 packets in a carton that
     *     holds 25 count as one whole carton, 0.4375 and 0.5625 of it, so its $20 of transport is $8.75 and $11.25.
     * AR: فراغ الكارتونة المشتركة يتوزع على موادها، كل وحدة حسب باكيتاتها: 7 و9 باكيتات بكارتونة تشيل 25 تنحسب كارتونة كاملة،
     *     0.4375 و0.5625 منها، فنقلها 20 $ ينقسم 8.75 $ و11.25 $.
     */
    public function test_the_empty_space_of_a_shared_carton_is_divided_by_the_packets_of_each_line(): void
    {
        $invoice = $this->invoice();
        $carton = $this->sharedCarton($invoice, number: 1, holds: 25, cbm: 0.1);
        $first = $this->addLine($invoice, packets: 7, in: $carton);
        $second = $this->addLine($invoice, packets: 9, in: $carton);

        $this->assertPart($first, cartons: 0.4375, transport: 8.75);
        $this->assertPart($second, cartons: 0.5625, transport: 11.25);
        $this->assertEqualsWithDelta(0.1, $invoice->fresh()->cbm, 0.000001);
    }

    /**
     * EN: Each shared carton is counted alone, with its own space and only its own items: carton 1 (0.1 CBM, holds 25) has 10 packets
     *     of one item, and carton 2 (0.08 CBM, holds 20) has 6 and 4 packets of two. Each is a whole carton, though together they
     *     would fill only 0.9 of one: $20 on the item of the first, and $9.60 and $6.40 on the items of the second, 0.18 CBM in all.
     * AR: كل كارتونة مشتركة تنحسب وحدها، بحجمها وبموادها بس: كارتونة 1 (0.1 CBM، تشيل 25) بيها 10 باكيتات من مادة، وكارتونة 2
     *     (0.08 CBM، تشيل 20) بيها 6 و4 باكيتات من مادتين. كل وحدة كارتونة كاملة، مع إن مجموعهن سوا يملي 0.9 بس:
     *     20 $ على مادة الأولى، و9.60 $ و6.40 $ على مواد الثانية، والمجموع 0.18 CBM.
     */
    public function test_each_shared_carton_of_an_invoice_is_counted_alone(): void
    {
        $invoice = $this->invoice();
        $one = $this->sharedCarton($invoice, number: 1, holds: 25, cbm: 0.1);
        $two = $this->sharedCarton($invoice, number: 2, holds: 20, cbm: 0.08);
        $alone = $this->addLine($invoice, packets: 10, in: $one);
        $six = $this->addLine($invoice, packets: 6, in: $two);
        $four = $this->addLine($invoice, packets: 4, in: $two);

        $this->assertPart($alone, cartons: 1, transport: 20);
        $this->assertPart($six, cartons: 0.6, transport: 9.6);
        $this->assertPart($four, cartons: 0.4, transport: 6.4);
        $this->assertEqualsWithDelta(0.18, $invoice->fresh()->cbm, 0.000001);
    }

    /**
     * EN: Changing or deleting a line changes what the others in its carton carry, down to the cost of their stock, and leaves the other
     *     cartons as they are: with 10 and 10 packets of a carton that holds 25 a piece of the first costs $1.05, with 10 and 15 it is
     *     $1.04, and alone it is $1.10. The item alone in carton 2 costs $1.10 all along.
     * AR: تعديل أو حذف بند يغيّر اللي يتحمله الباقي بكارتونته، لحد كلفة مخزونهم، والكراتين الثانية تبقى مثل ما هي: 10 و10 باكيتات من
     *     كارتونة تشيل 25 يعني قطعة الأول 1.05 $، و10 و15 تصير 1.04 $، ووحده 1.10 $. والمادة اللي وحدها بكارتونة 2 تبقى 1.10 $ طول الوقت.
     */
    public function test_changing_a_line_updates_only_the_lines_of_its_shared_carton(): void
    {
        $invoice = $this->invoice();
        $one = $this->sharedCarton($invoice, number: 1, holds: 25, cbm: 0.1);
        $first = $this->addLine($invoice, packets: 10, in: $one);
        $second = $this->addLine($invoice, packets: 10, in: $one);
        $elsewhere = $this->addLine($invoice, packets: 10, in: $this->sharedCarton($invoice, number: 2, holds: 25, cbm: 0.1));
        $this->assertLineCosts($first, cartons: 0.5, finalPieceCost: 1.05);

        $second->update(['boxes_count' => 15, 'price' => 15 * 20 * 7]);
        $this->assertLineCosts($first, cartons: 0.4, finalPieceCost: 1.04);
        $this->assertLineCosts($elsewhere, cartons: 1, finalPieceCost: 1.10);

        $second->delete();
        $this->assertLineCosts($first, cartons: 1, finalPieceCost: 1.10);
        $this->assertLineCosts($elsewhere, cartons: 1, finalPieceCost: 1.10);
    }

    /**
     * EN: Changing the space of the shared carton changes the cost of the items in it: with 10 and 15 packets of a carton of 0.1 CBM,
     *     a piece of the first costs $1.04, and at 0.2 CBM it is $1.08.
     * AR: تعديل حجم الكارتونة المشتركة يغيّر كلفة المواد اللي بيها: 10 و15 باكيت بكارتونة حجمها 0.1 CBM، قطعة الأول 1.04 $،
     *     وإذا الحجم صار 0.2 CBM تصير 1.08 $.
     */
    public function test_changing_the_space_of_a_shared_carton_updates_the_cost_of_its_lines(): void
    {
        $invoice = $this->invoice();
        $carton = $this->sharedCarton($invoice, number: 1, holds: 25, cbm: 0.1);
        $first = $this->addLine($invoice, packets: 10, in: $carton);
        $this->addLine($invoice, packets: 15, in: $carton);
        $this->assertLineCosts($first, cartons: 0.4, finalPieceCost: 1.04);

        $carton->update(['carton_cbm' => 0.2]);

        $this->assertLineCosts($first, cartons: 0.4, finalPieceCost: 1.08);
        $this->assertEqualsWithDelta(0.2, $invoice->fresh()->cbm, 0.000001);
    }

    /**
     * EN: Moving a line to another shared carton divides both again: 5 packets leave carton 1, whose 20 packets then carry it alone,
     *     and join the 10 packets of carton 2, a third and two thirds of it. Taken out of any shared carton, the line is a whole carton.
     * AR: نقل بند لكارتونة مشتركة ثانية يوزع الثنتين من جديد: 5 باكيتات تطلع من كارتونة 1، فباكيتاتها الـ 20 تتحملها وحدها،
     *     وتدخل ويا 10 باكيتات بكارتونة 2، يعني ثلث وثلثين. وإذا انشال البند من كل الكراتين المشتركة يصير كارتونة كاملة.
     */
    public function test_moving_a_line_between_shared_cartons_divides_both_again(): void
    {
        $invoice = $this->invoice();
        $one = $this->sharedCarton($invoice, number: 1, holds: 25, cbm: 0.1);
        $two = $this->sharedCarton($invoice, number: 2, holds: 25, cbm: 0.1);
        $moved = $this->addLine($invoice, packets: 5, in: $one);
        $left = $this->addLine($invoice, packets: 20, in: $one);
        $joined = $this->addLine($invoice, packets: 10, in: $two);
        $this->assertPart($left, cartons: 0.8, transport: 16);

        $moved->fresh()->update(['shared_carton_id' => $two->id]);
        $this->assertPart($left, cartons: 1, transport: 20);
        $this->assertPart($moved, cartons: 0.333333, transport: 6.666667);
        $this->assertPart($joined, cartons: 0.666667, transport: 13.333333);

        $moved->fresh()->update(['shared_carton_id' => null]);
        $this->assertPart($moved, cartons: 1, transport: 20);
        $this->assertPart($joined, cartons: 1, transport: 20);
    }

    /**
     * EN: A line cannot be in a shared carton of another invoice.
     * AR: البند ما يصير بكارتونة مشتركة مال فاتورة ثانية.
     */
    public function test_a_line_cannot_be_in_a_shared_carton_of_another_invoice(): void
    {
        $carton = $this->sharedCarton($this->invoice(), number: 1, holds: 25, cbm: 0.1);
        $invoice = $this->invoice();

        try {
            $this->addLine($invoice, packets: 5, in: $carton);
            $this->fail('The line must be refused.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('shared_carton_id', $exception->errors());
        }

        $this->assertSame(0, $invoice->items()->count());
    }

    /**
     * EN: Checks a line's part of the cartons and the transport it carries in dollars.
     * AR: يتأكد من حصة البند من الكراتين والنقل اللي يتحمله بالدولار.
     */
    private function assertPart(InvoiceItem $line, float $cartons, float $transport): void
    {
        $line = $line->fresh();

        $this->assertEqualsWithDelta($cartons, $line->cartons_count, 0.000001);
        $this->assertEqualsWithDelta($transport, $line->transport_cost_usd, 0.000001);
    }

    /**
     * EN: Checks a line's part of the cartons, the final cost of its piece in dollars, and that its stock has that same cost.
     * AR: يتأكد من حصة البند من الكراتين، والكلفة النهائية لقطعته بالدولار، وإن مخزونه بنفس هاي الكلفة.
     */
    private function assertLineCosts(InvoiceItem $line, float $cartons, float $finalPieceCost): void
    {
        $line = $line->fresh();

        $this->assertEqualsWithDelta($cartons, $line->cartons_count, 0.000001);
        $this->assertEqualsWithDelta($finalPieceCost, $line->final_unit_cost_usd, 0.000001);
        $this->assertEqualsWithDelta($finalPieceCost, $line->batches()->sole()->purchase_price, 0.000001);
    }

    /**
     * EN: A purchase invoice at 7 yuan for a dollar and $200 for one CBM.
     * AR: فاتورة شراء بسعر 7 يوان للدولار و200 $ للمتر المكعب.
     */
    private function invoice(): Invoice
    {
        return Invoice::factory()->purchase()->create(['exchange_rate' => 7, 'cbm_price' => 200]);
    }

    /**
     * EN: Adds a shared carton to the invoice: its number, the packets it holds, and its space in CBM.
     * AR: يضيف كارتونة مشتركة للفاتورة: رقمها، وكم باكيت تشيل، وحجمها بالـ CBM.
     */
    private function sharedCarton(Invoice $invoice, int $number, float $holds, float $cbm): SharedCarton
    {
        return $invoice->sharedCartons()->create(['number' => $number, 'boxes_per_carton' => $holds, 'carton_cbm' => $cbm]);
    }

    /**
     * EN: Adds a line of a new item: the given packets of 20 pieces at 7 yuan a piece ($1), in the given shared carton,
     *     or in its own cartons of 0.1 CBM that hold 25 packets.
     * AR: يضيف بند لمادة جديدة: الباكيتات المحددة، كل باكيت 20 قطعة بـ 7 يوان للقطعة (1 $)، بالكارتونة المشتركة المحددة،
     *     أو بكراتينه هو حجمها 0.1 CBM وتشيل 25 باكيت.
     */
    private function addLine(Invoice $invoice, float $packets, ?SharedCarton $in = null): InvoiceItem
    {
        return InvoiceItem::factory()->create([
            'invoice_id' => $invoice->id,
            'specific_description_id' => Item::factory()->create()->specificDescription->id,
            'boxes_count' => $packets,
            'pieces_per_packet' => 20,
            'unit_cost' => 7,
            'price' => $packets * 20 * 7,
            ...($in === null ? ['boxes_per_carton' => 25, 'carton_cbm' => 0.1] : ['shared_carton_id' => $in->id]),
        ])->fresh();
    }
}
