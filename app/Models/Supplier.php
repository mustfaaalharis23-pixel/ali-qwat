<?php

namespace App\Models;

use App\Metrics\Period;
use Database\Factories\SupplierFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

#[Fillable(['name_ar', 'name_zh', 'phone', 'email', 'contract', 'notes'])]
class Supplier extends BaseModel
{
    /** @use HasFactory<SupplierFactory> */
    use HasFactory, SoftDeletes;

    /**
     * The contract file is removed from the public disk when it is replaced or removed, or when the supplier is force deleted.
     * A soft deleted supplier keeps its file, so it can be restored.
     */
    protected static function booted(): void
    {
        static::updated(function (Supplier $supplier): void {
            if ($supplier->wasChanged('contract') && filled($supplier->getRawOriginal('contract'))) {
                Storage::disk('public')->delete($supplier->getRawOriginal('contract'));
            }
        });

        static::forceDeleted(function (Supplier $supplier): void {
            if (filled($supplier->contract)) {
                Storage::disk('public')->delete($supplier->contract);
            }
        });
    }

    /**
     * The items (products) of this supplier.
     *
     * @return HasMany<Item, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(Item::class);
    }

    /**
     * The invoices of this supplier. Only purchase invoices have a supplier.
     *
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * The total purchases from this supplier: the sum of the amounts of its purchase invoices.
     */
    public function totalPurchases(): float
    {
        return (float) $this->invoices()->purchases()->sum('amount');
    }

    /**
     * The total paid to this supplier: the sum of the paid amounts of its purchase invoices, which are the sums of their payoffs.
     */
    public function totalPaid(): float
    {
        return (float) $this->invoices()->purchases()->sum('paid_amount');
    }

    /**
     * The total debt to this supplier: the sum of the remaining of its debts.
     */
    public function totalDebt(): float
    {
        return (float) $this->invoices()->debts()->sum('remaining');
    }

    /**
     * Reads with every supplier of a list, for the list to show and sort by: what was bought from it inside the period, as
     * totalPurchases() counts it (purchases_amount); what is still owed to it, as totalDebt() counts it (debt); and what its
     * items sold inside the period after their orders' discounts, on the orders that are not deleted (items_sales_amount),
     * with for who may see the cost the profit they kept (items_profit).
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public static function withFigures(Builder $query, Period $period, bool $withCost): Builder
    {
        $sales = fn (string $figure): Builder => OrderItem::query()
            ->selectRaw("coalesce(sum({$figure}), 0)")
            ->join('items', 'items.id', '=', 'order_items.item_id')
            ->whereColumn('items.supplier_id', 'suppliers.id')
            ->whereHas('order', fn (Builder $order): Builder => $period->applyTo($order, 'date'));

        return $query->addSelect([
            'purchases_amount' => $period->applyTo(Invoice::query()->purchases()->selectRaw('coalesce(sum(invoices.amount), 0)')->whereColumn('invoices.supplier_id', 'suppliers.id'), 'invoices.date'),
            'debt' => Invoice::query()->debts()->selectRaw('coalesce(sum(invoices.remaining), 0)')->whereColumn('invoices.supplier_id', 'suppliers.id'),
            'items_sales_amount' => $sales('order_items.total_price - coalesce(order_items.discount, 0)'),
            ...($withCost ? ['items_profit' => $sales('order_items.profit')] : []),
        ]);
    }

    /**
     * The number of this supplier's items that are not deleted.
     */
    public function itemsCount(): int
    {
        return $this->items()->count();
    }
}
