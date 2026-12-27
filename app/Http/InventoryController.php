<?php

namespace App\Http;

use App\Jobs\SendPosEmail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryController
{
    public function index(Request $request, Workspace $workspace)
    {
        $workspace->authorizePermission('inventory.read');
        $data = $request->validate([
            'branch_id' => 'sometimes|integer',
            'product_id' => 'sometimes|integer',
            'low_stock' => 'sometimes|boolean',
        ]);
        $query = $workspace->operations('inventory');
        foreach (['branch_id', 'product_id'] as $column) {
            if (isset($data[$column])) {
                $query->where($column, $data[$column]);
            }
        }
        if ($data['low_stock'] ?? false) {
            $query->whereRaw(
                '(quantity - reserved_quantity) <= GREATEST(reorder_level, ('
                .'SELECT low_stock_threshold FROM products '
                .'WHERE products.shop_id = inventory.shop_id AND products.id = inventory.product_id))',
            );
        }

        return $query->select('inventory.*')
            ->selectRaw('(quantity - reserved_quantity) AS available_quantity')
            ->orderBy('branch_id')->orderBy('product_id')->paginate(50)
            ->through(fn (object $inventory) => $this->quantityResponse($inventory));
    }

    public function configure(Request $request, Workspace $workspace, int $branch, int $product)
    {
        $workspace->authorizePermission('inventory.manage');
        $workspace->branch($branch);
        $productRecord = $workspace->records('products')->where('id', $product)->firstOrFail();
        $data = $request->validate(['reorder_level' => 'required|numeric|between:0,1000000']);
        $data['reorder_level'] = $this->normalizeQuantity($data['reorder_level'], $productRecord->unit === 'piece');
        $key = $this->key($workspace, $branch, $product);
        DB::transaction(function () use ($workspace, $branch, $product, $key, $data): void {
            DB::table('inventory')->insertOrIgnore($key);
            $inventory = DB::table('inventory')->where($key)->lockForUpdate()->first();
            $productThreshold = (int) $workspace->records('products')->where('id', $product)->value('low_stock_threshold');
            $previousThreshold = max((int) $inventory->reorder_level, $productThreshold);
            $nextThreshold = max((int) $data['reorder_level'], $productThreshold);
            DB::table('inventory')->where($key)->update($data);
            if ($inventory->quantity > $previousThreshold && $inventory->quantity <= $nextThreshold) {
                SendPosEmail::stockAlert($workspace->shop, $branch, $product);
            }
        });

        return $this->show($workspace, $branch, $product);
    }

    public function show(Workspace $workspace, int $branch, int $product)
    {
        $workspace->authorizePermission('inventory.read');
        $workspace->branch($branch);

        $inventory = DB::table('inventory')->where($this->key($workspace, $branch, $product))
            ->select('inventory.*')->selectRaw('(quantity - reserved_quantity) AS available_quantity')
            ->firstOrFail();

        return response()->json($this->quantityResponse($inventory));
    }

    public function movements(Workspace $workspace)
    {
        $workspace->authorizePermission('inventory.manage');

        return $workspace->operations('stock_movements')->orderByDesc('id')->paginate(50);
    }

    public function adjust(Request $request, Workspace $workspace)
    {
        $workspace->authorizePermission('inventory.manage');
        $data = $request->validate([
            'branch_id' => 'required|integer',
            'product_id' => ['required', 'integer', $workspace->exists('products')],
            'delta' => 'required|numeric|between:-1000000,1000000|not_in:0',
            'note' => 'required|string|max:255',
        ]);
        $branch = $workspace->branch($data['branch_id']);
        $product = $workspace->records('products')->where('id', $data['product_id'])->firstOrFail();
        $data['delta'] = $this->normalizeQuantity($data['delta'], $product->unit === 'piece');

        return DB::transaction(function () use ($request, $workspace, $branch, $data) {
            $movement = $this->move($workspace, $branch, $data['product_id'], $data['delta'], 'adjustment', note: $data['note']);

            $request->attributes->set('audit_details', [
                'movement_id' => $movement,
                'delta' => $this->quantityValue($data['delta']),
            ]);

            return $this->show($workspace, $branch, $data['product_id']);
        }, 3);
    }

    public function transfer(Request $request, Workspace $workspace)
    {
        $workspace->authorizePermission('shop.admin');
        $data = $request->validate([
            'from_branch_id' => 'required|integer',
            'to_branch_id' => 'required|integer|different:from_branch_id',
            'product_id' => ['required', 'integer', $workspace->exists('products')],
            'quantity' => 'required|numeric|gt:0|lte:1000000',
            'note' => 'nullable|string|max:255',
        ]);
        $from = $workspace->branch($data['from_branch_id']);
        $to = $workspace->branch($data['to_branch_id']);
        $product = $workspace->records('products')->where('id', $data['product_id'])->firstOrFail();
        $data['quantity'] = $this->normalizeQuantity($data['quantity'], $product->unit === 'piece');
        if ($from === $to) {
            throw ValidationException::withMessages(['to_branch_id' => 'Choose a different destination branch.']);
        }

        DB::transaction(function () use ($request, $workspace, $from, $to, $data): void {
            $out = $this->move($workspace, $from, $data['product_id'], -$data['quantity'], 'transfer_out', note: $data['note'] ?? null);
            $in = $this->move($workspace, $to, $data['product_id'], $data['quantity'], 'transfer_in', $out, $data['note'] ?? null);
            $workspace->records('stock_movements')->where('id', $out)->update(['reference_id' => $in]);
            $request->attributes->set('audit_subject_id', (int) $data['product_id']);
            $request->attributes->set('audit_branch_id', $from);
            $request->attributes->set('audit_details', [
                'movement_id' => $out,
                'destination_movement_id' => $in,
                'destination_branch_id' => $to,
                'quantity' => $this->quantityValue($data['quantity']),
            ]);
        }, 3);

        return response()->noContent();
    }

    public function move(
        Workspace $workspace,
        int $branch,
        int $product,
        int|float|string $delta,
        string $reason,
        ?int $reference = null,
        ?string $note = null,
        bool $allowNegative = false,
    ): int
    {
        $key = $this->key($workspace, $branch, $product);
        DB::table('inventory')->insertOrIgnore($key);
        $query = DB::table('inventory')->where($key);
        $inventory = (clone $query)->lockForUpdate()->first();
        $deltaMilli = $this->toMilli($delta);
        $quantityMilli = $this->toMilli($inventory->quantity);
        $reservedMilli = $this->toMilli($inventory->reserved_quantity);
        $quantity = $quantityMilli + $deltaMilli;
        $productThreshold = (int) $workspace->records('products')->where('id', $product)->value('low_stock_threshold');
        $threshold = max($this->toMilli($inventory->reorder_level), $productThreshold * 1000);
        if ($deltaMilli < 0 && ! $allowNegative && -$deltaMilli > $quantityMilli - $reservedMilli) {
            throw ValidationException::withMessages(['quantity' => "Insufficient available stock for product $product."]);
        }
        if ((! $allowNegative && $quantity < 0) || abs($quantity) > 99999999999999) {
            throw ValidationException::withMessages(['quantity' => "Stock for product $product would be outside the supported range."]);
        }
        $query->update(['quantity' => $this->fromMilli($quantity)]);
        if ($quantityMilli > $threshold && $quantity <= $threshold) {
            SendPosEmail::stockAlert($workspace->shop, $branch, $product);
        }

        return DB::table('stock_movements')->insertGetId($key + [
            'user_id' => $workspace->user->id,
            'delta' => $this->fromMilli($deltaMilli),
            'reason' => $reason,
            'reference_id' => $reference,
            'note' => $note,
        ]);
    }

    private function toMilli(int|float|string $value): int
    {
        $decimal = is_float($value) ? number_format($value, 3, '.', '') : (string) $value;
        if (preg_match('/\A(-?)([0-9]+)(?:\.([0-9]{1,3}))?\z/D', $decimal, $matches) !== 1) {
            throw new \InvalidArgumentException('Inventory quantities must have at most three decimal places.');
        }
        $fraction = (int) str_pad($matches[3] ?? '', 3, '0');
        $milli = ((int) $matches[2] * 1000) + $fraction;

        return ($matches[1] ?? '') === '-' ? -$milli : $milli;
    }

    private function fromMilli(int $value): string
    {
        $sign = $value < 0 ? '-' : '';
        $absolute = abs($value);

        return $sign.intdiv($absolute, 1000).'.'.str_pad((string) ($absolute % 1000), 3, '0', STR_PAD_LEFT);
    }

    private function quantityResponse(object $inventory): object
    {
        foreach (['quantity', 'reorder_level', 'reserved_quantity', 'available_quantity'] as $field) {
            if (isset($inventory->{$field})) {
                $inventory->{$field} = $this->quantityValue($inventory->{$field});
            }
        }

        return $inventory;
    }

    private function quantityValue(int|float|string $quantity): int|float
    {
        $number = round((float) $quantity, 3);

        return $number === (float) (int) $number ? (int) $number : $number;
    }

    private function normalizeQuantity(int|float|string $value, bool $wholeNumber): string
    {
        $decimal = (string) $value;
        if (preg_match('/\A(-?)([0-9]+)(?:\.([0-9]{1,3}))?\z/D', $decimal, $matches) !== 1) {
            throw ValidationException::withMessages(['quantity' => 'Stock values must have at most three decimal places.']);
        }
        $fraction = (int) str_pad($matches[3] ?? '', 3, '0');
        if ($wholeNumber && $fraction !== 0) {
            throw ValidationException::withMessages(['quantity' => 'Piece-count stock must be a whole number.']);
        }
        $formatted = intdiv((int) $matches[2] * 1000 + $fraction, 1000)
            .'.'.str_pad((string) $fraction, 3, '0', STR_PAD_LEFT);

        return ($matches[1] ?? '') === '-' ? '-'.$formatted : $formatted;
    }

    private function key(Workspace $workspace, int $branch, int $product): array
    {
        $shop = $workspace->shop ?? DB::table('branches')->where('id', $branch)->value('shop_id');
        abort_if($shop === null, 404);

        return ['shop_id' => (int) $shop, 'branch_id' => $branch, 'product_id' => $product];
    }
}
