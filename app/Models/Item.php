<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Enums\OrderSaleType;
use App\Metrics\Period;
use Carbon\CarbonImmutable;
use Database\Factories\ItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

#[Fillable(['name', 'image', 'description', 'is_active', 'supplier_id', 'item_category_id', 'sale_price', 'piece_sale_price', 'pieces_per_packet'])]
class Item extends BaseModel
{
    /**
     * The pieces in one dozen. The stock and the purchases are counted in pieces, and the item and its sales speak in dozens:
     * its stock is shown in dozens, and its sale price and its cost are the price of one dozen.
     */
    public const PIECES_IN_A_DOZEN = 12;

    /** Under this many packets left, an item is low on stock. */
    public const LOW_STOCK_PACKETS = 2;

    /** The dozens under which an item has nothing left, so a remainder of rounding does not count as stock. */
    private const NO_STOCK = 0.0001;

    /**
     * The usual pieces a packet holds, offered first. The item form also takes any other whole number typed by hand, up to
     * MAX_PIECES_PER_PACKET; the item Excel and the color sets still take these only. An item's packet never changes.
     *
     * @var list<int>
     */
    public const PACKET_SIZES = [20, 24];

    /** The most pieces a packet typed by hand on the item form may hold. */
    public const MAX_PIECES_PER_PACKET = 9999;

    /** @use HasFactory<ItemFactory> */
    use HasFactory, SoftDeletes;

    /**
     * The image file is removed from the public disk when it is replaced or when the item is force deleted.
     * A soft deleted item keeps its file, so it can be restored.
     *
     * Every saved item has a specific description under the purchases description with the item's name,
     * and force deleting the item force deletes that description first.
     */
    protected static function booted(): void
    {
        static::saved(function (Item $item): void {
            $item->syncSpecificDescription();
        });

        static::updated(function (Item $item): void {
            $previous = $item->getRawOriginal('image');
            if ($item->wasChanged('image') && filled($previous)) {
                Storage::disk('public')->delete($previous);
            }
        });

        static::forceDeleting(function (Item $item): void {
            $item->specificDescription()->withTrashed()->first()?->forceDeleteQuietly();
        });

        static::forceDeleted(function (Item $item): void {
            if (filled($item->image)) {
                Storage::disk('public')->delete($item->image);
            }
        });
    }

    /**
     * The specific description of this item, under the purchases description.
     *
     * @return HasOne<SpecificDescription, $this>
     */
    public function specificDescription(): HasOne
    {
        return $this->hasOne(SpecificDescription::class);
    }

    /**
     * The stock batches of this item, one for every purchase line it came in on.
     *
     * @return HasMany<Batch, $this>
     */
    public function batches(): HasMany
    {
        return $this->hasMany(Batch::class);
    }

    /**
     * The sale lines of this item, one for every time it was sold on an order.
     *
     * @return HasMany<OrderItem, $this>
     */
    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * The supplier (company) of this item. An item can have no supplier.
     *
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * The category of this item, such as frames or lenses. An item can have no category.
     *
     * @return BelongsTo<ItemCategory, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ItemCategory::class, 'item_category_id');
    }

    /**
     * The stock batches of this item that came in on the purchase invoices both sides confirmed: the stock itself.
     * Eager load it with stockRelations() when a list of items shows their stock, so it is read once for the whole list.
     */
    public function confirmedBatches(): HasMany
    {
        return $this->hasMany(Batch::class)
            ->whereHas('invoice', fn (Builder $query): Builder => $query->where('status', InvoiceStatus::Confirmed));
    }

    /**
     * The lines of this item sold on the orders that are not deleted.
     * Eager load it with stockRelations() when a list of items shows their stock, so it is read once for the whole list.
     */
    public function soldLines(): HasMany
    {
        return $this->hasMany(OrderItem::class)->whereHas('order');
    }

    /**
     * What a list of items eager loads to show what is left of each one (its powers and its packet types) without reading
     * the stock again for every item: its confirmed batches with their powers and colors, and its sold lines. When these are
     * loaded the stock methods read them; when they are not, each method reads the database as it always did.
     * Load them only to show the stock: an item that is being sold must read it fresh.
     *
     * @return array<string|int, mixed>
     */
    public static function stockRelations(): array
    {
        return [
            'confirmedBatches' => fn (HasMany $query): HasMany => $query->orderBy('id'),
            'confirmedBatches.lensPower' => fn (BelongsTo $query): BelongsTo => $query->withTrashed(),
            'confirmedBatches.invoiceItem.colors.color' => fn (BelongsTo $query): BelongsTo => $query->withTrashed(),
            'confirmedBatches.colors',
            'soldLines' => fn (HasMany $query): HasMany => $query->select(['id', 'order_id', 'item_id', 'lens_power_id', 'colors', 'sold_color_id', 'pieces']),
        ];
    }

    /**
     * Whether the stock of this item was eager loaded with stockRelations().
     */
    protected function hasStockLoaded(): bool
    {
        return $this->relationLoaded('confirmedBatches') && $this->relationLoaded('soldLines');
    }

    /**
     * Loads soldQuantity() of every item of a list in the list's own query, so it does not ask the database once per item.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public static function withSoldQuantity(Builder $query): Builder
    {
        return $query->withSum(['orderItems as sold_quantity' => fn (Builder $lines): Builder => $lines->whereHas('order')], 'quantity');
    }

    /**
     * Reads with every item of a list what it sold inside the period, for the list to show and sort by: the dozens it sold
     * (sold_quantity) and what they came to after their orders' discounts (sales_amount), on the orders that are not deleted;
     * and for who may see the cost its profit (sales_profit), its margin as a ratio to sort by (sales_margin), and what its
     * stock is worth at its cost (stock_value, as stockValue() counts it).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public static function withSales(Builder $query, Period $period, bool $withCost): Builder
    {
        $net = 'order_items.total_price - coalesce(order_items.discount, 0)';
        $lines = fn (string $figure): Builder => OrderItem::query()
            ->selectRaw("coalesce({$figure}, 0)")
            ->whereColumn('order_items.item_id', 'items.id')
            ->whereHas('order', fn (Builder $order): Builder => $period->applyTo($order, 'date'));

        $query->addSelect([
            'sold_quantity' => $lines('sum(order_items.quantity)'),
            'sales_amount' => $lines("sum({$net})"),
        ]);

        if ($withCost) {
            $query->addSelect([
                'sales_profit' => $lines('sum(order_items.profit)'),
                'sales_margin' => $lines("case when sum({$net}) > 0 then sum(order_items.profit) / sum({$net}) end"),
            ])->selectRaw('greatest(items.available_quantity, 0) * coalesce(items.cost_price, 0) as stock_value');
        }

        return $query;
    }

    /**
     * The items with something in stock. This is the only definition of an item in stock.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function inStock(Builder $query): void
    {
        $query->where('available_quantity', '>', self::NO_STOCK);
    }

    /**
     * The items with nothing in stock. This is the only definition of an item out of stock.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function outOfStock(Builder $query): void
    {
        $query->where('available_quantity', '<=', self::NO_STOCK);
    }

    /**
     * The items in stock with less than LOW_STOCK_PACKETS packets left; an item without a packet size counts a dozen as its
     * packet. This is the only definition of an item low on stock.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function lowOnStock(Builder $query): void
    {
        $query->inStock()->whereRaw(
            'round(cast(available_quantity * ? as numeric), 3) < ? * coalesce(pieces_per_packet, ?)',
            [self::PIECES_IN_A_DOZEN, self::LOW_STOCK_PACKETS, self::PIECES_IN_A_DOZEN],
        );
    }

    /**
     * The active items. An inactive item is hidden across the system, so every list or count of items for work uses this.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * What the stock is worth now: for every active item that still has a quantity, its available dozens times
     * what one dozen of it last cost, all added up. An inactive item is out of the system everywhere, so it is not counted,
     * and an item without a quantity adds nothing. This is the only definition of the value of the stock.
     */
    public static function stockValue(): float
    {
        return (float) static::query()
            ->active()
            ->where('available_quantity', '>', 0)
            ->sum(DB::raw('available_quantity * cost_price'));
    }

    /**
     * What the stock was worth at the end of that day, worked out again from the beginning: for every active item,
     * the dozens it still had then times what one dozen of it cost then, all added up.
     * What it had then is the pieces that came in on the purchase invoices both sides confirmed and dated up to that day,
     * minus the pieces sold on the orders dated up to it. What a dozen cost then is 12 × the piece price of the last such purchase.
     * Nothing is read from the item's own columns, because those hold today's numbers only.
     * An item that had no quantity then adds nothing, exactly like the value of the stock now.
     * This is the only definition of the value of the stock at a moment.
     */
    public static function stockValueAt(CarbonImmutable $moment): float
    {
        $purchases = Batch::query()
            ->whereHas('invoice', fn (Builder $query): Builder => $query
                ->where('status', InvoiceStatus::Confirmed)
                ->where('date', '<=', $moment))
            ->orderBy('invoice_id')
            ->orderBy('id')
            ->get(['item_id', 'quantity', 'purchase_price']);

        $boughtQuantities = [];
        $costPrices = [];

        foreach ($purchases as $batch) {
            $boughtQuantities[$batch->item_id] = ($boughtQuantities[$batch->item_id] ?? 0.0) + (float) $batch->quantity;

            if ((float) $batch->quantity > 0 && (float) $batch->purchase_price > 0) {
                $costPrices[$batch->item_id] = round((float) $batch->purchase_price * self::PIECES_IN_A_DOZEN, 2);
            }
        }

        $soldQuantities = OrderItem::query()
            ->whereHas('order', fn (Builder $query): Builder => $query->where('date', '<=', $moment))
            ->toBase()
            ->selectRaw('item_id, sum(pieces) as pieces')
            ->groupBy('item_id')
            ->pluck('pieces', 'item_id');

        return (float) static::query()
            ->active()
            ->pluck('id')
            ->sum(function (int $itemId) use ($boughtQuantities, $soldQuantities, $costPrices): float {
                $pieces = ($boughtQuantities[$itemId] ?? 0.0) - (float) ($soldQuantities[$itemId] ?? 0.0);

                return $pieces > 0 ? $pieces / self::PIECES_IN_A_DOZEN * ($costPrices[$itemId] ?? 0.0) : 0.0;
            });
    }

    /**
     * The available quantity, in dozens: the pieces in stock over the pieces in a dozen. The stock is counted in pieces,
     * so it is always exact, and it is shown in dozens. This is the only definition of what the factory has.
     */
    public function availableQuantity(): float
    {
        return $this->availablePieces() / self::PIECES_IN_A_DOZEN;
    }

    /**
     * The pieces in stock: what came in on the purchase invoices both sides confirmed, minus every piece sold on the orders that are
     * not deleted. Nothing else enters it — a quantity that only the importer confirmed is not in the stock and is never counted here.
     */
    public function availablePieces(): float
    {
        $bought = (float) $this->batchesOfInvoicesWith(InvoiceStatus::Confirmed)->sum('quantity');
        $sold = (float) OrderItem::query()
            ->where('item_id', $this->id)
            ->whereHas('order')
            ->sum('pieces');

        return $bought - $sold;
    }

    /**
     * The incoming quantity, in dozens: what was bought and did not arrive yet, meaning the importer confirmed its invoice
     * and the receiver did not. It is information for the data entry only: it has no relation whatsoever to the
     * available quantity or to selling, and it becomes available only when both sides confirm the invoice.
     */
    public function incomingQuantity(): float
    {
        return (float) $this->batchesOfInvoicesWith(InvoiceStatus::ImporterConfirmed)->sum('quantity') / self::PIECES_IN_A_DOZEN;
    }

    /**
     * The dozens on the way of each of the given items, split by the stage of their purchase invoices: the same stock
     * incomingQuantity() counts, the invoices the importer confirmed and both sides did not yet. One query for all the items.
     *
     * @param  list<int>  $itemIds
     * @return array<int, array<string, float>> keyed by the item, then by the stage's value
     */
    public static function incomingDozensByStage(array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        return Batch::query()
            ->join('invoices', 'invoices.id', '=', 'batches.invoice_id')
            ->whereIn('batches.item_id', $itemIds)
            ->where('invoices.status', InvoiceStatus::ImporterConfirmed)
            ->whereNull('invoices.deleted_at')
            ->whereNotNull('invoices.stage')
            ->groupBy('batches.item_id', 'invoices.stage')
            ->selectRaw('batches.item_id, invoices.stage, SUM(batches.quantity) AS pieces')
            ->toBase()
            ->get()
            ->groupBy('item_id')
            ->map(fn (Collection $rows): array => $rows->mapWithKeys(fn (object $row): array => [
                (string) $row->stage => (float) $row->pieces / self::PIECES_IN_A_DOZEN,
            ])->all())
            ->all();
    }

    /**
     * The pieces left of this item at one lens power, or without a power when it is null: what came in at that power on the purchase
     * invoices both sides confirmed, minus what was sold at it on the orders that are not deleted. A sale takes only from its own power.
     */
    public function availablePiecesOfPower(?int $lensPowerId): float
    {
        $bought = (float) $this->batchesOfInvoicesWith(InvoiceStatus::Confirmed)
            ->where('lens_power_id', $lensPowerId)
            ->sum('quantity');

        $sold = (float) OrderItem::query()
            ->where('item_id', $this->id)
            ->where('lens_power_id', $lensPowerId)
            ->whereHas('order')
            ->sum('pieces');

        return $bought - $sold;
    }

    /**
     * Whether this item came in at any lens power on a purchase invoice both sides confirmed. Such an item is sold at a power.
     */
    public function wasBoughtWithPowers(): bool
    {
        if ($this->hasStockLoaded()) {
            return $this->confirmedBatches->contains(fn (Batch $batch): bool => $batch->lens_power_id !== null);
        }

        return $this->batchesOfInvoicesWith(InvoiceStatus::Confirmed)->whereNotNull('lens_power_id')->exists();
    }

    /**
     * The lens powers this item can be sold at, with what is left of each in dozens, from the lowest: the powers that still have pieces,
     * and the pieces without a power last when some are left too. An item never bought with a power gives an empty list,
     * because it is sold without one, as before.
     *
     * @return list<array{id: ?int, value: ?string, available_quantity: float}>
     */
    public function powersLeft(): array
    {
        if (! $this->wasBoughtWithPowers()) {
            return [];
        }

        $bought = $this->piecesBoughtByPower();
        $sold = $this->piecesSoldByPower();

        $values = $this->hasStockLoaded()
            ? $this->confirmedBatches->filter(fn (Batch $batch): bool => $batch->lensPower !== null)->mapWithKeys(fn (Batch $batch): array => [$batch->lens_power_id => $batch->lensPower->value])
            : LensPower::withTrashed()->whereIn('id', $bought->keys()->filter())->pluck('value', 'id');

        return $bought
            ->map(fn (mixed $pieces, int|string $lensPowerId): array => [
                'id' => $lensPowerId === '' ? null : (int) $lensPowerId,
                'value' => $lensPowerId === '' ? null : $values[$lensPowerId],
                'available_quantity' => round(((float) $pieces - (float) ($sold[$lensPowerId] ?? 0)) / self::PIECES_IN_A_DOZEN, 2),
            ])
            ->filter(fn (array $power): bool => $power['available_quantity'] > 0.0001)
            ->sortBy(fn (array $power): float => $power['value'] === null ? PHP_FLOAT_MAX : (float) $power['value'])
            ->values()
            ->all();
    }

    /**
     * The pieces that came in of this item at each lens power on the purchase invoices both sides confirmed, keyed by the power
     * (an empty key for the pieces without a power).
     *
     * @return Collection<int|string, float>
     */
    protected function piecesBoughtByPower(): Collection
    {
        if ($this->hasStockLoaded()) {
            return $this->confirmedBatches
                ->groupBy(fn (Batch $batch): string => (string) $batch->lens_power_id)
                ->map(fn (Collection $batches): float => (float) $batches->sum('quantity'));
        }

        return $this->batchesOfInvoicesWith(InvoiceStatus::Confirmed)
            ->toBase()
            ->selectRaw('lens_power_id, sum(quantity) as pieces')
            ->groupBy('lens_power_id')
            ->pluck('pieces', 'lens_power_id');
    }

    /**
     * The pieces sold of this item at each lens power on the orders that are not deleted, keyed by the power
     * (an empty key for the pieces without a power).
     *
     * @return Collection<int|string, float>
     */
    protected function piecesSoldByPower(): Collection
    {
        if ($this->hasStockLoaded()) {
            return $this->soldLines
                ->groupBy(fn (OrderItem $line): string => (string) $line->lens_power_id)
                ->map(fn (Collection $lines): float => (float) $lines->sum('pieces'));
        }

        return OrderItem::query()
            ->where('item_id', $this->id)
            ->whereHas('order')
            ->toBase()
            ->selectRaw('lens_power_id, sum(pieces) as pieces')
            ->groupBy('lens_power_id')
            ->pluck('pieces', 'lens_power_id');
    }

    /**
     * What came in of this item at each lens power, for its page: for every power its stock batches carry, the packets and pieces
     * that arrived (on the invoices both sides confirmed) and that are on their way (on the invoices only the importer confirmed),
     * and the pieces left of it (what arrived of it minus what was sold of it), from the lowest power to the highest,
     * with the pieces without a power last. The packets of a batch are its pieces over the pieces in a packet of its line.
     * Deleted lines and the lines of deleted invoices are not counted.
     *
     * @return Collection<int, array{power: ?string, arrived_packets: float, arrived_pieces: float, incoming_packets: float, incoming_pieces: float, remaining_pieces: float}>
     */
    public function quantitiesByPower(): Collection
    {
        return once(function (): Collection {
            $packetsOf = fn (Collection $batches): float => (float) $batches->sum(
                fn (Batch $batch): float => $batch->invoiceItem->pieces_per_packet > 0 ? $batch->quantity / $batch->invoiceItem->pieces_per_packet : 0.0,
            );
            $bought = $this->piecesBoughtByPower();
            $sold = $this->piecesSoldByPower();

            return Batch::query()
                ->where('item_id', $this->id)
                ->whereHas('invoice', fn (Builder $query): Builder => $query
                    ->whereIn('status', [InvoiceStatus::Confirmed, InvoiceStatus::ImporterConfirmed]))
                ->with(['invoice', 'invoiceItem', 'lensPower'])
                ->get()
                ->groupBy(fn (Batch $batch): string => (string) $batch->lens_power_id)
                ->map(function (Collection $batches) use ($packetsOf, $bought, $sold): array {
                    [$arrived, $incoming] = $batches->partition(fn (Batch $batch): bool => $batch->invoice->status === InvoiceStatus::Confirmed);

                    $lensPowerId = $batches->first()->lens_power_id;

                    return [
                        'power' => $batches->first()->lensPower?->value,
                        'arrived_packets' => $packetsOf($arrived),
                        'arrived_pieces' => (float) $arrived->sum('quantity'),
                        'incoming_packets' => $packetsOf($incoming),
                        'incoming_pieces' => (float) $incoming->sum('quantity'),
                        'remaining_pieces' => (float) ($bought[(string) $lensPowerId] ?? 0) - (float) ($sold[(string) $lensPowerId] ?? 0),
                    ];
                })
                ->sortBy(fn (array $row): float => $row['power'] === null ? PHP_FLOAT_MAX : (float) $row['power'])
                ->values();
        });
    }

    /**
     * The colors in one packet written one way only: each color with its pieces, from the lowest color, so the same mix
     * of colors is always the same list. A packet without colors is an empty list.
     *
     * @param  array<int, array{color_id: mixed, pieces: mixed}>|null  $colors
     * @return list<array{color_id: int, pieces: float}>
     */
    public static function colorMix(?array $colors): array
    {
        return collect($colors ?? [])
            ->map(fn (array $color): array => ['color_id' => (int) $color['color_id'], 'pieces' => (float) $color['pieces']])
            ->sortBy('color_id')
            ->values()
            ->all();
    }

    /**
     * A packet type as a key: its lens power and the mix of colors in its packets, such as "3|5:10,7:10".
     * Packets of the same power and the same mix are the same type, whichever purchase they came on.
     *
     * @param  array<int, array{color_id: mixed, pieces: mixed}>|null  $colors
     */
    public static function packetTypeKey(?int $lensPowerId, ?array $colors): string
    {
        return $lensPowerId.'|'.collect(self::colorMix($colors))
            ->map(fn (array $color): string => $color['color_id'].':'.$color['pieces'])
            ->implode(',');
    }

    /**
     * The pieces left of one packet type of this item: of its packets at this lens power with this mix of colors, what came in
     * on the purchase invoices both sides confirmed, minus what was sold of that type on the orders that are not deleted.
     * The seller chooses the type, and a sale takes only from it.
     *
     * @param  array<int, array{color_id: mixed, pieces: mixed}>|null  $colors
     * @return array{pieces: float, packets: int, pieces_by_color: array<int, float>}
     */
    public function availableStockOfPacketType(?int $lensPowerId, ?array $colors, ?int $exceptLineId = null): array
    {
        $key = self::packetTypeKey($lensPowerId, $colors);

        $bought = $this->piecesBoughtByPacketType()->get($key);

        return $bought === null
            ? ['pieces' => 0.0, 'packets' => 0, 'pieces_by_color' => []]
            : $this->remainingPacketStock($bought, $this->soldLinesByPacketType(exceptLineId: $exceptLineId)->get($key, collect()));
    }

    /**
     * Whether this item came in with mixes of colors at one lens power (or without a power when it is null), on a purchase invoice
     * both sides confirmed. Such packets are sold by choosing their colors.
     */
    public function hasColorMixesAt(?int $lensPowerId): bool
    {
        return $this->batchesOfInvoicesWith(InvoiceStatus::Confirmed)
            ->where('lens_power_id', $lensPowerId)
            ->whereHas('colors')
            ->exists();
    }

    /**
     * The price one piece of this item is sold at by retail: its own piece price, or its dozen's price ÷ 12 when it has none.
     */
    public function retailPiecePrice(): float
    {
        return $this->piece_sale_price !== null
            ? (float) $this->piece_sale_price
            : (float) $this->sale_price / self::PIECES_IN_A_DOZEN;
    }

    /**
     * The packet types the seller can choose from: every lens power with every mix of colors its packets came in, with the whole
     * packets left of it, the loose pieces of an opened packet beside them, and their dozens, from the lowest power (none last),
     * the oldest mix first. A wholesale sale takes whole packets only, so a type without a whole packet left is not listed;
     * a retail sale takes any piece, so with $withLoosePieces a type with loose pieces only is listed too.
     * An item without a packet size has none, because it is not sold.
     *
     * @return list<array{lens_power_id: ?int, colors: list<array{id: int, name: ?string, pieces: float}>, available_packets: int, loose_pieces: int, available_quantity: float, pieces_by_color: array<int, float>}>
     */
    public function packetTypesLeft(bool $withLoosePieces = false, ?int $exceptOrderId = null): array
    {
        $piecesPerPacket = (float) $this->pieces_per_packet;

        if ($piecesPerPacket <= 0) {
            return [];
        }

        $sold = $this->soldLinesByPacketType(exceptOrderId: $exceptOrderId);

        if ($this->hasStockLoaded()) {
            $names = $this->confirmedBatches
                ->flatMap(fn (Batch $batch): Collection => $batch->invoiceItem?->colors ?? collect())
                ->filter(fn (InvoiceItemColor $color): bool => $color->color !== null)
                ->mapWithKeys(fn (InvoiceItemColor $color): array => [$color->color_id => $color->color->name]);
            $powers = $this->confirmedBatches
                ->filter(fn (Batch $batch): bool => $batch->lensPower !== null)
                ->mapWithKeys(fn (Batch $batch): array => [$batch->lens_power_id => $batch->lensPower->value]);
        } else {
            $names = Color::withTrashed()->pluck('name', 'id');
            $powers = LensPower::withTrashed()->pluck('value', 'id');
        }

        return $this->piecesBoughtByPacketType()
            ->map(function (array $type, string $key) use ($sold, $piecesPerPacket, $names): array {
                $stock = $this->remainingPacketStock($type, $sold->get($key, collect()));

                return [
                    ...$type,
                    'available_packets' => $stock['packets'],
                    'loose_pieces' => max(0, (int) round($stock['pieces'] - $stock['packets'] * $piecesPerPacket)),
                    'available_quantity' => round($stock['pieces'] / self::PIECES_IN_A_DOZEN, 2),
                    'pieces_by_color' => $stock['pieces_by_color'],
                    'colors' => collect($type['colors'])
                        ->map(fn (array $color): array => ['id' => $color['color_id'], 'name' => $names[$color['color_id']] ?? null, 'pieces' => $color['pieces']])
                        ->all(),
                ];
            })
            ->filter(fn (array $type): bool => $type['available_packets'] >= 1 || ($withLoosePieces && $type['loose_pieces'] >= 1))
            ->sortBy([
                fn (array $first, array $second): int => ($powers[$first['lens_power_id']] ?? PHP_FLOAT_MAX) <=> ($powers[$second['lens_power_id']] ?? PHP_FLOAT_MAX),
                fn (array $first, array $second): int => $first['first_batch_id'] <=> $second['first_batch_id'],
            ])
            ->map(fn (array $type): array => Arr::only($type, ['lens_power_id', 'colors', 'available_packets', 'loose_pieces', 'available_quantity', 'pieces_by_color']))
            ->values()
            ->all();
    }

    /**
     * The pieces that came in of each packet type, on the purchase invoices both sides confirmed, keyed by the type:
     * each with its lens power, the mix of colors in its packets, and the first batch it came in, to keep the oldest first.
     *
     * @return Collection<string, array{lens_power_id: ?int, colors: list<array{color_id: int, pieces: float}>, pieces: float, pieces_by_color: array<int, float>, first_batch_id: int}>
     */
    protected function piecesBoughtByPacketType(): Collection
    {
        $batches = $this->hasStockLoaded()
            ? $this->confirmedBatches
            : $this->batchesOfInvoicesWith(InvoiceStatus::Confirmed)->with(['invoiceItem.colors', 'colors'])->orderBy('id')->get();

        return $batches
            ->groupBy(fn (Batch $batch): string => self::packetTypeKey($batch->lens_power_id === null ? null : (int) $batch->lens_power_id, $this->colorsOfBatch($batch)))
            ->map(fn (Collection $batches): array => [
                'lens_power_id' => $batches->first()->lens_power_id === null ? null : (int) $batches->first()->lens_power_id,
                'colors' => self::colorMix($this->colorsOfBatch($batches->first())),
                'pieces' => (float) $batches->sum('quantity'),
                'pieces_by_color' => $batches
                    ->flatMap(fn (Batch $batch): Collection => $batch->colors)
                    ->groupBy('color_id')
                    ->map(fn (Collection $colors): float => (float) $colors->sum('pieces'))
                    ->all(),
                'first_batch_id' => (int) $batches->first()->id,
            ]);
    }

    /**
     * @return Collection<string, Collection<int, OrderItem>>
     */
    protected function soldLinesByPacketType(?int $exceptOrderId = null, ?int $exceptLineId = null): Collection
    {
        $lines = $this->hasStockLoaded()
            ? $this->soldLines
            : $this->soldLines()->get(['id', 'order_id', 'lens_power_id', 'colors', 'sold_color_id', 'pieces']);

        return $lines
            ->reject(fn (OrderItem $line): bool => $line->order_id === $exceptOrderId || $line->id === $exceptLineId)
            ->groupBy(fn (OrderItem $line): string => self::packetTypeKey($line->lens_power_id, $line->colors));
    }

    /**
     * A complete packet needs every color in its mix. Retail sales use the remaining pieces of an opened packet first.
     *
     * @param  array{pieces: float, colors: list<array{color_id: int, pieces: float}>, pieces_by_color: array<int, float>}  $bought
     * @param  Collection<int, OrderItem>  $soldLines
     * @return array{pieces: float, packets: int, pieces_by_color: array<int, float>}
     */
    protected function remainingPacketStock(array $bought, Collection $soldLines): array
    {
        $size = max((int) $this->pieces_per_packet, 1);
        $pieces = $bought['pieces'] - (float) $soldLines->sum('pieces');
        $packets = (int) floor(($pieces + 0.0001) / $size);

        if ($bought['colors'] === []) {
            return ['pieces' => $pieces, 'packets' => max(0, $packets), 'pieces_by_color' => []];
        }

        $soldByColor = [];

        foreach ($soldLines as $line) {
            foreach ($line->soldPiecesByColor() as $colorId => $sold) {
                $soldByColor[$colorId] = ($soldByColor[$colorId] ?? 0.0) + $sold;
            }
        }

        $piecesByColor = [];

        foreach (collect($bought['colors'])->groupBy('color_id')->map->sum('pieces') as $colorId => $piecesPerPacket) {
            if ($piecesPerPacket <= 0) {
                continue;
            }

            $left = ($bought['pieces_by_color'][$colorId] ?? 0.0) - ($soldByColor[$colorId] ?? 0.0);
            $piecesByColor[$colorId] = $left;
            $packets = min($packets, (int) floor(($left + 0.0001) / $piecesPerPacket));
        }

        return ['pieces' => $pieces, 'packets' => max(0, $packets), 'pieces_by_color' => $piecesByColor];
    }

    /**
     * The mix of colors in one packet of a batch: the colors of its line, which are the same for all the line's packets,
     * or none for a line without colors.
     *
     * @return list<array{color_id: int, pieces: float}>
     */
    protected function colorsOfBatch(Batch $batch): array
    {
        return self::colorMix($batch->invoiceItem?->colors->map(fn (InvoiceItemColor $color): array => [
            'color_id' => $color->color_id,
            'pieces' => $color->pieces,
        ])->all());
    }

    /**
     * What is left of one color of this item at one lens power (or without a power when it is null), in pieces, for its page:
     * the pieces of the color that came in at that power on the purchase invoices both sides confirmed, minus the pieces of it
     * that left in the packets sold there. A sold packet takes its own colors with it.
     */
    public function availablePiecesOfColor(?int $lensPowerId, int $colorId): float
    {
        $bought = (float) BatchColor::query()
            ->where('color_id', $colorId)
            ->whereIn('batch_id', $this->batchesOfInvoicesWith(InvoiceStatus::Confirmed)->where('lens_power_id', $lensPowerId)->select('id'))
            ->sum('pieces');

        $sold = OrderItem::query()
            ->where('item_id', $this->id)
            ->where('lens_power_id', $lensPowerId)
            ->whereNotNull('colors')
            ->whereHas('order')
            ->get(['colors', 'sold_color_id', 'pieces'])
            ->sum(fn (OrderItem $line): float => $line->soldPiecesByColor()[$colorId] ?? 0.0);

        return $bought - $sold;
    }

    /**
     * What came in of this item in each color at each lens power, for its page, in pieces: the pieces that arrived (on the invoices
     * both sides confirmed) and that are on their way (on the invoices only the importer confirmed), and the pieces left
     * (what arrived minus what left in the packets sold), from the lowest power (the pieces without a power last), then by color.
     * Deleted lines and the lines of deleted invoices are not counted.
     *
     * @return Collection<int, array{power: ?string, color: ?string, arrived_pieces: float, incoming_pieces: float, remaining_pieces: float}>
     */
    public function quantitiesByColor(): Collection
    {
        return once(function (): Collection {
            $batches = Batch::query()
                ->where('item_id', $this->id)
                ->whereHas('invoice', fn (Builder $query): Builder => $query
                    ->whereIn('status', [InvoiceStatus::Confirmed, InvoiceStatus::ImporterConfirmed]));
            $sold = $this->piecesSoldByPowerAndColor();

            return $this->colorRowsOf($batches)
                ->groupBy(fn (array $row): string => $row['lens_power_id'].'|'.$row['color_id'])
                ->sortBy(fn (Collection $rows): string => $rows->first()['sort'])
                ->map(fn (Collection $rows, string $key): array => [
                    'power' => $rows->first()['power'],
                    'color' => $rows->first()['color'],
                    'arrived_pieces' => (float) $rows->where('arrived', true)->sum('pieces'),
                    'incoming_pieces' => (float) $rows->where('arrived', false)->sum('pieces'),
                    'remaining_pieces' => (float) $rows->where('arrived', true)->sum('pieces') - (float) ($sold[$key] ?? 0),
                ])
                ->values();
        });
    }

    /**
     * The pieces of each color that left in the packets sold of this item on the orders that are not deleted, keyed by
     * the lens power and the color ("power|color"). A sold packet takes its own colors with it, in the share of its mix.
     * It is availablePiecesOfColor() for every power and color at once.
     *
     * @return array<string, float>
     */
    protected function piecesSoldByPowerAndColor(): array
    {
        $sold = [];

        $lines = OrderItem::query()
            ->where('item_id', $this->id)
            ->whereNotNull('colors')
            ->whereHas('order')
            ->get(['lens_power_id', 'colors', 'sold_color_id', 'pieces']);

        foreach ($lines as $line) {
            foreach ($line->soldPiecesByColor() as $colorId => $pieces) {
                $key = ($line->lens_power_id === null ? '' : (int) $line->lens_power_id).'|'.$colorId;
                $sold[$key] = ($sold[$key] ?? 0.0) + $pieces;
            }
        }

        return $sold;
    }

    /**
     * The pieces of each color in the given batches, one row for each color of each batch, with whether its invoice arrived
     * (both sides confirmed it) and a key that sorts it by power (none last) and then by color name.
     *
     * @param  Builder<Batch>  $batches
     * @return Collection<int, array{lens_power_id: ?int, power: ?string, color_id: int, color: ?string, pieces: float, arrived: bool, sort: string}>
     */
    protected function colorRowsOf(Builder $batches): Collection
    {
        return $batches
            ->with(['invoice', 'lensPower', 'colors.color' => fn ($query) => $query->withTrashed()])
            ->get()
            ->flatMap(fn (Batch $batch): Collection => $batch->colors->map(fn (BatchColor $color): array => [
                'lens_power_id' => $batch->lens_power_id === null ? null : (int) $batch->lens_power_id,
                'power' => $batch->lensPower?->value,
                'color_id' => (int) $color->color_id,
                'color' => $color->color?->name,
                'pieces' => (float) $color->pieces,
                'arrived' => $batch->invoice->status === InvoiceStatus::Confirmed,
                'sort' => sprintf('%012.2f|%s', $batch->lensPower === null ? 999999999 : (float) $batch->lensPower->value, $color->color?->name),
            ]));
    }

    /**
     * What one piece comes to at this price of one dozen: the dozen's price ÷ the pieces in a dozen. It is only shown, never saved.
     */
    public static function piecePrice(float $dozenPrice): float
    {
        return $dozenPrice / self::PIECES_IN_A_DOZEN;
    }

    /**
     * Writes the available quantity again, from the beginning. Every change on the orders calls this, and nothing else:
     * it reads all the sales and all the purchases confirmed by both sides, and writes the number.
     * Nothing in the system adds to the number or takes from it, so it never drifts.
     */
    public function recalculateAvailableQuantity(): void
    {
        $this->available_quantity = $this->availableQuantity();

        $this->saveQuietly();
    }

    /**
     * Writes the available quantity, the incoming quantity, and the cost again, from the beginning.
     * Every change on the purchase side calls this, because a purchase can touch the three of them.
     */
    public function recalculateStock(): void
    {
        $costPrice = $this->costPriceOfTheLastPurchase();

        if (abs($costPrice - (float) $this->cost_price) > 0.0001) {
            $this->last_cost_price = (float) $this->cost_price;
        }

        $this->available_quantity = $this->availableQuantity();
        $this->incoming_quantity = $this->incomingQuantity();
        $this->cost_price = $costPrice;

        $this->saveQuietly();
    }

    /**
     * Everything sold of this item, in dozens: the quantity of its lines on the orders that are not deleted.
     */
    public function soldQuantity(): float
    {
        if (array_key_exists('sold_quantity', $this->attributes)) {
            return (float) $this->attributes['sold_quantity'];
        }

        return (float) OrderItem::query()
            ->where('item_id', $this->id)
            ->whereHas('order')
            ->sum('quantity');
    }

    /**
     * What each sale type sold of this item, since the beginning or inside the period: the wholesale by the packet and the retail
     * by the piece, each with its pieces, its dozens, its amount (the lines' total prices, as the item sales report counts them),
     * the lines' shares of their orders' discounts, what the amount came to after them (net), the profit its lines froze (after
     * the discount), and the orders it was sold on. Deleted orders and deleted lines are not counted.
     * This is the only definition of the sales of an item by sale type.
     *
     * @return array{wholesale: array{packets: ?float, pieces: int, dozens: float, amount: float, discount: float, net: float, orders: int, profit: float}, retail: array{pieces: int, dozens: float, amount: float, discount: float, net: float, orders: int, profit: float}}
     */
    public function salesByType(?Period $period = null): array
    {
        $query = OrderItem::query()
            ->where('order_items.item_id', $this->id)
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereNull('orders.deleted_at');

        $sales = ($period?->applyTo($query, 'orders.date') ?? $query)
            ->toBase()
            ->selectRaw('orders.sale_type, sum(order_items.pieces) as pieces, sum(order_items.total_price) as amount, sum(order_items.discount) as discount, sum(order_items.profit) as profit, count(distinct order_items.order_id) as orders')
            ->groupBy('orders.sale_type')
            ->get()
            ->keyBy('sale_type');

        $ofType = function (OrderSaleType $type) use ($sales): array {
            $sale = $sales->get($type->value);
            $pieces = (int) ($sale->pieces ?? 0);
            $amount = round((float) ($sale->amount ?? 0), 2);
            $discount = round((float) ($sale->discount ?? 0), 2);

            return [
                'pieces' => $pieces,
                'dozens' => round($pieces / self::PIECES_IN_A_DOZEN, 2),
                'amount' => $amount,
                'discount' => $discount,
                'net' => round($amount - $discount, 2),
                'orders' => (int) ($sale->orders ?? 0),
                'profit' => (float) ($sale->profit ?? 0),
            ];
        };

        $wholesale = $ofType(OrderSaleType::Wholesale);

        return [
            'wholesale' => ['packets' => $this->soldPackets($wholesale['pieces']), ...$wholesale],
            'retail' => $ofType(OrderSaleType::Retail),
        ];
    }

    /**
     * Sold pieces in this item's packets: the pieces ÷ the pieces in its packet, so pieces sold by the piece count as part of a packet
     * (72 pieces of a 20 pieces packet are 3.6 packets). Nothing for an item without a packet size.
     */
    public function soldPackets(float $pieces): ?float
    {
        $piecesPerPacket = (int) $this->pieces_per_packet;

        return $piecesPerPacket > 0 ? round($pieces / $piecesPerPacket, 2) : null;
    }

    /**
     * What is left of this item's packets now: its pieces, its whole packets, its loose pieces, and every opened packet with
     * its power, its colors, and the pieces left in it. A wholesale sale takes whole packets only; the loose pieces sell by the piece.
     *
     * @return array{pieces: int, whole_packets: int, loose_pieces: int, open_packets: list<array{power: ?string, colors: list<?string>, pieces_left: int}>}
     */
    public function stockBreakdown(): array
    {
        $types = collect($this->packetTypesLeft(withLoosePieces: true));
        $piecesPerPacket = (int) $this->pieces_per_packet;
        $powers = LensPower::withTrashed()->whereIn('id', $types->pluck('lens_power_id')->filter())->pluck('value', 'id');
        $wholePackets = (int) $types->sum('available_packets');
        $loosePieces = (int) $types->sum('loose_pieces');

        return [
            'pieces' => $wholePackets * $piecesPerPacket + $loosePieces,
            'whole_packets' => $wholePackets,
            'loose_pieces' => $loosePieces,
            'open_packets' => $types
                ->filter(fn (array $type): bool => $type['loose_pieces'] >= 1)
                ->map(fn (array $type): array => [
                    'power' => $type['lens_power_id'] === null ? null : (string) $powers[$type['lens_power_id']],
                    'colors' => array_column($type['colors'], 'name'),
                    'pieces_left' => (int) $type['loose_pieces'],
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * What one dozen of this item cost on average across everything bought of it: all the money paid for it
     * over all the pieces bought, × the pieces in a dozen, so a big purchase weighs more than a small one.
     * Only the purchases both sides confirmed are counted, like everywhere else.
     */
    public function averagePurchasePrice(): float
    {
        $batches = $this->purchases()->get();
        $quantity = (float) $batches->sum('quantity');

        if ($quantity <= 0) {
            return 0.0;
        }

        return round($batches->sum(fn (Batch $batch): float => (float) $batch->quantity * (float) $batch->purchase_price) / $quantity * self::PIECES_IN_A_DOZEN, 2);
    }

    /**
     * The most this item was ever bought for, per dozen.
     */
    public function highestPurchasePrice(): float
    {
        return round((float) $this->purchases()->max('purchase_price') * self::PIECES_IN_A_DOZEN, 2);
    }

    /**
     * The least this item was ever bought for, per dozen.
     */
    public function lowestPurchasePrice(): float
    {
        return round((float) $this->purchases()->min('purchase_price') * self::PIECES_IN_A_DOZEN, 2);
    }

    /**
     * The purchases of this item that count: the batches of the invoices both sides confirmed, of a real quantity and price.
     *
     * @return Builder<Batch>
     */
    protected function purchases(): Builder
    {
        return $this->batchesOfInvoicesWith(InvoiceStatus::Confirmed)
            ->where('quantity', '>', 0)
            ->where('purchase_price', '>', 0);
    }

    /**
     * The price of a dozen on the last batch that came in on an invoice both sides confirmed: its piece price × 12, rounded to two decimals.
     * A batch without a quantity or without a price, such as a return, does not set the cost. Without any batch the cost is zero.
     */
    protected function costPriceOfTheLastPurchase(): float
    {
        $batch = $this->purchases()
            ->orderByDesc('invoice_id')
            ->orderByDesc('id')
            ->first();

        return $batch === null ? 0.0 : round((float) $batch->purchase_price * self::PIECES_IN_A_DOZEN, 2);
    }

    /**
     * This item's batches that came in on invoices of the given status. Deleted batches and deleted invoices are left out.
     *
     * @return Builder<Batch>
     */
    protected function batchesOfInvoicesWith(InvoiceStatus $status): Builder
    {
        return Batch::query()
            ->where('item_id', $this->id)
            ->whereHas('invoice', fn (Builder $query): Builder => $query->where('status', $status));
    }

    /**
     * The public url of the item's picture, shown beside its name wherever the item is shown; nothing for an item without one.
     */
    public function imageUrl(): ?string
    {
        return $this->image ? Storage::disk('public')->url($this->image) : null;
    }

    /**
     * The profit margin: the sale price minus the cost price. It is not stored.
     * The cost price is read only for users: it is not fillable, so only the system sets it.
     */
    public function profitMargin(): float
    {
        return (float) $this->sale_price - (float) $this->cost_price;
    }

    /**
     * Creates the item's specific description, or renames it to the item's name.
     * It is saved without an audit, because it is a copy of the item.
     */
    protected function syncSpecificDescription(): void
    {
        $description = $this->specificDescription()->withTrashed()->first();

        if ($description === null) {
            (new SpecificDescription([
                'general_description_id' => GeneralDescription::purchases()->id,
                'item_id' => $this->id,
                'name' => $this->name,
            ]))->saveQuietly();

            return;
        }

        if ($description->name !== $this->name) {
            $description->name = $this->name;
            $description->saveQuietly();
        }
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sale_price' => 'float',
            'piece_sale_price' => 'float',
            'pieces_per_packet' => 'integer',
            'cost_price' => 'float',
            'last_cost_price' => 'float',
            'available_quantity' => 'float',
            'incoming_quantity' => 'float',
        ];
    }
}
