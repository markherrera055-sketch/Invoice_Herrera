<?php

namespace App\Http\Controllers\Ops;

use App\Http\Controllers\Ops\Concerns\ParsesQuoteLines;
use App\Models\Product;
use App\Models\Ops\QuoteTemplate;
use App\Services\Ops\AuditLogger;
use Illuminate\Http\Request;

/**
 * Standardized quotation templates (TO-BE process 1: "standardized quotation
 * templates in Invoice Ninja"). Each template is a named bundle of line items
 * with notes, terms and validity, so every quotation for the same service is
 * priced and worded the same way.
 */
class QuoteTemplateController extends OpsController
{
    use ParsesQuoteLines;

    public function index()
    {
        return view('ops::templates.index', [
            'templates' => QuoteTemplate::query()->forCompany($this->companyId())->orderByDesc('is_active')->orderBy('category')->orderBy('name')->get(),
        ]);
    }

    public function create()
    {
        return view('ops::templates.form', ['template' => new QuoteTemplate(['is_active' => true, 'valid_days' => 15]), 'products' => $this->products()]);
    }

    public function store(Request $request)
    {
        $template = new QuoteTemplate();
        $template->company_id = $this->companyId();
        $template->user_id = $this->user()->id;
        $this->fill($request, $template);

        AuditLogger::log($this->companyId(), 'quote_template.created', $template, ['name' => $template->name, 'total' => $template->total()], $this->user()->id);

        return redirect()->route('ops.templates.index')->with('ops_success', "Template \"{$template->name}\" saved.");
    }

    public function edit(string $id)
    {
        return view('ops::templates.form', ['template' => QuoteTemplate::forCompanyOrFail($this->companyId(), $id), 'products' => $this->products()]);
    }

    public function update(Request $request, string $id)
    {
        $template = QuoteTemplate::forCompanyOrFail($this->companyId(), $id);
        $before = $template->total();
        $this->fill($request, $template);

        AuditLogger::log($this->companyId(), 'quote_template.updated', $template, ['name' => $template->name, 'total_from' => $before, 'total_to' => $template->total()], $this->user()->id);

        return redirect()->route('ops.templates.index')->with('ops_success', "Template \"{$template->name}\" updated.");
    }

    private function fill(Request $request, QuoteTemplate $template): void
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'category' => 'nullable|string|max:100',
            'description' => 'nullable|string|max:1000',
            'public_notes' => 'nullable|string|max:2000',
            'terms' => 'nullable|string|max:2000',
            'valid_days' => 'nullable|integer|min:1|max:365',
            'is_active' => 'nullable|boolean',
        ]);

        $lines = collect($this->parseQuoteLines($request, $this->companyId()))->map(fn ($l) => [
            'product_key' => $l['product_key'],
            'notes' => $l['notes'],
            'cost' => (float) $l['cost'],
            'quantity' => (float) $l['quantity'],
            'type_id' => (string) $l['type_id'],
        ])->values()->all();

        $template->fill([
            'name' => $data['name'],
            'category' => $data['category'] ?? null,
            'description' => $data['description'] ?? null,
            'public_notes' => $data['public_notes'] ?? null,
            'terms' => $data['terms'] ?? null,
            'valid_days' => $data['valid_days'] ?? null,
            'is_active' => $request->boolean('is_active'),
        ]);
        $template->lines = $lines;
        $template->save();
    }

    private function products()
    {
        return Product::query()->where('company_id', $this->companyId())->where('is_deleted', false)->orderBy('product_key')->limit(500)->get();
    }
}
