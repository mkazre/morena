@php $r = fn ($c) => 'R '.number_format($c / 100, 2, '.', ' '); $b = config('platform.billing'); @endphp
<!doctype html>
<html lang="en-ZA">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Tax invoice {{ $invoice->number }}</title>
  <style>
    body { margin:0; padding:24px 16px; font-family:system-ui,sans-serif; color:#18181b; background:#f5f4f1; }
    .doc { max-width:760px; margin:0 auto; background:#fff; border:1px solid #e7e5e0; border-radius:14px; padding:32px; box-sizing:border-box; }
    .row { display:flex; justify-content:space-between; gap:20px; flex-wrap:wrap; }
    h1 { font-size:22px; margin:0; } .muted { color:#6b6b72; font-size:13px; line-height:1.6; }
    table { width:100%; border-collapse:collapse; margin-top:24px; font-size:14px; }
    th { text-align:left; font-size:12px; color:#6b6b72; text-transform:uppercase; letter-spacing:.03em; border-bottom:1px solid #e7e5e0; padding:8px 0; }
    td { padding:10px 0; border-bottom:1px solid #f0efeb; } .num { text-align:right; white-space:nowrap; }
    .paid { display:inline-block; padding:4px 10px; border-radius:999px; font-size:12px; font-weight:700; background:#eaf3ee; color:#2f7d5a; }
    .open { background:#fbf3e3; color:#c07c1e; }
    @media print { body { background:#fff; padding:0; } .doc { border:0; } .noprint { display:none; } }
  </style>
</head>
<body>
<div class="doc">
  <div class="row">
    <div><img src="/assets/logo.png" alt="{{ config('platform.product_name') }}" style="height:42px;width:auto;display:block;margin-bottom:16px"><h1>Tax invoice</h1><div class="muted">{{ $invoice->number }} · {{ $invoice->created_at->format('j F Y') }}</div></div>
    <div class="muted" style="text-align:right"><strong style="color:#18181b">{{ $b['legal_name'] }}</strong><br>{{ $b['address'] }}@if($b['vat_number'])<br>VAT {{ $b['vat_number'] }}@endif<br>{{ $b['email'] }}</div>
  </div>
  <div class="muted" style="margin-top:22px"><strong style="color:#18181b">Billed to</strong><br>{{ $tenant->name }}<br>{{ $tenant->host() }}@if($tenant->vat_number)<br>VAT {{ $tenant->vat_number }}@endif @if($tenant->billing_address)<br>{{ $tenant->billing_address }}@endif</div>
  <table>
    <thead><tr><th>Description</th><th class="num">Amount</th></tr></thead>
    <tbody>
      @foreach ($invoice->lines as $l)<tr><td>{{ $l['label'] }}</td><td class="num">{{ $r($l['cents']) }}</td></tr>@endforeach
      <tr><td class="muted">VAT ({{ $b['vat_rate'] }}%, included)</td><td class="num muted">{{ $r($invoice->vat_cents) }}</td></tr>
      <tr><td><strong>Total (incl. VAT)</strong></td><td class="num"><strong>{{ $r($invoice->total_cents) }}</strong></td></tr>
    </tbody>
  </table>
  <p style="margin-top:20px"><span class="paid {{ $invoice->status === 'paid' ? '' : 'open' }}">{{ $invoice->status === 'paid' ? 'Paid '.$invoice->paid_at?->format('j M Y') : 'Due' }}</span></p>
  <p class="noprint" style="margin-top:20px"><button onclick="window.print()" style="padding:9px 16px;border-radius:8px;border:1px solid #e7e5e0;background:#fff;font-weight:600;cursor:pointer">Print or save as PDF</button></p>
</div>
</body>
</html>
