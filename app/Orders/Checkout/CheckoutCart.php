<?php

namespace App\Orders\Checkout;

use App\Enums\InvoiceStage;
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
use Illuminate\Support\Number;

/**
 * The cart of a sale, built the way the app's checkout is: the seller searches the items, chooses a power and the colors of
 * its packets on an item's card, and types the whole packets; the cart beside them shows each line with its pieces, its
 * dozens at the price of a dozen, and the total, with one discount off the whole sale (an amount, or a percent).
 * The admin application posts the cart, and the item cards and the cart summary are worked out here.
 * A new sale and the edit of a saved order share it. On an edit, the order's own lines are counted as available to it,
 * because their pieces are already out of the stock, and they keep the price they were sold at.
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
     * colors of its packets, and its whole packets.
     *
     * @var array<string, array{item_id: int, lens_power_id: ?int, colors: list<array{color_id: int, pieces: float}>, packets: int}>
     */
    private array $cart = [];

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
     * @var array<string, array{item_id: int, lens_power_id: ?int, colors: list<array{color_id: int, pieces: float}>, pieces: int, packets: int, price: float}>|null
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

        foreach ((array) ($input['cart'] ?? $input['lines'] ?? []) as $line) {
            if (! is_array($line) || ! isset($line['item_id']) || (int) ($line['packets'] ?? 0) <= 0) {
                continue;
            }

            $lensPowerId = filled($line['lens_power_id'] ?? null) ? (int) $line['lens_power_id'] : null;
            $colors = Item::colorMix(is_array($line['colors'] ?? null) ? $line['colors'] : []);
            $key = (int) $line['item_id'].'#'.Item::packetTypeKey($lensPowerId, $colors);

            $cart->cart[$key] = [
                'item_id' => (int) $line['item_id'],
                'lens_power_id' => $lensPowerId,
                'colors' => $colors,
                'packets' => ($cart->cart[$key]['packets'] ?? 0) + (int) $line['packets'],
            ];
        }

        return $cart;
    }

    /**
     * The order's saved lines, keyed like the cart, each with its pieces, packets, and the price it was sold at.
     *
     * @return array<string, array{item_id: int, lens_power_id: ?int, colors: list<array{color_id: int, pieces: float}>, pieces: int, packets: int, price: float}>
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
     * What the discount takes off the cart's total in dollars: its dinars at the cart's rate.
     */
    public function discount(): float
    {
        return $this->cartSummary()['discount'];
    }

    /**
     * What the discount takes off the cart's total in dinars: the amount typed, or the percent of the dinars rounded down to 250.
     */
    public function discountDinars(): float
    {
        return $this->cartSummary()['discountDinars'];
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
                'packetsLeft' => $left['packets'],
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
     * @return array{lines: list<array<string, mixed>>, subtotal: float, subtotalText: string, discount: float, discountText: string, discountPercent: ?float, total: float, totalText: string, dinarRate: float, subtotalDinars: float, subtotalDinarsText: string, discountDinars: float, discountDinarsText: string, totalDinars: float, totalDinarsText: string}
     */
    public function cartSummary(): array
    {
        $items = Item::query()->whereIn('id', array_column($this->cart, 'item_id'))->get()->keyBy('id');
        $powers = LensPower::withTrashed()->whereIn('id', array_filter(array_column($this->cart, 'lens_power_id')))->pluck('value', 'id');
        $colorNames = Color::withTrashed()->pluck('name', 'id');
        $savedLines = $this->linesOfThisOrder();
        $dinarRate = $this->dinarRate();

        $lines = collect($this->cart)
            ->filter(fn (array $line): bool => $items->has($line['item_id']))
            ->map(function (array $line, string $key) use ($items, $powers, $colorNames, $savedLines, $dinarRate): array {
                $item = $items[$line['item_id']];
                $pieces = $line['packets'] * (int) $item->pieces_per_packet;
                $price = (float) ($savedLines[$key]['price'] ?? $item->sale_price);
                $totalDinars = Order::lineInDinars($price, $pieces, $dinarRate);
                $total = round($totalDinars / ($dinarRate * 10), 2);

                return [
                    'key' => $key,
                    'name' => $item->name,
                    'image' => $this->imageOf($item),
                    'power' => $line['lens_power_id'] === null ? null : ($powers[$line['lens_power_id']] ?? null),
                    'colors' => array_map(fn (array $color): array => [
                        'name' => (string) ($colorNames[$color['color_id']] ?? ''),
                        'pieces' => $this->number($color['pieces']),
                    ], $line['colors']),
                    'packets' => $line['packets'],
                    'breakdown' => __('filament/resources/order.checkout.breakdown', [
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

        return [
            'lines' => $lines->all(),
            'subtotal' => $subtotal,
            'subtotalText' => $this->money($subtotal),
            'discount' => $discount,
            'discountText' => $this->money($discount),
            'discountPercent' => $this->cartDiscountPercent,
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
        $pieces = $inCart === null ? 0 : $inCart['packets'] * (int) $item->pieces_per_packet;
        $dozensLeft = (float) $item->available_quantity + $this->ownPiecesOf($item) / Item::PIECES_IN_A_DOZEN;

        return [
            'id' => $item->id,
            'name' => $item->name,
            'image' => $this->imageOf($item),
            'price' => $this->number((float) $item->sale_price),
            'priceDinars' => Number::format(Order::priceInDinars((float) $item->sale_price, $this->dinarRate())),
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
                'dozens' => $this->number($candidate['available_quantity']),
                'isSelected' => $candidate['key'] === $type['key'],
            ], $types),
            'dozensLeft' => $this->number($type['available_quantity'] ?? $dozensLeft),
            'packetsLeft' => $type['available_packets'] ?? 0,
            'lineKey' => $type === null ? null : $item->id.'#'.$type['key'],
            'inCart' => $inCart['packets'] ?? 0,
            'inCartBreakdown' => $inCart === null ? null : __('filament/resources/order.checkout.pieces_and_dozens', [
                'pieces' => $this->number($pieces),
                'dozens' => $this->number($pieces / Item::PIECES_IN_A_DOZEN),
            ]),
        ];
    }

    /**
     * What is left of a cart line's packet type, from the cart's items read once with their stock, instead of once per line.
     *
     * @param  array{item_id: int, lens_power_id: ?int, colors: list<array{color_id: int, pieces: float}>, packets: int}  $line
     * @return array{packets: int, dozens: float}
     */
    private function packetsLeftOf(array $line): array
    {
        $this->cartItems ??= Item::query()->whereIn('id', array_column($this->cart, 'item_id'))->with(Item::stockRelations())->get()->keyBy('id');
        $item = $this->cartItems->get($line['item_id']);
        $type = $item === null ? null : collect($this->typesAt($item, $line['lens_power_id']))
            ->firstWhere('key', Item::packetTypeKey($line['lens_power_id'], $line['colors']));

        return ['packets' => (int) ($type['available_packets'] ?? 0), 'dozens' => (float) ($type['available_quantity'] ?? 0)];
    }

    /**
     * The order's saved lines, keyed like the cart. A new sale has none.
     *
     * @return array<string, array{item_id: int, lens_power_id: ?int, colors: list<array{color_id: int, pieces: float}>, pieces: int, packets: int, price: float}>
     */
    private function linesOfThisOrder(): array
    {
        if ($this->order === null) {
            return [];
        }

        return $this->savedLines ??= $this->order->items()->get()
            ->mapWithKeys(fn (OrderItem $line): array => [
                $line->item_id.'#'.Item::packetTypeKey($line->lens_power_id, $line->colors) => [
                    'item_id' => (int) $line->item_id,
                    'lens_power_id' => $line->lens_power_id === null ? null : (int) $line->lens_power_id,
                    'colors' => Item::colorMix($line->colors),
                    'pieces' => (int) $line->pieces,
                    'packets' => (int) round($line->packets()),
                    'price' => (float) $line->price,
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
        return array_values(array_map(
            fn (array $line): CheckoutLine => new CheckoutLine(
                $line['item_id'],
                lensPowerId: $line['lens_power_id'],
                packets: $line['packets'],
                colors: $line['colors'],
            ),
            $this->cart,
        ));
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
     * The packet types of the item at a power, each with its key: the ones left in the stock, and on an edit the order's own
     * packets of each type added to them.
     *
     * @return list<array{lens_power_id: ?int, colors: list<array{id: int, name: ?string, pieces: float}>, available_packets: int, available_quantity: float, key: string}>
     */
    private function typesAt(Item $item, ?int $lensPowerId): array
    {
        $types = collect($item->packetTypesLeft())
            ->filter(fn (array $type): bool => $type['lens_power_id'] === $lensPowerId)
            ->map(fn (array $type): array => [
                ...$type,
                'key' => Item::packetTypeKey($type['lens_power_id'], array_map(fn (array $color): array => ['color_id' => $color['id'], 'pieces' => $color['pieces']], $type['colors'])),
            ])
            ->keyBy('key');

        $colorNames = once(fn () => Color::withTrashed()->pluck('name', 'id'));

        foreach ($this->ownLinesOf($item) as $line) {
            if ($line['lens_power_id'] !== $lensPowerId) {
                continue;
            }

            $key = Item::packetTypeKey($line['lens_power_id'], $line['colors']);
            $type = $types->get($key) ?? [
                'lens_power_id' => $lensPowerId,
                'colors' => array_map(fn (array $color): array => [
                    'id' => $color['color_id'],
                    'name' => $colorNames[$color['color_id']] ?? null,
                    'pieces' => $color['pieces'],
                ], $line['colors']),
                'available_packets' => 0,
                'available_quantity' => 0.0,
                'key' => $key,
            ];
            $type['available_packets'] += $line['packets'];
            $type['available_quantity'] = round($type['available_quantity'] + $line['pieces'] / Item::PIECES_IN_A_DOZEN, 2);
            $types->put($key, $type);
        }

        return $types->values()->all();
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
     * @return list<array{item_id: int, lens_power_id: ?int, colors: list<array{color_id: int, pieces: float}>, pieces: int, packets: int, price: float}>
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
        return once(fn (): float => $this->dinarRate ?? $this->order?->dinar_rate ?? Order::latestDinarRate());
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
