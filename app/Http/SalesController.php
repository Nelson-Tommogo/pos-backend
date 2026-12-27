<?php

namespace App\Http;

use App\Jobs\SendPosEmail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SalesController
{
    private const TENDER_METHODS = [...Workspace::METHODS, 'gift_card'];

    public function index(Request $request, Workspace $workspace, ?int $id = null)
    {
        $workspace->authorizeAnyPermission(['sales.read', 'payments.read', 'receipts.read']);
        $query = $workspace->operations('sales');
        if (! $workspace->hasPermission('sales.read.all')) {
            $query->where('user_id', $workspace->user->id);
        }
        if ($id !== null) {
            $sale = $query->where('id', $id)->first();
            if ($sale !== null) {
                return response()->json($this->receipt($workspace, $sale));
            }

            $cartQuery = $workspace->records('sale_carts')->where('id', $id);
            if ($workspace->user->branch_id !== null) {
                $cartQuery->where('branch_id', $workspace->user->branch_id);
            }
            $cart = $cartQuery->firstOrFail();
            abort_unless(
                (int) $cart->user_id === (int) $workspace->user->id
                    || $workspace->hasPermission('sales.read.all'),
                403,
            );

            return response()->json($this->cartResponse($cart));
        }

        $filters = $request->validate([
            'branch_id' => 'sometimes|required|integer',
            'from' => 'sometimes|required|date_format:Y-m-d',
            'to' => 'sometimes|required|date_format:Y-m-d',
            'timezone' => 'sometimes|required|timezone',
            'from_at' => 'sometimes|required|date_format:Y-m-d\TH:i:sP',
            'to_at' => 'sometimes|required|date_format:Y-m-d\TH:i:sP',
        ] + SaleFilters::rules($workspace));
        if (isset($filters['branch_id'])) {
            $query->where('branch_id', $workspace->branch($filters['branch_id']));
        }
        $hasDates = isset($filters['from']) || isset($filters['to']);
        $hasTimes = isset($filters['from_at']) || isset($filters['to_at']);
        if ($hasDates && $hasTimes) {
            throw ValidationException::withMessages(['from_at' => 'Use date filters or timestamp filters.']);
        }
        $zone = $filters['timezone'] ?? 'Africa/Nairobi';
        $start = isset($filters['from_at'])
            ? CarbonImmutable::parse($filters['from_at'])
            : (isset($filters['from']) ? CarbonImmutable::parse($filters['from'], $zone)->startOfDay() : null);
        $end = isset($filters['to_at'])
            ? CarbonImmutable::parse($filters['to_at'])
            : (isset($filters['to']) ? CarbonImmutable::parse($filters['to'], $zone)->startOfDay()->addDay() : null);
        if ($start !== null && $end !== null && $end <= $start) {
            throw ValidationException::withMessages([$hasTimes ? 'to_at' : 'to' => 'The end must follow the start.']);
        }
        if ($start !== null) {
            $query->where('created_at', '>=', $start->utc());
        }
        if ($end !== null) {
            $query->where('created_at', '<', $end->utc());
        }
        SaleFilters::apply($query, $filters, $workspace);

        return $query->select('id', 'branch_id', 'user_id', 'customer_id', 'currency', 'subtotal_minor', 'tax_minor', 'total_minor', 'created_at')
            ->orderByDesc('id')->paginate(50)->withQueryString();
    }

    public function createCart(Request $request, Workspace $workspace)
    {
        $workspace->authorizePermission('sales.create');
        $data = $request->validate([
            'client_uuid' => 'required|uuid',
            'branch_id' => 'required|integer',
            'register_id' => ['sometimes', 'required', 'integer', $workspace->exists('registers')],
            'device_id' => 'nullable|string|max:120',
            'items' => 'sometimes|array|list|max:100',
            'items.*' => 'required|array:product_id,quantity,weight,unit,variant_id,modifiers,batch_number,expiry_date,prescription_reference,table_id,recipe_deduction',
            'items.*.product_id' => ['required', 'integer', 'distinct', $workspace->exists('products')],
            'items.*.quantity' => 'sometimes|required|integer|between:1,10000',
            'items.*.weight' => 'sometimes|required|numeric|gt:0|lte:10000',
            'items.*.unit' => 'sometimes|string|max:24',
            'items.*.variant_id' => 'sometimes|string|max:80',
            'items.*.modifiers' => 'sometimes|array|list|max:100',
            'items.*.modifiers.*' => 'string|max:80',
            'items.*.batch_number' => 'sometimes|string|max:120',
            'items.*.expiry_date' => 'sometimes|date_format:Y-m-d',
            'items.*.prescription_reference' => 'sometimes|string|max:160',
            'items.*.table_id' => 'sometimes|string|max:120',
            'items.*.recipe_deduction' => 'sometimes|boolean',
        ]);
        $branch = $workspace->branch((int) $data['branch_id']);
        $items = $this->normalizeItems($data['items'] ?? []);
        $this->validateSaleItemCapabilities($workspace, $items);
        $registerId = isset($data['register_id']) ? (int) $data['register_id'] : null;
        if ($registerId !== null) {
            $this->assertRegisterForSale($workspace, $branch, $registerId);
        }
        $requestHash = hash('sha256', json_encode([
            $branch,
            $registerId,
            $data['device_id'] ?? null,
            $items,
        ], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($workspace, $data, $branch, $registerId, $items, $requestHash) {
            DB::table('shops')->where('id', $workspace->shop)->lockForUpdate()->firstOrFail();
            $existing = $workspace->records('sale_carts')->where('client_uuid', $data['client_uuid'])->first();
            if ($existing !== null) {
                abort_unless(
                    (int) $existing->user_id === (int) $workspace->user->id
                        && hash_equals($existing->request_hash, $requestHash),
                    409,
                    'The client sale UUID is already in use.',
                );

                return response()->json($this->cartResponse($existing));
            }

            $id = (int) DB::selectOne("SELECT nextval(pg_get_serial_sequence('sales', 'id')) AS id")->id;
            DB::table('sale_carts')->insert([
                'id' => $id,
                'shop_id' => $workspace->shop,
                'branch_id' => $branch,
                'register_id' => $registerId,
                'device_id' => $data['device_id'] ?? null,
                'user_id' => $workspace->user->id,
                'client_uuid' => $data['client_uuid'],
                'request_hash' => $requestHash,
                'items' => json_encode($items, JSON_THROW_ON_ERROR),
            ]);

            return response()->json($this->cartResponse(
                $workspace->records('sale_carts')->where('id', $id)->firstOrFail(),
            ), 201);
        }, 3);
    }

    public function updateCart(Request $request, Workspace $workspace, int $sale)
    {
        $workspace->authorizePermission('sales.cart.manage');
        $data = $request->validate([
            'items' => 'required|array|list|max:100',
            'items.*' => 'required|array:product_id,quantity,weight,unit,variant_id,modifiers,batch_number,expiry_date,prescription_reference,table_id,recipe_deduction',
            'items.*.product_id' => ['required', 'integer', 'distinct', $workspace->exists('products')],
            'items.*.quantity' => 'sometimes|required|integer|between:1,10000',
            'items.*.weight' => 'sometimes|required|numeric|gt:0|lte:10000',
            'items.*.unit' => 'sometimes|string|max:24',
            'items.*.variant_id' => 'sometimes|string|max:80',
            'items.*.modifiers' => 'sometimes|array|list|max:100',
            'items.*.modifiers.*' => 'string|max:80',
            'items.*.batch_number' => 'sometimes|string|max:120',
            'items.*.expiry_date' => 'sometimes|date_format:Y-m-d',
            'items.*.prescription_reference' => 'sometimes|string|max:160',
            'items.*.table_id' => 'sometimes|string|max:120',
            'items.*.recipe_deduction' => 'sometimes|boolean',
        ]);
        $items = $this->normalizeItems($data['items']);
        $this->validateSaleItemCapabilities($workspace, $items);

        return DB::transaction(function () use ($request, $workspace, $sale, $items) {
            $cart = $workspace->records('sale_carts')->where('id', $sale)->lockForUpdate()->firstOrFail();
            $this->authorizeCartMutation($workspace, $cart);
            abort_if($cart->state !== 'draft', 409, 'A completed cart cannot be changed.');

            $workspace->records('sale_carts')->where('id', $sale)->update([
                'items' => json_encode($items, JSON_THROW_ON_ERROR),
                'approved_prices' => '{}',
                'price_approved_by' => null,
                'price_approved_at' => null,
                'updated_at' => now(),
            ]);
            $request->attributes->set('audit_details', ['item_count' => count($items)]);

            return response()->json($this->cartResponse(
                $workspace->records('sale_carts')->where('id', $sale)->firstOrFail(),
            ));
        }, 3);
    }

    public function discountCart(Request $request, Workspace $workspace, int $sale)
    {
        $workspace->authorizePermission('sales.discount.approve');
        $data = $request->validate(['discount_minor' => 'required|integer|between:0,100000000000']);

        return DB::transaction(function () use ($request, $workspace, $sale, $data) {
            $cart = $workspace->records('sale_carts')->where('id', $sale)->lockForUpdate()->firstOrFail();
            $workspace->branch((int) $cart->branch_id);
            abort_if($cart->state !== 'draft', 409, 'A completed cart cannot be changed.');
            $items = json_decode($cart->items, true, flags: JSON_THROW_ON_ERROR);
            if ($items === [] && $data['discount_minor'] > 0) {
                throw ValidationException::withMessages(['discount_minor' => 'Add items before applying a discount.']);
            }
            $workspace->records('sale_carts')->where('id', $sale)->update([
                'discount_minor' => $data['discount_minor'],
                'updated_at' => now(),
            ]);
            $request->attributes->set('audit_details', ['discount_minor' => (int) $data['discount_minor']]);

            return response()->json($this->cartResponse(
                $workspace->records('sale_carts')->where('id', $sale)->firstOrFail(),
            ));
        }, 3);
    }

    public function overrideCartPrice(Request $request, Workspace $workspace, int $sale)
    {
        $workspace->authorizePermission('sales.price_override.approve');
        $data = $request->validate([
            'product_id' => 'required|integer',
            'price_minor' => 'required|integer|between:0,1000000000',
            'reason' => 'required|string|max:255',
        ]);

        return DB::transaction(function () use ($request, $workspace, $sale, $data) {
            $cart = $workspace->records('sale_carts')->where('id', $sale)->lockForUpdate()->firstOrFail();
            $workspace->branch((int) $cart->branch_id);
            abort_if($cart->state !== 'draft', 409, 'A completed cart cannot be changed.');
            $items = collect(json_decode($cart->items, true, flags: JSON_THROW_ON_ERROR));
            abort_unless($items->contains(fn (array $item) => (int) $item['product_id'] === (int) $data['product_id']), 404);
            $prices = json_decode($cart->approved_prices, true, flags: JSON_THROW_ON_ERROR);
            $prices[(string) $data['product_id']] = (int) $data['price_minor'];
            $workspace->records('sale_carts')->where('id', $sale)->update([
                'approved_prices' => json_encode($prices, JSON_THROW_ON_ERROR),
                'price_approved_by' => $workspace->user->id,
                'price_approved_at' => now(),
                'updated_at' => now(),
            ]);
            $request->attributes->set('audit_details', [
                'product_id' => (int) $data['product_id'],
                'price_minor' => (int) $data['price_minor'],
                'reason' => $data['reason'],
            ]);

            return response()->json($this->cartResponse(
                $workspace->records('sale_carts')->where('id', $sale)->firstOrFail(),
            ));
        }, 3);
    }

    public function completeCart(
        Request $request,
        Workspace $workspace,
        InventoryController $inventory,
        PaymentsController $payments,
        int $sale,
    ) {
        $workspace->authorizePermission('sales.create');
        $completion = $request->validate([
            'idempotency_key' => 'required|uuid',
            'shift_id' => ['sometimes', 'required', 'integer', $workspace->exists('register_shifts')],
            'customer_id' => ['nullable', 'integer', $workspace->exists('customers')],
            'customer' => 'nullable|array:name,phone,email',
            'customer.name' => 'nullable|string|max:160',
            'customer.phone' => 'nullable|string|max:60',
            'customer.email' => 'nullable|email|max:255',
            'email_receipt' => 'sometimes|boolean',
            'device_id' => 'nullable|string|max:120',
            'loyalty_points_redeemed' => 'sometimes|integer|between:0,100000000000',
            'method' => ['required_without:tenders', 'prohibited_with:tenders', Rule::in([...self::TENDER_METHODS, 'credit'])],
            'reference' => 'nullable|string|max:160',
            'amount_tendered_minor' => 'sometimes|integer|between:1,2000000000000000',
            'gift_card_code' => 'required_if:method,gift_card|prohibited_unless:method,gift_card|string|max:64',
            'tenders' => 'required_without:method|prohibited_with:method|array|list|min:1|max:5',
            'tenders.*' => 'required|array:method,amount_minor,amount_tendered_minor,reference,gift_card_code',
            'tenders.*.method' => ['required', Rule::in([...self::TENDER_METHODS, 'credit'])],
            'tenders.*.amount_minor' => 'required|integer|between:1,2000000000000000',
            'tenders.*.amount_tendered_minor' => 'sometimes|integer|between:1,2000000000000000',
            'tenders.*.reference' => 'nullable|string|max:160',
            'tenders.*.gift_card_code' => 'nullable|string|max:64',
        ]);

        return DB::transaction(function () use ($request, $workspace, $inventory, $payments, $sale, $completion) {
            $cart = $workspace->records('sale_carts')->where('id', $sale)->lockForUpdate()->firstOrFail();
            $this->authorizeCartMutation($workspace, $cart);
            $completionHash = hash('sha256', json_encode($completion, JSON_THROW_ON_ERROR));
            if ($cart->state === 'completed') {
                abort_unless(
                    $cart->completion_key === $completion['idempotency_key']
                        && hash_equals($cart->completion_hash, $completionHash),
                    409,
                    'The cart has already been completed with different payment details.',
                );

                return response()->json($this->receipt(
                    $workspace,
                    $workspace->operations('sales')->where('id', $cart->sale_id)->firstOrFail(),
                ));
            }
            abort_if($cart->state !== 'draft', 409, 'This cart cannot be completed.');
            $payload = $completion + [
                'branch_id' => (int) $cart->branch_id,
                'register_id' => $cart->register_id === null ? null : (int) $cart->register_id,
                'device_id' => $completion['device_id'] ?? $cart->device_id,
                'items' => json_decode($cart->items, true, flags: JSON_THROW_ON_ERROR),
                'discount_minor' => (int) $cart->discount_minor,
            ];
            $checkoutRequest = Request::create('/api/v1/sales/checkout', 'POST', $payload);
            $checkoutRequest->setUserResolver(fn () => $workspace->user);
            $response = $this->checkout(
                $checkoutRequest,
                new Workspace($checkoutRequest),
                $inventory,
                $payments,
                approvedPrices: json_decode($cart->approved_prices, true, flags: JSON_THROW_ON_ERROR),
            );
            $saleRecord = $response->getData(true);
            $workspace->records('sale_carts')->where('id', $sale)->update([
                'state' => 'completed',
                'completion_key' => $completion['idempotency_key'],
                'completion_hash' => $completionHash,
                'sale_id' => $saleRecord['id'],
                'updated_at' => now(),
            ]);
            $request->attributes->set('audit_subject_id', (int) $saleRecord['id']);
            $request->attributes->set('audit_branch_id', (int) $cart->branch_id);
            $request->attributes->set('audit_details', ['receipt_number' => $saleRecord['receipt_number']]);

            return response()->json($saleRecord, $response->getStatusCode());
        }, 3);
    }

    public function sync(Request $request, Workspace $workspace, InventoryController $inventory, PaymentsController $payments)
    {
        $workspace->authorizePermission('sales.sync');
        $data = $request->validate([
            'sales' => 'required|array|list|min:1|max:50',
            'sales.*' => 'required|array',
            'sales.*.client_uuid' => 'required|uuid',
            'sales.*.branch_id' => 'required|integer',
            'sales.*.device_id' => 'nullable|string|max:120',
            'sales.*.register_id' => ['sometimes', 'required', 'integer', $workspace->exists('registers')],
            'sales.*.shift_id' => ['sometimes', 'required', 'integer', $workspace->exists('register_shifts')],
            'sales.*.items' => 'required|array|list|min:1|max:100',
            'sales.*.items.*' => 'required|array:product_id,quantity,weight,unit,variant_id,modifiers,batch_number,expiry_date,prescription_reference,table_id,recipe_deduction',
            'sales.*.items.*.product_id' => ['required', 'integer', 'distinct', $workspace->exists('products')],
            'sales.*.items.*.quantity' => 'sometimes|required|integer|between:1,10000',
            'sales.*.items.*.weight' => 'sometimes|required|numeric|gt:0|lte:10000',
            'sales.*.items.*.unit' => 'sometimes|string|max:24',
            'sales.*.items.*.variant_id' => 'sometimes|string|max:80',
            'sales.*.items.*.modifiers' => 'sometimes|array|list|max:100',
            'sales.*.items.*.modifiers.*' => 'string|max:80',
            'sales.*.items.*.batch_number' => 'sometimes|string|max:120',
            'sales.*.items.*.expiry_date' => 'sometimes|date_format:Y-m-d',
            'sales.*.items.*.prescription_reference' => 'sometimes|string|max:160',
            'sales.*.items.*.table_id' => 'sometimes|string|max:120',
            'sales.*.items.*.recipe_deduction' => 'sometimes|boolean',
            'sales.*.method' => ['required_without:sales.*.tenders', Rule::in([...self::TENDER_METHODS, 'credit'])],
            'sales.*.tenders' => 'required_without:sales.*.method|array|list|min:1|max:5',
        ]);
        $results = [];
        foreach ($data['sales'] as $offlineSale) {
            $syncHash = hash('sha256', json_encode($offlineSale, JSON_THROW_ON_ERROR));
            $saved = $workspace->records('offline_sale_syncs')->where('client_uuid', $offlineSale['client_uuid'])->first();
            if ($saved !== null && ((int) $saved->user_id !== (int) $workspace->user->id
                || ! hash_equals($saved->request_hash, $syncHash))) {
                $results[] = [
                    'client_uuid' => $offlineSale['client_uuid'],
                    'sync_status' => 'conflict',
                    'message' => 'The client UUID is already assigned to a different sync request.',
                ];

                continue;
            }
            if ($saved !== null && $saved->sync_status === 'synced') {
                $results[] = [
                    'client_uuid' => $offlineSale['client_uuid'],
                    'sync_status' => 'synced',
                    'sale' => json_decode($saved->response, true, flags: JSON_THROW_ON_ERROR),
                ];

                continue;
            }

            $payload = $offlineSale;
            $payload['idempotency_key'] = $offlineSale['client_uuid'];
            unset($payload['client_uuid']);
            $syncRequest = Request::create('/api/v1/sales/checkout', 'POST', $payload);
            $syncRequest->setUserResolver(fn () => $workspace->user);
            try {
                $response = $this->checkout(
                    $syncRequest,
                    new Workspace($syncRequest),
                    $inventory,
                    $payments,
                );
                $sale = $response->getData(true);
                $persisted = $this->persistSyncStatus(
                    $workspace,
                    $offlineSale,
                    $syncHash,
                    'synced',
                    $sale,
                    null,
                );
                if (! $persisted) {
                    $results[] = [
                        'client_uuid' => $offlineSale['client_uuid'],
                        'sync_status' => 'conflict',
                        'message' => 'The client UUID is already assigned to a different sync request.',
                    ];

                    continue;
                }
                $results[] = [
                    'client_uuid' => $offlineSale['client_uuid'],
                    'sync_status' => 'synced',
                    'sale' => $sale,
                ];
            } catch (ValidationException $exception) {
                $errors = ['fields' => $exception->errors()];
                $this->persistSyncStatus($workspace, $offlineSale, $syncHash, 'conflict', null, $errors);
                $results[] = [
                    'client_uuid' => $offlineSale['client_uuid'],
                    'sync_status' => 'conflict',
                    'errors' => $errors['fields'],
                ];
            } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception) {
                if (! in_array($exception->getStatusCode(), [404, 409, 422], true)) {
                    throw $exception;
                }
                $errors = ['message' => $exception->getMessage(), 'status' => $exception->getStatusCode()];
                $this->persistSyncStatus($workspace, $offlineSale, $syncHash, 'conflict', null, $errors);
                $results[] = [
                    'client_uuid' => $offlineSale['client_uuid'],
                    'sync_status' => 'conflict',
                    'message' => $exception->getMessage(),
                ];
            }
        }

        return response()->json(['sales' => $results]);
    }

    public function syncStatus(Workspace $workspace, string $clientUuid)
    {
        $workspace->authorizePermission('sales.sync');
        $record = $workspace->records('offline_sale_syncs')->where('client_uuid', $clientUuid)->firstOrFail();
        $workspace->branch((int) $record->branch_id);
        abort_unless(
            (int) $record->user_id === (int) $workspace->user->id
                || $workspace->hasPermission('sales.read.all'),
            403,
        );
        unset($record->request_hash, $record->user_id);
        $record->response = $record->response === null ? null : json_decode($record->response, true, flags: JSON_THROW_ON_ERROR);
        $record->errors = $record->errors === null ? null : json_decode($record->errors, true, flags: JSON_THROW_ON_ERROR);

        return response()->json($record);
    }

    public function checkout(
        Request $request,
        Workspace $workspace,
        InventoryController $inventory,
        PaymentsController $payments,
        bool $providerSettlement = false,
        array $approvedPrices = [],
    )
    {
        $workspace->authorizePermission('sales.create');
        $data = $request->validate([
            'idempotency_key' => 'required|uuid',
            'branch_id' => 'required|integer',
            'register_id' => ['sometimes', 'nullable', 'integer', $workspace->exists('registers')],
            'device_id' => 'sometimes|nullable|string|max:120',
            'shift_id' => ['sometimes', 'required', 'integer', $workspace->exists('register_shifts')],
            'customer_id' => ['nullable', 'integer', $workspace->exists('customers')],
            'customer' => 'nullable|array:name,phone,email',
            'customer.name' => 'nullable|string|max:160',
            'customer.phone' => 'nullable|string|max:60',
            'customer.email' => 'nullable|email|max:255',
            'email_receipt' => 'sometimes|boolean',
            'discount_minor' => 'sometimes|integer|between:0,100000000000',
            'loyalty_points_redeemed' => 'sometimes|integer|between:0,100000000000',
            'items' => 'required|array|list|min:1|max:100',
            'items.*' => 'required|array:product_id,quantity,weight,unit,variant_id,modifiers,batch_number,expiry_date,prescription_reference,table_id,recipe_deduction',
            'items.*.product_id' => ['required', 'integer', 'distinct', $workspace->exists('products')],
            'items.*.quantity' => 'sometimes|required|integer|between:1,10000',
            'items.*.weight' => 'sometimes|required|numeric|gt:0|lte:10000',
            'items.*.unit' => 'sometimes|string|max:24',
            'items.*.variant_id' => 'sometimes|string|max:80',
            'items.*.modifiers' => 'sometimes|array|list|max:100',
            'items.*.modifiers.*' => 'string|max:80',
            'items.*.batch_number' => 'sometimes|string|max:120',
            'items.*.expiry_date' => 'sometimes|date_format:Y-m-d',
            'items.*.prescription_reference' => 'sometimes|string|max:160',
            'items.*.table_id' => 'sometimes|string|max:120',
            'items.*.recipe_deduction' => 'sometimes|boolean',
            'method' => ['required_without:tenders', 'prohibited_with:tenders', Rule::in([...self::TENDER_METHODS, 'credit'])],
            'reference' => 'nullable|string|max:160',
            'amount_tendered_minor' => 'sometimes|integer|between:1,2000000000000000',
            'gift_card_code' => 'required_if:method,gift_card|prohibited_unless:method,gift_card|string|max:64',
            'tenders' => 'required_without:method|prohibited_with:method|array|list|min:1|max:5',
            'tenders.*' => 'required|array:method,amount_minor,amount_tendered_minor,reference,gift_card_code',
            'tenders.*.method' => ['required', Rule::in([...self::TENDER_METHODS, 'credit'])],
            'tenders.*.amount_minor' => 'required|integer|between:1,2000000000000000',
            'tenders.*.amount_tendered_minor' => 'sometimes|integer|between:1,2000000000000000',
            'tenders.*.reference' => 'nullable|string|max:160',
            'tenders.*.gift_card_code' => 'nullable|string|max:64',
        ]);
        if (! $providerSettlement && (($data['method'] ?? null) === 'mpesa'
            || collect($data['tenders'] ?? [])->contains(fn (array $tender) => $tender['method'] === 'mpesa'))) {
            throw ValidationException::withMessages(['method' => 'M-Pesa checkout requires a verified payment intent.']);
        }
        $branch = $workspace->branch($data['branch_id']);
        if (($data['discount_minor'] ?? 0) > 0) {
            $workspace->authorizePermission('sales.discount.approve');
        }
        $data['items'] = $this->normalizeItems($data['items']);
        $this->validateSaleItemCapabilities($workspace, $data['items']);
        $data['items'] = $this->normalizeSaleUnits($workspace, $data['items']);
        if (isset($data['gift_card_code'])) {
            $data['gift_card_code'] = strtoupper($data['gift_card_code']);
        }
        if (isset($data['tenders'])) {
            foreach ($data['tenders'] as &$tender) {
                if (isset($tender['gift_card_code'])) {
                    $tender['gift_card_code'] = strtoupper($tender['gift_card_code']);
                }
            }
            unset($tender);
        }
        $customerDetails = $data['customer'] ?? [];
        ksort($customerDetails);
        $hashData = [
            $branch, (int) ($data['customer_id'] ?? 0), $customerDetails, $data['items'],
            $data['method'] ?? null, $data['reference'] ?? null, $data['gift_card_code'] ?? null,
            $data['amount_tendered_minor'] ?? null,
        ];
        if (isset($data['tenders'])) {
            $hashData[] = $data['tenders'];
        }
        $hashData[] = (int) ($data['discount_minor'] ?? 0);
        $hashData[] = (int) ($data['loyalty_points_redeemed'] ?? 0);
        $hashData[] = $approvedPrices;
        $hashData[] = isset($data['register_id']) ? (int) $data['register_id'] : null;
        $hashData[] = $data['device_id'] ?? null;
        if (isset($data['shift_id'])) {
            $hashData[] = (int) $data['shift_id'];
        }
        if ($data['email_receipt'] ?? false) {
            $hashData[] = true;
        }
        $hash = hash('sha256', json_encode($hashData, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($workspace, $inventory, $payments, $data, $branch, $hash, $providerSettlement, $approvedPrices) {
            $shop = DB::table('shops')->where('id', $workspace->shop)->lockForUpdate()->first();
            if (! $providerSettlement && $workspace->records('payment_intents')
                ->where('idempotency_key', $data['idempotency_key'])->exists()) {
                abort(409, 'The checkout key is already assigned to a provider payment intent.');
            }
            $existing = $workspace->records('sales')->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing !== null) {
                abort_unless($existing->user_id === $workspace->user->id && hash_equals($existing->request_hash, $hash), 409, 'The checkout key is already in use.');

                return response()->json($this->receipt($workspace, $existing));
            }

            $shift = null;
            if (isset($data['shift_id'])) {
                $shift = $workspace->operations('register_shifts')->where('id', $data['shift_id'])->lockForUpdate()->firstOrFail();
                abort_if(
                    $shift->closed_at !== null || (int) $shift->branch_id !== $branch
                        || (int) $shift->user_id !== (int) $workspace->user->id,
                    409,
                    'The shift is not open for this user and branch.',
                );
                if (isset($data['register_id'])) {
                    abort_unless((int) $shift->register_id === (int) $data['register_id'], 409, 'The register does not match the active shift.');
                }
            } elseif ($workspace->records('registers')->where('branch_id', $branch)->where('active', true)->exists()) {
                throw ValidationException::withMessages(['shift_id' => 'An open register shift is required for checkout at this branch.']);
            }
            $registerId = $shift?->register_id ?? (isset($data['register_id']) ? (int) $data['register_id'] : null);
            if ($registerId !== null) {
                $this->assertRegisterForSale($workspace, $branch, $registerId);
            }

            $capabilities = $workspace->capabilities();
            $this->validateSaleItemCapabilities($workspace, $data['items']);
            $products = $workspace->records('products')->whereIn('id', array_column($data['items'], 'product_id'))->get()->keyBy('id');
            $categories = $workspace->records('tax_categories')
                ->whereIn('id', $products->pluck('tax_category_id')->filter()->unique())
                ->get()->keyBy('id');
            $items = [];
            $subtotal = 0;
            foreach ($data['items'] as $item) {
                $product = $products[$item['product_id']];
                abort_if(! $product->active, 409, "Product {$product->id} is inactive.");
                $unitPrice = $approvedPrices[(string) $product->id] ?? (int) $product->price_minor;
                $quantityMilli = isset($item['weight'])
                    ? $this->weightToMilli($item['weight'])
                    : ((int) $item['quantity'] * 1000);
                $grossLineTotal = intdiv($unitPrice * $quantityMilli + 500, 1000);
                $taxCategory = $product->tax_category_id === null ? null : $categories[$product->tax_category_id];
                $taxBps = $taxCategory !== null
                    ? (int) $taxCategory->rate_bps
                    : ($product->tax_bps === null ? (int) $shop->tax_bps : (int) $product->tax_bps);
                $taxInclusive = $taxCategory !== null
                    ? $taxCategory->pricing_mode === 'inclusive'
                    : ((bool) $capabilities->tax_inclusive_pricing || (bool) $product->tax_inclusive);
                $lineSubtotal = $taxInclusive
                    ? $this->netOfInclusiveTax($grossLineTotal, $taxBps)
                    : $grossLineTotal;
                $subtotal += $lineSubtotal;
                $variant = $this->selectedVariant($product, $item['variant_id'] ?? null);
                $items[] = $item + [
                    'name' => $product->name,
                    'sku' => $product->sku,
                    'category' => $product->category,
                    'price_minor' => $unitPrice,
                    'cost_minor' => $product->cost_minor,
                    'total_minor' => $lineSubtotal,
                    'gross_total_minor' => $grossLineTotal,
                    'tax_bps' => $taxBps,
                    'tax_inclusive' => $taxInclusive,
                    'unit' => $product->unit,
                    'variant' => $variant ?? $product->variant,
                    'tax_category_id' => $taxCategory?->id,
                    'tax_category' => $taxCategory === null ? null : [
                        'id' => (int) $taxCategory->id,
                        'name' => $taxCategory->name,
                        'rate_bps' => (int) $taxCategory->rate_bps,
                        'pricing_mode' => $taxCategory->pricing_mode,
                    ],
                    'track_stock' => (bool) $product->track_stock,
                    'batch_number' => $item['batch_number'] ?? $product->batch_number,
                    'expiry_date' => $item['expiry_date'] ?? $product->expiry_date,
                    'prescription_reference' => $item['prescription_reference'] ?? null,
                ];
            }
            $discount = (int) ($data['discount_minor'] ?? 0);
            if ($discount > $subtotal) {
                throw ValidationException::withMessages(['discount_minor' => 'The discount cannot exceed the item subtotal.']);
            }
            $pointsRedeemed = (int) ($data['loyalty_points_redeemed'] ?? 0);
            $loyaltyDiscount = $pointsRedeemed;
            if ($loyaltyDiscount > $subtotal - $discount) {
                throw ValidationException::withMessages(['loyalty_points_redeemed' => 'The redemption cannot exceed the discounted item subtotal.']);
            }
            $this->allocateDiscount($items, $discount, $subtotal, 'discount_minor');
            $this->allocateDiscount($items, $loyaltyDiscount, $subtotal - $discount, 'loyalty_discount_minor');
            $tax = 0;
            $total = 0;
            foreach ($items as &$item) {
                $rate = (int) $item['tax_bps'];
                $lineSubtotal = (int) $item['discounted_total_minor'];
                $lineTax = $this->taxFor($lineSubtotal, $rate);
                $item['tax_minor'] = $lineTax;
                $item['final_total_minor'] = $lineSubtotal + $lineTax;
                $tax += $lineTax;
                $total += $lineSubtotal + $lineTax;
            }
            unset($item);
            $taxableSubtotal = $subtotal - $discount - $loyaltyDiscount;
            $pointsEarned = intdiv($taxableSubtotal, 100);
            $this->allocatePoints($items, $pointsEarned, $taxableSubtotal);
            $tenders = $data['tenders'] ?? [[
                'method' => $data['method'],
                'amount_minor' => $total,
                'reference' => $data['reference'] ?? null,
                'gift_card_code' => $data['gift_card_code'] ?? null,
            ]];
            if (! isset($data['tenders']) && $data['method'] === 'cash') {
                $tenders[0]['amount_tendered_minor'] = $data['amount_tendered_minor'] ?? $total;
            } elseif (! isset($data['tenders']) && isset($data['amount_tendered_minor'])) {
                throw ValidationException::withMessages(['amount_tendered_minor' => 'Only cash payments may include an amount tendered.']);
            }
            if (array_sum(array_column($tenders, 'amount_minor')) !== $total) {
                throw ValidationException::withMessages(['tenders' => 'Tender amounts must equal the sale total.']);
            }
            foreach ($tenders as $tender) {
                if ($tender['method'] === 'cash') {
                    if ((int) ($tender['amount_tendered_minor'] ?? $tender['amount_minor']) < (int) $tender['amount_minor']) {
                        throw ValidationException::withMessages(['tenders' => 'Cash tendered cannot be less than the amount due.']);
                    }
                } elseif (isset($tender['amount_tendered_minor'])) {
                    throw ValidationException::withMessages(['tenders' => 'Only cash tenders may include an amount tendered.']);
                }
            }
            $creditAmount = array_sum(array_map(
                fn (array $tender) => $tender['method'] === 'credit' ? (int) $tender['amount_minor'] : 0,
                $tenders,
            ));
            if ($creditAmount > 0 && ! isset($data['customer_id'])) {
                throw ValidationException::withMessages(['customer_id' => 'A customer is required for a credit tender.']);
            }
            $customer = null;
            if (isset($data['customer_id'])) {
                $query = $workspace->records('customers')->where('id', $data['customer_id']);
                $customer = (clone $query)->lockForUpdate()->firstOrFail();
                if ($pointsRedeemed > 0 && $pointsRedeemed > (int) $customer->loyalty_points) {
                    throw ValidationException::withMessages(['loyalty_points_redeemed' => 'The customer does not have enough loyalty points.']);
                }
                if ($creditAmount > 0) {
                    if ($customer->credit_limit_minor === 0 || $customer->balance_minor + $creditAmount > $customer->credit_limit_minor) {
                        throw ValidationException::withMessages(['customer_id' => 'The sale exceeds the available credit.']);
                    }
                    $query->increment('balance_minor', $creditAmount);
                }
            } elseif ($pointsRedeemed > 0) {
                throw ValidationException::withMessages(['customer_id' => 'A customer is required to redeem loyalty points.']);
            }
            if ($pointsRedeemed > 0) {
                $workspace->records('customers')->where('id', $customer->id)->decrement('loyalty_points', $pointsRedeemed);
            }
            foreach ($tenders as $tender) {
                if ($tender['method'] === 'gift_card' && empty($tender['gift_card_code'])) {
                    throw ValidationException::withMessages(['tenders' => 'A gift-card code is required for every gift-card tender.']);
                }
                if ($tender['method'] !== 'gift_card' && ! empty($tender['gift_card_code'])) {
                    throw ValidationException::withMessages(['tenders' => 'Gift-card codes can only be used with gift-card tenders.']);
                }
            }
            $details = array_replace(
                $customer ? ['name' => $customer->name, 'phone' => $customer->phone, 'email' => $customer->email] : [],
                $data['customer'] ?? [],
            );

            if (($data['email_receipt'] ?? false) && empty($details['email'])) {
                throw ValidationException::withMessages(['customer.email' => 'Provide an email address to send the receipt.']);
            }

            $receiptNumber = $this->nextReceiptNumber($workspace, $branch, $shop->timezone);
            $sale = DB::table('sales')->insertGetId([
                'shop_id' => $workspace->shop,
                'branch_id' => $branch,
                'register_id' => $registerId,
                'device_id' => $data['device_id'] ?? null,
                'user_id' => $workspace->user->id,
                'customer_id' => $customer?->id,
                'customer' => $details === [] ? null : json_encode($details, JSON_THROW_ON_ERROR),
                'idempotency_key' => $data['idempotency_key'],
                'request_hash' => $hash,
                'shift_id' => $shift?->id,
                'currency' => $shop->currency,
                'tax_bps' => $shop->tax_bps,
                'receipt_number' => $receiptNumber,
                'sync_status' => 'synced',
                'branding' => json_encode(
                    (array) json_decode($shop->receipt)
                        + ['name' => $shop->name, 'footer_text' => $capabilities->receipt_footer_text],
                    JSON_THROW_ON_ERROR,
                ),
                'subtotal_minor' => $subtotal,
                'discount_minor' => $discount,
                'loyalty_discount_minor' => $loyaltyDiscount,
                'loyalty_points_redeemed' => $pointsRedeemed,
                'loyalty_points_earned' => $pointsEarned,
                'tax_minor' => $tax,
                'total_minor' => $total,
                'items' => json_encode($items, JSON_THROW_ON_ERROR),
                'finalized_at' => now(),
            ]);
            foreach ($items as $item) {
                $product = $products[$item['product_id']];
                if (! $product->track_stock) {
                    continue;
                }
                $quantity = isset($item['weight']) ? '-'.$item['weight'] : -$item['quantity'];
                $inventory->move(
                    $workspace,
                    $branch,
                    $item['product_id'],
                    $quantity,
                    'sale',
                    $sale,
                    allowNegative: (bool) $capabilities->allow_negative_stock,
                );
            }
            $giftCardsByTender = [];
            foreach ($tenders as $tenderIndex => $tender) {
                if ($tender['method'] !== 'gift_card') {
                    continue;
                }
                $code = strtoupper($tender['gift_card_code']);
                $card = $workspace->records('gift_cards')
                    ->where('code_hash', hash('sha256', $code))
                    ->lockForUpdate()
                    ->first();
                if ($card === null || (int) $card->balance_minor < (int) $tender['amount_minor']) {
                    throw ValidationException::withMessages(['tenders' => 'The gift card is invalid or has insufficient balance.']);
                }
                $workspace->records('gift_cards')->where('id', $card->id)->decrement('balance_minor', $tender['amount_minor']);
                $giftCardsByTender[$tenderIndex] = (int) $card->id;
                DB::table('gift_card_transactions')->insert([
                    'shop_id' => $workspace->shop,
                    'gift_card_id' => $card->id,
                    'sale_id' => $sale,
                    'user_id' => $workspace->user->id,
                    'kind' => 'redeem',
                    'amount_minor' => $tender['amount_minor'],
                ]);
                $tender['reference'] = 'gift-card-'.$card->last_four;
            }
            if ($customer !== null && ($pointsRedeemed > 0 || $pointsEarned > 0)) {
                $workspace->records('customers')->where('id', $customer->id)->increment('loyalty_points', $pointsEarned);
                if ($pointsRedeemed > 0) {
                    DB::table('loyalty_transactions')->insert([
                        'shop_id' => $workspace->shop,
                        'customer_id' => $customer->id,
                        'sale_id' => $sale,
                        'points' => -$pointsRedeemed,
                    ]);
                }
                if ($pointsEarned > 0) {
                    DB::table('loyalty_transactions')->insert([
                        'shop_id' => $workspace->shop,
                        'customer_id' => $customer->id,
                        'sale_id' => $sale,
                        'points' => $pointsEarned,
                    ]);
                }
            }
            foreach ($tenders as $tenderIndex => $tender) {
                $payments->record(
                    $workspace,
                    $branch,
                    'sale',
                    $tender['method'],
                    (int) $tender['amount_minor'],
                    $tender['reference'] ?? (isset($tender['gift_card_code']) ? 'gift-card-'.substr(strtoupper($tender['gift_card_code']), -4) : null),
                    $customer?->id,
                    $sale,
                    tendered: $tender['method'] === 'cash'
                        ? (int) ($tender['amount_tendered_minor'] ?? $tender['amount_minor'])
                        : null,
                    shift: $shift?->id,
                    giftCard: $giftCardsByTender[$tenderIndex] ?? null,
                );
            }

            if ($data['email_receipt'] ?? false) {
                SendPosEmail::receipt($workspace->shop, $sale);
            }

            return response()->json($this->receipt($workspace, $workspace->operations('sales')->where('id', $sale)->firstOrFail()), 201);
        }, 3);
    }

    public function completeProviderIntent(array $checkout, User $user, string $reference): array
    {
        $checkout['method'] = 'mpesa';
        $checkout['reference'] = $reference;
        unset($checkout['phone'], $checkout['_quote'], $checkout['_reserved_quantities']);
        $request = Request::create('/api/v1/sales/checkout', 'POST', $checkout);
        $request->setUserResolver(fn () => $user);
        $workspace = new Workspace($request);
        $response = $this->checkout($request, $workspace, app(InventoryController::class), app(PaymentsController::class), true);

        return $response->getData(true);
    }

    public function quoteAmount(Workspace $workspace, array $items, int $discount): int
    {
        $this->validateSaleItemCapabilities($workspace, $items);
        $items = $this->normalizeSaleUnits($workspace, $items);
        $shop = $workspace->settings();
        $capabilities = $workspace->capabilities();
        $products = $workspace->records('products')->whereIn('id', array_column($items, 'product_id'))->get()->keyBy('id');
        $categories = $workspace->records('tax_categories')
            ->whereIn('id', $products->pluck('tax_category_id')->filter()->unique())
            ->get()->keyBy('id');
        $lines = [];
        $subtotal = 0;
        foreach ($items as $item) {
            $product = $products[$item['product_id']];
            if (! $product->active) {
                throw ValidationException::withMessages(['items' => "Product {$product->id} is inactive."]);
            }
            $category = $product->tax_category_id === null ? null : $categories[$product->tax_category_id];
            $rate = $category !== null
                ? (int) $category->rate_bps
                : ($product->tax_bps === null ? (int) $shop->tax_bps : (int) $product->tax_bps);
            $inclusive = $category !== null
                ? $category->pricing_mode === 'inclusive'
                : ((bool) $capabilities->tax_inclusive_pricing || (bool) $product->tax_inclusive);
            $quantityMilli = isset($item['weight'])
                ? $this->weightToMilli($item['weight'])
                : ((int) $item['quantity'] * 1000);
            $gross = intdiv((int) $product->price_minor * $quantityMilli + 500, 1000);
            $net = $inclusive ? $this->netOfInclusiveTax($gross, $rate) : $gross;
            $subtotal += $net;
            $lines[] = ['product_id' => (int) $product->id, 'total_minor' => $net, 'tax_bps' => $rate];
        }
        if ($discount > $subtotal) {
            throw ValidationException::withMessages(['discount_minor' => 'The discount cannot exceed the item subtotal.']);
        }
        $this->allocateDiscount($lines, $discount, $subtotal, 'discount_minor');
        $total = 0;
        foreach ($lines as $line) {
            $taxable = (int) $line['discounted_total_minor'];
            $total += $taxable + $this->taxFor($taxable, (int) $line['tax_bps']);
        }

        return $total;
    }

    public function receiptEndpoint(Request $request, Workspace $workspace, int $sale)
    {
        $workspace->authorizeAnyPermission(['sales.read', 'payments.read', 'receipts.read']);
        $data = $request->validate(['reprint' => 'sometimes|boolean']);
        $record = $workspace->operations('sales')->where('id', $sale)->firstOrFail();
        abort_unless(
            (int) $record->user_id === (int) $workspace->user->id || $workspace->hasPermission('sales.read.all'),
            403,
        );
        $receipt = $this->receipt($workspace, $record);
        $receipt->is_reprint = (bool) ($data['reprint'] ?? false);

        return response()->json($receipt);
    }

    private function receipt(Workspace $workspace, object $sale): object
    {
        unset($sale->request_hash, $sale->idempotency_key);
        foreach (['items', 'customer', 'branding'] as $column) {
            $sale->$column = $sale->$column === null ? null : json_decode($sale->$column);
        }
        if (! $workspace->hasPermission('products.cost.read')) {
            foreach ($sale->items as $item) {
                unset($item->cost_minor);
            }
        }
        $sale->payments = $workspace->operations('payments')->where('sale_id', $sale->id)->orderBy('id')->get();

        return $sale;
    }

    private function cartResponse(object $cart): object
    {
        unset($cart->request_hash, $cart->completion_key, $cart->completion_hash);
        $cart->items = json_decode($cart->items, true, flags: JSON_THROW_ON_ERROR);
        $cart->approved_prices = json_decode($cart->approved_prices, true, flags: JSON_THROW_ON_ERROR);

        return $cart;
    }

    private function persistSyncStatus(
        Workspace $workspace,
        array $offlineSale,
        string $requestHash,
        string $status,
        ?array $response,
        ?array $errors,
    ): bool {
        return DB::transaction(function () use ($workspace, $offlineSale, $requestHash, $status, $response, $errors): bool {
            DB::table('shops')->where('id', $workspace->shop)->lockForUpdate()->firstOrFail();
            $query = $workspace->records('offline_sale_syncs')->where('client_uuid', $offlineSale['client_uuid']);
            $current = (clone $query)->lockForUpdate()->first();
            if ($current !== null && ((int) $current->user_id !== (int) $workspace->user->id
                || ! hash_equals($current->request_hash, $requestHash))) {
                return false;
            }
            $values = [
                'branch_id' => (int) $offlineSale['branch_id'],
                'request_hash' => $requestHash,
                'sync_status' => $status,
                'sale_id' => $response['id'] ?? null,
                'response' => $response === null ? null : json_encode($response, JSON_THROW_ON_ERROR),
                'errors' => $errors === null ? null : json_encode($errors, JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ];
            if ($current === null) {
                $query->insert($values + [
                    'shop_id' => $workspace->shop,
                    'client_uuid' => $offlineSale['client_uuid'],
                    'user_id' => $workspace->user->id,
                ]);
            } else {
                $query->update($values);
            }

            return true;
        }, 3);
    }

    public function normalizeItems(array $items): array
    {
        usort($items, fn (array $a, array $b) => (int) $a['product_id'] <=> (int) $b['product_id']);

        return array_map(function (array $item): array {
            $normalized = ['product_id' => (int) $item['product_id']];
            if (isset($item['quantity'])) {
                $normalized['quantity'] = (int) $item['quantity'];
            }
            if (isset($item['unit'])) {
                $normalized['unit'] = (string) $item['unit'];
            }
            if (isset($item['weight'])) {
                $normalized['weight'] = $this->weightString($this->weightToMilli((string) $item['weight']));
            }
            foreach ([
                'variant_id', 'modifiers', 'batch_number', 'expiry_date',
                'prescription_reference', 'table_id', 'recipe_deduction',
            ] as $field) {
                if (array_key_exists($field, $item)) {
                    $normalized[$field] = $item[$field];
                }
            }

            return $normalized;
        }, $items);
    }

    public function validateSaleItemCapabilities(Workspace $workspace, array $items): void
    {
        $capabilities = $workspace->capabilities();
        $products = $workspace->records('products')
            ->whereIn('id', array_column($items, 'product_id'))
            ->get()->keyBy('id');
        foreach ($items as $index => $item) {
            $product = $products[$item['product_id']] ?? null;
            if ($product === null) {
                throw ValidationException::withMessages(["items.$index.product_id" => 'The product is unavailable.']);
            }
            $variants = json_decode($product->variants, true, flags: JSON_THROW_ON_ERROR);
            $modifiers = json_decode($product->modifiers, true, flags: JSON_THROW_ON_ERROR);
            $baseUnit = $product->unit ?? 'piece';
            $itemUnit = $item['unit'] ?? $baseUnit;
            ProductUnits::factor(
                $itemUnit,
                $baseUnit,
                ProductUnits::conversions($product->unit_conversions ?? null),
                "items.$index.unit",
            );
            if ($product->is_weighed) {
                if (! $capabilities->supports_weighed_items) {
                    throw ValidationException::withMessages(["items.$index.weight" => 'Weighed items are disabled for this shop.']);
                }
                if ($product->unit !== 'kg'
                    || (isset($item['weight']) === isset($item['quantity']))
                    || (isset($item['quantity']) && ! isset($item['unit']))
                    || (isset($item['weight']) && isset($item['unit']))) {
                    throw ValidationException::withMessages(["items.$index.weight" => 'Provide a weight in kilograms or a configured package quantity.']);
                }
            } elseif (! isset($item['quantity']) || isset($item['weight'])) {
                throw ValidationException::withMessages(["items.$index.quantity" => 'Provide a whole-number quantity for this product.']);
            }
            if (($variants !== [] || isset($item['variant_id'])) && ! $capabilities->supports_variants) {
                throw ValidationException::withMessages(["items.$index.variant_id" => 'Product variants are disabled for this shop.']);
            }
            if (($modifiers !== [] || ! empty($item['modifiers'])) && ! $capabilities->supports_modifiers) {
                throw ValidationException::withMessages(["items.$index.modifiers" => 'Product modifiers are disabled for this shop.']);
            }
            if (($product->batch_number !== null || $product->expiry_date !== null
                || isset($item['batch_number']) || isset($item['expiry_date']))
                && ! $capabilities->supports_batch_expiry) {
                throw ValidationException::withMessages(["items.$index.batch_number" => 'Batch and expiry tracking are disabled for this shop.']);
            }
            if (($product->requires_prescription || isset($item['prescription_reference']))
                && ! $capabilities->requires_prescription) {
                throw ValidationException::withMessages(["items.$index.prescription_reference" => 'Prescription handling is disabled for this shop.']);
            }
            if ($product->requires_prescription && empty($item['prescription_reference'])) {
                throw ValidationException::withMessages(["items.$index.prescription_reference" => 'A prescription reference is required for this product.']);
            }
            if (isset($item['table_id']) && ! $capabilities->supports_table_orders) {
                throw ValidationException::withMessages(["items.$index.table_id" => 'Table orders are disabled for this shop.']);
            }
            if (($item['recipe_deduction'] ?? false) && ! $capabilities->supports_recipe_deduction) {
                throw ValidationException::withMessages(["items.$index.recipe_deduction" => 'Recipe deduction is disabled for this shop.']);
            }
            if (isset($item['variant_id'])) {
                $this->selectedVariant($product, $item['variant_id']);
            }
            if (! empty($item['modifiers'])) {
                $allowed = array_map(
                    fn ($modifier, $key) => is_array($modifier)
                        ? (string) ($modifier['id'] ?? $modifier['name'] ?? $key)
                        : (string) $modifier,
                    $modifiers,
                    array_keys($modifiers),
                );
                foreach ($item['modifiers'] as $modifier) {
                    if (! in_array((string) $modifier, $allowed, true)) {
                        throw ValidationException::withMessages(["items.$index.modifiers" => 'A selected modifier is not available for this product.']);
                    }
                }
            }
        }
    }

    private function normalizeSaleUnits(Workspace $workspace, array $items): array
    {
        $products = $workspace->records('products')
            ->whereIn('id', array_column($items, 'product_id'))
            ->get()->keyBy('id');
        foreach ($items as $index => &$item) {
            $product = $products[$item['product_id']] ?? null;
            if ($product === null) {
                throw ValidationException::withMessages(["items.$index.product_id" => 'The product is unavailable.']);
            }
            $baseUnit = $product->unit ?? 'piece';
            $unit = $item['unit'] ?? $baseUnit;
            $factor = ProductUnits::factor(
                $unit,
                $baseUnit,
                ProductUnits::conversions($product->unit_conversions ?? null),
                "items.$index.unit",
            );
            if ($product->is_weighed) {
                if (isset($item['weight'])) {
                    $item['sale_quantity'] = $item['weight'];
                    $item['sale_unit'] = $baseUnit;
                } else {
                    $baseQuantity = ProductUnits::quantity($item['quantity'], $factor);
                    $item['sale_quantity'] = (int) $item['quantity'];
                    $item['sale_unit'] = $unit;
                    $item['weight'] = $this->weightString($this->weightToMilli(number_format((float) $baseQuantity, 3, '.', '')));
                    unset($item['quantity']);
                }
            } else {
                $item['sale_quantity'] = (int) $item['quantity'];
                $item['sale_unit'] = $unit;
                $item['quantity'] = ProductUnits::quantity($item['quantity'], $factor);
                if (! is_int($item['quantity'])) {
                    throw ValidationException::withMessages(["items.$index.unit" => 'This package must convert to a whole number of base units.']);
                }
            }
            unset($item['unit']);
        }
        unset($item);

        return $items;
    }

    private function selectedVariant(object $product, ?string $variantId): ?array
    {
        if ($variantId === null) {
            return null;
        }
        $variants = json_decode($product->variants, true, flags: JSON_THROW_ON_ERROR);
        foreach ($variants as $index => $variant) {
            if ((string) ($variant['id'] ?? $index) === $variantId) {
                return $variant + ['id' => (string) ($variant['id'] ?? $index)];
            }
        }

        throw ValidationException::withMessages(['items' => "Variant $variantId is not available for product {$product->id}."]);
    }

    public function weightToMilli(string $weight): int
    {
        if (preg_match('/\A([0-9]+)(?:\.([0-9]{1,3}))?\z/D', $weight, $matches) !== 1) {
            throw ValidationException::withMessages(['weight' => 'Weight must be a positive number with at most three decimal places.']);
        }
        $milli = ((int) $matches[1] * 1000) + (int) str_pad($matches[2] ?? '', 3, '0');
        if ($milli < 1 || $milli > 10000000) {
            throw ValidationException::withMessages(['weight' => 'Weight must be greater than zero and no more than 10000 kilograms.']);
        }

        return $milli;
    }

    private function weightString(int $milli): string
    {
        return intdiv($milli, 1000).'.'.str_pad((string) ($milli % 1000), 3, '0', STR_PAD_LEFT);
    }

    private function authorizeCartMutation(Workspace $workspace, object $cart): void
    {
        $workspace->branch((int) $cart->branch_id);
        abort_unless(
            (int) $cart->user_id === (int) $workspace->user->id
                || $workspace->hasPermission('sales.read.all'),
            403,
        );
    }

    private function assertRegisterForSale(Workspace $workspace, int $branch, int $register): void
    {
        $record = $workspace->operations('registers')->where('id', $register)->where('branch_id', $branch)->firstOrFail();
        abort_unless($record->active, 409, 'This register is inactive.');
        if (! $workspace->hasPermission('registers.manage')) {
            abort_unless((int) $record->assigned_user_id === (int) $workspace->user->id, 403);
        }
    }

    private function nextReceiptNumber(Workspace $workspace, int $branch, string $timezone): string
    {
        $date = CarbonImmutable::now($timezone)->toDateString();
        $key = ['shop_id' => $workspace->shop, 'branch_id' => $branch, 'receipt_date' => $date];
        DB::table('receipt_counters')->insertOrIgnore($key + ['next_number' => 1]);
        $counter = DB::table('receipt_counters')->where($key)->lockForUpdate()->firstOrFail();
        DB::table('receipt_counters')->where($key)->update(['next_number' => $counter->next_number + 1]);

        return CarbonImmutable::parse($date)->format('Ymd').'-'.str_pad((string) $counter->next_number, 6, '0', STR_PAD_LEFT);
    }

    private function netOfInclusiveTax(int $gross, int $taxBps): int
    {
        if ($taxBps === 0) {
            return $gross;
        }
        $divisor = 10000 + $taxBps;
        $net = $this->multiplyDivide($gross, 10000, $divisor);

        return $this->multiplyRemainder($gross, 10000, $divisor) * 2 >= $divisor ? $net + 1 : $net;
    }

    private function taxFor(int $taxable, int $taxBps): int
    {
        $tax = $this->multiplyDivide($taxable, $taxBps, 10000);

        return $this->multiplyRemainder($taxable, $taxBps, 10000) >= 5000 ? $tax + 1 : $tax;
    }

    private function allocateDiscount(array &$items, int $discount, int $subtotal, string $field): void
    {
        if ($discount === 0 || $subtotal === 0) {
            foreach ($items as &$item) {
                $item[$field] = 0;
                $item['discounted_total_minor'] ??= $item['total_minor'];
            }
            unset($item);

            return;
        }

        $allocated = 0;
        $remainders = [];
        foreach ($items as $index => $item) {
            $lineTotal = (int) ($item['discounted_total_minor'] ?? $item['total_minor']);
            $lineDiscount = $this->multiplyDivide($discount, $lineTotal, $subtotal);
            $items[$index][$field] = $lineDiscount;
            $items[$index]['discounted_total_minor'] = $lineTotal - $lineDiscount;
            $allocated += $lineDiscount;
            $remainders[$index] = $this->multiplyRemainder($discount, $lineTotal, $subtotal);
        }
        $indices = array_keys($items);
        usort($indices, fn (int $a, int $b) => $remainders[$b] <=> $remainders[$a]
            ?: $items[$a]['product_id'] <=> $items[$b]['product_id']);
        for ($remaining = $discount - $allocated; $remaining > 0; $remaining--) {
            $index = $indices[($discount - $allocated - $remaining) % count($indices)];
            $items[$index][$field]++;
            $items[$index]['discounted_total_minor']--;
        }
    }

    private function allocatePoints(array &$items, int $points, int $taxableSubtotal): void
    {
        $allocated = 0;
        $remainders = [];
        foreach ($items as $index => $item) {
            $lineTotal = (int) $item['discounted_total_minor'];
            $itemPoints = $points === 0 || $taxableSubtotal === 0
                ? 0
                : $this->multiplyDivide($points, $lineTotal, $taxableSubtotal);
            $items[$index]['loyalty_points_earned'] = $itemPoints;
            $items[$index]['loyalty_points_redeemed'] = (int) $item['loyalty_discount_minor'];
            $allocated += $itemPoints;
            $remainders[$index] = $points === 0 || $taxableSubtotal === 0
                ? 0
                : $this->multiplyRemainder($points, $lineTotal, $taxableSubtotal);
        }
        if ($points === 0) {
            return;
        }
        $indices = array_keys($items);
        usort($indices, fn (int $a, int $b) => $remainders[$b] <=> $remainders[$a]
            ?: $items[$a]['product_id'] <=> $items[$b]['product_id']);
        for ($remaining = $points - $allocated; $remaining > 0; $remaining--) {
            $index = $indices[($points - $allocated - $remaining) % count($indices)];
            $items[$index]['loyalty_points_earned']++;
        }
    }

    private function multiplyDivide(int $a, int $b, int $divisor): int
    {
        $quotient = 0;
        $remainder = 0;
        foreach (str_split(decbin($b)) as $bit) {
            $current = $remainder * 2 + ($bit === '1' ? $a : 0);
            $quotient = $quotient * 2 + intdiv($current, $divisor);
            $remainder = $current % $divisor;
        }

        return $quotient;
    }

    private function multiplyRemainder(int $a, int $b, int $divisor): int
    {
        $remainder = 0;
        foreach (str_split(decbin($b)) as $bit) {
            $current = $remainder * 2 + ($bit === '1' ? $a : 0);
            $remainder = $current % $divisor;
        }

        return $remainder;
    }
}
