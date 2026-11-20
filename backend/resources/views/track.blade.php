<!doctype html>
<html lang="en-ZA">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
  <title>Your sale — {{ $deal->property_title }} | {{ $s->company_name }}</title>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;800&display=swap" rel="stylesheet">
  <style>
    :root { --brand: {{ $bp['primary'] }}; --ink:#1c1a19; --muted:#6b6660; --line:#e8e3e0; --ok:#2f7d5a; }
    * { box-sizing:border-box; }
    body { margin:0; font-family:'Plus Jakarta Sans',sans-serif; color:var(--ink); background:#f4efeb; padding:20px 16px; }
    .card { max-width:560px; margin:0 auto 14px; background:#fff; border-radius:18px; padding:22px; border:1px solid var(--line); }
    img.logo { height:36px; max-width:70%; object-fit:contain; display:block; margin-bottom:14px; }
    h1 { font-size:21px; margin:0 0 4px; } .muted { color:var(--muted); font-size:14px; line-height:1.5; }
    ol { list-style:none; padding:0; margin:14px 0 0; }
    li { position:relative; padding:0 0 18px 34px; }
    li::before { content:''; position:absolute; left:6px; top:4px; width:14px; height:14px; border-radius:50%; border:2px solid var(--line); background:#fff; }
    li::after { content:''; position:absolute; left:13px; top:22px; bottom:2px; width:2px; background:var(--line); }
    li:last-child::after { display:none; }
    li.done::before { background:var(--ok); border-color:var(--ok); } li.done::after { background:var(--ok); }
    li.current::before { background:var(--brand); border-color:var(--brand); box-shadow:0 0 0 4px color-mix(in srgb, var(--brand) 20%, transparent); }
    li .name { font-weight:700; } li.next .name { color:var(--muted); font-weight:600; } li .when { color:var(--muted); font-size:13px; }
    .pill { display:inline-block; padding:4px 10px; border-radius:999px; font-size:12px; font-weight:700; background:color-mix(in srgb, var(--brand) 12%, #fff); color:var(--brand); }
    a.btn { display:inline-block; margin:8px 8px 0 0; padding:10px 16px; border-radius:10px; background:var(--brand); color:#fff; text-decoration:none; font-weight:700; font-size:14px; }
    a.btn.alt { background:#fff; color:var(--ink); border:1px solid var(--line); }
  </style>
</head>
<body>
  <div class="card">
    <img class="logo" src="{{ url('/branding/logo') }}" alt="{{ $s->company_name }}">
    <span class="pill">{{ $lost ? 'This sale did not go ahead' : ($registered ? 'Registered — congratulations!' : 'In progress') }}</span>
    <h1 style="margin-top:10px">{{ $deal->property_title }}</h1>
    <div class="muted">
      @if ($deal->registration_date) Registered on {{ \Illuminate\Support\Carbon::parse($deal->registration_date)->format('j F Y') }}.
      @elseif ($deal->expected_close_date) Expected registration: around {{ \Illuminate\Support\Carbon::parse($deal->expected_close_date)->format('j F Y') }}.
      @endif
      Updated {{ $deal->updated_at->diffForHumans() }}.
    </div>
    @unless ($lost)
    <ol>
      @foreach ($stages as $st)
        <li class="{{ $st['state'] }}"><div class="name">{{ $st['name'] }}</div>
          <div class="when">{{ $st['state'] === 'current' ? 'Where we are now' : '' }}{{ $st['done_on'] ? ($st['state'] === 'current' ? ' · since ' : 'Done ').\Illuminate\Support\Carbon::parse($st['done_on'])->format('j M Y') : '' }}</div></li>
      @endforeach
    </ol>
    @endunless
  </div>
  @if ($agent)
  <div class="card">
    <div class="muted">Questions? Your agent</div>
    <div style="font-weight:800;font-size:17px;margin-top:2px">{{ $agent->user?->name }}</div>
    @if ($agent->user?->phone)<a class="btn" href="tel:{{ preg_replace('/[^0-9+]/', '', $agent->user->phone) }}">Call</a><a class="btn alt" href="https://wa.me/{{ preg_replace('/\D/', '', preg_replace('/^0/', '27', $agent->user->phone)) }}">WhatsApp</a>@endif
    @if ($agent->user?->email)<a class="btn alt" href="mailto:{{ $agent->user->email }}">Email</a>@endif
  </div>
  @endif
  <p class="muted" style="text-align:center">{{ $s->company_name }} · This page is private to you — please don’t share the link.</p>
</body>
</html>
