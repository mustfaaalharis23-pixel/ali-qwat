<?php

namespace App\Http\Controllers\Admin\Dashboard;

use App\Admin\Pages\FinancialDashboard;
use App\Admin\Pages\MonitoringDashboard;
use App\Http\Controllers\Controller;
use App\Invoices\TransferCashierMoney;
use App\Invoices\TransferToChina;
use App\Invoices\YuanBox;
use App\Lenses\InactiveItemsWithStockLens;
use App\Lenses\ItemsSoldAtALossLens;
use App\Lenses\ItemsWithALowMarginLens;
use App\Lenses\ItemsWithANegativeQuantityLens;
use App\Lenses\ItemsWithoutSalesLens;
use App\Lenses\ItemsWithoutSupplierLens;
use App\Lenses\Lens;
use App\Metrics\Cards\AccountantBalanceMetric;
use App\Metrics\Cards\CashSalesBoxMetric;
use App\Metrics\Cards\GeneralExpensesMetric;
use App\Metrics\Cards\HeldPaymentsBoxMetric;
use App\Metrics\Cards\InvoiceCountMetric;
use App\Metrics\Cards\PostpaidSalesBoxMetric;
use App\Metrics\Cards\PurchaseExpensesMetric;
use App\Metrics\Cards\RevenuesMetric;
use App\Metrics\Cards\StockValueMetric;
use App\Metrics\Cards\TotalDebtMetric;
use App\Metrics\Cards\ValueMetric;
use App\Metrics\Currency;
use App\Metrics\FormattedValue;
use App\Metrics\HasSources;
use App\Metrics\YuanBoxSources;
use App\Models\CustomerPayment;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\User;
use App\Orders\WeeklyPaymentReminders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;

/**
 * The dashboards of the admin application: the financial cards, the monitoring lens counts, the cashier money transfer,
 * and the weekly payment reminders of the home page. The numbers come from the cards of app/Metrics/Cards and the lenses of app/Lenses.
 */
class DashboardController extends Controller
{
    /**
     * The financial cards by their key, in the order the dashboard shows them.
     *
     * @var array<string, class-string<ValueMetric>>
     */
    public const FINANCIAL_CARDS = [
        'accountant_balance' => AccountantBalanceMetric::class,
        'cash_sales_box' => CashSalesBoxMetric::class,
        'postpaid_sales_box' => PostpaidSalesBoxMetric::class,
        'held_payments_box' => HeldPaymentsBoxMetric::class,
        'general_expenses' => GeneralExpensesMetric::class,
        'purchase_expenses' => PurchaseExpensesMetric::class,
        'revenues' => RevenuesMetric::class,
        'invoice_count' => InvoiceCountMetric::class,
        'total_debt' => TotalDebtMetric::class,
        'stock_value' => StockValueMetric::class,
    ];

    /**
     * The lenses the monitoring dashboard counts.
     *
     * @var list<class-string<Lens>>
     */
    private const LENSES = [
        ItemsWithoutSupplierLens::class,
        InactiveItemsWithStockLens::class,
        ItemsWithANegativeQuantityLens::class,
        ItemsSoldAtALossLens::class,
        ItemsWithALowMarginLens::class,
        ItemsWithoutSalesLens::class,
    ];

    /**
     * The financial dashboard: its cards' keys, and whether the cashier money transfer card shows.
     */
    public function financial(): JsonResponse
    {
        Gate::authorize('viewAny', FinancialDashboard::class);

        return response()->json([
            'title' => __('filament/pages/financial_dashboard.title'),
            'cards' => array_keys(self::FINANCIAL_CARDS),
            'can_transfer_cashier_money' => Gate::allows('transferCashierMoney', FinancialDashboard::class),
        ]);
    }

    /**
     * One financial card at the chosen range.
     */
    public function metric(Request $request, string $key): JsonResponse
    {
        return response()->json(['key' => $key, ...$this->financialCard($key)->toPayload($request->query('range'))]);
    }

    /**
     * Where a financial card's number comes from, at the chosen range, for a card that can show it.
     */
    public function metricSources(Request $request, string $key): JsonResponse
    {
        return response()->json($this->cardWithSources($request, $key)->sources());
    }

    /**
     * The rows behind one line of a financial card's sources.
     */
    public function metricSourceRows(Request $request, string $key): JsonResponse
    {
        return $this->sourceRows($request, $this->cardWithSources($request, $key));
    }

    /**
     * Where the yuan box's number comes from.
     */
    public function yuanBoxSources(): JsonResponse
    {
        Gate::authorize('viewAny', FinancialDashboard::class);

        return response()->json((new YuanBoxSources)->sources());
    }

    /**
     * The transfers to China behind the yuan box's sources.
     */
    public function yuanBoxSourceRows(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', FinancialDashboard::class);

        return $this->sourceRows($request, new YuanBoxSources);
    }

    /**
     * The financial card under that key, once the user may see the financial dashboard.
     */
    private function financialCard(string $key): ValueMetric
    {
        Gate::authorize('viewAny', FinancialDashboard::class);
        abort_unless(array_key_exists($key, self::FINANCIAL_CARDS), 404);

        return app(self::FINANCIAL_CARDS[$key]);
    }

    /**
     * The financial card under that key at the chosen range, when it can show where its number comes from.
     */
    private function cardWithSources(Request $request, string $key): ValueMetric&HasSources
    {
        $card = $this->financialCard($key);
        abort_unless($card instanceof HasSources, 404);
        $card->range = $request->query('range');

        return $card;
    }

    /**
     * The rows behind the asked line of those sources, and whether the user may open the invoices they link to.
     */
    private function sourceRows(Request $request, HasSources $sources): JsonResponse
    {
        $request->validate(['group' => ['required', 'integer'], 'line' => ['required', 'integer']]);

        return response()->json([
            ...$sources->sourceRows($request->integer('group'), $request->integer('line')),
            'can_open' => Gate::allows('viewAny', Invoice::class),
        ]);
    }

    /**
     * Everyone who holds money (every cashier, and anyone else with dinars from a cash sale), with the money on each, for the cashier money transfer card.
     */
    public function cashiers(): JsonResponse
    {
        Gate::authorize('transferCashierMoney', FinancialDashboard::class);

        $transfer = new TransferCashierMoney;

        return response()->json([
            'label' => __('metrics.cards.cashier_money_transfer'),
            'explanation' => __('metrics.cards_info.cashier_money_transfer.explanation'),
            'example' => __('metrics.cards_info.cashier_money_transfer.example'),
            'description' => $transfer->description()?->name,
            'can_transfer' => Gate::allows('create', Invoice::class),
            'rate' => Order::latestDinarRate(),
            'cashiers' => $transfer->holders()
                ->map(function (User $cashier) use ($transfer): array {
                    $dinars = $transfer->dinarsOn($cashier);
                    $money = $transfer->moneyOn($cashier);
                    $dollars = $transfer->dollarsOn($cashier);

                    return [
                        'id' => $cashier->id,
                        'name' => $cashier->name,
                        'dinars' => $dinars,
                        'dinars_text' => FormattedValue::of($dinars, Currency::IraqiDinar)->number.' '.Currency::IraqiDinar->symbol(),
                        'money' => $money,
                        'money_text' => FormattedValue::of($money, Currency::UsDollar)->number,
                        'dollars' => $dollars,
                        ...$transfer->heldBreakdownOf($cashier),
                    ];
                })
                ->all(),
        ]);
    }

    /**
     * Moves all the money on a cashier to the accountant's box: the dinars as the dollars they were changed into, which are typed
     * only when dinars are on them, and the held dollars of the payments as they are. The rules are TransferCashierMoney's.
     */
    public function transfer(Request $request): JsonResponse
    {
        Gate::authorize('transferCashierMoney', FinancialDashboard::class);

        $cashier = User::query()->findOrFail($request->validate(['cashier_id' => ['required', 'integer']])['cashier_id']);
        $transfer = new TransferCashierMoney;
        $dinars = $transfer->dinarsOn($cashier);
        $dollars = $transfer->dollarsOn($cashier);

        $data = $request->validate(
            ['dollars' => [$dinars > 0 ? 'required' : 'nullable', 'numeric', 'gt:0']],
            attributes: ['dollars' => __('metrics.cashier_money_transfer.dollars')],
        );

        $invoice = $transfer->handle($request->user(), $cashier, isset($data['dollars']) ? (float) $data['dollars'] : null, today());
        $amount = fn (float $value, Currency $currency): string => FormattedValue::of($value, $currency)->number.' '.$currency->symbol();

        return response()->json([
            'message' => __('metrics.cashier_money_transfer.'.match (true) {
                $dinars > 0 && $dollars > 0 => 'transferred_both',
                $dinars > 0 => 'transferred',
                default => 'transferred_payments',
            }, [
                'dinars' => $amount($dinars, Currency::IraqiDinar),
                'dollars' => $amount((float) $invoice->fresh()->amount, Currency::UsDollar),
                'payments' => $amount($dollars, Currency::UsDollar),
                'cashier' => $cashier->name,
            ]),
        ]);
    }

    /**
     * The yuan box card: the yuan held in China for the suppliers, what they cost in dollars, and the average rate they were
     * bought at, with whether the user may send dollars to China. It shows to whoever sees the financial dashboard.
     */
    public function yuanBox(): JsonResponse
    {
        Gate::authorize('viewAny', FinancialDashboard::class);

        $box = new YuanBox;
        $yuan = $box->yuan();
        $cost = $box->cost();
        $rate = $box->averageRate();

        return response()->json([
            'label' => __('metrics.cards.yuan_box'),
            'explanation' => __('metrics.cards_info.yuan_box.explanation'),
            'example' => __('metrics.cards_info.yuan_box.example'),
            'yuan' => $yuan,
            'yuan_text' => FormattedValue::of($yuan, Currency::ChineseYuan)->number,
            'cost' => $cost,
            'cost_text' => FormattedValue::of($cost, Currency::UsDollar)->number,
            'average_rate' => $rate,
            'average_rate_text' => $rate === null ? null : Number::format($rate, maxPrecision: 4),
            'min_rate' => YuanBox::MIN_RATE,
            'max_rate' => YuanBox::MAX_RATE,
            'can_transfer' => Gate::allows('transferToChina', FinancialDashboard::class) && Gate::allows('create', Invoice::class),
        ]);
    }

    /**
     * Sends dollars from the accountant's box to China, changed into the yuan received. The rules are TransferToChina's.
     */
    public function transferToChina(Request $request): JsonResponse
    {
        Gate::authorize('transferToChina', FinancialDashboard::class);

        $data = $request->validate(
            ['dollars' => ['required', 'numeric', 'gt:0'], 'yuan' => ['required', 'numeric', 'gt:0'], 'notes' => ['nullable', 'string', 'max:65535']],
            attributes: ['dollars' => __('metrics.yuan_box.dollars'), 'yuan' => __('metrics.yuan_box.yuan'), 'notes' => __('metrics.yuan_box.notes')],
        );

        (new TransferToChina)->handle($request->user(), (float) $data['dollars'], (float) $data['yuan'], today(), $data['notes'] ?? null);

        return response()->json([
            'message' => __('metrics.yuan_box.transferred', [
                'dollars' => FormattedValue::of((float) $data['dollars'], Currency::UsDollar)->number.' '.Currency::UsDollar->symbol(),
                'yuan' => FormattedValue::of((float) $data['yuan'], Currency::ChineseYuan)->number.' '.Currency::ChineseYuan->symbol(),
            ]),
        ], 201);
    }

    /**
     * The monitoring dashboard: a card for every lens the user may open, the ones that need attention first.
     */
    public function monitoring(): JsonResponse
    {
        Gate::authorize('viewAny', MonitoringDashboard::class);

        [$needAttention, $calm] = collect(self::LENSES)
            ->filter(fn (string $lens): bool => $lens::canAccess())
            ->map(function (string $lens): array {
                $count = $lens::count();

                return [
                    'key' => $lens::uriKey(),
                    'label' => $lens::label(),
                    'explanation' => $lens::explanation(),
                    'guidance' => $lens::guidance(),
                    'count' => $count,
                    'number' => FormattedValue::of($count)->number,
                    'path' => '/lenses/'.$lens::uriKey(),
                    'needs_attention' => $count > 0,
                ];
            })
            ->partition(fn (array $card): bool => $card['needs_attention']);

        return response()->json([
            'title' => __('filament/pages/monitoring_dashboard.title'),
            'cards' => $needAttention->merge($calm)->values(),
        ]);
    }

    /**
     * The weekly payment reminders of today for the home page: every order with a weekly payment that is not fully paid,
     * the late ones first. The page groups them by customer. Only a user who may see the customer payments gets them,
     * and only one who may record a payment gets the pay buttons.
     */
    public function reminders(): JsonResponse
    {
        if (! Gate::allows('viewAny', CustomerPayment::class)) {
            return response()->json(['visible' => false, 'rows' => [], 'can_pay' => false]);
        }

        $rows = (new WeeklyPaymentReminders)->ordersOn(today())->map(fn (array $row): array => [
            'order_id' => $row['order']->id,
            'customer_id' => $row['order']->customer_id,
            'customer' => $row['order']->customer?->name,
            'phone' => $row['order']->customer?->phone,
            'weekly_payment' => (float) $row['order']->weekly_payment,
            'late' => round($row['late'], 2),
            'late_since' => $row['late_since']?->toDateString(),
            'days_late' => $row['late_since'] === null ? null : (int) $row['late_since']->diffInDays(today()),
            'next_due_date' => $row['next_due_date']?->toDateString(),
            'next_amount' => round($row['next_amount'], 2),
            'remaining' => round($row['remaining'], 2),
            'weeks_left' => $row['weeks_left'],
            'is_due_today' => ($row['next_due_date']?->isToday() ?? false) && $row['next_amount'] > 0.0001,
        ]);

        return response()->json([
            'visible' => true,
            'rows' => $rows->values(),
            'can_pay' => Gate::allows('create', CustomerPayment::class),
        ]);
    }
}
