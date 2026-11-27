<!doctype html>
<html lang="en-ZA">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
  <title>{{ $title }} | {{ config('platform.product_name') }}</title>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;800&display=swap" rel="stylesheet">
  <style>
    :root { --bg:#f5f4f1; --card:#fff; --ink:#18181b; --muted:#6b6b72; --line:#e7e5e0; }
    @media (prefers-color-scheme: dark) { :root { --bg:#121214; --card:#1c1c20; --ink:#f2f2f3; --muted:#a1a1aa; --line:#2c2c31; } .brand img { background:#fff; padding:6px 12px; border-radius:10px; } }
    body { margin:0; min-height:100vh; display:flex; align-items:center; justify-content:center; padding:16px; box-sizing:border-box;
      font-family:'Plus Jakarta Sans',system-ui,sans-serif; background:var(--bg); color:var(--ink); }
    .card { max-width:440px; width:100%; background:var(--card); border:1px solid var(--line); border-radius:18px; padding:32px; text-align:center; }
    .brand { font-weight:800; letter-spacing:-.01em; color:var(--muted); font-size:14px; margin-bottom:18px; }
    h1 { font-size:22px; margin:0 0 8px; } p { color:var(--muted); line-height:1.6; margin:0; overflow-wrap:anywhere; }
  </style>
</head>
<body>
  <div class="card">
    <div class="brand"><img src="/assets/logo.png" alt="{{ config('platform.product_name') }}" style="height:40px;width:auto;display:inline-block"></div>
    <h1>{{ $title }}</h1>
    <p>{{ $message }}</p>
    @if (! empty($actionUrl))<p style="margin-top:18px"><a href="{{ $actionUrl }}" style="display:inline-block;padding:12px 20px;border-radius:10px;background:var(--ink);color:var(--card);font-weight:700;text-decoration:none">{{ $actionText ?? 'Continue' }}</a></p>@endif
  </div>
</body>
</html>
