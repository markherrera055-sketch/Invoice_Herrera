{{--
    Quotation line editor. Posts lines[n][kind|product|description|quantity|price].
    Props: $products (collection), $prefill (bool: add service fee + labor rows), $rows (optional existing lines)
--}}
@php $uid = 'le' . \Illuminate\Support\Str::random(6); @endphp
<div class="lines" id="{{ $uid }}">
    <div class="line muted" style="font-size:12px;font-weight:600">
        <span>Type</span><span class="desc">Item / description</span><span>Qty</span><span>Unit price</span><span></span>
    </div>
    @if (! empty($rows))
        @foreach ($rows as $i => $row)
            @include('ops::partials.line_row', [
                'i' => $i,
                'kind' => ($row['product_key'] ?? '') === config('pcfix.defaults.labor_product_key') ? 'labor' : ((string) ($row['type_id'] ?? '1') === '2' ? 'fee' : 'part'),
                'desc' => $row['notes'] ?? '',
                'qty' => $row['quantity'] ?? 1,
                'price' => $row['cost'] ?? '',
                'productKey' => $row['product_key'] ?? null,
            ])
        @endforeach
    @elseif ($prefill ?? true)
        @include('ops::partials.line_row', ['i' => 0, 'kind' => 'fee', 'desc' => 'Service / diagnostic fee', 'qty' => 1, 'price' => config('pcfix.defaults.service_fee')])
        @include('ops::partials.line_row', ['i' => 1, 'kind' => 'labor', 'desc' => 'Labor (hours)', 'qty' => 1, 'price' => config('pcfix.defaults.labor_rate')])
    @else
        @include('ops::partials.line_row', ['i' => 0, 'kind' => 'part', 'desc' => '', 'qty' => 1, 'price' => ''])
    @endif
</div>
<button type="button" class="btn btn-sm" onclick="pcfixAddLine('{{ $uid }}')">+ Add line</button>
<small class="muted">Item prices default to the Invoice Ninja product price when left blank.</small>

<template id="{{ $uid }}-tpl">
    @include('ops::partials.line_row', ['i' => '__I__', 'kind' => 'part', 'desc' => '', 'qty' => 1, 'price' => ''])
</template>

@once
@push('scripts')
<script>
function pcfixAddLine(id) {
  var wrap = document.getElementById(id);
  var html = document.getElementById(id + '-tpl').innerHTML.replace(/__I__/g, 'n' + Date.now());
  wrap.insertAdjacentHTML('beforeend', html);
}
function pcfixKind(sel) {
  var row = sel.closest('.line');
  row.querySelector('.p-part').style.display = sel.value === 'part' ? '' : 'none';
  row.querySelector('.p-desc').style.display = sel.value === 'part' ? 'none' : '';
}
</script>
@endpush
@endonce

