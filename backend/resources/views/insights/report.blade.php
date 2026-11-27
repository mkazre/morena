@php
  $money = fn ($n) => $n === null ? '—' : 'R '.number_format((float) $n, 0, '.', ' ');
  $short = fn ($n) => $n === null ? '—' : ($n >= 1e6 ? 'R'.number_format($n / 1e6, 2).'m' : 'R'.number_format($n / 1e3, 0).'k');
  $pct = fn ($n) => $n === null ? '—' : (($n > 0 ? '+' : '').number_format((float) $n, 1).'%');
  $date = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('j M Y') : '—';
  $types = \App\Models\Listing::PROPERTY_TYPES;
  $typeLabel = [
    'property' => 'Property report', 'valuation' => 'Valuation report', 'area' => 'Area & street report',
    'scheme' => 'Estate & sectional scheme report', 'market' => 'Market insights',
  ][$r->type] ?? 'Property insights';
  $st = $x['stats'] ?? [];
  $v = $x['valuation'] ?? null;
  $subj = $x['subject'] ?? [];
  $agent = $x['agent'] ?? [];
  $intl = function (?string $p) { $d = preg_replace('/\D/', '', (string) $p); if ($d === '') return null; return str_starts_with($d, '0') ? '27'.substr($d, 1) : $d; };

  // Trend chart (quarterly medians) as an inline SVG.
  $trend = collect($st['trend'] ?? [])->filter(fn ($t) => $t['median'])->values();
  $chart = null;
  if ($trend->count() >= 2) {
    $W = 640; $H = 200; $pad = 36;
    $max = $trend->max('median'); $min = $trend->min('median');
    $span = max($max - $min, $max * 0.1);
    $lo = $min - $span * 0.15; $hi = $max + $span * 0.15;
    $xs = fn ($i) => $pad + $i * (($W - $pad * 2) / max($trend->count() - 1, 1));
    $ys = fn ($val) => $H - $pad + 10 - (($val - $lo) / ($hi - $lo)) * ($H - $pad * 1.5);
    $pts = $trend->map(fn ($t, $i) => round($xs($i), 1).','.round($ys($t['median']), 1))->implode(' ');
    $area = $pts.' '.round($xs($trend->count() - 1), 1).','.($H - $pad + 10).' '.$pad.','.($H - $pad + 10);
    $chart = compact('W', 'H', 'pts', 'area', 'xs', 'ys', 'pad');
  }
  $comps = collect($v['comparables'] ?? []);
  $sales = collect($st['recent_sales'] ?? []);
  $mapPoints = ($comps->count() ? $comps : $sales)->filter(fn ($s) => ! empty($s['lat']))->map(fn ($s) => [
      'lng' => (float) $s['lng'], 'lat' => (float) $s['lat'], 'price' => $s['adjusted'] ?? $s['price'], 'label' => $s['property'] ?? '', 'date' => $s['date'] ?? null])->values();
  $subjectPt = ! empty($subj['lat']) ? ['lat' => (float) $subj['lat'], 'lng' => (float) $subj['lng']] : null;
  $geometry = $x['geometry'] ?? null;
  $hasMap = $subjectPt || $mapPoints->count() || $geometry;
  $logo = url('/branding/logo');
@endphp
<!doctype html>
<html lang="en-ZA">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{{ $r->title }} — {{ $typeLabel }} | {{ $s->company_name }}</title>
  <meta name="robots" content="noindex">
  <meta property="og:title" content="{{ $r->title }} — {{ $typeLabel }}">
  <meta property="og:description" content="{{ \Illuminate\Support\Str::limit($x['summary'] ?? '', 180) }}">
  <meta property="og:image" content="{{ $agent['photo_url'] ?? $logo }}">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  @if ($hasMap)
  <link rel="stylesheet" href="https://unpkg.com/maplibre-gl@4.7.1/dist/maplibre-gl.css">
  <script src="https://unpkg.com/maplibre-gl@4.7.1/dist/maplibre-gl.js" defer></script>
  @endif
  <style>
    :root { --brand:{{ $bp['primary'] }}; --brand-d:{{ $bp['dark'] }}; --ink:#1c1a19; --muted:#6b6660; --line:#ece5e0; --soft:#f8f4f1; --bg:#f4efeb; --ok:#2f7d5a; --warn:#c07c1e; --bad:#b42318; }
    * { box-sizing: border-box; }
    body { margin:0; font-family:'Plus Jakarta Sans',system-ui,sans-serif; background:var(--bg); color:var(--ink); -webkit-font-smoothing:antialiased; }
    a { color:var(--brand); }
    .wrap { max-width:1040px; margin:0 auto; padding:0 16px; }
    .hero { background:linear-gradient(135deg,var(--ink) 0%,{{ $bp['dark'] }} 55%,var(--brand) 100%); color:#fff; padding:28px 0 84px; position:relative; overflow:hidden; }
    .hero::after { content:''; position:absolute; right:-120px; top:-120px; width:420px; height:420px; border-radius:50%; background:radial-gradient(circle,rgba(255,255,255,.10),transparent 70%); }
    .hero .top { display:flex; justify-content:space-between; align-items:center; gap:12px; }
    .hero img.logo { height:30px; background:#fff; padding:8px 14px; border-radius:12px; box-shadow:0 6px 18px rgba(0,0,0,.2); } /* its own white tile on the dark header */
    .pill { display:inline-flex; gap:6px; align-items:center; padding:6px 12px; border-radius:999px; background:rgba(255,255,255,.12); font-size:12px; font-weight:600; letter-spacing:.02em; }
    .hero h1 { font-size:clamp(26px,4.4vw,40px); line-height:1.12; margin:26px 0 8px; letter-spacing:-.02em; }
    .hero .sub { opacity:.78; font-size:14px; }
    .lift { margin-top:-58px; position:relative; z-index:2; }
    .card { background:#fff; border:1px solid var(--line); border-radius:18px; padding:22px; box-shadow:0 10px 30px rgba(28,26,25,.06); }
    .grid { display:grid; gap:16px; }
    .g2 { grid-template-columns:repeat(2,minmax(0,1fr)); } .g3 { grid-template-columns:repeat(3,minmax(0,1fr)); } .g4 { grid-template-columns:repeat(4,minmax(0,1fr)); }
    @media (max-width:820px) { .g3,.g4 { grid-template-columns:repeat(2,minmax(0,1fr)); } .g2 { grid-template-columns:1fr; } }
    h2 { font-size:18px; margin:0 0 4px; letter-spacing:-.01em; } .lede { color:var(--muted); font-size:13px; margin:0 0 16px; }
    .section { margin-top:18px; }
    .kpi .l { font-size:12px; color:var(--muted); font-weight:600; } .kpi .v { font-size:22px; font-weight:800; margin-top:4px; letter-spacing:-.01em; } .kpi .s { font-size:12px; color:var(--muted); margin-top:2px; }
    .up { color:var(--ok); } .down { color:var(--bad); }
    .value { display:grid; grid-template-columns:1.2fr 1fr; gap:22px; align-items:center; }
    @media (max-width:820px) { .value { grid-template-columns:1fr; } }
    .value .big { font-size:clamp(34px,6vw,48px); font-weight:800; letter-spacing:-.03em; color:var(--brand); line-height:1; }
    .band { position:relative; height:12px; border-radius:999px; background:linear-gradient(90deg,#f3d9de,var(--brand),#f3d9de); margin:18px 0 8px; }
    .band i { position:absolute; top:-5px; width:22px; height:22px; border-radius:50%; background:#fff; border:4px solid var(--brand); left:calc(50% - 11px); box-shadow:0 2px 8px rgba(0,0,0,.2); }
    .band-l { display:flex; justify-content:space-between; font-size:12.5px; color:var(--muted); font-weight:600; }
    .conf { display:inline-flex; gap:8px; align-items:center; padding:6px 12px; border-radius:999px; font-size:12px; font-weight:700; }
    .summary { font-size:15.5px; line-height:1.65; margin:0; }
    .note { margin-top:14px; padding:14px 16px; border-left:4px solid var(--brand); background:var(--soft); border-radius:10px; font-size:14px; line-height:1.6; white-space:pre-line; }
    #map { height:380px; border-radius:14px; overflow:hidden; border:1px solid var(--line); }
    table { width:100%; border-collapse:collapse; font-size:13.5px; } th { text-align:left; font-size:11.5px; text-transform:uppercase; letter-spacing:.05em; color:var(--muted); font-weight:700; padding:8px 8px; border-bottom:1px solid var(--line); }
    td { padding:10px 8px; border-bottom:1px solid #f3eeea; } td.n, th.n { text-align:right; white-space:nowrap; }
    .tbl { overflow-x:auto; }
    @media (max-width:600px) { .hs { display:none; } td, th { padding:9px 5px; font-size:12.5px; } }
    .bars .row { display:grid; grid-template-columns:110px 1fr 46px; gap:10px; align-items:center; font-size:13px; margin:7px 0; }
    .bars .track { height:10px; border-radius:6px; background:#f1ebe7; overflow:hidden; } .bars .fill { height:100%; border-radius:6px; background:var(--brand); }
    .chips { display:flex; flex-wrap:wrap; gap:8px; } .chip { padding:6px 11px; border-radius:999px; background:var(--soft); border:1px solid var(--line); font-size:12.5px; font-weight:600; }
    .agent { display:flex; gap:14px; align-items:center; }
    .agent .ph { width:64px; height:64px; border-radius:50%; background:var(--brand) center/cover no-repeat; color:#fff; display:flex; align-items:center; justify-content:center; font-weight:800; font-size:20px; flex-shrink:0; }
    .btns { display:flex; gap:10px; flex-wrap:wrap; margin-top:14px; }
    .btn { display:inline-flex; gap:8px; align-items:center; padding:11px 16px; border-radius:12px; font-weight:700; font-size:14px; text-decoration:none; border:1px solid var(--line); background:#fff; color:var(--ink); cursor:pointer; font-family:inherit; }
    .btn.p { background:var(--brand); color:#fff; border-color:var(--brand); } .btn.w { background:#25d366; color:#fff; border-color:#25d366; }
    .muted { color:var(--muted); } .small { font-size:12.5px; }
    .src { font-size:12px; color:var(--muted); line-height:1.6; }
    .score { width:74px; height:74px; border-radius:50%; display:flex; align-items:center; justify-content:center; font-weight:800; font-size:22px; flex-shrink:0;
      background:conic-gradient(var(--brand) calc(var(--v)*1%), #f1ebe7 0); position:relative; }
    .score::after { content:''; position:absolute; inset:8px; border-radius:50%; background:#fff; } .score span { position:relative; z-index:1; }
    footer { padding:28px 0 40px; text-align:center; font-size:12px; color:var(--muted); }
    @media print {
      body { background:#fff; } .hero { padding-bottom:30px; -webkit-print-color-adjust:exact; print-color-adjust:exact; } .lift { margin-top:16px; }
      .card { box-shadow:none; break-inside:avoid; } .noprint { display:none !important; } #map { height:300px; }
    }
  </style>
</head>
<body>
<header class="hero">
  <div class="wrap">
    <div class="top">
      <img class="logo" src="{{ $logo }}" alt="{{ $s->company_name }}">
      <span class="pill">{{ $typeLabel }}</span>
    </div>
    <h1>{{ $r->title }}</h1>
    <div class="sub">
      @if (! empty($subj['suburb'])){{ $subj['suburb'] }}@if (! empty($subj['town'])), {{ $subj['town'] }}@endif · @endif
      Prepared {{ $date($x['generated_at'] ?? $r->created_at) }}@if (! empty($agent['name'])) by {{ $agent['name'] }}@endif
    </div>
  </div>
</header>

<main class="wrap lift">
  {{-- Summary + valuation --}}
  @if ($v && ! empty($v['estimate']))
  <section class="card">
    <div class="value">
      <div>
        <div class="muted small" style="font-weight:700;letter-spacing:.05em;text-transform:uppercase">Estimated value</div>
        <div class="big" style="margin-top:8px">{{ $money($v['estimate']) }}</div>
        <div class="band"><i></i></div>
        <div class="band-l"><span>{{ $short($v['low']) }}</span><span>Likely range</span><span>{{ $short($v['high']) }}</span></div>
      </div>
      <div>
        @php $c = $v['confidence']; $cc = $c >= 75 ? ['#eaf3ee', '#2f7d5a'] : ($c >= 50 ? ['#fbf3e3', '#c07c1e'] : ['#f5e9e9', '#b42318']); @endphp
        <div style="display:flex;gap:14px;align-items:center">
          <div class="score" style="--v:{{ $c }}"><span>{{ $c }}</span></div>
          <div><div class="conf" style="background:{{ $cc[0] }};color:{{ $cc[1] }}">{{ $v['confidence_label'] }} confidence</div>
            <div class="small muted" style="margin-top:6px">Based on {{ count($v['comparables']) }} comparable sales{{ $v['municipal_value'] ? ' and the municipal valuation' : '' }}. Area growth about {{ $v['annual_growth_percent'] }}% a year.</div></div>
        </div>
        @if (! empty($x['loom_valuation']['value']))<div class="small" style="margin-top:10px">LOOM Property Insights estimate: <b>{{ $money($x['loom_valuation']['value']) }}</b>{{ ! empty($x['loom_valuation']['low']) ? ' ('.$short($x['loom_valuation']['low']).' – '.$short($x['loom_valuation']['high']).')' : '' }}</div>@endif
        @if ($v['condition_adjust_percent'])<div class="small" style="margin-top:10px">Adjusted {{ $pct($v['condition_adjust_percent']) }} for condition &amp; finishes (AI photo assessment).</div>@endif
      </div>
    </div>
  </section>
  @endif

  <section class="card {{ $v && ! empty($v['estimate']) ? 'section' : '' }}">
    <h2>In a nutshell</h2>
    <p class="summary">{{ $x['summary'] ?? '' }}</p>
    @if ($r->agent_note)<div class="note"><b>{{ strtok($agent['name'] ?? 'Your agent', ' ') }}’s note:</b> {{ $r->agent_note }}</div>@endif
  </section>

  {{-- Key figures --}}
  @if (! empty($st))
  <section class="grid g4 section">
    <div class="card kpi"><div class="l">Median sale price</div><div class="v">{{ $short($st['median_price'] ?? null) }}</div><div class="s">{{ $st['sales'] ?? 0 }} sales in 3 years</div></div>
    <div class="card kpi"><div class="l">Price trend</div><div class="v {{ ($st['growth_percent'] ?? 0) >= 0 ? 'up' : 'down' }}">{{ $pct($st['growth_percent'] ?? null) }}</div><div class="s">first vs latest quarter</div></div>
    <div class="card kpi"><div class="l">Time to sell</div><div class="v">{{ isset($st['median_days_on_market']) ? (int) $st['median_days_on_market'].' days' : '—' }}</div><div class="s">{{ isset($st['sale_to_list_percent']) ? $st['sale_to_list_percent'].'% of asking' : 'median days on market' }}</div></div>
    <div class="card kpi"><div class="l">{{ isset($st['median_per_m2']) ? 'Price per m²' : 'Owners hold for' }}</div><div class="v">{{ isset($st['median_per_m2']) ? 'R'.number_format($st['median_per_m2'], 0, '.', ' ') : (isset($st['avg_years_owned']) ? $st['avg_years_owned'].' yrs' : '—') }}</div><div class="s">{{ isset($st['gross_yield_percent']) ? 'Rental yield '.$st['gross_yield_percent'].'%' : ($st['active_listings'] ?? 0).' homes for sale now' }}</div></div>
  </section>
  @endif

  {{-- Map --}}
  @if ($hasMap)
  <section class="card section">
    <h2>{{ $comps->count() ? 'Comparable sales' : 'Recent sales' }} on the map</h2>
    <p class="lede">{{ $subjectPt ? 'The property is the dark pin; ' : '' }}circles are sold homes, labelled with their price.</p>
    <div id="map"></div>
  </section>
  @endif

  {{-- Trend + ownership --}}
  @if ($chart || ! empty($st['ownership']))
  <section class="grid g2 section">
    @if ($chart)
    <div class="card">
      <h2>Price trend</h2><p class="lede">Median sale price per quarter.</p>
      <svg viewBox="0 0 {{ $chart['W'] }} {{ $chart['H'] }}" width="100%" role="img" aria-label="Median price trend">
        <defs><linearGradient id="g" x1="0" x2="0" y1="0" y2="1"><stop offset="0" stop-color="{{ $bp['primary'] }}" stop-opacity=".25"/><stop offset="1" stop-color="{{ $bp['primary'] }}" stop-opacity="0"/></linearGradient></defs>
        <polygon points="{{ $chart['area'] }}" fill="url(#g)"/>
        <polyline points="{{ $chart['pts'] }}" fill="none" stroke="{{ $bp['primary'] }}" stroke-width="3" stroke-linejoin="round" stroke-linecap="round"/>
        @foreach ($trend as $i => $t)
          <circle cx="{{ $chart['xs']($i) }}" cy="{{ $chart['ys']($t['median']) }}" r="4" fill="#fff" stroke="{{ $bp['primary'] }}" stroke-width="2"><title>{{ $t['period'] }}: {{ $money($t['median']) }} ({{ $t['count'] }} sales)</title></circle>
          @if ($i === 0 || $i === $trend->count() - 1 || $trend->count() <= 8)
          <text x="{{ $chart['xs']($i) }}" y="{{ $chart['H'] - 4 }}" font-size="11" text-anchor="middle" fill="#6b6660">{{ $t['period'] }}</text>
          @endif
        @endforeach
        <text x="{{ $chart['xs']($trend->count() - 1) }}" y="{{ $chart['ys']($trend->last()['median']) - 12 }}" font-size="12" font-weight="700" text-anchor="end" fill="#1c1a19">{{ $short($trend->last()['median']) }}</text>
      </svg>
    </div>
    @endif
    @if (! empty($st['ownership']) && collect($st['ownership'])->sum('count') > 0)
    @php $own = collect($st['ownership']); $omax = max($own->max('count'), 1); @endphp
    <div class="card">
      <h2>How long owners stay</h2><p class="lede">Years since each home last changed hands{{ isset($st['avg_years_owned']) ? ' — average '.$st['avg_years_owned'].' years' : '' }}.</p>
      <div class="bars">
        @foreach ($own as $o)
          <div class="row"><span>{{ $o['band'] }}</span><div class="track"><div class="fill" style="width:{{ round($o['count'] / $omax * 100) }}%"></div></div><span class="small" style="text-align:right">{{ $o['count'] }}</span></div>
        @endforeach
      </div>
    </div>
    @endif
  </section>
  @endif

  {{-- Comparables / recent sales table --}}
  @if ($comps->count() || $sales->count())
  <section class="card section">
    <h2>{{ $comps->count() ? 'Comparable sales used' : 'Recent sales' }}</h2>
    <p class="lede">{{ $comps->count() ? 'Prices adjusted to today’s market and to this property’s size.' : 'The latest recorded sales.' }}</p>
    <div class="tbl"><table>
      <thead><tr><th>Property</th><th>Sold</th><th class="n hs">Price</th>@if ($comps->count())<th class="n">Adjusted</th><th class="n hs">Distance</th>@endif<th class="n hs">Beds</th><th class="n hs">Size</th></tr></thead>
      <tbody>
      @foreach (($comps->count() ? $comps : $sales)->take(15) as $c)
        <tr><td>{{ $c['property'] }}</td><td>{{ $date($c['date']) }}</td><td class="n hs">{{ $money($c['price']) }}</td>
          @if ($comps->count())<td class="n"><b>{{ $money($c['adjusted']) }}</b></td><td class="n hs">{{ $c['km'] !== null ? $c['km'].' km' : '—' }}</td>@endif
          <td class="n hs">{{ $c['beds'] ?? '—' }}</td><td class="n hs">{{ ! empty($c['floor_m2']) ? $c['floor_m2'].' m²' : (! empty($c['land_m2']) ? $c['land_m2'].' m² erf' : '—') }}</td></tr>
      @endforeach
      </tbody>
    </table></div>
  </section>
  @endif

  {{-- Property history & municipal values --}}
  @if (! empty($x['history']) || ! empty($x['municipal']))
  <section class="grid g2 section">
    <div class="card">
      <h2>Sales history</h2><p class="lede">{{ isset($x['owned_years']) && $x['owned_years'] ? 'Current owner for about '.$x['owned_years'].' years.' : 'Recorded transfers of this property.' }}</p>
      @forelse ($x['history'] ?? [] as $h)
        <div style="display:flex;justify-content:space-between;padding:9px 0;border-bottom:1px solid #f3eeea;font-size:14px"><span>{{ $date($h['date']) }}</span><b>{{ $money($h['price']) }}</b></div>
      @empty <p class="muted small">No transfers on record yet.</p> @endforelse
    </div>
    <div class="card">
      <h2>Municipal valuation</h2><p class="lede">Values on the municipality’s valuation roll (used for rates).</p>
      @forelse ($x['municipal'] ?? [] as $m)
        <div style="display:flex;justify-content:space-between;padding:9px 0;border-bottom:1px solid #f3eeea;font-size:14px"><span>{{ $m['roll'] ?? 'Roll' }} {{ $m['year'] }}{{ $m['category'] ? ' · '.$m['category'] : '' }}</span><b>{{ $money($m['value']) }}</b></div>
      @empty <p class="muted small">Not on an imported valuation roll yet.</p> @endforelse
    </div>
  </section>
  @endif

  {{-- Scheme units --}}
  @if (! empty($x['units']))
  <section class="card section">
    <h2>Units in {{ $subj['title'] ?? 'the scheme' }}</h2><p class="lede">{{ count($x['units']) }} units on record.</p>
    <div class="tbl"><table><thead><tr><th>Unit</th><th class="n">Size</th><th>Last sold</th><th class="n">Price</th><th class="n">Municipal value</th><th class="n">Owned</th></tr></thead><tbody>
      @foreach ($x['units'] as $u)
        <tr><td>{{ $u['unit'] ?? '—' }}</td><td class="n">{{ $u['floor_m2'] ? $u['floor_m2'].' m²' : '—' }}</td><td>{{ $date($u['last_sale']) }}</td><td class="n">{{ $money($u['price']) }}</td><td class="n">{{ $money($u['municipal_value']) }}</td><td class="n">{{ $u['owned_years'] ? $u['owned_years'].' yrs' : '—' }}</td></tr>
      @endforeach
    </tbody></table></div>
  </section>
  @endif

  {{-- Market share --}}
  @if (! empty($x['share']['sales']))
  @php $sh = $x['share']; @endphp
  <section class="card section">
    <h2>Who sells here</h2><p class="lede">Share of the last {{ $sh['months'] }} months’ recorded sales ({{ $sh['sales_total'] }}). Other agencies are anonymised.</p>
    <div class="bars">
      @foreach (collect($sh['sales'])->take(8) as $a)
        <div class="row"><span style="{{ $a['agency'] === 'You' ? 'font-weight:800;color:var(--brand)' : '' }}">{{ $a['agency'] === 'You' ? $s->company_name : $a['agency'] }}</span><div class="track"><div class="fill" style="width:{{ $a['percent'] }}%;{{ $a['agency'] === 'You' ? '' : 'background:#c9b8b0' }}"></div></div><span class="small" style="text-align:right">{{ $a['percent'] }}%</span></div>
      @endforeach
    </div>
  </section>
  @endif

  {{-- Safety, amenities, demographics --}}
  @if (! empty($x['safety']) || (! empty($x['amenities']) && collect($x['amenities']['categories'])->sum('count') > 0))
  <section class="grid g2 section">
    @if (! empty($x['safety']))
    @php $sf = $x['safety']; @endphp
    <div class="card">
      <h2>Safety</h2><p class="lede">Reported crime at {{ $sf['precinct'] }} police station ({{ $sf['latest_year'] }}).</p>
      <div style="display:flex;gap:14px;align-items:center;margin-bottom:10px">
        <div class="kpi"><div class="v {{ ($sf['change_percent'] ?? 0) <= 0 ? 'up' : 'down' }}">{{ $pct($sf['change_percent']) }}</div><div class="s">vs the year before</div></div>
      </div>
      @foreach ($sf['groups'] as $g)
        <div style="display:flex;justify-content:space-between;padding:7px 0;border-bottom:1px solid #f3eeea;font-size:13.5px"><span>{{ $g['group'] }}</span><span><b>{{ number_format($g['count']) }}</b> <span class="{{ ($g['change_percent'] ?? 0) <= 0 ? 'up' : 'down' }} small">{{ $g['change_percent'] !== null ? $pct($g['change_percent']) : '' }}</span></span></div>
      @endforeach
    </div>
    @endif
    @if (! empty($x['amenities']) && collect($x['amenities']['categories'])->sum('count') > 0)
    @php $am = $x['amenities']; @endphp
    <div class="card">
      <div style="display:flex;justify-content:space-between;gap:12px;align-items:flex-start"><div><h2>What’s nearby</h2><p class="lede">Within {{ $am['radius_km'] }} km.</p></div>
        <div class="score" style="--v:{{ $am['score'] }}" title="Convenience score"><span>{{ $am['score'] }}</span></div></div>
      @foreach ($am['categories'] as $cat)
        @if ($cat['count'])
        <div style="display:flex;justify-content:space-between;padding:7px 0;border-bottom:1px solid #f3eeea;font-size:13.5px"><span>{{ $cat['label'] }}</span><span class="muted">{{ $cat['count'] }} · nearest {{ $cat['nearest'][0]['km'] }} km{{ ! empty($cat['nearest'][0]['name']) ? ' ('.\Illuminate\Support\Str::limit($cat['nearest'][0]['name'], 26).')' : '' }}</span></div>
        @endif
      @endforeach
    </div>
    @endif
  </section>
  @endif

  {{-- Affordability --}}
  @if (! empty($x['rates']['monthly_bond']))
  @php $rt = $x['rates']; @endphp
  <section class="card section">
    <h2>What it costs to buy here</h2><p class="lede">At {{ $v && $v['estimate'] ? 'the estimated value' : 'the median price' }}, with a {{ $rt['deposit_percent'] }}% deposit at prime ({{ $rt['prime'] }}%) over 20 years.</p>
    <div class="grid g3">
      <div class="kpi"><div class="l">Bond repayment</div><div class="v">{{ $money($rt['monthly_bond']) }}</div><div class="s">per month</div></div>
      <div class="kpi"><div class="l">Gross income needed</div><div class="v">{{ $money($rt['income_needed']) }}</div><div class="s">per month (30% rule)</div></div>
      <div class="kpi"><div class="l">Transfer duty</div><div class="v">{{ $money($rt['transfer_duty']) }}</div><div class="s">SARS, natural person</div></div>
    </div>
  </section>
  @endif

  {{-- Agent --}}
  @if (! empty($agent['name']))
  <section class="card section">
    <div class="agent">
      <div class="ph" style="{{ ! empty($agent['photo_url']) ? 'background-image:url('.e($agent['photo_url']).');color:transparent' : '' }}">{{ collect(explode(' ', $agent['name']))->map(fn ($w) => mb_substr($w, 0, 1))->take(2)->implode('') }}</div>
      <div><div style="font-weight:800;font-size:17px">{{ $agent['name'] }}</div><div class="muted small">{{ $agent['title'] ?? '' }}{{ ! empty($agent['company']) ? ' · '.$agent['company'] : '' }}</div>
        @if (! empty($agent['ppra']))<div class="muted small">PPRA FFC {{ $agent['ppra'] }}</div>@endif</div>
    </div>
    <div class="btns noprint">
      @if (! empty($agent['phone']))<a class="btn p" href="tel:{{ preg_replace('/[^\d+]/', '', $agent['phone']) }}">Call {{ strtok($agent['name'], ' ') }}</a>
        @if ($wa = $intl($agent['phone']))<a class="btn w" href="https://wa.me/{{ $wa }}?text={{ rawurlencode('Hi '.strtok($agent['name'], ' ').', I’m looking at the '.$typeLabel.' for '.$r->title.'.') }}" target="_blank" rel="noopener">WhatsApp</a>@endif
      @endif
      @if (! empty($agent['email']))<a class="btn" href="mailto:{{ $agent['email'] }}?subject={{ rawurlencode($r->title) }}">Email</a>@endif
      @if (! empty($agent['card_url']))<a class="btn" href="{{ $agent['card_url'] }}">Digital card</a>@endif
      <button class="btn" type="button" onclick="window.print()">Save as PDF</button>
    </div>
  </section>
  @endif

  <section class="section src">
    <b>About this report.</b> Figures come from {{ $s->company_name }}’s own sales and listings, sales shared by participating agencies,
    municipal valuation rolls, SAPS crime statistics (SAPS Annual Crime Records 2005–2026, DataFirst, doi.org/10.25828/5MAW-4H90), Stats SA Census 2022, the Department of Basic Education school list and OpenStreetMap
    @if (collect($x['history'] ?? [])->whereIn('source', ['loom', 'afrigis', 'windeed', 'lightstone', 'searchworks'])->count()), plus Deeds Office records via licensed data partners @endif
    — as at {{ $date($x['generated_at'] ?? $r->created_at) }}. Estimates are automated and indicative, not a formal valuation by a registered valuer; a site visit can change the picture.
    {{ $v['method'] ?? '' }}
  </section>
</main>
<footer>{{ $s->company_name }} · {{ $typeLabel }} · {{ url('/') }}</footer>

@if ($hasMap)
<script>
  window.addEventListener('DOMContentLoaded', function () {
    if (!window.maplibregl) return;
    var subject = @json($subjectPt), pts = @json($mapPoints), geom = @json($geometry);
    var centre = subject ? [subject.lng, subject.lat] : (pts.length ? [pts[0].lng, pts[0].lat] : [28.19, -25.75]);
    var map = new maplibregl.Map({ container: 'map', style: @json($mapStyle), center: centre, zoom: 14, attributionControl: { compact: true }, cooperativeGestures: true });
    map.addControl(new maplibregl.NavigationControl({ showCompass: false }), 'top-right');
    var bounds = new maplibregl.LngLatBounds();
    map.on('load', function () {
      if (geom) {
        map.addSource('area', { type: 'geojson', data: { type: 'Feature', geometry: geom } });
        map.addLayer({ id: 'area-fill', type: 'fill', source: 'area', paint: { 'fill-color': '{{ $bp['primary'] }}', 'fill-opacity': 0.08 } });
        map.addLayer({ id: 'area-line', type: 'line', source: 'area', paint: { 'line-color': '{{ $bp['primary'] }}', 'line-width': 2 } });
      }
      var fmt = function (n) { return n >= 1e6 ? 'R' + (n / 1e6).toFixed(2) + 'm' : 'R' + Math.round(n / 1e3) + 'k'; };
      pts.forEach(function (p) {
        var el = document.createElement('div');
        el.style.cssText = 'padding:3px 7px;border-radius:999px;background:#fff;border:2px solid {{ $bp['primary'] }};font:700 11px Plus Jakarta Sans,sans-serif;color:{{ $bp['primary'] }};box-shadow:0 2px 6px rgba(0,0,0,.18);white-space:nowrap';
        el.textContent = fmt(p.price);
        new maplibregl.Marker({ element: el }).setLngLat([p.lng, p.lat]).setPopup(new maplibregl.Popup({ offset: 14 }).setText(p.label + (p.date ? ' — ' + p.date : ''))).addTo(map);
        bounds.extend([p.lng, p.lat]);
      });
      if (subject) { new maplibregl.Marker({ color: '#1c1a19' }).setLngLat([subject.lng, subject.lat]).addTo(map); bounds.extend([subject.lng, subject.lat]); }
      if (!bounds.isEmpty()) map.fitBounds(bounds, { padding: 50, maxZoom: 16, duration: 0 });
    });
  });
</script>
@endif
</body>
</html>
