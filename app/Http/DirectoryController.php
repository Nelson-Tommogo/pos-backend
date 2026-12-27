<?php

namespace App\Http;

use App\Jobs\SendPosEmail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class DirectoryController
{
    private const WRITE_PERMISSIONS = [
        'branches' => 'shop.admin',
        'products' => 'products.manage',
        'suppliers' => 'suppliers.manage',
        'customers' => 'customers.manage',
        'expenses' => 'expenses.manage',
    ];

    public function index(Request $request, Workspace $workspace, string $resource, ?int $id = null): \Illuminate\Pagination\LengthAwarePaginator|\Illuminate\Http\JsonResponse
    {
        $query = $this->query($workspace, $resource);
        if ($id !== null) {
            $record = $query->where('id', $id)->firstOrFail();

            return response()->json($resource === 'products' ? $this->productResponse($record) : $record);
        }

        $data = $request->validate([
            'q' => 'sometimes|string|max:120',
            'barcode' => 'sometimes|string|max:120',
            'active' => 'sometimes|boolean',
        ]);
        if ($resource === 'products' && isset($data['barcode'])) {
            $query->where('barcode', $data['barcode']);
        }
        if ($resource === 'products' && isset($data['active'])) {
            $query->where('active', $data['active']);
        }
        if (isset($data['q'])) {
            $column = $resource === 'expenses' ? 'description' : 'name';
            $term = $this->escapeLike($data['q']).'%';
            $query->where(function ($query) use ($resource, $column, $term, $data): void {
                if ($resource === 'products') {
                    $query->whereRaw('lower(name) LIKE lower(?)', [$term])
                        ->orWhereRaw('lower(sku) LIKE lower(?)', [$term])
                        ->orWhere('barcode', $data['q']);
                } else {
                    $query->where($column, 'ilike', '%'.$data['q'].'%');
                }
            });
        }

        $records = $query->orderBy('id')->paginate(50);

        return $resource === 'products' ? $records->through(fn ($product) => $this->productResponse($product)) : $records;
    }

    public function lookup(Request $request, Workspace $workspace)
    {
        $query = $this->query($workspace, 'products');
        $data = $request->validate(['barcode' => 'required|string|max:120']);
        $product = $query->where('barcode', $data['barcode'])->first();

        abort_if($product === null || ! $product->active, 404);

        return response()->json($this->productResponse($product));
    }

    public function search(Request $request, Workspace $workspace)
    {
        $query = $this->query($workspace, 'products');
        $data = $request->validate(['q' => 'required|string|min:1|max:120']);
        $term = $this->escapeLike($data['q']).'%';
        $products = $query
            ->where('active', true)
            ->where(function ($query) use ($term, $data): void {
                $query->whereRaw('lower(name) LIKE lower(?)', [$term])
                    ->orWhereRaw('lower(sku) LIKE lower(?)', [$term])
                    ->orWhere('barcode', $data['q']);
            })
            ->orderByRaw('CASE WHEN lower(sku) = lower(?) THEN 0 WHEN lower(name) = lower(?) THEN 1 ELSE 2 END', [$data['q'], $data['q']])
            ->orderBy('name')
            ->limit(50)
            ->get();

        return response()->json($products->map(fn ($product) => $this->productResponse($product)));
    }

    public function uploadProductImage(Request $request, Workspace $workspace, int $id)
    {
        $workspace->authorizePermission('products.manage');
        $image = $request->validate([
            'image' => 'required|image|mimes:jpeg,png,webp|max:5120',
        ])['image'];
        $workspace->records('products')->where('id', $id)->firstOrFail();
        $path = "products/{$workspace->shop}/{$id}/".Str::uuid().'.'.$image->extension();
        $stored = $image->storeAs(dirname($path), basename($path), 'public');
        if ($stored === false) {
            throw new RuntimeException('The product image could not be stored.');
        }

        try {
            $previousImagePath = DB::transaction(function () use ($workspace, $id, $stored, $request): ?string {
                $product = $workspace->records('products')->where('id', $id)->lockForUpdate()->firstOrFail();
                $workspace->records('products')->where('id', $id)->update(['image_path' => $stored]);
                $request->attributes->set('audit_subject_id', $id);

                return $product->image_path;
            });
        } catch (\Throwable $exception) {
            if (! Storage::disk('public')->delete($stored)) {
                report(new RuntimeException('The newly uploaded product image could not be cleaned up after a failed database update.'));
            }
            throw $exception;
        }

        if ($previousImagePath !== null && ! Storage::disk('public')->delete($previousImagePath)) {
            throw new RuntimeException('The previous product image could not be removed.');
        }

        return response()->json($this->productResponse(
            $this->query($workspace, 'products')->where('id', $id)->firstOrFail(),
        ));
    }

    public function deleteProductImage(Request $request, Workspace $workspace, int $id)
    {
        $workspace->authorizePermission('products.manage');

        $product = DB::transaction(function () use ($workspace, $id, $request) {
            $product = $workspace->records('products')->where('id', $id)->lockForUpdate()->firstOrFail();
            $workspace->records('products')->where('id', $id)->update(['image_path' => null]);
            $request->attributes->set('audit_subject_id', $id);

            return $product;
        });

        if ($product->image_path !== null && ! Storage::disk('public')->delete($product->image_path)) {
            throw new RuntimeException('The product image could not be removed from storage.');
        }

        return response()->json($this->productResponse(
            $this->query($workspace, 'products')->where('id', $id)->firstOrFail(),
        ));
    }

    public function save(Request $request, Workspace $workspace, string $resource, ?int $id = null)
    {
        if ($resource === 'products') {
            $workspace->authorizePermission('products.manage');
        } else {
            $workspace->authorizePermission(self::WRITE_PERMISSIONS[$resource]);
        }
        $query = $this->query($workspace, $resource);
        $current = $id === null ? null : (clone $query)->where('id', $id)->firstOrFail();
        $data = $resource === 'products'
            ? $this->productData($workspace, $request->all(), $id)
            : $request->validate($this->rules($workspace, $resource, $id));

        return DB::transaction(function () use ($request, $workspace, $resource, $query, $current, $id, $data) {
            DB::table('shops')->where('id', $workspace->shop)->lockForUpdate()->first();
            if ($resource === 'products') {
                $data = $this->productData($workspace, $request->all(), $id);
            }

            if ($resource === 'expenses' && isset($data['branch_id'])) {
                $workspace->branch($data['branch_id']);
                if ($current !== null && $current->branch_id !== (int) $data['branch_id']) {
                    throw ValidationException::withMessages(['branch_id' => 'An expense cannot change branches.']);
                }
            }
            if ($resource === 'customers' && isset($data['credit_limit_minor'])) {
                $workspace->authorizePermission('shop.admin');
                if ($id !== null && (clone $query)->where('id', $id)->lockForUpdate()->firstOrFail()->balance_minor > $data['credit_limit_minor']) {
                    throw ValidationException::withMessages(['credit_limit_minor' => 'The limit is below the outstanding balance.']);
                }
            }
            if ($id === null) {
                $newId = DB::table($resource)->insertGetId($data + ['shop_id' => $workspace->shop]);
                if ($resource === 'customers' && isset($data['email'])) {
                    SendPosEmail::customer($workspace->shop, $newId);
                }

                $record = $query->where('id', $newId)->firstOrFail();

                return response()->json($resource === 'products' ? $this->productResponse($record) : $record, 201);
            }

            $query->where('id', $id);
            if ($data !== []) {
                $query->update($data);
            }

            $record = $query->firstOrFail();

            return response()->json($resource === 'products' ? $this->productResponse($record) : $record);
        });
    }

    public function productData(Workspace $workspace, array $input, ?int $id = null): array
    {
        $required = $id === null ? 'required' : 'sometimes|required';
        $unique = fn (string $column) => $this->unique($workspace, 'products', $column, $id);

        $data = validator($input, [
            'name' => "$required|string|max:160",
            'sku' => [$required, 'string', 'max:80', $unique('sku')],
            'barcode' => ['nullable', 'string', 'max:120', $unique('barcode')],
            'category' => 'nullable|string|max:120',
            'variant' => 'nullable|string|max:120',
            'variants' => 'sometimes|array|list|max:100',
            'variants.*' => 'required|array:id,size,color',
            'variants.*.id' => 'nullable|string|max:80',
            'variants.*.size' => 'nullable|string|max:64',
            'variants.*.color' => 'nullable|string|max:64',
            'unit' => 'sometimes|in:piece,kg,m,litre',
            'unit_conversions' => 'sometimes|array|max:20',
            'unit_conversions.*' => 'required|numeric|gt:1|lte:1000000',
            'is_weighed' => 'sometimes|boolean',
            'track_stock' => 'sometimes|boolean',
            'tax_category_id' => ['nullable', 'integer', $workspace->exists('tax_categories')],
            'modifiers' => 'sometimes|array|list|max:100',
            'modifiers.*' => 'array',
            'batch_number' => 'nullable|string|max:120',
            'expiry_date' => 'nullable|date_format:Y-m-d',
            'requires_prescription' => 'sometimes|boolean',
            'tax_bps' => 'nullable|integer|between:0,10000',
            'tax_inclusive' => 'sometimes|boolean',
            'active' => 'sometimes|boolean',
            'low_stock_threshold' => 'sometimes|integer|between:0,1000000',
            'price_minor' => "$required|integer|between:0,1000000000",
            'cost_minor' => "$required|integer|between:0,1000000000",
        ])->validate();
        $existing = $id === null ? [] : (array) $workspace->records('products')->where('id', $id)->firstOrFail();
        $effective = array_replace($existing, $data);
        foreach (['variants', 'modifiers', 'unit_conversions'] as $jsonField) {
            if (is_string($effective[$jsonField] ?? null)) {
                $effective[$jsonField] = json_decode($effective[$jsonField], true, flags: JSON_THROW_ON_ERROR);
            }
        }
        ProductUnits::validateConversions(
            $effective['unit_conversions'] ?? [],
            $effective['unit'] ?? 'piece',
            'unit_conversions',
        );
        $capabilities = $workspace->capabilities();
        $featureFields = [
            'is_weighed' => 'supports_weighed_items',
            'variants' => 'supports_variants',
            'modifiers' => 'supports_modifiers',
            'batch_number' => 'supports_batch_expiry',
            'expiry_date' => 'supports_batch_expiry',
            'requires_prescription' => 'requires_prescription',
        ];
        foreach ($featureFields as $field => $flag) {
            $value = $effective[$field] ?? null;
            $isUsed = is_array($value) ? $value !== [] : (is_bool($value) ? $value : $value !== null && $value !== '');
            if ($isUsed && ! $capabilities->{$flag}) {
                throw ValidationException::withMessages([$field => "The {$flag} capability is disabled for this shop."]);
            }
        }
        if (($effective['is_weighed'] ?? false) && ($effective['unit'] ?? 'piece') !== 'kg') {
            throw ValidationException::withMessages(['unit' => 'Weighed products must use kilograms.']);
        }
        if (isset($data['variants'])) {
            $data['variants'] = json_encode($data['variants'], JSON_THROW_ON_ERROR);
        }
        if (isset($data['modifiers'])) {
            $data['modifiers'] = json_encode($data['modifiers'], JSON_THROW_ON_ERROR);
        }
        if (isset($data['unit_conversions'])) {
            $data['unit_conversions'] = json_encode((object) $data['unit_conversions'], JSON_THROW_ON_ERROR);
        }

        return $data;
    }

    private function query(Workspace $workspace, string $resource)
    {
        $workspace->authorizeDirectoryRead($resource);
        if ($resource === 'expenses') {
            return $workspace->operations('expenses');
        }

        $query = $workspace->records($resource);
        if ($resource === 'branches' && $workspace->user->branch_id !== null) {
            $query->where('id', $workspace->user->branch_id);
        }
        if ($resource === 'customers' && ! $workspace->hasPermission('payments.read')) {
            $query->select('id', 'shop_id', 'name', 'email', 'phone', 'address', 'loyalty_points');
        }
        if ($resource === 'products' && ! $workspace->hasPermission('products.cost.read')) {
            $query->select(
                'id', 'shop_id', 'name', 'sku', 'barcode', 'category', 'variant', 'variants',
                'price_minor', 'tax_bps', 'tax_inclusive', 'tax_category_id', 'unit', 'is_weighed',
                'unit_conversions', 'track_stock', 'modifiers', 'batch_number', 'expiry_date', 'requires_prescription',
                'active', 'low_stock_threshold', 'image_path',
            );
        }
        if ($resource === 'products') {
            $stock = DB::table('inventory')->selectRaw('coalesce(sum(quantity), 0)')
                ->whereColumn('inventory.shop_id', 'products.shop_id')
                ->whereColumn('inventory.product_id', 'products.id');
            $availableStock = DB::table('inventory')->selectRaw('coalesce(sum(quantity - reserved_quantity), 0)')
                ->whereColumn('inventory.shop_id', 'products.shop_id')
                ->whereColumn('inventory.product_id', 'products.id');
            if ($workspace->user->branch_id !== null) {
                $stock->where('inventory.branch_id', $workspace->user->branch_id);
                $availableStock->where('inventory.branch_id', $workspace->user->branch_id);
            }
            $query->addSelect([
                'stock_qty' => $stock,
                'available_stock_qty' => $availableStock,
            ]);
        }

        return $query;
    }

    private function productResponse(object $product): object
    {
        $product->variants = json_decode($product->variants, true, flags: JSON_THROW_ON_ERROR);
        $product->modifiers = json_decode($product->modifiers, true, flags: JSON_THROW_ON_ERROR);
        $product->unit_conversions = ProductUnits::conversions($product->unit_conversions ?? null);
        if (! isset($product->stock_qty)) {
            $inventory = DB::table('inventory')->where('shop_id', $product->shop_id)
                ->where('product_id', $product->id);
            $product->stock_qty = (float) (clone $inventory)->sum('quantity');
            $product->available_stock_qty = (float) $inventory->sum(DB::raw('quantity - reserved_quantity'));
        }
        $product->stock_qty = $this->quantityResponse($product->stock_qty);
        $product->available_stock_qty = $this->quantityResponse($product->available_stock_qty);
        $product->image_url = $product->image_path === null ? null : Storage::disk('public')->url($product->image_path);
        unset($product->image_path);

        return $product;
    }

    private function quantityResponse(int|float|string $quantity): int|float
    {
        $number = round((float) $quantity, 3);

        return $number === (float) (int) $number ? (int) $number : $number;
    }

    public function rules(Workspace $workspace, string $resource, ?int $id): array
    {
        $required = $id === null ? 'required' : 'sometimes|required';
        $contact = [
            'name' => "$required|string|max:160",
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:60',
            'address' => 'nullable|string|max:255',
        ];

        return match ($resource) {
            'branches' => [
                'name' => [$required, 'string', 'max:160', $this->unique($workspace, 'branches', 'name', $id)],
                'address' => 'nullable|string|max:255',
            ],
            'suppliers' => $contact,
            'customers' => $contact + ['credit_limit_minor' => 'sometimes|required|integer|between:0,100000000000'],
            'expenses' => [
                'branch_id' => [$required, 'integer', $workspace->exists('branches')],
                'description' => "$required|string|max:255",
                'amount_minor' => "$required|integer|between:1,100000000000",
                'incurred_on' => "$required|date_format:Y-m-d",
            ],
        };
    }

    private function unique(Workspace $workspace, string $table, string $column, ?int $id)
    {
        $rule = Rule::unique($table, $column)->where('shop_id', $workspace->shop);

        return $id === null ? $rule : $rule->ignore($id);
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
