<?php

namespace App\Invoices;

use App\Admin\Pages\FinancialDashboard;
use App\Metrics\Currency;
use App\Metrics\FormattedValue;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\SpecificDescription;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;
use Illuminate\Validation\ValidationException;

class TransferToChina
{
    /**
     * Sends dollars from the accountant's box to China, where they were changed into the given yuan: an output invoice with no
     * images, with one line of the dollars under the transfer to China description, that keeps the yuan and the rate they make.
     * So the accountant's box goes down by the dollars and the yuan box goes up by the yuan, which cost those dollars.
     * It is saved once, when the yuan received are known, and the fee of the transfer is inside the dollars.
     * The actor needs both the transfer to China permission and invoice.create. The dollars and the yuan must be more than zero,
     * and the rate they make must be one that makes sense, so an amount typed wrong is caught.
     * Either everything is saved or nothing is.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function handle(User $actor, float $dollars, float $yuan, CarbonInterface|string $date, ?string $notes = null): Invoice
    {
        Gate::forUser($actor)->authorize('transferToChina', FinancialDashboard::class);
        Gate::forUser($actor)->authorize('create', Invoice::class);

        $dollars = round($dollars, 2);
        $yuan = round($yuan, 2);

        if ($dollars <= 0) {
            throw ValidationException::withMessages([
                'dollars' => __('invoices.validation.yuan_transfer_dollars_must_be_positive'),
            ]);
        }

        if ($yuan <= 0) {
            throw ValidationException::withMessages([
                'yuan' => __('invoices.validation.yuan_transfer_yuan_must_be_positive'),
            ]);
        }

        $rate = $yuan / $dollars;

        if ($rate < YuanBox::MIN_RATE || $rate > YuanBox::MAX_RATE) {
            throw ValidationException::withMessages([
                'yuan' => __('invoices.validation.yuan_transfer_rate_out_of_the_market', [
                    'rate' => Number::format($rate, maxPrecision: 2),
                    'min' => Number::format(YuanBox::MIN_RATE),
                    'max' => Number::format(YuanBox::MAX_RATE),
                ]),
            ]);
        }

        $description = SpecificDescription::forYuanTransfer()
            ?? throw ValidationException::withMessages([
                'description' => __('invoices.validation.yuan_transfer_description_missing'),
            ]);

        return DB::transaction(function () use ($actor, $dollars, $yuan, $rate, $date, $notes, $description): Invoice {
            $received = FormattedValue::of($yuan, Currency::ChineseYuan);

            $invoice = new Invoice([
                'name' => "{$description->name} - {$received->number} {$received->currency}",
                'type' => $description->generalDescription->type,
                'general_description_id' => $description->general_description_id,
                'user_id' => $actor->id,
                'date' => $date,
                'exchange_rate' => round($rate, 6),
                'images' => [],
                'notes' => $notes,
            ]);
            $invoice->forceFill(['amount_cny' => $yuan])->save();

            InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'specific_description_id' => $description->id,
                'price' => $dollars,
            ]);

            return $invoice;
        });
    }
}
