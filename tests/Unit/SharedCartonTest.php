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
     * EN: A line in a shared carton takes only its part of the carton: 5 packets of a carton that holds 25 are 0.2 of a carton,
     *     0.02 CBM, so at $200 a CBM its 100 pieces carry $4, $0.04 a piece, and a piece bought at $1 costs $1.04 in the end.
     * AR: البند اللي بكارتونة مشتركة ياخذ حصته من الكارتونة بس: 5 باكيتات من كارتونة تشيل 25 هي 0.2 كارتونة،
     *     يعني 0.02 CBM، فبسعر 200 $ للمتر قطعه الـ 100 تتحمل 4 $، يعني 0.04 $ للقطعة، والقطعة المشتراة بـ 1 $ كلفتها النهائية 1.04 $.
     */
    public function test_a_line_in_a_shared_carton_takes_only_its_part_of_the_carton(): void
    {
        $line = $this->addLine($this->invoice(), packets: 5, sharesCarton: true);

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

        $this->assertEqualsWithDelta(0.4, $first->cartons_count, 0.000001);
        $this->assertEqualsWithDelta(0.6, $second->cartons_count, 0.000001);
        $this->assertEqualsWithDelta(1, $invoice->items()->sum('cartons_count'), 0.000001);
    }

    /**
     * EN: Taking a line out of the shared carton counts its carton whole again: 0.2 of a carton becomes 1 carton and $20 of transport.
     * AR: إذا انشال البند من الكارتونة المشتركة ترجع كارتونته تنحسب كاملة: 0.2 كارتونة تصير كارتونة وحدة ونقلها 20 $.
     */
    public function test_taking_a_line_out_of_the_shared_carton_counts_its_carton_whole_again(): void
    {
        $line = $this->addLine($this->invoice(), packets: 5, sharesCarton: true);

        $line->update(['shares_carton' => false]);

        $this->assertEqualsWithDelta(1, $line->fresh()->cartons_count, 0.000001);
        $this->assertEqualsWithDelta(20, $line->fresh()->transport_cost_usd, 0.000001);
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
