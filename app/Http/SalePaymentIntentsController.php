<?php

namespace App\Http;

use App\Billing\SalePaymentIntents;
use Illuminate\Http\Request;

class SalePaymentIntentsController
{
    public function create(Request $request, Workspace $workspace, SalePaymentIntents $payments)
    {
        $workspace->authorizePermission('payments.process');
        $data = $request->validate([
            'idempotency_key' => 'required|uuid',
            'branch_id' => 'required|integer',
            'shift_id' => ['sometimes', 'required', 'integer', $workspace->exists('register_shifts')],
            'customer_id' => ['nullable', 'integer', $workspace->exists('customers')],
            'customer' => 'nullable|array:name,phone,email',
            'customer.name' => 'nullable|string|max:160',
            'customer.phone' => 'nullable|string|max:60',
            'customer.email' => 'nullable|email|max:255',
            'email_receipt' => 'sometimes|boolean',
            'discount_minor' => 'sometimes|integer|between:0,100000000000',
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
            'phone' => ['required', 'string', 'regex:/\A(?:\+?254|0)[17][0-9]{8}\z/'],
            'tenders' => 'prohibited',
            'method' => 'prohibited',
            'gift_card_code' => 'prohibited',
            'loyalty_points_redeemed' => 'prohibited',
        ]);
        if (($data['discount_minor'] ?? 0) > 0) {
            $workspace->authorizePermission('sales.discount.approve');
        }
        $phone = str_starts_with($data['phone'], '0')
            ? '254'.substr($data['phone'], 1)
            : ltrim($data['phone'], '+');
        unset($data['phone']);
        [$intent, $created] = $payments->start($workspace, $data, $phone);

        return response()->json($intent, $created ? 202 : 200);
    }

    public function show(Workspace $workspace, int $attempt)
    {
        $workspace->authorizePermission('payments.process');
        $intent = $workspace->operations('payment_intents')->where('id', $attempt)->firstOrFail();
        abort_unless(
            (int) $intent->user_id === (int) $workspace->user->id
                || $workspace->hasPermission('shop.admin'),
            403,
        );
        unset($intent->request_hash, $intent->idempotency_key, $intent->phone, $intent->checkout, $intent->merchant_request_id);

        return response()->json($intent);
    }

    public function reconcile(Workspace $workspace, SalePaymentIntents $payments, int $attempt)
    {
        $workspace->authorizePermission('payments.process');
        abort_if($workspace->isPlatformAdmin(), 403);
        $intent = $workspace->operations('payment_intents')->where('id', $attempt)->firstOrFail();
        abort_unless(
            (int) $intent->user_id === (int) $workspace->user->id || $workspace->hasPermission('shop.admin'),
            403,
        );

        return response()->json($payments->reconcile($intent));
    }

    public function callback(Request $request, SalePaymentIntents $payments)
    {
        $checkoutRequestId = $request->input('Body.stkCallback.CheckoutRequestID');
        if (is_string($checkoutRequestId) && preg_match('/\A[a-zA-Z0-9_-]{1,120}\z/D', $checkoutRequestId) === 1) {
            $intent = $payments->byCheckoutRequest($checkoutRequestId);
            if ($intent !== null) {
                $payments->reconcile($intent);
            }
        }

        return response()->json(['ResultCode' => 0, 'ResultDesc' => 'Accepted']);
    }
}
