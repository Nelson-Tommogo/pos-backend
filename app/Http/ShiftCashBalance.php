<?php

namespace App\Http;

use Illuminate\Support\Facades\DB;

class ShiftCashBalance
{
    public static function expected(Workspace $workspace, object $shift): int
    {
        $cashPayments = (int) $workspace->operations('payments')->where('shift_id', $shift->id)
            ->where('method', 'cash')->where('status', 'confirmed')->sum('amount_minor');
        $cashRefunds = (int) $workspace->operations('sale_returns')->where('shift_id', $shift->id)
            ->where('refund_method', 'cash')->sum('total_minor');
        $movements = DB::table('shift_cash_movements')->where('shift_id', $shift->id);
        if ($workspace->shop !== null) {
            $movements->where('shop_id', $workspace->shop);
        }
        $cashIn = (int) (clone $movements)->where('direction', 'in')->sum('amount_minor');
        $cashOut = (int) (clone $movements)->where('direction', 'out')->sum('amount_minor');

        return (int) $shift->opening_cash_minor + $cashPayments + $cashIn - $cashRefunds - $cashOut;
    }
}
