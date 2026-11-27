<!doctype html>
<html lang="en-ZA">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
  <title>Pay {{ $invoice->number }} | {{ config('platform.product_name') }}</title>
  <style>
    body { margin:0; min-height:100vh; display:flex; align-items:center; justify-content:center; padding:16px; box-sizing:border-box; font-family:system-ui,sans-serif; background:#f5f4f1; color:#18181b; }
    .card { max-width:420px; width:100%; background:#fff; border:1px solid #e7e5e0; border-radius:18px; padding:28px; text-align:center; }
    button { margin-top:16px; width:100%; padding:13px; border:0; border-radius:10px; background:#18181b; color:#fff; font:700 15px system-ui,sans-serif; cursor:pointer; }
    p { color:#6b6b72; line-height:1.6; margin:6px 0 0; }
  </style>
</head>
<body>
  <form class="card" method="post" action="{{ $form['url'] }}" id="pf">
    @foreach ($form['fields'] as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
    <div><img src="/assets/logo.png" alt="{{ config('platform.product_name') }}" style="height:38px;width:auto;display:inline-block"></div>
    <h1 style="font-size:22px;margin:10px 0 0">R {{ number_format($invoice->total_cents / 100, 2, '.', ' ') }}</h1>
    <p>Invoice {{ $invoice->number }} · {{ $invoice->tenant->name }}</p>
    <p>Taking you to PayFast to pay securely…</p>
    <button type="submit">Continue to PayFast</button>
  </form>
  <script>setTimeout(function () { document.getElementById('pf').submit(); }, 600);</script>
</body>
</html>
