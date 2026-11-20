<!doctype html>
<html lang="en-ZA">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
  <title>Welcome — {{ $listing->title }} | {{ $s->company_name }}</title>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;800&display=swap" rel="stylesheet">
  <style>
    :root { --brand: {{ $bp['primary'] }}; --ink:#1c1a19; --muted:#6b6660; --line:#e8e3e0; }
    * { box-sizing:border-box; }
    body { margin:0; min-height:100vh; font-family:'Plus Jakarta Sans',sans-serif; color:var(--ink); background:#f4efeb; padding:20px 16px; }
    .card { max-width:460px; margin:0 auto; background:#fff; border-radius:18px; padding:24px; border:1px solid var(--line); }
    img.logo { height:38px; max-width:70%; object-fit:contain; display:block; margin-bottom:16px; }
    h1 { font-size:22px; margin:0 0 4px; } p { color:var(--muted); line-height:1.55; margin:0 0 16px; }
    label { display:block; font-weight:700; font-size:13px; margin:12px 0 6px; }
    input, select { width:100%; padding:12px; border:1px solid var(--line); border-radius:10px; font:inherit; font-size:16px; }
    .check { display:flex; gap:10px; align-items:flex-start; font-weight:500; font-size:13.5px; color:var(--muted); }
    .check input { width:auto; margin-top:3px; }
    button { width:100%; margin-top:18px; padding:14px; border:0; border-radius:12px; background:var(--brand); color:#fff; font:700 16px inherit; font-family:inherit; cursor:pointer; }
    .err { color:#b42318; font-size:13px; margin-top:6px; } .ok { text-align:center; } .ok h1 { margin-top:8px; }
  </style>
</head>
<body>
  <div class="card">
    <img class="logo" src="{{ url('/branding/logo') }}" alt="{{ $s->company_name }}">
    @if ($done)
      <div class="ok"><h1>Thank you!</h1><p>You’re signed in. Enjoy the viewing — your agent will be in touch.</p></div>
    @else
      <h1>Welcome to the show day</h1>
      <p>{{ $listing->title }}{{ $listing->suburb ? ', '.$listing->suburb : '' }}. Please sign in — it takes 20 seconds.</p>
      <form method="post">
        @csrf
        <input type="hidden" name="t" value="{{ $started }}">
        <input type="text" name="website" tabindex="-1" autocomplete="off" style="position:absolute;left:-9999px" aria-hidden="true">
        <label for="name">Full name</label><input id="name" name="name" required autocomplete="name" value="{{ old('name') }}">
        @error('name')<div class="err">{{ $message }}</div>@enderror
        <label for="phone">Mobile</label><input id="phone" name="phone" type="tel" autocomplete="tel" value="{{ old('phone') }}">
        @error('phone')<div class="err">{{ $message }}</div>@enderror
        <label for="email">Email</label><input id="email" name="email" type="email" autocomplete="email" value="{{ old('email') }}">
        <label for="position">Where are you in your search?</label>
        <select id="position" name="position"><option value="">Choose…</option><option>Just looking</option><option>Ready to buy</option><option>Need to sell first</option><option>Pre-approved for a bond</option><option>Cash buyer</option></select>
        <label class="check"><input type="checkbox" name="consent" value="1"> <span>{{ $s->company_name }} may send me similar properties and news. I can opt out at any time (POPIA).</span></label>
        <button type="submit">Sign in</button>
      </form>
    @endif
  </div>
</body>
</html>
