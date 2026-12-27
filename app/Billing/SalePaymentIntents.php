<?php

namespace App\Billing;

use App\Http\AuditTrail;
use App\Http\ProductUnits;
use App\Http\SalesController;
use App\Http\Workspace;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class SalePaymentIntents
{
    public function __construct(private Daraja $daraja) {}

    public function start(Workspace $workspace, array $checkout, string $phone): array
    {
        $this->expireStale();
        $branch = $workspace->branch((int) $checkout['branch_id']);
        $checkout['branch_id'] = $branch;
        $sales = app(SalesController::class);
        $checkout['items'] = $sales->normalizeItems($checkout['items']);
        if (isset($checkout['customer'])) {
            ksort($checkout['customer']);
        }
        $hash = hash('sha256', json_encode([$checkout, $phone], JSON_THROW_ON_ERROR));

        [$intent, $amount] = DB::transaction(function () use ($workspace, $checkout, $phone, $hash, $branch, $sales): array {
            $shop = DB::table('shops')->where('id', $workspace->shop)->lockForUpdate()->firstOrFail();
            if ($shop->currency !== 'KES') {
                throw ValidationException::withMessages(['branch_id' => 'M-Pesa checkout is available only for KES shops.']);
            }
            $query = $workspace->records('payment_intents');
            $existing = (clone $query)->where('idempotency_key', $checkout['idempotency_key'])->first();
            if ($existing !== null) {
                abort_unless(
                    (int) $existing->user_id === (int) $workspace->user->id
                        && hash_equals($existing->request_hash, $hash),
                    409,
                    'The payment intent key is already in use.',
                );

                return [$existing, null];
            }
            if ($workspace->records('sales')->where('idempotency_key', $checkout['idempotency_key'])->exists()) {
                abort(409, 'The checkout key is already assigned to a completed sale.');
            }
            abort_unless($this->daraja->configured(), 503, 'M-Pesa is unavailable.');

            if (isset($checkout['shift_id'])) {
                $shift = $workspace->operations('register_shifts')->where('id', $checkout['shift_id'])->lockForUpdate()->firstOrFail();
                abort_if(
                    $shift->closed_at !== null || (int) $shift->branch_id !== $branch
                        || (int) $shift->user_id !== (int) $workspace->user->id,
                    409,
                    'The shift is not open for this user and branch.',
                );
            } elseif ($workspace->records('registers')->where('branch_id', $branch)->where('active', true)->exists()) {
                throw ValidationException::withMessages(['shift_id' => 'An open register shift is required for checkout at this branch.']);
            }

            $products = $workspace->records('products')
                ->whereIn('id', array_column($checkout['items'], 'product_id'))
                ->get()->keyBy('id');
            $sales->validateSaleItemCapabilities($workspace, $checkout['items']);
            $categories = $workspace->records('tax_categories')
                ->whereIn('id', $products->pluck('tax_category_id')->filter()->unique())
                ->get()->keyBy('id');
            $productQuote = [];
            $reservedQuantities = [];
            foreach ($checkout['items'] as $item) {
                $product = $products[$item['product_id']];
                $category = $product->tax_category_id === null ? null : $categories[$product->tax_category_id];
                $conversions = ProductUnits::conversions($product->unit_conversions ?? null);
                $unit = $item['unit'] ?? $product->unit;
                $factor = ProductUnits::factor($unit, $product->unit, $conversions, 'items');
                $productQuote[$item['product_id']] = [
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'category' => $product->category,
                    'price_minor' => (int) $product->price_minor,
                    'cost_minor' => (int) $product->cost_minor,
                    'unit' => $product->unit,
                    'unit_conversions' => $conversions,
                    'tax_category_id' => $category === null ? null : (int) $category->id,
                    'tax_rate_bps' => $category === null ? null : (int) $category->rate_bps,
                    'tax_pricing_mode' => $category?->pricing_mode,
                ];
                $reservedQuantities[$item['product_id']] = isset($item['weight'])
                    ? $sales->weightToMilli($item['weight'])
                    : $this->toMilli(ProductUnits::quantity($item['quantity'], $factor));
            }
            $amount = $sales->quoteAmount($workspace, $checkout['items'], (int) ($checkout['discount_minor'] ?? 0));
            if ($amount < 1) {
                throw ValidationException::withMessages(['discount_minor' => 'A provider payment must have a positive amount.']);
            }
            if ($amount % 100 !== 0) {
                throw ValidationException::withMessages(['discount_minor' => 'M-Pesa payments must total a whole currency unit.']);
            }
            $customerDetails = $checkout['customer'] ?? [];
            if (isset($checkout['customer_id'])) {
                $customer = $workspace->records('customers')->where('id', $checkout['customer_id'])->firstOrFail();
                $customerDetails = array_replace([
                    'name' => $customer->name,
                    'phone' => $customer->phone,
                    'email' => $customer->email,
                ], $customerDetails);
            }
            if (($checkout['email_receipt'] ?? false) && empty($customerDetails['email'])) {
                throw ValidationException::withMessages(['customer.email' => 'Provide an email address to send the receipt.']);
            }
            $checkout['_quote'] = [
                'currency' => $shop->currency,
                'tax_bps' => (int) $shop->tax_bps,
                'products' => $productQuote,
            ];
            $checkout['_reserved_quantities'] = $reservedQuantities;

            foreach ($checkout['items'] as $item) {
                $key = ['shop_id' => $workspace->shop, 'branch_id' => $branch, 'product_id' => $item['product_id']];
                $product = $products[$item['product_id']];
                if (! $product->track_stock) {
                    continue;
                }
                DB::table('inventory')->insertOrIgnore($key);
                $stock = DB::table('inventory')->where($key)->lockForUpdate()->firstOrFail();
                $needed = $checkout['_reserved_quantities'][$item['product_id']]
                    ?? (isset($item['weight'])
                        ? $sales->weightToMilli($item['weight'])
                        : ((int) $item['quantity'] * 1000));
                $available = $this->toMilli($stock->quantity) - $this->toMilli($stock->reserved_quantity);
                if (! $workspace->capabilities()->allow_negative_stock && $available < $needed) {
                    throw ValidationException::withMessages(['items' => "Insufficient available stock for product {$item['product_id']}."]);
                }
                DB::table('inventory')->where($key)->increment('reserved_quantity', $this->fromMilli($needed));
            }

            $id = $query->insertGetId([
                'shop_id' => $workspace->shop,
                'branch_id' => $branch,
                'user_id' => $workspace->user->id,
                'idempotency_key' => $checkout['idempotency_key'],
                'request_hash' => $hash,
                'state' => 'starting',
                'amount_minor' => $amount,
                'phone' => $phone,
                'checkout' => json_encode($checkout, JSON_THROW_ON_ERROR),
                'expires_at' => now()->addMinutes(10),
            ]);

            return [$query->where('id', $id)->firstOrFail(), $amount];
        }, 3);

        if ($amount === null) {
            return [$this->intent((int) $intent->id), false];
        }

        try {
            $reply = $this->daraja->push(
                (int) $intent->id,
                $amount,
                $phone,
                'POS'.substr(str_pad(strtoupper(base_convert((string) $intent->id, 10, 36)), 9, '0', STR_PAD_LEFT), -9),
                'POS sale',
            );
            $code = $this->code($reply['ResponseCode'] ?? null);
            if ($code === '0' && $this->validIdentifier($reply['CheckoutRequestID'] ?? null)
                && $this->validIdentifier($reply['MerchantRequestID'] ?? null)) {
                DB::table('payment_intents')->where('id', $intent->id)->where('state', 'starting')->update([
                    'state' => 'pending',
                    'checkout_request_id' => $reply['CheckoutRequestID'],
                    'merchant_request_id' => $reply['MerchantRequestID'],
                ]);
            } elseif ($code !== null && $code !== '0') {
                $this->fail((int) $intent->id, $code);
            } else {
                DB::table('payment_intents')->where('id', $intent->id)->where('state', 'starting')->update(['state' => 'review']);
            }
        } catch (DarajaNotSubmitted) {
            $this->fail((int) $intent->id, 'not_submitted');
        } catch (Throwable $exception) {
            logger()->warning('POS M-Pesa submission needs review.', ['payment_intent_id' => $intent->id]);
            DB::table('payment_intents')->where('id', $intent->id)->where('state', 'starting')->update(['state' => 'review']);
        }

        $intent = $this->intent((int) $intent->id);
        AuditTrail::record($workspace->user, 'payment_intent.create', 'payment_intent', (int) $intent->id,
            $branch, ['amount_minor' => (int) $intent->amount_minor, 'state' => $intent->state]);

        return [$intent, true];
    }

    public function reconcile(object $intent): object
    {
        if (! in_array($intent->state, ['pending', 'review'], true) || $intent->checkout_request_id === null) {
            return $this->intent((int) $intent->id);
        }
        if (! $this->daraja->configured()) {
            abort(503, 'M-Pesa is unavailable.');
        }
        $claimed = DB::table('payment_intents')->where('id', $intent->id)->whereIn('state', ['pending', 'review'])
            ->where(fn ($query) => $query->whereNull('checked_at')->orWhere('checked_at', '<', now()->subSeconds(30)))
            ->update(['checked_at' => now()]);
        if ($claimed === 0) {
            return $this->intent((int) $intent->id);
        }

        try {
            $reply = $this->daraja->query($intent->checkout_request_id);
        } catch (Throwable) {
            logger()->warning('POS M-Pesa status query could not be completed.', ['payment_intent_id' => $intent->id]);

            return $this->intent((int) $intent->id);
        }
        if (($reply['CheckoutRequestID'] ?? null) !== $intent->checkout_request_id
            || ($reply['MerchantRequestID'] ?? null) !== $intent->merchant_request_id
            || $this->code($reply['ResponseCode'] ?? null) !== '0') {
            return $this->expireIntentIfDue((int) $intent->id);
        }

        $result = $this->code($reply['ResultCode'] ?? null);
        if ($result === '0') {
            $this->settle((int) $intent->id);
        } elseif (in_array($result, ['1', '1032'], true)) {
            $this->fail((int) $intent->id, $result);
        } else {
            $this->expireIntentIfDue((int) $intent->id);
        }

        return $this->intent((int) $intent->id);
    }

    public function byCheckoutRequest(string $checkoutRequestId): ?object
    {
        return DB::table('payment_intents')->where('checkout_request_id', $checkoutRequestId)->first();
    }

    public function reconcilePending(int $limit = 20): int
    {
        $this->expireStale();
        $intents = DB::table('payment_intents')->whereIn('state', ['pending', 'review'])
            ->whereNotNull('checkout_request_id')
            ->where(fn ($query) => $query->whereNull('checked_at')->orWhere('checked_at', '<', now()->subMinute()))
            ->orderByRaw('checked_at ASC NULLS FIRST')->orderBy('id')->limit($limit)->get();
        foreach ($intents as $intent) {
            $this->reconcile($intent);
        }

        return $intents->count();
    }

    public function expireStale(): void
    {
        $ids = DB::table('payment_intents')->whereIn('state', ['starting', 'pending', 'review'])
            ->where('expires_at', '<=', now())->where('reservation_released', false)
            ->orderBy('id')->limit(100)->pluck('id');
        foreach ($ids as $id) {
            $this->expireIntentIfDue((int) $id);
        }
    }

    private function settle(int $id): void
    {
        try {
            DB::transaction(function () use ($id): void {
                $snapshot = DB::table('payment_intents')->where('id', $id)->firstOrFail();
                DB::table('shops')->where('id', $snapshot->shop_id)->lockForUpdate()->firstOrFail();
                $query = DB::table('payment_intents')->where('id', $id);
                $intent = (clone $query)->lockForUpdate()->firstOrFail();
                if ($intent->state === 'settled' || ! in_array($intent->state, ['pending', 'review'], true)) {
                    return;
                }
                if ($intent->reservation_released || now()->greaterThanOrEqualTo($intent->expires_at)) {
                    $this->release($intent);
                    $query->update(['state' => 'review', 'reservation_released' => true, 'result_code' => 'late_confirmation']);

                    return;
                }
                $checkout = json_decode($intent->checkout, true, flags: JSON_THROW_ON_ERROR);
                if (! $this->quoteMatches($intent, $checkout)) {
                    $query->update(['state' => 'review', 'result_code' => 'quote_changed']);

                    return;
                }

                $this->release($intent);
                $sale = app(SalesController::class)->completeProviderIntent(
                    $checkout,
                    User::query()->findOrFail($intent->user_id),
                    $intent->checkout_request_id,
                );
                $actor = User::query()->findOrFail($intent->user_id);
                AuditTrail::record($actor, 'sale.checkout', 'sale', (int) $sale['id'], (int) $intent->branch_id,
                    ['payment_intent_id' => (int) $intent->id, 'provider' => 'mpesa']);
                AuditTrail::record($actor, 'payment_intent.settle', 'payment_intent', (int) $intent->id,
                    (int) $intent->branch_id, ['sale_id' => (int) $sale['id']]);
                $query->update([
                    'state' => 'settled',
                    'sale_id' => $sale['id'],
                    'settled_at' => now(),
                    'provider_reference' => $intent->checkout_request_id,
                    'result_code' => '0',
                    'reservation_released' => true,
                ]);
            }, 3);
        } catch (Throwable $exception) {
            logger()->error('Verified POS M-Pesa payment requires manual settlement review.', [
                'payment_intent_id' => $id,
                'exception' => $exception::class,
            ]);
            DB::table('payment_intents')->where('id', $id)->whereIn('state', ['pending', 'review'])
                ->update(['state' => 'review', 'result_code' => 'settlement_error']);
        }
    }

    private function quoteMatches(object $intent, array $checkout): bool
    {
        $shop = DB::table('shops')->where('id', $intent->shop_id)->first();
        $quote = $checkout['_quote'] ?? null;
        if ($shop === null || ! is_array($quote)
            || $shop->currency !== ($quote['currency'] ?? null)
            || (int) $shop->tax_bps !== ($quote['tax_bps'] ?? null)) {
            return false;
        }
        $products = DB::table('products')->where('shop_id', $intent->shop_id)
            ->whereIn('id', array_column($checkout['items'], 'product_id'))->get()->keyBy('id');
        $quoteRequest = Request::create('/api/v1/sales/checkout', 'POST', ['shop_id' => (int) $intent->shop_id]);
        $quoteUser = User::query()->findOrFail($intent->user_id);
        $quoteRequest->setUserResolver(fn () => $quoteUser);
        $shopWorkspace = new Workspace($quoteRequest);
        $categories = DB::table('tax_categories')->where('shop_id', $intent->shop_id)
            ->whereIn('id', $products->pluck('tax_category_id')->filter()->unique())->get()->keyBy('id');
        foreach ($checkout['items'] as $item) {
            $product = $products[$item['product_id']] ?? null;
            $priced = $quote['products'][$item['product_id']] ?? null;
            $category = $product === null || $product->tax_category_id === null
                ? null
                : $categories[$product->tax_category_id];
            $conversions = $product === null ? [] : ProductUnits::conversions($product->unit_conversions ?? null);
            $quotedConversions = $priced['unit_conversions'] ?? [];
            $quotedUnit = $priced['unit'] ?? ($product->unit ?? 'piece');
            if (is_array($quotedConversions)) {
                ksort($quotedConversions);
            }
            ksort($conversions);
            if ($product === null || ! is_array($priced)
                || $product->name !== ($priced['name'] ?? null)
                || $product->sku !== ($priced['sku'] ?? null)
                || $product->category !== ($priced['category'] ?? null)
                || (int) $product->price_minor !== ($priced['price_minor'] ?? null)
                || (int) $product->cost_minor !== ($priced['cost_minor'] ?? null)
                || $product->unit !== $quotedUnit
                || $conversions !== $quotedConversions
                || ($category === null ? null : (int) $category->id) !== ($priced['tax_category_id'] ?? null)
                || ($category === null ? null : (int) $category->rate_bps) !== ($priced['tax_rate_bps'] ?? null)
                || ($category?->pricing_mode) !== ($priced['tax_pricing_mode'] ?? null)) {
                return false;
            }
        }

        return app(SalesController::class)->quoteAmount(
            $shopWorkspace,
            $checkout['items'],
            (int) ($checkout['discount_minor'] ?? 0),
        ) === (int) $intent->amount_minor;
    }

    private function fail(int $id, string $code): void
    {
        DB::transaction(function () use ($id, $code): void {
            $snapshot = DB::table('payment_intents')->where('id', $id)->firstOrFail();
            DB::table('shops')->where('id', $snapshot->shop_id)->lockForUpdate()->firstOrFail();
            $query = DB::table('payment_intents')->where('id', $id);
            $intent = (clone $query)->lockForUpdate()->firstOrFail();
            if (! in_array($intent->state, ['pending', 'review', 'starting'], true)) {
                return;
            }
            $this->release($intent);
            $query->update(['state' => 'failed', 'result_code' => $code, 'reservation_released' => true]);
            AuditTrail::record(User::query()->findOrFail($intent->user_id), 'payment_intent.fail', 'payment_intent',
                $id, (int) $intent->branch_id, ['result_code' => $code]);
        }, 3);
    }

    private function expireIntentIfDue(int $id): object
    {
        $snapshot = DB::table('payment_intents')->where('id', $id)->firstOrFail();
        if (now()->lessThan($snapshot->expires_at) || $snapshot->reservation_released) {
            return $this->intent($id);
        }
        DB::transaction(function () use ($id, $snapshot): void {
            DB::table('shops')->where('id', $snapshot->shop_id)->lockForUpdate()->firstOrFail();
            $query = DB::table('payment_intents')->where('id', $id);
            $intent = (clone $query)->lockForUpdate()->firstOrFail();
            if ($intent->reservation_released || ! in_array($intent->state, ['starting', 'pending', 'review'], true)) {
                return;
            }
            $this->release($intent);
            $query->update(['state' => 'review', 'reservation_released' => true]);
            AuditTrail::record(User::query()->findOrFail($intent->user_id), 'payment_intent.expire', 'payment_intent',
                $id, (int) $intent->branch_id);
        }, 3);

        return $this->intent($id);
    }

    private function release(object $intent): void
    {
        if ($intent->reservation_released) {
            return;
        }
        $checkout = json_decode($intent->checkout, true, flags: JSON_THROW_ON_ERROR);
        $products = DB::table('products')->where('shop_id', $intent->shop_id)
            ->whereIn('id', array_column($checkout['items'], 'product_id'))->get()->keyBy('id');
        foreach ($checkout['items'] as $item) {
            $product = $products[$item['product_id']] ?? null;
            if ($product === null) {
                throw new \LogicException('A payment intent product no longer exists.');
            }
            if (! $product->track_stock) {
                continue;
            }
            $key = [
                'shop_id' => $intent->shop_id,
                'branch_id' => $intent->branch_id,
                'product_id' => $item['product_id'],
            ];
            $stock = DB::table('inventory')->where($key)->lockForUpdate()->firstOrFail();
            $needed = $checkout['_reserved_quantities'][$item['product_id']]
                ?? (isset($item['weight'])
                    ? (int) round((float) $item['weight'] * 1000)
                    : ((int) $item['quantity'] * 1000));
            if ($this->toMilli($stock->reserved_quantity) < $needed) {
                throw new \LogicException('The payment intent reservation is inconsistent with inventory.');
            }
            DB::table('inventory')->where($key)->decrement('reserved_quantity', $this->fromMilli($needed));
        }
    }

    private function toMilli(int|float|string $value): int
    {
        return (int) round((float) $value * 1000);
    }

    private function fromMilli(int $value): string
    {
        return intdiv($value, 1000).'.'.str_pad((string) ($value % 1000), 3, '0', STR_PAD_LEFT);
    }

    private function intent(int $id): object
    {
        $intent = DB::table('payment_intents')->where('id', $id)->firstOrFail();
        unset($intent->request_hash, $intent->idempotency_key, $intent->phone, $intent->checkout, $intent->merchant_request_id);

        return $intent;
    }

    private function validIdentifier(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-zA-Z0-9_-]{1,120}$/D', $value) === 1;
    }

    private function code(mixed $value): ?string
    {
        return (is_int($value) || is_string($value)) && preg_match('/^[0-9]{1,12}$/D', (string) $value)
            ? (string) $value
            : null;
    }
}
