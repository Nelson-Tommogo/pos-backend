<?php

namespace App\Http;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ReportsController
{
    public function today(Request $request): array
    {
        $zone = $request->validate(['timezone' => 'sometimes|required|timezone'])['timezone'] ?? 'Africa/Nairobi';
        $today = CarbonImmutable::today($zone)->toDateString();
        $request->merge(['from' => $today, 'to' => $today, 'timezone' => $zone]);

        return $this->index($request);
    }

    public function sales(Request $request): array
    {
        $request->validate([
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d',
            'timezone' => 'sometimes|required|timezone',
        ]);

        return $this->index($request);
    }

    public function topProducts(Request $request): array
    {
        $report = $this->index($request);
        if ($request->user()->role === 'platform_admin') {
            return [
                'shops' => array_map(
                    fn (array $shop) => [
                        'shop_id' => $shop['shop_id'],
                        'shop_name' => $shop['shop_name'],
                        'currency' => $shop['currency'],
                        'products' => $shop['top_products'],
                    ],
                    $report['shops'],
                ),
            ];
        }

        return ['products' => $report['top_products']];
    }

    public function shift(Request $request, RegisterController $registers, int $shift)
    {
        $workspace = new Workspace($request);
        $workspace->authorizePermission('reports.read');

        return $registers->report($workspace, $shift);
    }

    public function index(Request $request): array
    {
        $isPlatformAdmin = $request->user()->role === 'platform_admin';
        $workspace = $isPlatformAdmin ? null : new Workspace($request);
        $rules = [
            'from' => 'sometimes|required|date_format:Y-m-d',
            'to' => 'sometimes|required|date_format:Y-m-d',
            'branch_id' => ['sometimes', 'required', 'integer', Rule::exists('branches', 'id')],
            'timezone' => 'sometimes|required|timezone',
            'from_at' => 'sometimes|required|date_format:Y-m-d\TH:i:sP',
            'to_at' => 'sometimes|required|date_format:Y-m-d\TH:i:sP',
        ];

        if ($isPlatformAdmin) {
            $rules += [
                'shop_id' => ['sometimes', 'required', 'integer', Rule::exists('shops', 'id')],
                'salesperson_id' => ['sometimes', 'required', 'integer', Rule::exists('users', 'id')],
                'customer_id' => ['sometimes', 'required', 'integer', Rule::exists('customers', 'id')],
                'product_id' => ['sometimes', 'required', 'integer', Rule::exists('products', 'id')],
                'payment_method' => ['sometimes', 'required', Rule::in([...Workspace::METHODS, 'credit'])],
            ];
        } else {
            $rules += SaleFilters::rules($workspace);
        }

        $data = $request->validate($rules);
        $zone = $data['timezone'] ?? 'Africa/Nairobi';
        $today = CarbonImmutable::today($zone);
        $precise = isset($data['from_at']) || isset($data['to_at']);
        if ($precise && (! isset($data['from_at'], $data['to_at']) || isset($data['from']) || isset($data['to']))) {
            throw ValidationException::withMessages(['from_at' => 'Provide both timestamps or use the date filters.']);
        }
        $start = $precise
            ? CarbonImmutable::parse($data['from_at'])->setTimezone($zone)
            : CarbonImmutable::parse($data['from'] ?? $today->subDays(6)->toDateString(), $zone)->startOfDay();
        $end = $precise
            ? CarbonImmutable::parse($data['to_at'])->setTimezone($zone)
            : CarbonImmutable::parse($data['to'] ?? $today->toDateString(), $zone)->startOfDay()->addDay();
        if ($end <= $start || $end > $start->addDays(366)) {
            throw ValidationException::withMessages([$precise ? 'to_at' : 'to' => 'Choose an ordered range of at most 366 days.']);
        }

        $from = $start->toDateString();
        $to = $end->subSecond()->toDateString();
        $range = [$start->utc(), $end->utc()];

        if (! $isPlatformAdmin) {
            $workspace->authorizePermission('reports.read');

            return $this->shopReport($workspace, $data, $zone, $from, $to, $range);
        }

        $shops = DB::table('shops')->select('id', 'name')->orderBy('id');
        if (isset($data['shop_id'])) {
            $shops->where('id', $data['shop_id']);
        }
        if (isset($data['branch_id'])) {
            $branchShopId = (int) DB::table('branches')->where('id', $data['branch_id'])->value('shop_id');
            if (isset($data['shop_id']) && (int) $data['shop_id'] !== $branchShopId) {
                throw ValidationException::withMessages([
                    'branch_id' => 'The branch does not belong to the selected shop.',
                ]);
            }
            $shops->where('id', $branchShopId);
        }

        $reports = [];
        foreach ($shops->get() as $shop) {
            $shopWorkspace = new Workspace($request, (int) $shop->id);
            $reports[] = [
                'shop_id' => (int) $shop->id,
                'shop_name' => $shop->name,
                ...$this->shopReport($shopWorkspace, $data, $zone, $from, $to, $range),
            ];
        }

        return [
            'from' => $from,
            'to' => $to,
            'from_at' => $range[0]->toIso8601String(),
            'to_at' => $range[1]->toIso8601String(),
            'timezone' => $zone,
            'shops' => $reports,
        ];
    }

    private function shopReport(Workspace $workspace, array $data, string $zone, string $from, string $to, array $range): array
    {
        $branch = isset($data['branch_id']) ? $workspace->branch($data['branch_id']) : null;
        $sales = $workspace->operations('sales');
        $payments = $workspace->operations('payments');
        $expenses = $workspace->operations('expenses')->whereBetween('incurred_on', [$from, $to]);
        $inventory = $workspace->operations('inventory');
        $purchases = $workspace->operations('purchases');
        $returnSales = $workspace->operations('sales');
        foreach ([$sales, $payments, $inventory, $expenses, $purchases] as $query) {
            if ($branch !== null) {
                $query->where('branch_id', $branch);
            }
        }
        if ($branch !== null) {
            $returnSales->where('branch_id', $branch);
        }
        foreach ([$sales, $payments] as $query) {
            $query->where('created_at', '>=', $range[0])->where('created_at', '<', $range[1]);
        }

        SaleFilters::apply($sales, $data, $workspace);
        SaleFilters::apply($returnSales, $data, $workspace);
        $salePayments = (clone $payments)->where('kind', 'sale')->where('status', 'confirmed')
            ->whereIn('sale_id', (clone $sales)->select('id'));
        $repayments = $payments->where('kind', 'repayment');
        if (isset($data['customer_id'])) {
            $repayments->where('customer_id', $data['customer_id']);
        }
        $returns = $workspace->operations('sale_returns')
            ->where('created_at', '>=', $range[0])->where('created_at', '<', $range[1])
            ->whereIn('sale_id', (clone $returnSales)->select('id'));
        if (isset($data['product_id'])) {
            $returns->whereExists(DB::table('sale_return_items')->selectRaw('1')
                ->whereColumn('sale_return_items.return_id', 'sale_returns.id')
                ->where('sale_return_items.product_id', $data['product_id']));
        }

        return DB::transaction(function () use ($workspace, $sales, $salePayments, $repayments, $returns, $inventory, $expenses, $purchases, $zone, $from, $to, $range): array {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $totals = (clone $sales)->selectRaw('count(*) AS sale_count, coalesce(sum(total_minor), 0)::bigint AS sales_minor, coalesce(round(avg(total_minor)), 0)::bigint AS average_minor')->first();
            $lines = (clone $sales)->crossJoin(DB::raw('LATERAL jsonb_array_elements(items) AS line'));
            $cost = (clone $lines)
                ->selectRaw("coalesce(sum((line->>'cost_minor')::bigint * (line->>'quantity')::bigint), 0)::bigint AS cost_minor")
                ->value('cost_minor');
            $subtotal = (int) (clone $sales)->selectRaw(
                'coalesce(sum(subtotal_minor - discount_minor - loyalty_discount_minor), 0)::bigint AS amount',
            )->value('amount');
            $tax = (int) (clone $sales)->sum('tax_minor');
            $returnSummary = (clone $returns)->selectRaw(
                'count(*)::integer AS return_count, coalesce(sum(subtotal_minor), 0)::bigint AS subtotal_minor, coalesce(sum(tax_minor), 0)::bigint AS tax_minor, coalesce(sum(total_minor), 0)::bigint AS total_minor',
            )->first();
            $restockedReturnCost = (int) DB::table('sale_return_items')
                ->join('sale_returns', function ($join): void {
                    $join->on('sale_returns.id', '=', 'sale_return_items.return_id')
                        ->on('sale_returns.shop_id', '=', 'sale_return_items.shop_id');
                })
                ->where('sale_return_items.shop_id', $workspace->shop)
                ->whereIn('sale_returns.id', (clone $returns)->where('restocked', true)->select('id'))
                ->selectRaw('coalesce(sum(sale_return_items.quantity * sale_return_items.unit_cost_minor), 0)::bigint AS cost_minor')
                ->value('cost_minor');
            $costAfterRestockedReturns = $cost - $restockedReturnCost;
            $purchaseSummary = $purchases
                ->crossJoin(DB::raw('LATERAL jsonb_array_elements(purchases.items) AS item'))
                ->selectRaw(
                    "count(DISTINCT purchases.id) FILTER (WHERE created_at >= ? AND created_at < ?) AS orders_placed,
                     count(DISTINCT purchases.id) FILTER (WHERE received_at >= ? AND received_at < ?) AS orders_received,
                     coalesce(sum((item->>'cost_minor')::bigint * (item->>'quantity')::bigint)
                         FILTER (WHERE received_at >= ? AND received_at < ?), 0)::bigint AS received_cost_minor",
                    [...$range, ...$range, ...$range],
                )
                ->where(function ($query) use ($range): void {
                    [$start, $end] = $range;
                    $query->where(fn ($query) => $query->where('created_at', '>=', $start)->where('created_at', '<', $end))
                        ->orWhere(fn ($query) => $query->where('received_at', '>=', $start)->where('received_at', '<', $end));
                })->first();
            $low = (clone $inventory)->whereRaw('(quantity - reserved_quantity) <= reorder_level')
                ->select('inventory.*')->selectRaw('(quantity - reserved_quantity) AS available_quantity');

            return [
                'from' => $from,
                'to' => $to,
                'from_at' => $range[0]->toIso8601String(),
                'to_at' => $range[1]->toIso8601String(),
                'timezone' => $zone,
                'currency' => $workspace->settings()->currency,
                'totals' => $totals,
                'returns' => $returnSummary,
                'net_sales_minor' => (int) $totals->sales_minor - (int) $returnSummary->total_minor,
                'purchases' => $purchaseSummary,
                'gross_profit_minor' => $subtotal - (int) $returnSummary->subtotal_minor - $costAfterRestockedReturns,
                'financial_summary' => [
                    'sales_excluding_tax_minor' => $subtotal,
                    'tax_minor' => $tax,
                    'returned_excluding_tax_minor' => (int) $returnSummary->subtotal_minor,
                    'returned_tax_minor' => (int) $returnSummary->tax_minor,
                    'credit_returns_minor' => (int) (clone $returns)->where('refund_method', 'credit')->sum('total_minor'),
                    'estimated_cost_minor' => $costAfterRestockedReturns,
                    'recorded_expenses_minor' => (int) $expenses->sum('amount_minor'),
                    'credit_sales_minor' => (int) (clone $salePayments)->where('method', 'credit')->sum('amount_minor'),
                    'credit_repayments_minor' => (int) $repayments->sum('amount_minor'),
                ],
                'top_products' => $lines
                    ->selectRaw("(line->>'product_id')::bigint AS product_id, sum((line->>'quantity')::bigint)::bigint AS quantity, sum(coalesce((line->>'discounted_total_minor')::bigint, (line->>'total_minor')::bigint))::bigint AS sales_excluding_tax_minor")
                    ->groupByRaw('1')->orderByDesc('sales_excluding_tax_minor')->orderBy('product_id')->limit(20)->get(),
                'daily_sales' => (clone $sales)->selectRaw('(created_at AT TIME ZONE ?)::date AS day, branch_id, sum(total_minor)::bigint AS total_minor', [$zone])
                    ->groupByRaw('1, branch_id')->orderBy('day')->orderBy('branch_id')->get(),
                'payment_mix' => $salePayments->selectRaw('method, sum(amount_minor)::bigint AS total_minor')->groupBy('method')->orderBy('method')->get(),
                'refund_mix' => (clone $returns)->selectRaw('refund_method AS method, sum(total_minor)::bigint AS total_minor')
                    ->groupBy('refund_method')->orderBy('refund_method')->get(),
                'cashiers' => (clone $sales)->selectRaw('user_id, count(*) AS sale_count, sum(total_minor)::bigint AS total_minor')
                    ->groupBy('user_id')->orderBy('user_id')->get(),
                'low_stock_count' => (clone $low)->count(),
                'low_stock' => $low->orderBy('branch_id')->orderBy('product_id')->limit(50)->get(),
                'stock_categories' => $inventory->join('products', 'inventory.product_id', '=', 'products.id')
                    ->where('products.shop_id', $workspace->shop)
                    ->selectRaw("coalesce(products.category, 'Uncategorized') AS category, sum(inventory.quantity) AS quantity")
                    ->groupBy('category')->orderBy('category')->get(),
            ];
        });
    }
}
