<?php

namespace Tests\Unit;

use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Item;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
     * EN: A line in a shared carton takes only its part of the carton: 5 packets of a carton that holds 25, with another item's 20 packets
     *     filling the rest, are 0.2 of a carton, 0.02 CBM, so at $200 a CBM its 100 pieces carry $4, $0.04 a piece,
     *     and a piece bought at $1 costs $1.04 in the end.
     * AR: البند اللي بكارتونة مشتركة ياخذ حصته من الكارتونة بس: 5 باكيتات من كارتونة تشيل 25، والباقي تمليه 20 باكيت من مادة ثانية،
     *     هي 0.2 كارتونة، يعني 0.02 CBM، فبسعر 200 $ للمتر قطعه الـ 100 تتحمل 4 $، يعني 0.04 $ للقطعة،
     *     والقطعة المشتراة بـ 1 $ كلفتها النهائية 1.04 $.
     */
    public function test_a_line_in_a_shared_carton_takes_only_its_part_of_the_carton(): void
    {
        $invoice = $this->invoice();
        $line = $this->addLine($invoice, packets: 5, sharesCarton: true);
        $this->addLine($invoice, packets: 20, sharesCarton: true);

        $line->refresh();
        $this->assertTrue($line->shares_carton);
        $this->assertEqualsWithDelta(0.2, $line->cartons_count, 0.000001);
        $this->assertEqualsWithDelta(0.02, $line->cbm, 0.000001);
        $this->assertEqualsWithDelta(4, $line->transport_cost_usd, 0.000001);
        $this->assertEqualsWithDelta(0.04, $line->transport_cost_per_piece_usd, 0.000001);
        $this->assertEqualsWithDelta(1.04, $line->final_unit_cost_usd, 0.000001);
    }

    /**
     * EN: Five items of 5 packets each share one carton of 25: together they are exactly 1 carton, 0.1 CBM, and $20 of transport
     *     on the invoice, not 5 cartons and $100.
     * AR: خمس مواد كل وحدة 5 باكيتات تتشارك كارتونة وحدة تشيل 25: سوا يطلعن كارتونة وحدة بالضبط، 0.1 CBM، ونقل الفاتورة 20 $،
     *     مو 5 كراتين و100 $.
     */
    public function test_the_lines_of_a_shared_carton_add_up_to_the_carton(): void
    {
        $invoice = $this->invoice();

        foreach (range(1, 5) as $ignored) {
            $this->addLine($invoice, packets: 5, sharesCarton: true);
        }

        $invoice->refresh();
        $this->assertEqualsWithDelta(1, $invoice->items()->sum('cartons_count'), 0.000001);
        $this->assertEqualsWithDelta(0.1, $invoice->cbm, 0.000001);
        $this->assertEqualsWithDelta(20, $invoice->transport_cost_usd, 0.000001);
    }

    /**
     * EN: Items packed differently share a carton by the part each fills: 10 packets of an item packed 25 a carton (0.4)
     *     and 12 packets of an item packed 20 a carton (0.6) fill one carton.
     * AR: المواد اللي تعبئتها مختلفة تتشارك الكارتونة بقد ما كل وحدة تملي منها: 10 باكيتات من مادة تعبئتها 25 بالكارتونة (0.4)
     *     و12 باكيت من مادة تعبئتها 20 بالكارتونة (0.6) يملن كارتونة وحدة.
     */
    public function test_items_packed_differently_share_a_carton_by_the_part_each_fills(): void
    {
        $invoice = $this->invoice();
        $first = $this->addLine($invoice, packets: 10, boxesPerCarton: 25, sharesCarton: true);
        $second = $this->addLine($invoice, packets: 12, boxesPerCarton: 20, sharesCarton: true);

        $this->assertEqualsWithDelta(0.4, $first->fresh()->cartons_count, 0.000001);
        $this->assertEqualsWithDelta(0.6, $second->fresh()->cartons_count, 0.000001);
        $this->assertEqualsWithDelta(1, $invoice->items()->sum('cartons_count'), 0.000001);
    }

    /**
     * EN: The empty space of a shared carton is divided on the items in it, each by the part it fills: 7 packets of an item packed 25
     *     a carton (0.28) and 9 packets of an item packed 20 a carton (0.45) fill 0.73 of a carton, which counts as a whole one.
     *     So they are 0.383562 and 0.616438 of it, and its $20 of transport is $7.67 on the first and $12.33 on the second.
     * AR: فراغ الكارتونة المشتركة يتوزع على المواد اللي بيها، كل وحدة بقد حصتها: 7 باكيتات من مادة تعبئتها 25 (0.28)
     *     و9 باكيتات من مادة تعبئتها 20 (0.45) يملن 0.73 كارتونة، وتنحسب كارتونة كاملة.
     *     فتصير حصصهن 0.383562 و0.616438، ونقلها 20 $ ينقسم 7.67 $ على الأولى و12.33 $ على الثانية.
     */
    public function test_the_empty_space_of_a_shared_carton_is_divided_by_the_part_each_line_fills(): void
    {
        $invoice = $this->invoice();
        $first = $this->addLine($invoice, packets: 7, boxesPerCarton: 25, sharesCarton: true);
        $second = $this->addLine($invoice, packets: 9, boxesPerCarton: 20, sharesCarton: true);

        $this->assertEqualsWithDelta(0.383562, $first->fresh()->cartons_count, 0.000001);
        $this->assertEqualsWithDelta(0.616438, $second->fresh()->cartons_count, 0.000001);
        $this->assertEqualsWithDelta(7.671233, $first->fresh()->transport_cost_usd, 0.000001);
        $this->assertEqualsWithDelta(12.328767, $second->fresh()->transport_cost_usd, 0.000001);
        $this->assertEqualsWithDelta(0.1, $invoice->fresh()->cbm, 0.000001);
        $this->assertEqualsWithDelta(20, $invoice->fresh()->transport_cost_usd, 0.000001);
    }

    /**
     * EN: Shared lines that fill more than one carton are rounded up together, not each alone: 1.2 and 1.1 cartons are 2.3,
     *     which counts as 3 cartons and $60 of transport, divided 1.565217 and 1.434783.
     * AR: البنود المشتركة اللي تملي أكثر من كارتونة تتقرّب لفوق سوا، مو كل بند وحده: 1.2 و1.1 كارتونة هي 2.3،
     *     وتنحسب 3 كراتين ونقلها 60 $، تنقسم 1.565217 و1.434783.
     */
    public function test_several_shared_cartons_are_rounded_up_together(): void
    {
        $invoice = $this->invoice();
        $first = $this->addLine($invoice, packets: 30, boxesPerCarton: 25, sharesCarton: true);
        $second = $this->addLine($invoice, packets: 22, boxesPerCarton: 20, sharesCarton: true);

        $this->assertEqualsWithDelta(1.565217, $first->fresh()->cartons_count, 0.000001);
        $this->assertEqualsWithDelta(1.434783, $second->fresh()->cartons_count, 0.000001);
        $this->assertEqualsWithDelta(60, $invoice->fresh()->transport_cost_usd, 0.000001);
    }

    /**
     * EN: A full shared carton stays one carton: 3, 6, 7, 7, and 7 packets of a carton that holds 30 add up to a hair over 1
     *     in the computer's arithmetic, and that must not become 2 cartons.
     * AR: الكارتونة المشتركة المليانة تبقى كارتونة وحدة: 3 و6 و7 و7 و7 باكيتات من كارتونة تشيل 30 يطلع مجموعهن بحساب الكمبيوتر
     *     أكثر من 1 بشعرة، وهذا ما لازم يصير كارتونتين.
     */
    public function test_a_full_shared_carton_does_not_become_two_by_a_rounding_error(): void
    {
        $invoice = $this->invoice();

        foreach ([3, 6, 7, 7, 7] as $packets) {
            $this->addLine($invoice, packets: $packets, boxesPerCarton: 30, sharesCarton: true);
        }

        $this->assertEqualsWithDelta(1, $invoice->items()->sum('cartons_count'), 0.000001);
        $this->assertEqualsWithDelta(20, $invoice->fresh()->transport_cost_usd, 0.000001);
    }

    /**
     * EN: Changing or deleting one shared line changes what the other carries, down to the cost of its stock: with 10 and 10 packets
     *     of a carton that holds 25 the first line is half the carton and its piece costs $1.05. When the second becomes 15 packets
     *     the first is 0.4 and its piece costs $1.04, and when the second is deleted the first carries the whole carton and its piece costs $1.10.
     * AR: تعديل أو حذف بند مشترك يغيّر اللي يتحمله البند الثاني، لحد كلفة مخزونه: 10 و10 باكيتات من كارتونة تشيل 25
     *     يعني البند الأول نص الكارتونة وقطعته كلفتها 1.05 $. إذا الثاني صار 15 باكيت يصير الأول 0.4 وقطعته 1.04 $،
     *     وإذا انحذف الثاني يتحمل الأول الكارتونة كاملة وقطعته تصير 1.10 $.
     */
    public function test_changing_a_shared_line_updates_the_cost_of_the_others(): void
    {
        $invoice = $this->invoice();
        $first = $this->addLine($invoice, packets: 10, sharesCarton: true);
        $second = $this->addLine($invoice, packets: 10, sharesCarton: true);
        $this->assertLineCosts($first, cartons: 0.5, finalPieceCost: 1.05);

        $second->update(['boxes_count' => 15, 'price' => 15 * 20 * 7]);
        $this->assertLineCosts($first, cartons: 0.4, finalPieceCost: 1.04);

        $second->delete();
        $this->assertLineCosts($first, cartons: 1, finalPieceCost: 1.10);
        $this->assertEqualsWithDelta(20, $invoice->fresh()->transport_cost_usd, 0.000001);
    }

    /**
     * EN: Taking a line out of the shared carton counts a whole carton for it, and the line left behind carries the shared carton alone:
     *     5 and 20 packets of a carton that holds 25 go from $4 and $16 of transport to $20 each.
     * AR: إذا انشال البند من الكارتونة المشتركة تنحسب إله كارتونة كاملة، والبند الباقي يتحمل الكارتونة المشتركة وحده:
     *     5 و20 باكيت من كارتونة تشيل 25 يتحول نقلهن من 4 $ و16 $ إلى 20 $ لكل واحد.
     */
    public function test_taking_a_line_out_of_the_shared_carton_counts_a_whole_carton_for_each(): void
    {
        $invoice = $this->invoice();
        $taken = $this->addLine($invoice, packets: 5, sharesCarton: true);
        $left = $this->addLine($invoice, packets: 20, sharesCarton: true);

        $taken->fresh()->update(['shares_carton' => false]);

        $this->assertEqualsWithDelta(1, $taken->fresh()->cartons_count, 0.000001);
        $this->assertEqualsWithDelta(20, $taken->fresh()->transport_cost_usd, 0.000001);
        $this->assertEqualsWithDelta(1, $left->fresh()->cartons_count, 0.000001);
        $this->assertEqualsWithDelta(20, $left->fresh()->transport_cost_usd, 0.000001);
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
     * EN: Adds a line of a new item: the given packets of 20 pieces at 7 yuan a piece ($1), in cartons of 0.1 CBM that hold
     *     the given packets, in a shared carton or not.
     * AR: يضيف بند لمادة جديدة: الباكيتات المحددة، كل باكيت 20 قطعة بـ 7 يوان للقطعة (1 $)، بكراتين حجمها 0.1 CBM تشيل
     *     الباكيتات المحددة، بكارتونة مشتركة أو لا.
     */
    private function addLine(Invoice $invoice, float $packets, float $boxesPerCarton = 25, bool $sharesCarton = false): InvoiceItem
    {
        return InvoiceItem::factory()->create([
            'invoice_id' => $invoice->id,
            'specific_description_id' => Item::factory()->create()->specificDescription->id,
            'boxes_count' => $packets,
            'pieces_per_packet' => 20,
            'boxes_per_carton' => $boxesPerCarton,
            'carton_cbm' => 0.1,
            'unit_cost' => 7,
            'price' => $packets * 20 * 7,
            'shares_carton' => $sharesCarton,
        ])->fresh();
    }
}
