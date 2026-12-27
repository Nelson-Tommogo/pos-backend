<?php

namespace App\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class OpaqueApiIds
{
    private const FIELD_ENTITIES = [
        'shop_id' => 'shops',
        'branch_id' => 'branches',
        'product_id' => 'products',
        'user_id' => 'users',
        'actor_id' => 'users',
        'created_by' => 'users',
        'assigned_user_id' => 'users',
        'customer_id' => 'customers',
        'supplier_id' => 'suppliers',
        'sale_id' => 'sales',
        'payment_id' => 'payments',
        'paymentId' => 'payments',
        'register_id' => 'registers',
        'shift_id' => 'register_shifts',
        'shift' => 'register_shifts',
        'gift_card_id' => 'gift_cards',
        'invoice_id' => 'subscription_invoices',
        'plan_id' => 'subscription_plans',
        'tax_category_id' => 'tax_categories',
        'return_id' => 'sale_returns',
        'salesperson_id' => 'users',
        'subject_id' => 'users',
        'register_shift_id' => 'register_shifts',
        'sale_return_id' => 'sale_returns',
        'gift_card_transaction_id' => 'gift_card_transactions',
        'payment_attempt_id' => 'subscription_payment_attempts',
        'last_invoice_id' => 'subscription_invoices',
        'from_branch_id' => 'branches',
        'to_branch_id' => 'branches',
        'destination_branch_id' => 'branches',
        'movement_id' => 'stock_movements',
        'destination_movement_id' => 'stock_movements',
    ];

    private const CHILD_ENTITIES = [
        'shops' => 'shops',
        'shop' => 'shops',
        'branches' => 'branches',
        'branch' => 'branches',
        'users' => 'users',
        'user' => 'users',
        'administrator' => 'users',
        'team' => 'users',
        'products' => 'products',
        'product' => 'products',
        'customers' => 'customers',
        'customer' => 'customers',
        'suppliers' => 'suppliers',
        'supplier' => 'suppliers',
        'sales' => 'sales',
        'sale' => 'sales',
        'receipts' => 'sales',
        'payments' => 'payments',
        'payment' => 'payments',
        'purchases' => 'purchases',
        'purchase' => 'purchases',
        'expenses' => 'expenses',
        'expense' => 'expenses',
        'registers' => 'registers',
        'register' => 'registers',
        'shifts' => 'register_shifts',
        'shift' => 'register_shifts',
        'roles' => 'roles',
        'role' => 'roles',
        'tax_categories' => 'tax_categories',
        'gift_cards' => 'gift_cards',
        'gift_card' => 'gift_cards',
        'returns' => 'sale_returns',
        'invoices' => 'subscription_invoices',
        'plans' => 'subscription_plans',
        'attempts' => 'subscription_payment_attempts',
        'payment_intents' => 'payment_intents',
        'audit-events' => 'audit_events',
        'settings' => 'shops',
        'me' => 'users',
        'data' => null,
    ];

    public function __construct(private readonly OpaqueIds $ids) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('api/v1/*') || $request->isMethod('OPTIONS') || $this->isProviderCallback($request)) {
            return $next($request);
        }

        $this->decodeRequest($request);
        $response = $next($request);
        $contentType = strtolower($response->headers->get('Content-Type', ''));
        if ($response->getStatusCode() < 400
            && str_contains($contentType, 'application/json')
            && $response->getContent() !== '') {
            $payload = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $mapped = $this->mapValue($payload, $this->routeEntity($request));
            $response->setContent(json_encode($mapped, JSON_THROW_ON_ERROR));
        }

        return $response;
    }

    private function decodeRequest(Request $request): void
    {
        $route = $request->route();
        if ($route !== null) {
            foreach ($route->parameters() as $name => $value) {
                $entity = $this->parameterEntity($request, (string) $name);
                if ($entity !== null && is_string($value)) {
                    $route->setParameter($name, $this->ids->decode($entity, $value));
                }
            }
        }

        $request->query->replace($this->mapInput($request->query->all()));
        if ($request->isJson()) {
            $request->json()->replace($this->mapInput($request->json()->all()));
        } else {
            $request->request->replace($this->mapInput($request->request->all()));
        }
    }

    private function mapInput(array $input): array
    {
        foreach ($input as $key => $value) {
            if (is_array($value)) {
                $input[$key] = $this->mapInput($value);
                continue;
            }
            $entity = match ($key) {
                'subject_id' => $this->subjectEntity($input['subject_type'] ?? null),
                'reference_id' => $this->referenceEntity($input['reason'] ?? null),
                default => self::FIELD_ENTITIES[$key] ?? null,
            };
            if ($entity !== null && $value !== null && $value !== '') {
                $decoded = $this->ids->decode($entity, $value);
                if ($decoded !== null) {
                    $input[$key] = $decoded;
                }
            } elseif ($key === 'subject_id' && $value !== null && $value !== '') {
                $input[$key] = $this->ids->decodeAny($value);
            }
        }

        return $input;
    }

    private function mapValue(mixed $value, ?string $entity): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $mapped = [];
        foreach ($value as $key => $child) {
            if ($key === 'id' && $entity !== null) {
                $mapped[$key] = $this->ids->encode($entity, $child);
                continue;
            }
            if ($key === 'subject_id') {
                $subjectEntity = $this->subjectEntity($value['subject_type'] ?? null);
                $mapped[$key] = $subjectEntity === null ? $child : $this->ids->encode($subjectEntity, $child);
                continue;
            }
            if ($key === 'reference_id') {
                $referenceEntity = $this->referenceEntity($value['reason'] ?? null);
                $mapped[$key] = $referenceEntity === null ? $child : $this->ids->encode($referenceEntity, $child);
                continue;
            }
            if (is_string($key) && isset(self::FIELD_ENTITIES[$key])) {
                $mapped[$key] = $this->ids->encode(self::FIELD_ENTITIES[$key], $child);
                continue;
            }
            $childEntity = is_string($key)
                ? (self::CHILD_ENTITIES[$key] ?? (in_array($key, ['data', 'shops'], true) ? $entity : null))
                : $entity;
            $mapped[$key] = $this->mapValue($child, $childEntity);
        }

        return $mapped;
    }

    private function routeEntity(Request $request): ?string
    {
        $segments = array_slice(explode('/', trim($request->path(), '/')), 2);
        $first = $segments[0] ?? null;
        if ($first === 'billing') {
            return match ($segments[1] ?? null) {
                'plans' => 'subscription_plans',
                'invoices' => 'subscription_invoices',
                'payments' => 'subscription_payment_attempts',
                default => null,
            };
        }
        if ($first === 'sales' && ($segments[1] ?? null) === 'payment-intents') {
            return 'payment_intents';
        }
        if ($first === 'sales' && in_array('returns', $segments, true)) {
            return 'sale_returns';
        }
        if ($first === 'sales' && in_array('payments', $segments, true)) {
            return 'payments';
        }
        if ($first === 'sales' && in_array('refund', $segments, true)) {
            return 'sale_returns';
        }
        if ($first === 'sales' && in_array('receipt', $segments, true)) {
            return 'sales';
        }
        if ($first === 'reports' && ($segments[1] ?? null) === 'shifts') {
            return 'register_shifts';
        }
        if ($first === 'credit-customers' && in_array('repayments', $segments, true)) {
            return 'payments';
        }
        if ($first === 'team' || $first === 'users') {
            return 'users';
        }
        if ($first === 'credit-customers') {
            return 'customers';
        }
        if ($first === 'inventory' && ($segments[1] ?? null) === 'movements') {
            return 'stock_movements';
        }
        if ($first === 'inventory' || $first === 'reports' || $first === 'dashboard' || $first === 'analytics') {
            return null;
        }

        return self::CHILD_ENTITIES[$first ?? ''] ?? null;
    }

    private function parameterEntity(Request $request, string $parameter): ?string
    {
        if ($parameter === 'id') {
            return $this->routeEntity($request);
        }
        if ($parameter === 'attempt' && str_contains($request->path(), '/sales/payment-intents/')) {
            return 'payment_intents';
        }
        return match ($parameter) {
            'shop' => 'shops',
            'branch' => 'branches',
            'gift_card' => 'gift_cards',
            'product' => 'products',
            'customer' => 'customers',
            'sale' => 'sales',
            'paymentId' => 'payments',
            'register' => 'registers',
            'shift' => 'register_shifts',
            'role' => 'roles',
            'invoice' => 'subscription_invoices',
            'attempt' => 'subscription_payment_attempts',
            default => null,
        };
    }

    private function isProviderCallback(Request $request): bool
    {
        return $request->is('api/v1/billing/mpesa/callback')
            || $request->is('api/v1/payments/mpesa/callback');
    }

    private function subjectEntity(mixed $subject): ?string
    {
        return match ($subject) {
            'shop' => 'shops',
            'user' => 'users',
            'product' => 'products',
            'customer' => 'customers',
            'supplier' => 'suppliers',
            'sale' => 'sales',
            'payment' => 'payments',
            'purchase' => 'purchases',
            'expense' => 'expenses',
            'register' => 'registers',
            'register_shift' => 'register_shifts',
            'sale_return' => 'sale_returns',
            'gift_card' => 'gift_cards',
            'role' => 'roles',
            'tax_category' => 'tax_categories',
            'subscription_payment' => 'subscription_payment_attempts',
            'payment_intent' => 'payment_intents',
            default => null,
        };
    }

    private function referenceEntity(mixed $reason): ?string
    {
        return match ($reason) {
            'transfer_in', 'transfer_out' => 'stock_movements',
            'purchase' => 'purchases',
            'sale' => 'sales',
            'sale_return', 'return' => 'sale_returns',
            default => null,
        };
    }
}
