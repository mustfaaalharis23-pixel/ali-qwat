import type { Abilities } from '../../components/RecordActions';

/** An enum as the server sends it for a badge. */
export interface EnumBadge {
    value: string;
    label: string;
    color: string | null;
}

export interface OrderRow {
    id: number;
    customer: { id: number; name: string } | null;
    date: string | null;
    payment_type: EnumBadge | null;
    sale_type?: EnumBadge | null;
    items_count?: number;
    amount: number;
    total_amount: number;
    paid_amount: number;
    down_payment: number | null;
    weekly_payment: number | null;
    remaining: number;
    total_cost: number | null;
    profit: number | null;
    /** The profit ÷ what the order came to after its discount, for who may see the cost. */
    profit_margin_percentage: number | null;
    /** The discount ÷ the amount before it. */
    discount_percentage: number;
    cashier: string | null;
    user: string | null;
    deleted_at: string | null;
    print?: PrintLinks | null;
    can: Abilities;
}

export interface PrintLinks {
    a4: string;
    pos: string;
}

export interface OrderLine {
    id: number;
    item: { id: number; name: string; image_url: string | null } | null;
    power: string | null;
    colors: { name: string; pieces: number }[];
    quantity: number;
    packets: number;
    pieces: number;
    /** Whether the line was sold by the piece, on a retail order. */
    is_by_piece: boolean;
    price: number;
    total_price: number;
    /** The line's share of the order's discount, and what the line came to after it. */
    discount: number;
    net: number;
    cost_price: number | null;
    profit: number | null;
    /** The line's profit ÷ what it came to after its discount, for who may see the cost. */
    profit_margin_percentage: number | null;
}

export interface OrderPaymentLine {
    id: number;
    date: string;
    amount: number;
    is_down_payment: boolean;
    user: string | null;
    receipt_url: string;
}

export interface OrderDetails extends OrderRow {
    notes: string | null;
    discount: number;
    lines: OrderLine[];
    payments: OrderPaymentLine[] | null;
    weekly: { amount: number; is_late: boolean; late_text: string; is_due_today: boolean; next_text: string; left_text: string } | null;
    print: PrintLinks | null;
    can: Abilities & { pay: boolean; see_cost: boolean };
}

/** A cart line counts whole packets on a wholesale sale and individual pieces on a retail sale. */
export interface CartLineInput {
    item_id: number;
    lens_power_id: number | null;
    colors: { color_id: number; pieces: number }[];
    packets?: number;
    pieces?: number;
    sold_color_id?: number | null;
}

export type SaleType = 'wholesale' | 'retail';

export interface ItemCard {
    id: number;
    name: string;
    image: string | null;
    price: string;
    priceDinars: string;
    /** The price one piece sells at by retail, in dollars, and whether it is only the dozen's price ÷ 12. */
    piecePrice: string;
    piecePriceDinars: string;
    isDividedPiecePrice: boolean;
    piecesPerPacket: number;
    isOutOfStock: boolean;
    /** The dozens on the way on purchases not received yet, or null when none are. */
    incomingDozens: string | null;
    /** The dozens on the way split by the stage of their purchase invoices, in the stages' order. */
    incoming: { stage: EnumBadge; dozens: string }[];
    powers: { id: number | null; value: string; dozens: string; isSelected: boolean }[];
    showsTypes: boolean;
    types: { key: string; colors: { name: string; pieces: string }[]; packets: number; loosePieces: number; dozens: string; isSelected: boolean }[];
    dozensLeft: string;
    packetsLeft: number;
    /** The loose pieces of an opened packet of the type the card is on, and every piece left of it. */
    loosePieces: number;
    piecesLeft: number;
    retailColors: { id: number; name: string; piecesLeft: number }[];
    lineKey: string | null;
    inCart: number;
    inCartBreakdown: string | null;
    line: Pick<CartLineInput, 'item_id' | 'lens_power_id' | 'colors'> | null;
    powerKey: string;
}

export interface CartSummaryLine {
    key: string;
    name: string;
    image: string | null;
    power: string | number | null;
    colors: { name: string; pieces: string }[];
    packets: number;
    pieces: number;
    /** The dollar price per piece from the catalog or the saved order line. */
    piecePrice: number;
    piecePriceDinars: string | null;
    breakdown: string;
    total: number;
    totalText: string;
    totalDinars: number;
    totalDinarsText: string;
    item_id: number;
    lens_power_id: number | null;
    colorIds: { color_id: number; pieces: number }[];
    soldColorId: number | null;
    packetsLeft: number;
    piecesLeft: number;
    dozensLeft: string;
}

export interface CartSummary {
    quoteToken: string;
    lines: CartSummaryLine[];
    subtotal: number;
    subtotalText: string;
    discount: number;
    discountText: string;
    discountPercent: number | null;
    /** The items whose lines the discount takes below their cost, by name only. */
    losingItems: string[];
    total: number;
    totalText: string;
    dinarRate: number;
    subtotalDinars: number;
    subtotalDinarsText: string;
    discountDinars: number;
    discountDinarsText: string;
    totalDinars: number;
    totalDinarsText: string;
}

export interface Customer {
    id: number;
    name: string;
    phone: string | null;
    email: string | null;
    payment_type: EnumBadge | null;
    is_invoice_by_invoice: boolean;
    contract: string | null;
    contract_url: string | null;
    debt: number;
    /** What the customer bought inside the list's period, on the list only; the profit and margin for who may see the cost. */
    purchases_amount?: number;
    orders_count?: number;
    purchases_profit?: number;
    purchases_margin?: number;
    last_order_date?: string | null;
    deleted_at: string | null;
    can: Abilities & { pay: boolean };
}

export interface CustomerPayment {
    id: number;
    customer?: { id: number; name: string } | null;
    date: string | null;
    amount: number;
    is_down_payment: boolean;
    image_url: string | null;
    notes: string | null;
    user?: string | null;
    /** Who still holds the money of the payment, until a transfer moves it to the accountant; null once it is with the accountant. */
    held_by?: string | null;
    invoice?: { id: number; name: string | null } | null;
    allocations?: { order_id: number; order_date: string | null; order_total: number | null; amount: number }[];
    receipt_url: string | null;
    deleted_at: string | null;
    can: Abilities;
}
