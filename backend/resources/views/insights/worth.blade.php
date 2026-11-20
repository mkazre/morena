@php
  $r = $card?->resolved();
  $who = $r['first_name'] ?? null;
@endphp
<!doctype html>
<html lang="en-ZA">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title>What’s my home worth? | {{ $s->company_name }}</title>
  <meta name="description" content="Get an instant estimate of your home’s value from recent sales in your area, then a free personal valuation from {{ $s->company_name }}.">
  <meta property="og:title" content="What’s my home worth?">
  <meta property="og:description" content="Instant estimate from recent sales near you — free, no obligation.">
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <style>
    :root { --brand:{{ $bp['primary'] }}; --ink:#1c1a19; --muted:#6b6660; --line:#ece5e0; --soft:#f8f4f1; }
    * { box-sizing:border-box; } body { margin:0; font-family:'Plus Jakarta Sans',sans-serif; color:var(--ink); background:linear-gradient(160deg,#1c1a19,{{ $bp['dark'] }} 50%,{{ $bp['primary'] }}); min-height:100vh; padding:24px 16px; }
    .box { max-width:520px; margin:0 auto; background:#fff; border-radius:22px; padding:26px; box-shadow:0 30px 60px rgba(0,0,0,.25); }
    img.logo { height:34px; } h1 { font-size:26px; margin:16px 0 6px; letter-spacing:-.02em; } .lede { color:var(--muted); font-size:14px; margin:0 0 18px; line-height:1.55; }
    label { display:block; font-size:12px; font-weight:700; color:var(--muted); margin:12px 0 5px; }
    input, select { width:100%; padding:12px 13px; border:1px solid var(--line); border-radius:12px; font:inherit; font-size:15px; background:#fff; }
    input:focus, select:focus { outline:2px solid color-mix(in srgb, {{ $bp['primary'] }} 25%, transparent); border-color:var(--brand); }
    .two { display:grid; grid-template-columns:1fr 1fr; gap:10px; }
    .chips { display:flex; flex-wrap:wrap; gap:8px; } .chips label { margin:0; padding:9px 13px; border-radius:999px; border:1px solid var(--line); font-size:13px; color:var(--ink); cursor:pointer; font-weight:600; }
    .chips input { display:none; } .chips input:checked + span { color:#fff; } .chips label:has(input:checked) { background:var(--brand); border-color:var(--brand); color:#fff; }
    button { width:100%; margin-top:18px; padding:14px; border:0; border-radius:14px; background:var(--brand); color:#fff; font:inherit; font-weight:800; font-size:16px; cursor:pointer; }
    button:disabled { opacity:.6; } .err { color:#b42318; font-size:13px; margin-top:10px; min-height:18px; }
    .step { display:none; } .step.on { display:block; animation:in .35s ease; } @keyframes in { from { opacity:0; transform:translateY(8px); } }
    .result { text-align:center; } .range { font-size:clamp(28px,7vw,38px); font-weight:800; color:var(--brand); letter-spacing:-.02em; margin:10px 0 4px; }
    .muted { color:var(--muted); font-size:13px; line-height:1.55; } .hp { position:absolute; left:-9999px; }
    .check { display:flex; gap:8px; align-items:flex-start; font-size:12.5px; color:var(--muted); font-weight:500; margin-top:12px; } .check input { width:auto; margin-top:2px; }
  </style>
</head>
<body>
  <div class="box">
    <img class="logo" src="{{ url('/branding/logo') }}" alt="{{ $s->company_name }}">
    <form id="f" novalidate>
      <div class="step on" data-step="1">
        <h1>What’s my home worth?</h1>
        <p class="lede">An instant estimate from recent sales near you{{ $who ? ', then a free personal valuation from '.$who : '' }}. Takes 30 seconds.</p>
        <label for="address">Street address</label><input id="address" name="address" placeholder="e.g. 12 Oak Street" autocomplete="street-address" required>
        <label for="suburb">Suburb</label><input id="suburb" name="suburb" placeholder="e.g. Garsfontein" required>
        <label for="type">Type of home</label>
        <select id="type" name="property_type">@foreach ($types as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach</select>
        <div class="two"><div><label for="beds">Bedrooms</label><input id="beds" name="beds" type="number" min="0" max="20" inputmode="numeric"></div>
          <div><label for="floor">Floor size (m²) <span style="font-weight:500">optional</span></label><input id="floor" name="floor_m2" type="number" min="10" max="5000" inputmode="numeric"></div></div>
        <button type="button" data-next>Next</button>
      </div>
      <div class="step" data-step="2">
        <h1>Where should we send it?</h1>
        <p class="lede">We’ll show your estimate straight away{{ $who ? ' and '.$who.' will follow up with a full valuation' : '' }}.</p>
        <label for="name">Your name</label><input id="name" name="name" autocomplete="name" required>
        <div class="two"><div><label for="phone">Mobile</label><input id="phone" name="phone" type="tel" autocomplete="tel"></div>
          <div><label for="email">Email</label><input id="email" name="email" type="email" autocomplete="email"></div></div>
        <label>Thinking of selling?</label>
        <div class="chips">
          <label><input type="radio" name="selling" value="now"><span>Now</span></label><label><input type="radio" name="selling" value="3m"><span>In 3 months</span></label>
          <label><input type="radio" name="selling" value="12m"><span>This year</span></label><label><input type="radio" name="selling" value="curious" checked><span>Just curious</span></label>
        </div>
        <label class="check"><input type="checkbox" name="marketing" value="1"> Send me occasional market updates for my area. You can unsubscribe at any time.</label>
        <input class="hp" name="company_url" tabindex="-1" autocomplete="off" aria-hidden="true">
        <input type="hidden" name="t" value="{{ $token }}"><input type="hidden" name="agent" value="{{ $card?->slug }}">
        <button type="submit" id="go">Show my estimate</button>
        <p class="muted" style="margin-top:12px">{{ $s->company_name }} uses your details only to respond to this request (POPIA).</p>
      </div>
      <div class="step result" data-step="3">
        <h1 id="rTitle">Your estimate</h1>
        <div class="range" id="range">—</div>
        <div class="muted" id="rNote"></div>
        <p style="margin-top:18px;font-weight:600" id="rMsg"></p>
        @if ($card)<a href="{{ $card->url() }}" style="display:inline-block;margin-top:8px;color:var(--brand);font-weight:700">View {{ $who }}’s digital card</a>@endif
      </div>
      <div class="err" id="err" role="alert"></div>
    </form>
  </div>
<script>
  (function () {
    var f = document.getElementById('f'), err = document.getElementById('err');
    var show = function (n) { f.querySelectorAll('.step').forEach(function (s) { s.classList.toggle('on', s.dataset.step === String(n)); }); err.textContent = ''; };
    f.querySelector('[data-next]').onclick = function () {
      if (!f.address.value.trim() || !f.suburb.value.trim()) { err.textContent = 'Please fill in the address and suburb.'; return; }
      show(2);
    };
    var fmt = function (n) { return 'R' + (n / 1e6).toFixed(2) + 'm'; };
    f.onsubmit = function (e) {
      e.preventDefault();
      if (!f.name.value.trim() || (!f.phone.value.trim() && !f.email.value.trim())) { err.textContent = 'Please add your name and a phone number or email.'; return; }
      var b = document.getElementById('go'); b.disabled = true; b.textContent = 'Working it out…';
      var data = new FormData(f);
      fetch(location.pathname, { method: 'POST', headers: { Accept: 'application/json' }, body: data })
        .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
        .then(function (res) {
          b.disabled = false; b.textContent = 'Show my estimate';
          if (!res.ok) { var e1 = res.j.errors ? Object.values(res.j.errors)[0][0] : (res.j.message || 'Please try again.'); err.textContent = e1; return; }
          var est = res.j.estimate;
          document.getElementById('range').textContent = est ? fmt(est.low) + ' – ' + fmt(est.high) : 'We’ll be in touch';
          document.getElementById('rNote').textContent = est ? 'Based on ' + est.comparables + ' comparable sales · ' + est.confidence.toLowerCase() + ' confidence. An automated estimate, not a formal valuation.' : 'There aren’t enough recorded sales nearby for an instant range — an agent will do a personal valuation.';
          document.getElementById('rMsg').textContent = res.j.message;
          show(3);
        })
        .catch(function () { b.disabled = false; b.textContent = 'Show my estimate'; err.textContent = 'Network problem — please try again.'; });
    };
  })();
</script>
</body>
</html>
