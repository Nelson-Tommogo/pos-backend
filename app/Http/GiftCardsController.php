<?php

namespace App\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

class GiftCardsController
{
    public function index(Workspace $workspace)
    {
        $workspace->authorizePermission('payments.read');

        return $workspace->records('gift_cards')
            ->select('id', 'shop_id', 'last_four', 'balance_minor', 'created_by', 'created_at')
            ->orderByDesc('id')
            ->paginate(50);
    }

    public function create(Request $request, Workspace $workspace)
    {
        $workspace->authorizePermission('gift_cards.manage');
        $data = $request->validate([
            'idempotency_key' => 'required|uuid',
            'amount_minor' => 'required|integer|between:1,100000000000',
        ]);

        return DB::transaction(function () use ($request, $workspace, $data) {
            DB::table('shops')->where('id', $workspace->shop)->lockForUpdate()->firstOrFail();
            $existing = DB::table('gift_card_transactions')
                ->where('shop_id', $workspace->shop)
                ->where('idempotency_key', $data['idempotency_key'])
                ->first();

            if ($existing !== null) {
                abort_unless(
                    $existing->kind === 'issue'
                        && (int) $existing->amount_minor === (int) $data['amount_minor']
                        && (int) $existing->user_id === (int) $workspace->user->id,
                    409,
                    'The gift-card key is already in use.',
                );
                $request->attributes->set('audit_replay', true);

                $card = DB::table('gift_cards')->where('shop_id', $workspace->shop)->where('id', $existing->gift_card_id)->firstOrFail();

                return response()->json($this->issued($card), 200);
            }

            $code = Str::upper(Str::random(24));
            $id = DB::table('gift_cards')->insertGetId([
                'shop_id' => $workspace->shop,
                'code_hash' => hash('sha256', $code),
                'code_encrypted' => Crypt::encryptString($code),
                'last_four' => substr($code, -4),
                'balance_minor' => $data['amount_minor'],
                'created_by' => $workspace->user->id,
            ]);
            DB::table('gift_card_transactions')->insert([
                'shop_id' => $workspace->shop,
                'gift_card_id' => $id,
                'user_id' => $workspace->user->id,
                'kind' => 'issue',
                'amount_minor' => $data['amount_minor'],
                'idempotency_key' => $data['idempotency_key'],
            ]);

            return response()->json($this->issued(DB::table('gift_cards')->where('id', $id)->firstOrFail()), 201);
        }, 3);
    }

    private function issued(object $card): array
    {
        return [
            'id' => (int) $card->id,
            'last_four' => $card->last_four,
            'balance_minor' => (int) $card->balance_minor,
            'code' => Crypt::decryptString($card->code_encrypted),
        ];
    }
}
