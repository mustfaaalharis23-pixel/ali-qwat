<?php

namespace App\Invoices;

use App\Metrics\Currency;
use App\Metrics\FormattedValue;
use App\Metrics\Period;
use App\Models\Invoice;
use App\Models\Payoff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The yuan box: the yuan held in China for paying the suppliers. Yuan come in with the transfers to China and go out with the
 * payoffs of the purchase invoices, so nothing is written down for the box itself: it is always worked out again.
 * The box also knows what its yuan cost in dollars: the dollars of the transfers minus what the payoffs took at the box's
 * average, which every payoff keeps. This is the only definition of the yuan box.
 */
class YuanBox
{
    /**
     * The lowest and highest yuan for one dollar that make sense, so an amount typed wrong is caught.
     */
    public const float MIN_RATE = 5;

    public const float MAX_RATE = 10;

    /**
     * The yuan in the box now, or at the end of the given moment: the yuan of the transfers minus the payoffs, each on its own date.
     */
    public function yuan(?CarbonImmutable $at = null): float
    {
        return $this->inMinusOut('amount_cny', 'amount', $at);
    }

    /**
     * What the yuan in the box cost in dollars, now or at the end of the given moment: the dollars of the transfers minus
     * what the payoffs cost, each on its own date.
     */
    public function cost(?CarbonImmutable $at = null): float
    {
        return $this->inMinusOut('amount', 'cost_usd', $at);
    }

    /**
     * The sum of a column of the transfers minus the sum of a column of the payoffs, each dated up to the moment, in one query.
     */
    private function inMinusOut(string $transferColumn, string $payoffColumn, ?CarbonImmutable $at): float
    {
        $upTo = new Period(null, $at);

        $sums = DB::query()
            ->selectSub($upTo->applyTo(Invoice::query()->yuanTransfers(), 'date')->selectRaw("COALESCE(SUM({$transferColumn}), 0)"), 'came_in')
            ->selectSub($upTo->applyTo(Payoff::query(), 'date')->selectRaw("COALESCE(SUM({$payoffColumn}), 0)"), 'went_out')
            ->first();

        return round((float) $sums->came_in - (float) $sums->went_out, 2);
    }

    /**
     * The yuan one dollar bought on average, of everything in the box now, or null for a box without yuan.
     */
    public function averageRate(): ?float
    {
        $yuan = $this->yuan();
        $cost = $this->cost();

        return $yuan > 0 && $cost > 0 ? $yuan / $cost : null;
    }

    /**
     * What the payoff's yuan cost in dollars, at the box's average: its share of the box's cost, and all of it when the payoff
     * empties the box, so no cent is ever left on an empty box. A payoff being changed is first put back in the box.
     * Yuan the box cannot cover (which the screens refuse) cost what the invoice's own rate says, so they have no exchange difference.
     */
    public function costOf(Payoff $payoff, bool $isAlreadyInTheBox): float
    {
        $yuan = (float) $payoff->amount;
        $boxYuan = $this->yuan() + ($isAlreadyInTheBox ? (float) $payoff->getOriginal('amount') : 0);
        $boxCost = $this->cost() + ($isAlreadyInTheBox ? (float) $payoff->getOriginal('cost_usd') : 0);

        if ($boxYuan <= 0 || $yuan > $boxYuan + 0.004) {
            $rate = (float) Invoice::withTrashed()->whereKey($payoff->invoice_id)->value('exchange_rate');

            return $rate > 0 ? round($yuan / $rate, 2) : 0.0;
        }

        return abs($yuan - $boxYuan) < 0.005 ? round($boxCost, 2) : round($yuan * $boxCost / $boxYuan, 2);
    }

    /**
     * The box must hold the yuan a payoff takes. A payoff being changed already holds its old yuan, which count as in the box.
     *
     * @throws ValidationException
     */
    public function ensureCovers(float $yuan, string $field = 'amount', float $alreadyTaken = 0): void
    {
        $available = round($this->yuan() + $alreadyTaken, 2);

        if ($yuan <= $available + 0.004) {
            return;
        }

        $formatted = FormattedValue::of(max($available, 0), Currency::ChineseYuan);

        throw ValidationException::withMessages([
            $field => __('invoices.validation.payoff_exceeds_the_yuan_box', ['yuan' => "{$formatted->number} {$formatted->currency}"]),
        ]);
    }
}
