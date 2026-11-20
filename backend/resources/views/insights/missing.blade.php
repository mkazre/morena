<!doctype html>
<html lang="en-ZA">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
  <title>Report not available | {{ $s->company_name }}</title>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;800&display=swap" rel="stylesheet">
  <style>
    body { margin:0; min-height:100vh; display:flex; align-items:center; justify-content:center; padding:16px; font-family:'Plus Jakarta Sans',sans-serif; background:#f4efeb; color:#1c1a19; }
    .card { max-width:440px; background:#fff; border-radius:18px; padding:32px; text-align:center; border:1px solid #ece5e0; }
    img { height:40px; margin-bottom:18px; } h1 { font-size:22px; margin:0 0 8px; } p { color:#6b6660; line-height:1.6; }
  </style>
</head>
<body>
  <div class="card">
    <img src="{{ url('/branding/logo') }}" alt="{{ $s->company_name }}">
    <h1>This report isn’t available</h1>
    <p>The link may have been mistyped or the report removed. Please ask your agent at {{ $s->company_name }} to send it again.</p>
    @if ($s->company_website)<p><a href="{{ $s->company_website }}" style="color:{{ $bp['primary'] }};font-weight:700">Visit {{ $s->company_name }}</a></p>@endif
  </div>
</body>
</html>
