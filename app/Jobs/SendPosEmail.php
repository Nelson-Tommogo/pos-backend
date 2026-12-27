<?php

namespace App\Jobs;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use NumberFormatter;
use Throwable;

class SendPosEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 30;
    public array $backoff = [30, 120];

    private function __construct(
        private string $kind,
        private int $record,
        private ?int $shop,
        private ?int $branch = null,
        private ?string $reportDate = null,
    )
    {
        $this->onQueue('mail');
    }

    public static function account(User $user): void
    {
        self::schedule(new self('account', $user->id, $user->shop_id));
    }

    public static function customer(int $shop, int $customer): void
    {
        self::schedule(new self('customer', $customer, $shop));
    }

    public static function receipt(int $shop, int $sale): void
    {
        self::schedule(new self('receipt', $sale, $shop));
    }

    public static function stockAlert(int $shop, int $branch, int $product): void
    {
        self::schedule(new self('stock_alert', $product, $shop, $branch));
    }

    public static function dailyReport(int $shop, int $user, string $date): void
    {
        self::schedule(new self('daily_report', $user, $shop, reportDate: $date));
    }

    private static function schedule(self $job): void
    {
        $queue = config('queue.connections.'.config('queue.default'));
        if (($queue['driver'] ?? null) === 'database'
            && ($queue['connection'] ?? config('database.default')) === config('database.default')) {
            // The pending job and its business record commit in the same database transaction.
            Bus::dispatch($job->beforeCommit());

            return;
        }

        DB::afterCommit(function () use ($job): void {
            try {
                Bus::dispatch($job);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    public function handle(): void
    {
        match ($this->kind) {
            'account' => $this->accountEmail(),
            'customer' => $this->customerEmail(),
            'receipt' => $this->receiptEmail(),
            'stock_alert' => $this->stockAlertEmail(),
            'daily_report' => $this->dailyReportEmail(),
        };
    }

    private function accountEmail(): void
    {
        if (app()->environment('production') && in_array(config('mail.default'), ['log', 'array'], true)) {
            throw new \RuntimeException('Account setup emails require a real production mailer; configure MAIL_MAILER and SMTP credentials.');
        }

        DB::transaction(function (): void {
            $user = User::where('shop_id', $this->shop)->lockForUpdate()->find($this->record);
            if ($user !== null) {
                $status = Password::sendResetLink(['email' => $user->email], function (User $recipient, string $token): string {
                    $recipient->sendAccountSetupNotification($token);

                    return Password::RESET_LINK_SENT;
                });
                if ($status !== Password::RESET_LINK_SENT) {
                    throw new \RuntimeException("Could not send the account setup email for user {$user->id}: {$status}");
                }
            }
        });
    }

    private function customerEmail(): void
    {
        $customer = DB::table('customers')->where('shop_id', $this->shop)->where('id', $this->record)->first();
        if ($customer?->email === null) {
            return;
        }
        $shop = DB::table('shops')->where('id', $this->shop)->value('name');
        Mail::raw(
            "Hello {$customer->name},\n\nYour customer record has been created with {$shop}.\n\nThank you.",
            fn ($message) => $message->to($customer->email)->subject('Welcome to your shop'),
        );
    }

    private function receiptEmail(): void
    {
        $sale = DB::table('sales')->where('shop_id', $this->shop)->where('id', $this->record)->first();
        if ($sale === null) {
            return;
        }
        $recipient = json_decode($sale->customer ?? 'null')?->email;
        if ($recipient === null) {
            return;
        }
        $shop = json_decode($sale->branding)->name ?? 'Northstar POS';
        $lines = [$shop, "Receipt #{$sale->id}", ''];
        foreach (json_decode($sale->items) as $item) {
            $amount = $this->formatMoney($item->total_minor, $sale->currency);
            $quantity = $item->sale_quantity ?? $item->quantity;
            $unit = isset($item->sale_unit) ? " {$item->sale_unit}" : '';
            $lines[] = "{$quantity}{$unit} × {$item->name}: {$amount}";
        }
        $lines[] = 'Subtotal: '.$this->formatMoney($sale->subtotal_minor, $sale->currency);
        $lines[] = 'Tax: '.$this->formatMoney($sale->tax_minor, $sale->currency);
        $lines[] = 'Total: '.$this->formatMoney($sale->total_minor, $sale->currency);
        $lines[] = "\nThank you for your purchase.";
        Mail::raw(
            implode("\n", $lines),
            fn ($message) => $message->to($recipient)->subject("Receipt #{$sale->id}"),
        );
    }

    private function stockAlertEmail(): void
    {
        $inventory = DB::table('inventory')
            ->join('products', function ($join): void {
                $join->on('products.shop_id', '=', 'inventory.shop_id')
                    ->on('products.id', '=', 'inventory.product_id');
            })
            ->join('branches', function ($join): void {
                $join->on('branches.shop_id', '=', 'inventory.shop_id')
                    ->on('branches.id', '=', 'inventory.branch_id');
            })
            ->where('inventory.shop_id', $this->shop)
            ->where('inventory.branch_id', $this->branch)
            ->where('inventory.product_id', $this->record)
            ->whereColumn('inventory.quantity', '<=', 'inventory.reorder_level')
            ->select('products.name as product_name', 'products.sku', 'branches.name as branch_name', 'inventory.quantity', 'inventory.reorder_level')
            ->first();
        if ($inventory === null) {
            return;
        }

        $recipients = DB::table('users')
            ->where('shop_id', $this->shop)
            ->whereIn('role', ['administrator', 'branch_manager', 'store_manager', 'stock_clerk'])
            ->where(fn ($query) => $query->whereNull('branch_id')->orWhere('branch_id', $this->branch))
            ->get(['email']);
        $shop = DB::table('shops')->where('id', $this->shop)->value('name');
        foreach ($recipients as $recipient) {
            Mail::raw(
                "{$shop} stock alert\n\nBranch: {$inventory->branch_name}\nProduct: {$inventory->product_name} ({$inventory->sku})\nRemaining: {$inventory->quantity}\nReorder level: {$inventory->reorder_level}",
                fn ($message) => $message->to($recipient->email)->subject("Low stock: {$inventory->product_name}"),
            );
        }
    }

    private function dailyReportEmail(): void
    {
        $user = DB::table('users')->where('shop_id', $this->shop)->find($this->record);
        if ($user === null) {
            return;
        }
        $stockAuthorized = in_array($user->role, ['administrator', 'branch_manager', 'store_manager', 'stock_clerk'], true);
        $financeAuthorized = in_array($user->role, ['administrator', 'branch_manager', 'store_manager', 'accountant'], true);
        if (! $stockAuthorized && ! $financeAuthorized) {
            return;
        }

        $zone = 'Africa/Nairobi';
        $day = CarbonImmutable::parse($this->reportDate, $zone);
        $start = $day->startOfDay()->utc();
        $end = $day->addDay()->startOfDay()->utc();
        $lines = [DB::table('shops')->where('id', $this->shop)->value('name'), 'Daily operations report for '.$day->toDateString(), ''];
        $branch = $user->branch_id;
        $currency = DB::table('shops')->where('id', $this->shop)->value('currency');
        if ($stockAuthorized) {
            $stock = DB::table('inventory')->where('shop_id', $this->shop)
                ->when($branch !== null, fn ($query) => $query->where('branch_id', $branch))
                ->selectRaw('count(*)::integer AS product_balances, coalesce(sum(quantity), 0)::bigint AS units_remaining')
                ->first();
            $low = DB::table('inventory')->where('inventory.shop_id', $this->shop)
                ->when($branch !== null, fn ($query) => $query->where('inventory.branch_id', $branch))
                ->whereColumn('inventory.quantity', '<=', 'inventory.reorder_level');
            $lines[] = 'Current stock: '.$stock->units_remaining.' units across '.$stock->product_balances.' product balances.';
            $lines[] = 'Low-stock product balances: '.$low->count().'.';
            foreach ((clone $low)->join('products', function ($join): void {
                $join->on('products.shop_id', '=', 'inventory.shop_id')->on('products.id', '=', 'inventory.product_id');
            })->join('branches', function ($join): void {
                $join->on('branches.shop_id', '=', 'inventory.shop_id')->on('branches.id', '=', 'inventory.branch_id');
            })->orderBy('branches.name')->orderBy('products.name')->limit(50)
                ->get(['branches.name as branch_name', 'products.name as product_name', 'products.sku', 'inventory.quantity', 'inventory.reorder_level']) as $item) {
                $lines[] = "Low: {$item->branch_name} — {$item->product_name} ({$item->sku}), {$item->quantity} remaining (reorder at {$item->reorder_level}).";
            }
            $lines[] = '';
        }
        if ($financeAuthorized) {
            $sales = DB::table('sales')->where('shop_id', $this->shop)
                ->when($branch !== null, fn ($query) => $query->where('branch_id', $branch))
                ->where('created_at', '>=', $start)->where('created_at', '<', $end);
            $lines[] = 'Sales: '.$sales->count().' receipts, '.$this->formatMoney((int) (clone $sales)->sum('total_minor'), $currency).'.';
        }

        if ($stockAuthorized || $financeAuthorized) {
            $purchases = DB::table('purchases')->where('shop_id', $this->shop)
                ->when($branch !== null, fn ($query) => $query->where('branch_id', $branch));
            $placed = (clone $purchases)->where('created_at', '>=', $start)->where('created_at', '<', $end)->count();
            $received = (clone $purchases)->where('received_at', '>=', $start)->where('received_at', '<', $end);
            $receivedCost = (clone $received)->crossJoin(DB::raw('LATERAL jsonb_array_elements(purchases.items) AS item'))
                ->selectRaw("coalesce(sum((item->>'cost_minor')::bigint * (item->>'quantity')::bigint), 0)::bigint AS received_cost_minor")
                ->first()->received_cost_minor;
            $lines[] = 'Purchases: '.$placed.' orders placed, '.$received->count().' received; received goods cost '.$this->formatMoney((int) $receivedCost, $currency).'.';
        }

        Mail::raw(
            implode("\n", $lines),
            fn ($message) => $message->to($user->email)->subject('Daily POS report: '.$day->toDateString()),
        );
    }

    private function formatMoney(int $minor, string $currency): string
    {
        if (class_exists(NumberFormatter::class)) {
            $formatter = new NumberFormatter('en_KE', NumberFormatter::CURRENCY);
            $formatter->setTextAttribute(NumberFormatter::CURRENCY_CODE, $currency);
            $digits = $formatter->getAttribute(NumberFormatter::FRACTION_DIGITS);
            $formatted = $formatter->formatCurrency($minor / (10 ** $digits), $currency);
            if ($formatted !== false) {
                return $formatted;
            }
        }

        return "{$currency} {$minor} (minor units)";
    }
}
