<?php

namespace App\Http;

use Illuminate\Support\Facades\DB;

class ShiftCashBalance
{
    public static function expected(Workspace $workspace, object $shift): int
    {
        $cashPayments = (int) $workspace->operations('payments')->where('shift_id', $shift->id)
            ->where('method', 'cash')->where('status', 'confirmed')->where('kind', 'sale')->sum('amount_minor');
        $cashRefunds = (int) $workspace->operations('sale_returns')->where('shift_id', $shift->id)
            ->where('refund_method', 'cash')->sum('total_minor');
        $cashIn = (int) DB::table('shift_cash_movements')->where('shop_id', $workspace->shop)
            ->where('shift_id', $shift->id)->where('direction', 'in')->sum('amount_minor');
        $cashOut = (int) DB::table('shift_cash_movements')->where('shop_id', $workspace->shop)
            ->where('shift_id', $shift->id)->where('direction', 'out')->sum('amount_minor');

        return (int) $shift->opening_cash_minor + $cashPayments + $cashIn - $cashRefunds - $cashOut;
    }
}
