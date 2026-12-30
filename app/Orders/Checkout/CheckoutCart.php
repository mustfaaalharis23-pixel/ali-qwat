<?php

namespace App\Orders\Checkout;

use App\Enums\InvoiceStage;
use App\Enums\OrderSaleType;
use App\Enums\Package;
use App\Http\Resources\Admin\Sales\SalesPayload;
use App\Metrics\Currency;
use App\Metrics\FormattedValue;
use App\Models\Color;
use App\Models\Item;
use App\Models\LensPower;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Number;
use Illuminate\Validation\Rule;

/**
 * The cart of a sale, built the way the app's checkout is: the seller searches the items, chooses a power and the colors of
 * its packets on an item's card, and types the whole packets; the cart beside them shows each line with its pieces, its
 * dozens at the price of a dozen, and the total, with one discount off the whole sale (an amount, or a percent).
 * The admin application posts the cart, and the item cards and the cart summary are worked out here.
 * A new sale and the edit of a saved order share it. On an edit, the order's own lines are counted as available to it,
 * because their pieces are already out of the stock, and they keep the price they were sold at.
 * A retail sale is built the same way in pieces: the cards show the whole packets and the loose pieces of an opened packet,
 * the seller enters the number of pieces, and each new line takes its price from the item.
 */
class CheckoutCart
{
    /**
     * The name the seller searches the items by.
     */
    private string $itemSearch = '';

    /**
     * The category the seller shows the items of; null shows every category.
     */
    private ?int $itemCategoryId = null;

    /**
     * The dozens on the way of the items listed, by the stage of their purchase invoices, read once for the whole list.
     *
     * @var array<int, array<string, float>>
     */
    private array $incomingDozensByStage = [];

    /**
     * The sale being built, keyed by the item and its packet type ("item#power|colors"): each line an item at a power with the
     * colors of its packets, and its whole packets, or on a retail sale its pieces of the selected color.
     *
     * @var array<string, array{item_id: int, lens_power_id: ?int, colors: list<array{color_id: int, pieces: float}>, packets: int, pieces: int, sold_color_id: ?int}>
     */
    private array $cart = [];

    /**
     * Whether the sale is wholesale or retail. An order being edited keeps its own.
     */
    private OrderSaleType $saleType = OrderSaleType::Wholesale;

    /**
     * The discount off the whole sale as the seller typed it in dollars. Not used while a percent is typed.
     */
    private float $cartDiscount = 0;

    /**
     * The discount off the whole sale as the seller typed it in percent, or null when it is typed in dollars.
     * A percent follows the cart: add or take out packets and the discount changes with them.
     */
    private ?float $cartDiscountPercent = null;

    /**
     * The dollar rate in dinars the seller typed, or null to show the order's own rate (or the rate of the last sale).
     */
    private ?float $dinarRate = null;

    /**
     * The discount off the whole sale as the seller typed it in dinars, or null when it was not typed in dinars.
     */
    private ?float $cartDiscountDinars = null;

    /**
     * The power the seller is on for each item, by item id: a power's id, or "none" for the packets without a power.
     *
     * @var array<string, int|string>
     */
    private array $chosenPowers = [];

    /**
     * The packet type the seller is on for each item at each power, keyed by "item|power".
     *
     * @var array<string, string>
     */
    private array $chosenTypes = [];

    /**
     * The order's saved lines, read once.
     *
     * @var array<string, array{item_id: int, lens_power_id: ?int, colors: list<array{color_id: int, pieces: float}>, pieces: int, packets: int, price: float, cost_price: float, sold_color_id: ?int, total_dinars: ?float, display_piece_price_dinars: ?float}>|null
     */
    private ?array $savedLines = null;

    /**
     * The items of the cart with their stock, read once.
     *
     * @var Collection<int, Item>|null
     */
    private ?Collection $cartItems = null;

    public function __construct(private readonly ?Order $order = null) {}

    /**
     * The cart from the request: its lines, its discount (an amount, or a percent when one is given), the item search,
     * and the power and packet type each item card is on.
     *
     * @param  array<string, mixed>  $input
     */
    public static function from(array $input, ?Order $order = null): self
    {
        $cart = new self($order);
        $requestedType = $input['sale_type'] ?? null;
        $cart->saleType = $order?->sale_type ?? (is_string($requestedType) ? OrderSaleType::tryFrom($requestedType) : null) ?? OrderSaleType::Wholesale;
        $lines = $input['cart'] ?? $input['lines'] ?? [];
        $cart->validateLines($requestedType, $lines);
        $retail = $cart->isRetail();
        $cart->itemSearch = trim((string) ($input['search'] ?? ''));
        $cart->itemCategoryId = filled($input['item_category_id'] ?? null) ? (int) $input['item_category_id'] : null;
        $cart->cartDiscount = max(0.0, (float) ($input['discount'] ?? 0));
        $cart->cartDiscountPercent = isset($input['discount_percent']) && $input['discount_percent'] !== '' && $input['discount_percent'] !== null
            ? min(100.0, max(0.0, (float) $input['discount_percent']))
            : null;
        $cart->dinarRate = isset($input['dinar_rate']) && is_numeric($input['dinar_rate']) ? (float) $input['dinar_rate'] : null;
        $cart->cartDiscountDinars = isset($input['discount_dinars']) && is_numeric($input['discount_dinars']) ? max(0.0, (float) $input['discount_dinars']) : null;
        $cart->chosenPowers = array_map(fn (mixed $power): int|string => $power === 'none' || $power === null ? 'none' : (int) $power, (array) ($input['chosen_powers'] ?? []));
        $cart->chosenTypes = array_map('strval', (array) ($input['chosen_types'] ?? []));

        foreach ($lines as $line) {
            $lensPowerId = filled($line['lens_power_id'] ?? null) ? (int) $line['lens_power_id'] : null;
            $colors = Item::colorMix(is_array($line['colors'] ?? null) ? $line['colors'] : []);
            $soldColorId = $retail && filled($line['sold_color_id'] ?? null) ? (int) $line['sold_color_id'] : null;
            $key = self::lineKey((int) $line['item_id'], $lensPowerId, $colors, $soldColorId);

            $cart->cart[$key] = [
                'item_id' => (int) $line['item_id'],
                'lens_power_id' => $lensPowerId,
                'colors' => $colors,
                'sold_color_id' => $soldColorId,
                'packets' => $retail ? 0 : ($cart->cart[$key]['packets'] ?? 0) + (int) $line['packets'],
                'pieces' => $retail ? ($cart->cart[$key]['pieces'] ?? 0) + (int) $line['pieces'] : 0,
            ];
        }

        return $cart;
    }

    private function validateLines(mixed $requestedType, mixed $lines): void
    {
        $unit = $this->isRetail() ? 'pieces' : 'packets';
        $otherUnit = $this->isRetail() ? 'packets' : 'pieces';
        $unitMessage = __("orders.validation.{$this->saleType->value}_line_unit");

        Validator::validate(['sale_type' => $requestedType, 'lines' => $lines], [
            'sale_type' => ['nullable', $this->order === null ? Rule::enum(OrderSaleType::class) : Rule::in([$this->saleType->value])],
            'lines' => ['array', 'list'],
            'lines.*.item_id' => ['required', 'integer'],
            'lines.*.piece_price' => ['prohibited'],
            "lines.*.{$unit}" => ['bail', "required_without:lines.*.{$otherUnit}", 'nullable', 'integer', 'min:1'],
            "lines.*.{$otherUnit}" => ['prohibited'],
        ], [
            'sale_type.in' => __('filament/resources/order.checkout.sale_type_locked'),
            'lines.*.piece_price.prohibited' => __('orders.validation.price_from_item'),
            "lines.*.{$unit}.*" => $unitMessage,
            "lines.*.{$otherUnit}.prohibited" => $unitMessage,
        ], [
            'sale_type' => __('filament/resources/order.fields.sale_type'),
            'lines' => __('filament/resources/order.fields.items'),
        ]);
    }

    /**
     * The order's saved lines, keyed like the cart, each with its pieces, packets, and the price it was sold at.
     *
     * @return array<string, array{item_id: int, lens_power_id: ?int, colors: list<array{color_id: int, pieces: float}>, pieces: int, packets: int, price: float, cost_price: float, sold_color_id: ?int, total_dinars: ?float, display_piece_price_dinars: ?float}>
     */
    public function savedLines(): array
    {
        return $this->linesOfThisOrder();
    }

    /**
     * Whether the cart has no lines.
     */
    public function isEmpty(): bool
    {
        return $this->cart === [];
    }

    /**
     * The cart's lines as the checkout takes them.
     *
     * @return list<CheckoutLine>
     */
    public function lines(): array
    {
        return $this->checkoutLines();
    }

    /**
     * The cart summary, each line with the packets left of its type, so the browser keeps the packets within the stock.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $summary = $this->cartSummary();

        $summary['lines'] = array_map(function (array $line): array {
            $cartLine = $this->cart[$line['key']];
            $left = $this->packetsLeftOf($cartLine);

            return [
                ...$line,
                'item_id' => $cartLine['item_id'],
                'lens_power_id' => $cartLine['lens_power_id'],
                'colorIds' => $cartLine['colors'],
                'soldColorId' => $cartLine['sold_color_id'],
                'packetsLeft' => $left['packets'],
                'piecesLeft' => $left['pieces'],
                'dozensLeft' => $this->number($left['dozens']),
            ];
        }, $summary['lines']);

        return $summary;
    }

    /**
     * The items the seller searches, as the cards show them: the active items with a packet size, the order's own items first on an
     * edit, then the ones in stock, each with its powers and the color mixes at the power it is on, the type it is on, and the
     * packets of it already in the cart.
     *
     * @return list<array<string, mixed>>
     */
    public function checkoutItems(): array
    {
        $ownItemIds = array_values(array_unique(array_map('intval', array_column($this->linesOfThisOrder(), 'item_id'))));

        $items = Item::query()
            ->active()
            ->whereNotNull('pieces_per_packet')
            ->when(filled($this->itemSearch), fn ($query) => $query->whereLike('name', '%'.trim($this->itemSearch).'%'))
            ->when($this->itemCategoryId !== null, fn ($query) => $query->where('item_category_id', $this->itemCategoryId))
            ->when($ownItemIds !== [], fn ($query) => $query->orderByRaw('CASE WHEN id IN ('.implode(',', $ownItemIds).') THEN 0 ELSE 1 END'))
            ->orderByRaw('available_quantity <= 0')
            ->orderBy('name')
            ->limit(30)
            ->with(Item::stockRelations())
            ->get();

        $this->incomingDozensByStage = Item::incomingDozensByStage($items->modelKeys());

        return $items->map(fn (Item $item): array => $this->itemCard($item))->all();
    }

    /**
     * The cart as it is shown: each line with its item, power, colors, packets, pieces, dozens, price of a dozen, and total,
     * and the sale's total before its discount, its discount (and the percent it was typed as), and what it comes to. A line the order already had keeps the price it was sold at; any other takes its item's sale price.
     * The totals come from the pieces, so a dozen that is not whole never shifts them.
     *
     * @return array{quoteToken: string, lines: list<array<string, mixed>>, subtotal: float, subtotalText: string, discount: float, discountText: string, discountPercent: ?float, losingItems: list<string>, total: float, totalText: string, dinarRate: float, subtotalDinars: float, subtotalDinarsText: string, discountDinars: float, discountDinarsText: string, totalDinars: float, totalDinarsText: string}
     */
    public function cartSummary(bool $lockItems = false): array
    {
        $savedLines = $this->linesOfThisOrder();
        $itemIds = array_column($this->cart, 'item_id');
        $items = Item::query()
            ->whereKey($lockItems ? [...$itemIds, ...array_column($savedLines, 'item_id')] : $itemIds)
            ->orderBy('id')
            ->when($lockItems, fn ($query) => $query->lockForUpdate())
            ->get()->keyBy('id');
        $powers = LensPower::withTrashed()->whereIn('id', array_filter(array_column($this->cart, 'lens_power_id')))->pluck('value', 'id');
        $colorNames = Color::withTrashed()->pluck('name', 'id');
        $dinarRate = $this->dinarRate();
        $quotedLines = [];
        $lineCosts = [];

        $lines = collect($this->cart)
            ->filter(fn (array $line): bool => $items->has($line['item_id']))
            ->map(function (array $line, string $key) use ($items, $powers, $colorNames, $savedLines, $dinarRate, &$quotedLines, &$lineCosts): array {
                $item = $items[$line['item_id']];
                $pieces = $this->isRetail() ? $line['pieces'] : $line['packets'] * (int) $item->pieces_per_packet;
                $savedLine = $savedLines[$key] ?? null;
                $price = $savedLine['price'] ?? $this->checkoutLineOf($line)->dozenPriceFor($item);
                [$piecePriceDinars, $totalDinars] = $this->linePricesInDinars($price, $pieces, $dinarRate, $savedLine);
                $quotedLines[$key] = [$line['packets'], $pieces, $price, $piecePriceDinars, $totalDinars];
                $total = round($totalDinars / ($dinarRate * 10), 2);
                $lineCosts[$key] = round(($savedLine['cost_price'] ?? (float) ($item->cost_price ?? 0)) * $pieces / Item::PIECES_IN_A_DOZEN, 2);
                $piecePrice = $price / Item::PIECES_IN_A_DOZEN;
                $colors = $line['sold_color_id'] === null ? $line['colors'] : [['color_id' => $line['sold_color_id'], 'pieces' => $pieces]];

                return [
                    'key' => $key,
                    'name' => $item->name,
                    'image' => $this->imageOf($item),
                    'power' => $line['lens_power_id'] === null ? null : ($powers[$line['lens_power_id']] ?? null),
                    'colors' => array_map(fn (array $color): array => [
                        'name' => (string) ($colorNames[$color['color_id']] ?? ''),
                        'pieces' => $this->number($color['pieces']),
                    ], $colors),
                    'packets' => $line['packets'],
                    'pieces' => $pieces,
                    'piecePrice' => round($piecePrice, 2),
                    'piecePriceDinars' => $piecePriceDinars === null ? null : Number::format($piecePriceDinars),
                    'isDividedPiecePrice' => $savedLine === null && $item->piece_sale_price === null,
                    'breakdown' => $piecePriceDinars !== null
                        ? __('filament/resources/order.checkout.breakdown_pieces', [
                            'pieces' => $this->number($pieces),
                            'price' => $this->dinarsLabel($piecePriceDinars),
                        ])
                        : __('filament/resources/order.checkout.breakdown', [
                            'pieces' => $this->number($pieces),
                            'dozens' => $this->number($pieces / Item::PIECES_IN_A_DOZEN),
                            'price' => $this->dinarsLabel(Order::priceInDinars($price, $dinarRate)),
                        ]),
                    'total' => $total,
                    'totalText' => $this->money($total),
                    'totalDinars' => $totalDinars,
                    'totalDinarsText' => Number::format($totalDinars),
                ];
            })
            ->values();

        $subtotal = round((float) $lines->sum('total'), 2);
        $subtotalDinars = (float) $lines->sum('totalDinars');
        $discountDinars = $this->cartDiscountPercent !== null
            ? Order::dinarsDownTo250($subtotalDinars * $this->cartDiscountPercent / 100)
            : ($this->cartDiscountDinars ?? round($this->cartDiscount * $dinarRate * 10));
        $discount = round($discountDinars / ($dinarRate * 10), 2);
        $total = round($subtotal - $discount, 2);
        $totalDinars = $subtotalDinars - $discountDinars;
        ksort($quotedLines, SORT_STRING);

        return [
            'quoteToken' => hash('sha256', json_encode([$this->order?->id, $this->saleType->value, $dinarRate, $discountDinars, $quotedLines], JSON_THROW_ON_ERROR)),
            'lines' => $lines->all(),
            'subtotal' => $subtotal,
            'subtotalText' => $this->money($subtotal),
            'discount' => $discount,
            'discountText' => $this->money($discount),
            'discountPercent' => $this->cartDiscountPercent,
            'losingItems' => $this->itemsTheDiscountMakesLose($lines->all(), $lineCosts, $subtotal, $discount),
            'dinarRate' => $dinarRate,
            'subtotalDinars' => $subtotalDinars,
            'subtotalDinarsText' => $this->dinarsLabel($subtotalDinars),
            'discountDinars' => $discountDinars,
            'discountDinarsText' => $this->dinarsLabel($discountDinars),
            'totalDinars' => $totalDinars,
            'totalDinarsText' => Number::format($totalDinars),
            'total' => $total,
            'totalText' => $this->money($total),
        ];
    }

    /**
     * The items whose lines the discount takes below what they cost us, though the whole order may still profit: each line takes
     * its share of the discount by its share of the total, as Order::applyDiscount spreads it. A saved line is held to the cost
     * it was sold at, any other line to its item's cost of now. Only the names are given, never a cost.
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, float>  $lineCosts
     * @return list<string>
     */
    private function itemsTheDiscountMakesLose(array $lines, array $lineCosts, float $subtotal, float $discount): array
    {
        if ($discount <= 0 || $subtotal <= 0) {
            return [];
        }

        $losing = array_filter($lines, fn (array $line): bool => round($line['total'] - $discount * $line['total'] / $subtotal - $lineCosts[$line['key']], 2) < 0);

        return array_values(array_unique(array_column($losing, 'name')));
    }

    /**
     * An item as its card shows it, with the cart line its + adds: the item, the power, and the colors of one
     * packet of the type the card is on. Null when nothing is left to add.
     *
     * @return array<string, mixed>
     */
    private function itemCard(Item $item): array
    {
        $powerId = $this->powerOf($item, $this->powersOf($item));
        $type = $this->typeOf($item, $powerId);

        return [
            ...$this->baseCardOf($item),
            'line' => $type === null ? null : [
                'item_id' => $item->id,
                'lens_power_id' => $type['lens_power_id'],
                'colors' => array_map(fn (array $color): array => ['color_id' => (int) $color['id'], 'pieces' => (float) $color['pieces']], $type['colors']),
            ],
            'powerKey' => $this->powerKey($powerId),
        ];
    }

    /**
     * An item as its card shows it, before the cart line its + adds.
     *
     * @return array<string, mixed>
     */
    private function baseCardOf(Item $item): array
    {
        $powers = $this->powersOf($item);
        $powerId = $this->powerOf($item, $powers);
        $types = $this->typesAt($item, $powerId);
        $type = $this->typeOf($item, $powerId, $types);
        $inCart = $type === null ? null : ($this->cart[$item->id.'#'.$type['key']] ?? null);
        $pieces = $inCart === null ? 0 : ($this->isRetail() ? $inCart['pieces'] : $inCart['packets'] * (int) $item->pieces_per_packet);
        $dozensLeft = (float) $item->available_quantity + $this->ownPiecesOf($item) / Item::PIECES_IN_A_DOZEN;

        return [
            'id' => $item->id,
            'name' => $item->name,
            'image' => $this->imageOf($item),
            'price' => $this->number((float) $item->sale_price),
            'priceDinars' => Number::format(Order::priceInDinars((float) $item->sale_price, $this->dinarRate())),
            'piecePrice' => $this->number(round($item->retailPiecePrice(), 2)),
            'piecePriceDinars' => Number::format(Order::priceInDinars($item->retailPiecePrice() * Item::PIECES_IN_A_DOZEN, $this->dinarRate(), Item::PIECES_IN_A_DOZEN)),
            'isDividedPiecePrice' => $item->piece_sale_price === null,
            'piecesPerPacket' => (int) $item->pieces_per_packet,
            'isOutOfStock' => $dozensLeft <= 0 || $types === [],
            'incomingDozens' => (float) $item->incoming_quantity > 0 ? $this->number((float) $item->incoming_quantity) : null,
            'incoming' => $this->incomingOf($item),
            'powers' => array_map(fn (array $power): array => [
                'id' => $power['id'],
                'value' => $power['value'] ?? __('filament/resources/lens_power.none'),
                'dozens' => $this->number($power['available_quantity']),
                'isSelected' => $power['id'] === $powerId,
            ], $powers),
            'showsTypes' => collect($types)->contains(fn (array $type): bool => $type['colors'] !== []),
            'types' => array_map(fn (array $candidate): array => [
                'key' => $candidate['key'],
                'colors' => array_map(fn (array $color): array => ['name' => (string) $color['name'], 'pieces' => $this->number($color['pieces'])], $candidate['colors']),
                'packets' => $candidate['available_packets'],
                'loosePieces' => $candidate['loose_pieces'],
                'dozens' => $this->number($candidate['available_quantity']),
                'isSelected' => $candidate['key'] === $type['key'],
            ], $types),
            'dozensLeft' => $this->number($type['available_quantity'] ?? $dozensLeft),
            'packetsLeft' => $type['available_packets'] ?? 0,
            'loosePieces' => $type['loose_pieces'] ?? 0,
            'piecesLeft' => $type === null ? 0 : $type['available_packets'] * (int) $item->pieces_per_packet + $type['loose_pieces'],
            'retailColors' => ! $this->isRetail() || $type === null ? [] : array_map(fn (array $color): array => [
                'id' => $color['id'],
                'name' => $color['name'],
                'piecesLeft' => max(0, (int) floor(($type['pieces_by_color'][$color['id']] ?? 0) + 0.0001)),
            ], $type['colors']),
            'lineKey' => $type === null ? null : $item->id.'#'.$type['key'],
            'inCart' => $inCart === null ? 0 : ($this->isRetail() ? $inCart['pieces'] : $inCart['packets']),
            'inCartBreakdown' => $inCart === null ? null : __('filament/resources/order.checkout.pieces_and_dozens', [
                'pieces' => $this->number($pieces),
                'dozens' => $this->number($pieces / Item::PIECES_IN_A_DOZEN),
            ]),
        ];
    }

    /**
     * What is left of a cart line's packet type, from the cart's items read once with their stock, instead of once per line.
     *
     * @param  array{item_id: int, lens_power_id: ?int, colors: list<array{color_id: int, pieces: float}>, packets: int, pieces: int, sold_color_id: ?int}  $line
     * @return array{packets: int, pieces: int, dozens: float}
     */
    private function packetsLeftOf(array $line): array
    {
        $this->cartItems ??= Item::query()->whereIn('id', array_column($this->cart, 'item_id'))->with(Item::stockRelations())->get()->keyBy('id');
        $item = $this->cartItems->get($line['item_id']);
        $type = $item === null ? null : collect($this->typesAt($item, $line['lens_power_id']))
            ->firstWhere('key', Item::packetTypeKey($line['lens_power_id'], $line['colors']));

        $pieces = $type === null ? 0 : (int) $type['available_packets'] * (int) $item->pieces_per_packet + (int) $type['loose_pieces'];

        if ($line['sold_color_id'] !== null) {
            $pieces = min($pieces, max(0, (int) floor(($type['pieces_by_color'][$line['sold_color_id']] ?? 0) + 0.0001)));
        }

        return [
            'packets' => (int) ($type['available_packets'] ?? 0),
            'pieces' => $pieces,
            'dozens' => (float) ($type['available_quantity'] ?? 0),
        ];
    }

    /**
     * The order's saved lines, keyed like the cart. A new sale has none.
     *
     * @return array<string, array{item_id: int, lens_power_id: ?int, colors: list<array{color_id: int, pieces: float}>, pieces: int, packets: int, price: float, cost_price: float, sold_color_id: ?int, total_dinars: ?float, display_piece_price_dinars: ?float}>
     */
    private function linesOfThisOrder(): array
    {
        if ($this->order === null) {
            return [];
        }

        return $this->savedLines ??= $this->order->items()->get()
            ->mapWithKeys(fn (OrderItem $line): array => [
                self::lineKey($line->item_id, $line->lens_power_id, $line->colors, $line->sold_color_id) => [
                    'item_id' => (int) $line->item_id,
                    'lens_power_id' => $line->lens_power_id === null ? null : (int) $line->lens_power_id,
                    'colors' => Item::colorMix($line->colors),
                    'sold_color_id' => $line->sold_color_id,
                    'pieces' => (int) $line->pieces,
                    'packets' => $line->package === Package::Piece ? 0 : (int) round($line->packets()),
                    'price' => (float) $line->price,
                    'cost_price' => (float) $line->cost_price,
                    'total_dinars' => $line->total_dinars,
                    'display_piece_price_dinars' => $line->package === Package::Piece && $this->order->dinar_rate !== null
                        ? $line->retailUnitPriceInDinars($this->order->dinar_rate)
                        : null,
                ],
            ])
            ->all();
    }

    /**
     * The cart's lines as the checkout takes them.
     *
     * @return list<CheckoutLine>
     */
    private function checkoutLines(): array
    {
        return array_values(array_map(fn (array $line): CheckoutLine => $this->checkoutLineOf($line), $this->cart));
    }

    /**
     * A cart line carries its whole packets or its retail pieces and their selected color.
     *
     * @param  array{item_id: int, lens_power_id: ?int, colors: list<array{color_id: int, pieces: float}>, packets: int, pieces: int, sold_color_id: ?int}  $line
     */
    private function checkoutLineOf(array $line): CheckoutLine
    {
        return $this->isRetail()
            ? new CheckoutLine($line['item_id'], lensPowerId: $line['lens_power_id'], colors: $line['colors'], pieces: $line['pieces'], soldColorId: $line['sold_color_id'])
            : new CheckoutLine($line['item_id'], lensPowerId: $line['lens_power_id'], packets: $line['packets'], colors: $line['colors']);
    }

    /**
     * Keep the original charge on an unchanged retail line, including sales from before unit prices were stored.
     *
     * @param  array{price: float, pieces: int, total_dinars: ?float, display_piece_price_dinars: ?float}|null  $savedLine
     * @return array{?float, float} The piece price and the line total in dinars.
     */
    private function linePricesInDinars(float $price, int $pieces, float $rate, ?array $savedLine): array
    {
        if (! $this->isRetail()) {
            return [null, Order::lineInDinars($price, $pieces, $rate)];
        }

        if ($savedLine !== null && $savedLine['total_dinars'] !== null && $savedLine['price'] === $price
            && $savedLine['pieces'] === $pieces && $this->order?->dinar_rate === $rate) {
            return [$savedLine['display_piece_price_dinars'], $savedLine['total_dinars']];
        }

        $unitPrice = Order::priceInDinars($price, $rate, Item::PIECES_IN_A_DOZEN);

        return [$unitPrice, Order::lineInDinars($price, $pieces, $rate, $unitPrice)];
    }

    /**
     * Whether the sale is sold by the piece.
     */
    public function isRetail(): bool
    {
        return $this->saleType === OrderSaleType::Retail;
    }

    /**
     * The lens powers the item can be sold at, with what is left of each in dozens: the powers left in the stock, and on an edit
     * the order's own pieces at each power added to them, from the lowest power (none last).
     *
     * @return list<array{id: ?int, value: ?string, available_quantity: float}>
     */
    private function powersOf(Item $item): array
    {
        $powers = $item->powersLeft();
        $ownLines = $this->ownLinesOf($item);

        if ($ownLines === [] || ! $item->wasBoughtWithPowers()) {
            return $powers;
        }

        $powers = collect($powers)->keyBy(fn (array $power): string => $this->powerKey($power['id']));
        $values = LensPower::withTrashed()->whereIn('id', array_filter(array_column($ownLines, 'lens_power_id')))->pluck('value', 'id');

        foreach ($ownLines as $line) {
            $key = $this->powerKey($line['lens_power_id']);
            $power = $powers->get($key) ?? [
                'id' => $line['lens_power_id'],
                'value' => $line['lens_power_id'] === null ? null : ($values[$line['lens_power_id']] ?? null),
                'available_quantity' => 0.0,
            ];
            $power['available_quantity'] = round($power['available_quantity'] + $line['pieces'] / Item::PIECES_IN_A_DOZEN, 2);
            $powers->put($key, $power);
        }

        return $powers
            ->sortBy(fn (array $power): float => $power['value'] === null ? PHP_FLOAT_MAX : (float) $power['value'])
            ->values()
            ->all();
    }

    /**
     * The power the item's card is on: the one picked, else its lowest. Null for an item without powers, or for its packets
     * without a power.
     *
     * @param  list<array{id: ?int, value: ?string, available_quantity: float}>  $powers
     */
    private function powerOf(Item $item, array $powers): ?int
    {
        if ($powers === []) {
            return null;
        }

        $chosen = $this->chosenPowers[(string) $item->id] ?? null;
        $ids = array_column($powers, 'id');

        if ($chosen === 'none' && in_array(null, $ids, true)) {
            return null;
        }

        if ($chosen !== null && in_array((int) $chosen, $ids, true)) {
            return (int) $chosen;
        }

        return $powers[0]['id'];
    }

    /**
     * The packet types of the item at a power, each with its key: the ones left in the stock (on a retail sale, the ones with loose
     * pieces only too), and on an edit the order's own pieces of each type added to them.
     *
     * @return list<array{lens_power_id: ?int, colors: list<array{id: int, name: ?string, pieces: float}>, available_packets: int, loose_pieces: int, available_quantity: float, pieces_by_color: array<int, float>, key: string}>
     */
    private function typesAt(Item $item, ?int $lensPowerId): array
    {
        return collect($item->packetTypesLeft(withLoosePieces: $this->isRetail(), exceptOrderId: $this->order?->id))
            ->filter(fn (array $type): bool => $type['lens_power_id'] === $lensPowerId)
            ->map(fn (array $type): array => [
                ...$type,
                'key' => Item::packetTypeKey($type['lens_power_id'], array_map(fn (array $color): array => ['color_id' => $color['id'], 'pieces' => $color['pieces']], $type['colors'])),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  list<array{color_id: int, pieces: float}>|null  $colors
     */
    private static function lineKey(int $itemId, ?int $lensPowerId, ?array $colors, ?int $soldColorId): string
    {
        return $itemId.'#'.Item::packetTypeKey($lensPowerId, $colors).($soldColorId === null ? '' : '#'.$soldColorId);
    }

    /**
     * The packet type the item's card is on at a power: the one picked, else the first. Null when nothing is left there.
     *
     * @param  list<array<string, mixed>>|null  $types
     * @return array<string, mixed>|null
     */
    private function typeOf(Item $item, ?int $lensPowerId, ?array $types = null): ?array
    {
        $types ??= $this->typesAt($item, $lensPowerId);
        $chosen = $this->chosenTypes[$item->id.'|'.$this->powerKey($lensPowerId)] ?? null;

        return collect($types)->firstWhere('key', $chosen) ?? ($types[0] ?? null);
    }

    /**
     * The order's saved lines of the item.
     *
     * @return list<array{item_id: int, lens_power_id: ?int, colors: list<array{color_id: int, pieces: float}>, pieces: int, packets: int, price: float, cost_price: float, sold_color_id: ?int, total_dinars: ?float, display_piece_price_dinars: ?float}>
     */
    private function ownLinesOf(Item $item): array
    {
        return array_values(array_filter($this->linesOfThisOrder(), fn (array $line): bool => $line['item_id'] === $item->id));
    }

    /**
     * The pieces of the item the order already has saved.
     */
    private function ownPiecesOf(Item $item): int
    {
        return (int) array_sum(array_column($this->ownLinesOf($item), 'pieces'));
    }

    private function powerKey(?int $lensPowerId): string
    {
        return $lensPowerId === null ? 'none' : (string) $lensPowerId;
    }

    private function imageOf(Item $item): ?string
    {
        return filled($item->image) ? Storage::disk('public')->url($item->image) : null;
    }

    /**
     * The dollar rate in dinars the cart is shown at: the one the seller typed, else the order's own, else the rate of the last sale.
     */
    private function dinarRate(): float
    {
        return once(function (): float {
            $rate = $this->dinarRate ?? $this->order?->dinar_rate ?? Order::latestDinarRate();
            Order::ensureDinarRateIsInTheMarket($rate);

            return $rate;
        });
    }

    /**
     * Dinars as the seller reads them on the sale screen, with the dinar's sign.
     */
    private function dinarsLabel(float $dinars): string
    {
        return Number::format($dinars).' '.Currency::IraqiDinar->symbol();
    }

    private function money(float $amount): string
    {
        return FormattedValue::of($amount, Currency::UsDollar)->number;
    }

    /**
     * The dozens of the item on the way, one entry for each stage its purchase invoices are at, in the stages' order.
     *
     * @return list<array{stage: array{value: string, label: string, color: string|null}, dozens: string}>
     */
    private function incomingOf(Item $item): array
    {
        $dozensByStage = $this->incomingDozensByStage[$item->id] ?? [];

        return collect(InvoiceStage::cases())
            ->filter(fn (InvoiceStage $stage): bool => ($dozensByStage[$stage->value] ?? 0) > 0)
            ->map(fn (InvoiceStage $stage): array => [
                'stage' => SalesPayload::enum($stage),
                'dozens' => $this->number($dozensByStage[$stage->value]),
            ])
            ->values()
            ->all();
    }

    private function number(float|int $value): string
    {
        return (string) Number::format($value, maxPrecision: 2);
    }
}
