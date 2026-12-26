<?php

namespace App\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TaxCategoriesController
{
    public function index(Workspace $workspace)
    {
        $workspace->authorizeRead(array_unique([...Workspace::SALES, ...Workspace::STOCK]));

        return $workspace->records('tax_categories')
            ->where('active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'rate_bps', 'pricing_mode', 'active']);
    }

    public function store(Request $request, Workspace $workspace)
    {
        $workspace->authorize(['administrator']);
        $data = $request->validate([
            'name' => [
                'required', 'string', 'max:120',
                Rule::unique('tax_categories', 'name')->where('shop_id', $workspace->shop),
            ],
            'rate_bps' => 'required|integer|between:0,10000',
            'pricing_mode' => ['required', Rule::in(['inclusive', 'exclusive'])],
            'active' => 'sometimes|boolean',
        ]);
        $id = $workspace->records('tax_categories')->insertGetId($data + ['shop_id' => $workspace->shop]);
        $request->attributes->set('audit_subject_id', $id);
        $request->attributes->set('audit_details', [
            'name' => $data['name'],
            'rate_bps' => (int) $data['rate_bps'],
            'pricing_mode' => $data['pricing_mode'],
        ]);

        return response()->json($workspace->records('tax_categories')->where('id', $id)->firstOrFail(), 201);
    }
}
