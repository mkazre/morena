@php
  // ---- helpers ------------------------------------------------------------------------------------
  $intl = function (?string $p) { $d = preg_replace('/\D/', '', (string) $p); if ($d === '') return null; if (str_starts_with($d, '0')) $d = '27'.substr($d, 1); return $d; };
  $money = fn ($n) => 'R '.number_format((float) $n, 0, '.', ' ');
  $ico = function (string $n, int $s = 20, string $extra = '') {
    $p = [
      'phone' => '<path d="M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.13.96.36 1.9.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.91.34 1.85.57 2.81.7A2 2 0 0 1 22 16.92z"/>',
      'mail' => '<rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/>',
      'globe' => '<circle cx="12" cy="12" r="10"/><path d="M12 2a14.5 14.5 0 0 0 0 20 14.5 14.5 0 0 0 0-20"/><path d="M2 12h20"/>',
      'user-plus' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M19 8v6M22 11h-6"/>',
      'share' => '<circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><path d="m8.59 13.51 6.83 3.98M15.41 6.51l-6.82 3.98"/>',
      'qr' => '<rect width="5" height="5" x="3" y="3" rx="1"/><rect width="5" height="5" x="16" y="3" rx="1"/><rect width="5" height="5" x="3" y="16" rx="1"/><path d="M21 16h-3a2 2 0 0 0-2 2v3M21 21v.01M12 7v3a2 2 0 0 1-2 2H7M3 12h.01M12 3h.01M12 16v.01M16 12h1M21 12v.01M12 21v-1"/>',
      'message' => '<path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/>',
      'badge' => '<path d="M3.85 8.62a4 4 0 0 1 4.78-4.77 4 4 0 0 1 6.74 0 4 4 0 0 1 4.78 4.78 4 4 0 0 1 0 6.74 4 4 0 0 1-4.77 4.78 4 4 0 0 1-6.75 0 4 4 0 0 1-4.78-4.77 4 4 0 0 1 0-6.76Z"/><path d="m9 12 2 2 4-4"/>',
      'pin' => '<path d="M20 10c0 6-8 12-8 12s-8-6-8-12a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="3"/>',
      'bed' => '<path d="M2 4v16M2 8h18a2 2 0 0 1 2 2v10M2 17h20M6 8v9"/>',
      'bath' => '<path d="M9 6 6.5 3.5a1.5 1.5 0 0 0-1-.5C4.68 3 4 3.68 4 4.5V17a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-5M10 5 8 7M2 12h20M7 19v2M17 19v2"/>',
      'copy' => '<rect width="14" height="14" x="8" y="8" rx="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>',
      'x' => '<path d="M18 6 6 18M6 6l12 12"/>',
      'calc' => '<rect width="16" height="20" x="4" y="2" rx="2"/><path d="M8 6h8M16 14v4M16 10h.01M12 10h.01M8 10h.01M12 14h.01M8 14h.01M12 18h.01M8 18h.01"/>',
      'send' => '<path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/>',
      'home' => '<path d="m3 9 9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><path d="M9 22V12h6v10"/>',
      'download' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3"/>',
      'check' => '<path d="M20 6 9 17l-5-5"/>',
      'play' => '<path d="m7 4 13 8-13 8z"/>',
      'sms' => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
      'linkedin' => '<path d="M16 8a6 6 0 0 1 6 6v7h-4v-7a2 2 0 0 0-4 0v7h-4v-7a6 6 0 0 1 6-6z"/><rect width="4" height="12" x="2" y="9"/><circle cx="4" cy="4" r="2"/>',
      'facebook' => '<path d="M18 2h-3a5 5 0 0 0-5 5v3H7v4h3v8h4v-8h3l1-4h-4V7a1 1 0 0 1 1-1h3z"/>',
      'instagram' => '<rect width="20" height="20" x="2" y="2" rx="5"/><path d="M16 11.37A4 4 0 1 1 12.63 8 4 4 0 0 1 16 11.37zM17.5 6.5h.01"/>',
      'youtube' => '<path d="M2.5 17a24.12 24.12 0 0 1 0-10 2 2 0 0 1 1.4-1.4 49.56 49.56 0 0 1 16.2 0A2 2 0 0 1 21.5 7a24.12 24.12 0 0 1 0 10 2 2 0 0 1-1.4 1.4 49.55 49.55 0 0 1-16.2 0A2 2 0 0 1 2.5 17"/><path d="m10 15 5-3-5-3z"/>',
      'x-social' => '<path d="M4 4l11.733 16h4.267l-11.733-16zM4 20l6.768-6.768m2.46-2.46L20 4"/>',
      'tiktok' => '<path d="M21 7.917v4.034a9.948 9.948 0 0 1-5-1.951v4.5a6.5 6.5 0 1 1-8-6.326v4.326a2.5 2.5 0 1 0 4 2v-11.5h4.083a6.005 6.005 0 0 0 4.917 4.917z"/>',
    ][$n] ?? '';
    return '<svg xmlns="http://www.w3.org/2000/svg" width="'.$s.'" height="'.$s.'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" '.$extra.'>'.$p.'</svg>';
  };
  $wa = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M17.47 14.38c-.3-.15-1.76-.87-2.03-.97-.27-.1-.47-.15-.67.15-.2.3-.77.97-.94 1.17-.17.2-.35.22-.65.07-.3-.15-1.26-.46-2.4-1.48-.89-.79-1.49-1.77-1.66-2.07-.17-.3-.02-.46.13-.61.13-.13.3-.35.45-.52.15-.17.2-.3.3-.5.1-.2.05-.37-.02-.52-.08-.15-.67-1.62-.92-2.22-.24-.58-.49-.5-.67-.51h-.57c-.2 0-.52.07-.79.37-.27.3-1.04 1.02-1.04 2.48s1.07 2.88 1.21 3.08c.15.2 2.1 3.2 5.08 4.49.71.31 1.26.49 1.69.63.71.23 1.36.2 1.87.12.57-.09 1.76-.72 2.01-1.41.25-.69.25-1.29.17-1.41-.07-.12-.27-.2-.57-.35zM12.04 21.5a9.45 9.45 0 0 1-4.82-1.32l-.35-.21-3.58.94.96-3.49-.23-.36a9.43 9.43 0 0 1-1.45-5.03c0-5.22 4.25-9.47 9.48-9.47a9.4 9.4 0 0 1 6.7 2.78 9.4 9.4 0 0 1 2.77 6.7c0 5.22-4.25 9.46-9.47 9.46zm8.06-17.53A11.32 11.32 0 0 0 12.04.63C5.76.63.65 5.74.65 12.02c0 2.01.52 3.97 1.52 5.69L.55 23.6l6.04-1.58a11.36 11.36 0 0 0 5.44 1.39c6.28 0 11.39-5.11 11.39-11.39 0-3.04-1.18-5.9-3.33-8.05z"/></svg>';

  // ---- theme ---------------------------------------------------------------------------------------
  $themes = [
    'classic' => ['bg' => '#f4efeb', 'surface' => '#ffffff', 'soft' => '#f8f4f1', 'text' => '#1c1a19', 'muted' => '#6b6660', 'line' => '#ece5e0', 'accent' => $bp['primary'], 'hero1' => '#1c1a19', 'hero2' => $bp['primary'], 'heroText' => '#ffffff', 'logoInvert' => true],
    'midnight' => ['bg' => '#0d0f13', 'surface' => '#171a21', 'soft' => '#1e222b', 'text' => '#f3f0ea', 'muted' => '#a29d95', 'line' => '#2a2f3a', 'accent' => '#c9a45c', 'hero1' => '#0d0f13', 'hero2' => '#2b2f3b', 'heroText' => '#ffffff', 'logoInvert' => true],
    'pearl' => ['bg' => '#fbfaf8', 'surface' => '#ffffff', 'soft' => '#f6f2ee', 'text' => '#1c1a19', 'muted' => '#6b6660', 'line' => '#eee8e2', 'accent' => $bp['primary'], 'hero1' => '#f6ede6', 'hero2' => '#ead8cc', 'heroText' => '#1c1a19', 'logoInvert' => false],
    'emerald' => ['bg' => '#eff4f1', 'surface' => '#ffffff', 'soft' => '#f3f8f5', 'text' => '#13201b', 'muted' => '#5d6b65', 'line' => '#dfe8e3', 'accent' => '#1f6b52', 'hero1' => '#0c241d', 'hero2' => '#1f6b52', 'heroText' => '#ffffff', 'logoInvert' => true],
  ];
  $t = $themes[$r['theme']] ?? $themes['classic'];
  if ($r['accent']) { $t['accent'] = $r['accent']; if ($t['logoInvert'] && $r['theme'] !== 'midnight') { $t['hero2'] = $r['accent']; } }
  $dark = $r['theme'] === 'midnight';

  $url = $card->url();
  $phoneIntl = $intl($r['phone']);
  $waIntl = $intl($r['whatsapp']);
  $waText = $r['whatsapp_greeting'] ?: 'Hi '.$r['first_name'].', I found your digital business card and would like some help with a property.';
  $socialIcon = ['linkedin' => 'linkedin', 'facebook' => 'facebook', 'instagram' => 'instagram', 'tiktok' => 'tiktok', 'x' => 'x-social', 'youtube' => 'youtube'];
  $socialNames = \App\Models\AgentCard::SOCIALS;
  $title = $r['name'].' · '.$r['job_title'].' at '.$r['company'];
  $desc = $r['headline'] ?: ('Contact '.$r['name'].', '.$r['job_title'].' at '.$r['company'].'. Save my details, see my listings or send me a message.');

  // Intro video: YouTube / Vimeo id.
  $video = null;
  if ($r['video_url']) {
    if (preg_match('~(?:youtu\.be/|v=|/embed/|/shorts/)([A-Za-z0-9_-]{11})~', $r['video_url'], $m)) $video = ['yt', $m[1]];
    elseif (preg_match('~vimeo\.com/(?:video/)?(\d+)~', $r['video_url'], $m)) $video = ['vimeo', $m[1]];
  }
  // Office hours (Johannesburg time).
  $now = now('Africa/Johannesburg'); $h = $now->hour + $now->minute / 60;
  $open = ($now->isWeekday() && $h >= 8 && $h < 17.5) || ($now->isSaturday() && $h >= 9 && $h < 13);
  $prime = (float) config('morena.prime_rate', 10.5);
@endphp
<!DOCTYPE html>
<html lang="en-ZA">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title>{{ $title }}</title>
<meta name="description" content="{{ $desc }}">
@if ($preview)<meta name="robots" content="noindex">@endif
<link rel="canonical" href="{{ $url }}">
<meta property="og:type" content="profile">
<meta property="og:title" content="{{ $r['name'] }} — {{ $r['job_title'] }}">
<meta property="og:description" content="{{ $desc }}">
<meta property="og:url" content="{{ $url }}">
<meta property="og:site_name" content="{{ $r['company'] }}">
@if ($r['photo_url'])<meta property="og:image" content="{{ $r['photo_url'] }}">@else<meta property="og:image" content="{{ url('/assets/icons/icon-512.png') }}">@endif
<meta name="twitter:card" content="summary">
<meta name="theme-color" content="{{ $t['hero1'] }}">
<link rel="icon" type="image/png" href="/assets/icons/icon-192.png">
<link rel="apple-touch-icon" href="{{ $r['photo_url'] ?: '/assets/icons/apple-touch-icon.png' }}">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<script type="application/ld+json">{!! json_encode(array_filter([
  '@context' => 'https://schema.org', '@type' => 'RealEstateAgent', 'name' => $r['name'], 'jobTitle' => $r['job_title'], 'url' => $url,
  'image' => $r['photo_url'], 'telephone' => $r['phone'], 'email' => $r['email'], 'description' => $r['headline'],
  'worksFor' => array_filter(['@type' => 'RealEstateAgent', 'name' => $r['company'], 'url' => $r['website'], 'address' => $r['company_address']]),
  'areaServed' => $r['areas'] ?: null, 'knowsLanguage' => $r['languages'] ?: null, 'sameAs' => array_values($r['socials']) ?: null,
]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
<style>
  :root {
    --bg: {{ $t['bg'] }}; --surface: {{ $t['surface'] }}; --soft: {{ $t['soft'] }}; --text: {{ $t['text'] }}; --muted: {{ $t['muted'] }};
    --line: {{ $t['line'] }}; --accent: {{ $t['accent'] }}; --hero1: {{ $t['hero1'] }}; --hero2: {{ $t['hero2'] }}; --heroText: {{ $t['heroText'] }};
    --ok: #2f9e6e; --radius: 20px; --shadow: 0 1px 2px rgba(20,10,10,.04), 0 8px 28px rgba(20,10,10,.07);
    color-scheme: {{ $dark ? 'dark' : 'light' }};
  }
  * { box-sizing: border-box; }
  html { scroll-behavior: smooth; -webkit-text-size-adjust: 100%; }
  body { margin: 0; background: var(--bg); color: var(--text); font-family: 'Plus Jakarta Sans', system-ui, -apple-system, 'Segoe UI', sans-serif; font-size: 15px; line-height: 1.55; }
  a { color: inherit; text-decoration: none; }
  button { font: inherit; color: inherit; cursor: pointer; border: 0; background: none; }
  .backdrop { position: fixed; inset: 0; z-index: -1; background: radial-gradient(1200px 600px at 50% -10%, color-mix(in srgb, var(--hero2) 28%, transparent), transparent 70%), var(--bg); }
  .wrap { max-width: 480px; margin: 0 auto; padding: 0 0 110px; }
  @media (min-width: 560px) { .wrap { padding: 28px 0 120px; } .shell { border-radius: 28px; overflow: hidden; box-shadow: 0 30px 80px rgba(20,10,10,.18); } }
  .shell { background: var(--bg); }

  /* hero */
  .hero { position: relative; color: var(--heroText); padding: 18px 20px 72px; background: linear-gradient(155deg, var(--hero1) 0%, var(--hero2) 100%); overflow: hidden; }
  .hero::before { content: ''; position: absolute; width: 420px; height: 420px; right: -160px; top: -200px; border-radius: 50%; background: radial-gradient(circle, rgba(255,255,255,.16), transparent 65%); }
  .hero::after { content: ''; position: absolute; inset: auto -10% -1px -10%; height: 60px; background: var(--bg); border-radius: 50% 50% 0 0 / 100% 100% 0 0; }
  .topbar { position: relative; display: flex; align-items: center; justify-content: space-between; z-index: 2; }
  /* On a dark header the logo sits on its own white tile, so it keeps its colours. */
  .topbar img { height: 34px; width: auto; display: block; {{ $t['logoInvert'] ? 'height: 28px; background: #fff; padding: 7px 12px; border-radius: 12px; box-shadow: 0 6px 18px rgba(0,0,0,.18);' : '' }} }
  .round { width: 40px; height: 40px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; background: {{ $t['logoInvert'] ? 'rgba(255,255,255,.14)' : 'rgba(0,0,0,.06)' }}; backdrop-filter: blur(8px); transition: transform .15s, background .15s; }
  .round:hover { transform: scale(1.06); }
  .who { position: relative; z-index: 2; text-align: center; margin-top: 18px; }
  .avatar { position: relative; width: 132px; height: 132px; margin: 0 auto; border-radius: 50%; padding: 4px; background: conic-gradient(from 210deg, rgba(255,255,255,.95), color-mix(in srgb, var(--accent) 60%, #fff), rgba(255,255,255,.95)); box-shadow: 0 14px 40px rgba(0,0,0,.28); }
  .avatar img, .avatar .ini { width: 100%; height: 100%; border-radius: 50%; object-fit: cover; display: flex; align-items: center; justify-content: center; background: var(--accent); color: #fff; font-size: 42px; font-weight: 800; border: 3px solid var(--hero1); }
  .status { position: absolute; right: 8px; bottom: 8px; width: 22px; height: 22px; border-radius: 50%; border: 4px solid var(--hero1); background: {{ $open ? 'var(--ok)' : '#c9a45c' }}; }
  .status::after { content: ''; position: absolute; inset: -4px; border-radius: 50%; border: 2px solid {{ $open ? 'var(--ok)' : 'transparent' }}; animation: pulse 2s infinite; }
  @keyframes pulse { from { transform: scale(1); opacity: .9; } to { transform: scale(1.9); opacity: 0; } }
  h1 { font-size: 26px; line-height: 1.2; margin: 14px 0 4px; font-weight: 800; letter-spacing: -.02em; }
  .role { font-size: 14.5px; opacity: .85; font-weight: 500; }
  .pills { display: flex; flex-wrap: wrap; gap: 8px; justify-content: center; margin-top: 12px; }
  .pill { display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 700; padding: 6px 11px; border-radius: 999px; background: {{ $t['logoInvert'] ? 'rgba(255,255,255,.14)' : 'rgba(0,0,0,.06)' }}; }
  .pill svg { width: 15px; height: 15px; }

  /* quick actions */
  .quick { position: relative; z-index: 3; margin: -46px 16px 0; background: var(--surface); border-radius: var(--radius); box-shadow: var(--shadow); padding: 16px 10px; display: grid; grid-template-columns: repeat(4, 1fr); gap: 4px; border: 1px solid var(--line); }
  .qa { display: flex; flex-direction: column; align-items: center; gap: 7px; font-size: 12px; font-weight: 600; color: var(--muted); padding: 4px 0; border-radius: 12px; }
  .qa span.i { width: 50px; height: 50px; border-radius: 16px; display: flex; align-items: center; justify-content: center; color: var(--accent); background: color-mix(in srgb, var(--accent) 10%, var(--surface)); transition: transform .15s, background .15s, color .15s; }
  .qa:hover span.i { transform: translateY(-2px); background: var(--accent); color: #fff; }
  .qa.wa span.i { color: #1f9d55; background: color-mix(in srgb, #25d366 14%, var(--surface)); }
  .qa.wa:hover span.i { background: #25d366; color: #fff; }

  .cta { display: grid; grid-template-columns: 1.4fr 1fr; gap: 10px; margin: 14px 16px 0; }
  .btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; padding: 14px 16px; border-radius: 16px; font-weight: 700; font-size: 15px; transition: transform .12s, box-shadow .15s, opacity .15s; }
  .btn:active { transform: scale(.98); }
  .btn-primary { background: var(--accent); color: #fff; box-shadow: 0 8px 22px color-mix(in srgb, var(--accent) 35%, transparent); }
  .btn-ghost { background: var(--surface); border: 1px solid var(--line); color: var(--text); }
  .btn-block { width: 100%; }

  .facts { display: grid; grid-auto-flow: column; grid-auto-columns: 1fr; margin: 14px 16px 0; background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius); overflow: hidden; }
  .fact { padding: 14px 8px; text-align: center; }
  .fact + .fact { border-left: 1px solid var(--line); }
  .fact b { display: block; font-size: 22px; font-weight: 800; color: var(--accent); letter-spacing: -.02em; }
  .fact small { font-size: 11.5px; color: var(--muted); font-weight: 600; }

  /* sections */
  section.block { margin: 14px 16px 0; background: var(--surface); border: 1px solid var(--line); border-radius: var(--radius); padding: 20px; }
  .eyebrow { font-size: 11.5px; font-weight: 800; letter-spacing: .09em; text-transform: uppercase; color: var(--accent); margin: 0 0 4px; }
  h2 { font-size: 19px; margin: 0 0 12px; letter-spacing: -.01em; }
  .headline { font-size: 17px; font-weight: 600; line-height: 1.5; margin: 0 0 12px; }
  .bio { color: var(--muted); font-size: 14.5px; }
  .bio.clamp { display: -webkit-box; -webkit-line-clamp: 5; -webkit-box-orient: vertical; overflow: hidden; }
  .more { color: var(--accent); font-weight: 700; font-size: 14px; margin-top: 6px; }
  .chips { display: flex; flex-wrap: wrap; gap: 8px; }
  .chip { font-size: 13px; font-weight: 600; padding: 7px 12px; border-radius: 999px; background: var(--soft); border: 1px solid var(--line); }
  .sub { font-size: 12px; font-weight: 700; color: var(--muted); text-transform: uppercase; letter-spacing: .06em; margin: 16px 0 8px; }
  .sub:first-of-type { margin-top: 0; }

  /* video */
  .video { position: relative; aspect-ratio: 16/9; border-radius: 14px; overflow: hidden; background: #000; }
  .video img, .video iframe { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; border: 0; }
  .video .play { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; }
  .video .play span { width: 64px; height: 64px; border-radius: 50%; background: rgba(255,255,255,.92); color: var(--accent); display: flex; align-items: center; justify-content: center; box-shadow: 0 10px 30px rgba(0,0,0,.35); }

  /* listings */
  .rail { display: flex; gap: 12px; overflow-x: auto; scroll-snap-type: x mandatory; margin: 0 -20px; padding: 2px 20px 6px; scrollbar-width: none; }
  .rail::-webkit-scrollbar { display: none; }
  .home { flex: 0 0 78%; scroll-snap-align: start; border-radius: 16px; overflow: hidden; border: 1px solid var(--line); background: var(--soft); }
  .home .ph { position: relative; aspect-ratio: 4/3; background: linear-gradient(135deg, var(--hero1), var(--hero2)); }
  .home .ph img { width: 100%; height: 100%; object-fit: cover; display: block; }
  .home .ph .tag { position: absolute; left: 10px; top: 10px; background: rgba(0,0,0,.6); color: #fff; font-size: 11px; font-weight: 700; padding: 4px 9px; border-radius: 999px; backdrop-filter: blur(6px); }
  .home .ph .noimg { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; color: rgba(255,255,255,.5); }
  .home .in { padding: 12px 14px 14px; }
  .home .price { font-size: 18px; font-weight: 800; letter-spacing: -.01em; }
  .home .t { font-size: 13.5px; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  .home .meta { display: flex; gap: 12px; font-size: 12.5px; color: var(--muted); margin-top: 6px; align-items: center; }
  .home .meta span { display: inline-flex; gap: 4px; align-items: center; }
  .home .meta svg { width: 15px; height: 15px; }
  .home .ask { margin-top: 10px; width: 100%; padding: 10px; border-radius: 12px; font-size: 13.5px; font-weight: 700; background: color-mix(in srgb, var(--accent) 10%, var(--surface)); color: var(--accent); }

  /* testimonials */
  .quote { flex: 0 0 86%; scroll-snap-align: start; border-radius: 16px; padding: 18px; background: var(--soft); border: 1px solid var(--line); }
  .stars { color: #e3a008; display: flex; gap: 2px; margin-bottom: 8px; }
  .stars svg { width: 16px; height: 16px; fill: currentColor; stroke: none; }
  .quote p { margin: 0 0 12px; font-size: 14.5px; }
  .quote .by { font-weight: 700; font-size: 13.5px; }
  .quote .by small { display: block; color: var(--muted); font-weight: 500; }

  /* calculator */
  details.calc summary { list-style: none; display: flex; align-items: center; gap: 12px; cursor: pointer; }
  details.calc summary::-webkit-details-marker { display: none; }
  details.calc summary .i { width: 42px; height: 42px; border-radius: 12px; background: color-mix(in srgb, var(--accent) 10%, var(--surface)); color: var(--accent); display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
  details.calc summary b { display: block; }
  details.calc summary small { color: var(--muted); }
  .grid2 { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
  .result { margin-top: 14px; padding: 16px; border-radius: 14px; background: linear-gradient(135deg, var(--hero1), var(--hero2)); color: #fff; }
  .result b { font-size: 26px; font-weight: 800; display: block; letter-spacing: -.02em; }
  .result small { opacity: .8; }

  /* form */
  label.f { display: block; font-size: 12.5px; font-weight: 700; color: var(--muted); margin: 12px 0 6px; }
  input.in, textarea.in, select.in { width: 100%; padding: 13px 14px; border-radius: 12px; border: 1.5px solid var(--line); background: var(--soft); color: var(--text); font: inherit; font-size: 15px; outline: none; transition: border-color .15s, background .15s; }
  input.in:focus, textarea.in:focus, select.in:focus { border-color: var(--accent); background: var(--surface); }
  textarea.in { min-height: 96px; resize: vertical; }
  .intents { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; }
  .intents label { position: relative; }
  .intents input { position: absolute; opacity: 0; pointer-events: none; }
  .intents span { display: block; text-align: center; padding: 11px 8px; border-radius: 12px; border: 1.5px solid var(--line); background: var(--soft); font-weight: 600; font-size: 13.5px; cursor: pointer; transition: all .15s; }
  .intents input:checked + span { border-color: var(--accent); background: color-mix(in srgb, var(--accent) 10%, var(--surface)); color: var(--accent); }
  .intents input:focus-visible + span { outline: 2px solid var(--accent); outline-offset: 2px; }
  .seg { display: flex; gap: 6px; }
  .seg label { flex: 1; }
  .seg input { position: absolute; opacity: 0; }
  .seg span { display: block; text-align: center; padding: 9px 4px; border-radius: 10px; border: 1.5px solid var(--line); font-size: 13px; font-weight: 600; cursor: pointer; }
  .seg input:checked + span { border-color: var(--accent); color: var(--accent); background: color-mix(in srgb, var(--accent) 8%, var(--surface)); }
  .about-listing { display: none; align-items: center; justify-content: space-between; gap: 8px; padding: 10px 12px; border-radius: 12px; background: color-mix(in srgb, var(--accent) 8%, var(--surface)); color: var(--accent); font-weight: 600; font-size: 13.5px; margin-bottom: 4px; }
  .about-listing.on { display: flex; }
  .consent { display: flex; gap: 10px; align-items: flex-start; font-size: 12.5px; color: var(--muted); margin-top: 14px; }
  .consent input { margin-top: 3px; accent-color: var(--accent); width: 17px; height: 17px; flex-shrink: 0; }
  .err { color: #c0392b; font-size: 13px; font-weight: 600; margin-top: 10px; display: none; }
  .hp { position: absolute; left: -9999px; width: 1px; height: 1px; overflow: hidden; }
  .done { display: none; text-align: center; padding: 10px 0; }
  .done .tick { width: 76px; height: 76px; border-radius: 50%; margin: 6px auto 14px; background: var(--ok); color: #fff; display: flex; align-items: center; justify-content: center; animation: pop .5s cubic-bezier(.2,1.6,.4,1); }
  .done .tick svg { width: 38px; height: 38px; stroke-width: 3; }
  @keyframes pop { from { transform: scale(.3); opacity: 0; } to { transform: scale(1); opacity: 1; } }
  .small { font-size: 12.5px; color: var(--muted); }

  /* socials + share */
  .socials { display: flex; flex-wrap: wrap; gap: 10px; }
  .soc { display: inline-flex; align-items: center; gap: 8px; padding: 10px 14px; border-radius: 14px; background: var(--soft); border: 1px solid var(--line); font-weight: 600; font-size: 13.5px; }
  .soc:hover { border-color: var(--accent); color: var(--accent); }
  .qrbox { display: flex; gap: 16px; align-items: center; }
  .qrbox .qr { width: 120px; height: 120px; flex-shrink: 0; padding: 8px; background: #fff; border-radius: 14px; border: 1px solid var(--line); }
  .qrbox .qr svg { width: 100%; height: 100%; display: block; }

  footer { text-align: center; padding: 26px 20px 10px; color: var(--muted); font-size: 12.5px; }
  footer img { height: 26px; margin-bottom: 8px; {{ $dark ? 'background: #fff; padding: 6px 10px; border-radius: 10px;' : 'opacity: .9;' }} }
  footer a { color: var(--accent); font-weight: 700; }

  /* dock */
  .dock { position: fixed; z-index: 20; left: 50%; transform: translateX(-50%); bottom: calc(14px + env(safe-area-inset-bottom)); width: calc(100% - 28px); max-width: 452px; display: grid; grid-template-columns: repeat(4, 1fr); padding: 8px; gap: 4px; border-radius: 22px; background: color-mix(in srgb, var(--surface) 82%, transparent); backdrop-filter: blur(18px) saturate(1.6); -webkit-backdrop-filter: blur(18px) saturate(1.6); border: 1px solid var(--line); box-shadow: 0 14px 40px rgba(0,0,0,.16); }
  .dock a, .dock button { display: flex; flex-direction: column; align-items: center; gap: 3px; padding: 7px 0; border-radius: 14px; font-size: 11.5px; font-weight: 700; color: var(--muted); }
  .dock a:hover, .dock button:hover { color: var(--accent); background: color-mix(in srgb, var(--accent) 8%, transparent); }
  .dock .main { background: var(--accent); color: #fff !important; }
  .dock .main:hover { background: var(--accent); filter: brightness(1.08); }

  /* sheets */
  .sheet-bg { position: fixed; inset: 0; z-index: 40; background: rgba(10,8,8,.5); backdrop-filter: blur(4px); opacity: 0; pointer-events: none; transition: opacity .2s; }
  .sheet { position: fixed; z-index: 41; left: 50%; bottom: 0; width: 100%; max-width: 480px; transform: translate(-50%, 105%); background: var(--surface); border-radius: 26px 26px 0 0; padding: 10px 20px calc(24px + env(safe-area-inset-bottom)); transition: transform .28s cubic-bezier(.2,.9,.3,1); max-height: 92vh; overflow: auto; }
  .sheet.open { transform: translate(-50%, 0); }
  .sheet-bg.open { opacity: 1; pointer-events: auto; }
  .grab { width: 44px; height: 5px; border-radius: 3px; background: var(--line); margin: 0 auto 14px; }
  .sheet h3 { margin: 0 0 4px; font-size: 18px; }
  .sharegrid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 12px; margin: 18px 0; }
  .sharegrid a, .sharegrid button { display: flex; flex-direction: column; align-items: center; gap: 6px; font-size: 12px; font-weight: 600; color: var(--muted); }
  .sharegrid .i { width: 54px; height: 54px; border-radius: 18px; display: flex; align-items: center; justify-content: center; background: var(--soft); color: var(--text); border: 1px solid var(--line); }
  .linkrow { display: flex; gap: 8px; align-items: center; padding: 6px 6px 6px 14px; border-radius: 14px; border: 1px solid var(--line); background: var(--soft); }
  .linkrow span { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 13.5px; font-weight: 600; }
  .linkrow button { padding: 9px 14px; border-radius: 10px; background: var(--accent); color: #fff; font-weight: 700; font-size: 13px; }
  .bigqr { width: 260px; max-width: 80%; margin: 18px auto; padding: 14px; border-radius: 22px; background: #fff; box-shadow: var(--shadow); }
  .bigqr svg { width: 100%; height: auto; display: block; }
  .toast { position: fixed; z-index: 60; left: 50%; top: 18px; transform: translate(-50%, -140%); background: #1c1a19; color: #fff; padding: 11px 18px; border-radius: 999px; font-size: 14px; font-weight: 600; transition: transform .25s; box-shadow: 0 10px 30px rgba(0,0,0,.25); }
  .toast.on { transform: translate(-50%, 0); }
  .reveal { opacity: 0; transform: translateY(14px); transition: opacity .5s ease, transform .5s ease; }
  .reveal.in { opacity: 1; transform: none; }
  @media (prefers-reduced-motion: reduce) { .reveal { opacity: 1; transform: none; transition: none; } .status::after { animation: none; } html { scroll-behavior: auto; } }
  @media print { .dock, .topbar .round, .sheet, .sheet-bg { display: none !important; } }
</style>
</head>
<body>
<div class="backdrop"></div>
<div class="wrap">
<div class="shell">
  <header class="hero">
    <div class="topbar">
      <a href="{{ $r['website'] ?: $url }}" @if($r['website']) target="_blank" rel="noopener" data-track="website" @endif aria-label="{{ $r['company'] }}"><img src="/branding/logo" alt="{{ $r['company'] }}"></a>
      <div style="display:flex;gap:8px">
        <button class="round" type="button" data-open="qr" aria-label="Show QR code">{!! $ico('qr', 19) !!}</button>
        <button class="round" type="button" data-share aria-label="Share this card">{!! $ico('share', 19) !!}</button>
      </div>
    </div>
    <div class="who">
      <div class="avatar">
        @if ($r['photo_url'])<img src="{{ $r['photo_url'] }}" alt="{{ $r['name'] }}" width="124" height="124">@else<div class="ini">{{ $r['initials'] }}</div>@endif
        <span class="status" title="{{ $open ? 'Available now' : 'Outside office hours' }}"></span>
      </div>
      <h1>{{ $r['name'] }}</h1>
      <div class="role">{{ $r['job_title'] }} · {{ $r['company'] }}</div>
      <div class="pills">
        @if ($r['ppra_number'])<span class="pill" title="Fidelity Fund Certificate {{ $r['ppra_number'] }}">{!! $ico('badge', 15) !!} PPRA registered · FFC {{ $r['ppra_number'] }}</span>
        @else<span class="pill">{!! $ico('badge', 15) !!} PPRA registered</span>@endif
        @if ($r['branch'])<span class="pill">{!! $ico('pin', 15) !!} {{ $r['branch'] }}</span>@endif
        <span class="pill"><span style="width:8px;height:8px;border-radius:50%;background:{{ $open ? '#3ddc97' : '#e3b55c' }}"></span>{{ $open ? 'Available now' : 'Leave a message' }}</span>
      </div>
    </div>
  </header>

  <nav class="quick" aria-label="Contact {{ $r['first_name'] }}">
    @if ($phoneIntl)<a class="qa" href="tel:+{{ $phoneIntl }}" data-track="call"><span class="i">{!! $ico('phone', 22) !!}</span>Call</a>@endif
    @if ($waIntl)<a class="qa wa" href="https://wa.me/{{ $waIntl }}?text={{ rawurlencode($waText) }}" target="_blank" rel="noopener" data-track="whatsapp"><span class="i">{!! $wa !!}</span>WhatsApp</a>@endif
    @if ($r['email'])<a class="qa" href="mailto:{{ $r['email'] }}?subject={{ rawurlencode('Enquiry via your digital business card') }}" data-track="email"><span class="i">{!! $ico('mail', 22) !!}</span>Email</a>@endif
    @if ($r['website'])<a class="qa" href="{{ $r['website'] }}" target="_blank" rel="noopener" data-track="website"><span class="i">{!! $ico('globe', 22) !!}</span>Website</a>
    @else<a class="qa" href="#enquire"><span class="i">{!! $ico('message', 22) !!}</span>Message</a>@endif
  </nav>

  <div class="cta">
    <a class="btn btn-primary" href="{{ url('/card/'.$card->slug.'/contact.vcf') }}" data-save>{!! $ico('user-plus', 19) !!} Save contact</a>
    <a class="btn btn-ghost" href="#enquire">{!! $ico('send', 18) !!} Enquire</a>
  </div>

  @if (count($stats))
  <div class="facts reveal">
    @isset($stats['listings'])<div class="fact"><b data-count="{{ $stats['listings'] }}">{{ $stats['listings'] }}</b><small>On the market</small></div>@endisset
    @isset($stats['sold'])<div class="fact"><b data-count="{{ $stats['sold'] }}">{{ $stats['sold'] }}</b><small>Deals closed</small></div>@endisset
    @isset($stats['years'])<div class="fact"><b data-count="{{ $stats['years'] }}">{{ $stats['years'] }}</b><small>{{ $stats['years'] == 1 ? 'Year' : 'Years' }} with {{ \Illuminate\Support\Str::before($r['company'], ' ') }}</small></div>@endisset
  </div>
  @endif

  @if ($r['headline'] || $r['bio'] || $r['areas'] || $r['specialities'] || $r['languages'])
  <section class="block reveal">
    <p class="eyebrow">Get to know me</p>
    @if ($r['headline'])<p class="headline">“{{ $r['headline'] }}”</p>@endif
    @if ($r['bio'])
      <div class="bio clamp" id="bio">{!! nl2br(e($r['bio'])) !!}</div>
      <button class="more" type="button" id="bioMore" hidden>Read more</button>
    @endif
    @if ($r['areas'] || $r['specialities'] || $r['languages'])<div style="margin-top:{{ $r['bio'] || $r['headline'] ? '18px' : '0' }}">
      @if ($r['areas'])<div class="sub">Areas I serve</div><div class="chips">@foreach ($r['areas'] as $a)<span class="chip">📍 {{ $a }}</span>@endforeach</div>@endif
      @if ($r['specialities'])<div class="sub">Specialities</div><div class="chips">@foreach ($r['specialities'] as $a)<span class="chip">{{ $a }}</span>@endforeach</div>@endif
      @if ($r['languages'])<div class="sub">I speak</div><div class="chips">@foreach ($r['languages'] as $a)<span class="chip">{{ $a }}</span>@endforeach</div>@endif
    </div>@endif
  </section>
  @endif

  @if ($video)
  <section class="block reveal">
    <p class="eyebrow">Say hello</p>
    <h2>A quick intro from {{ $r['first_name'] }}</h2>
    @if ($video[0] === 'yt')
      <div class="video" id="video" data-src="https://www.youtube-nocookie.com/embed/{{ $video[1] }}?autoplay=1&rel=0">
        <img src="https://i.ytimg.com/vi/{{ $video[1] }}/hqdefault.jpg" alt="" loading="lazy">
        <button class="play" type="button" aria-label="Play video"><span>{!! $ico('play', 26, 'fill="currentColor"') !!}</span></button>
      </div>
    @else
      <div class="video"><iframe src="https://player.vimeo.com/video/{{ $video[1] }}" loading="lazy" allow="autoplay; fullscreen; picture-in-picture" allowfullscreen title="Intro video"></iframe></div>
    @endif
  </section>
  @endif

  @if ($listings->count())
  <section class="block reveal">
    <p class="eyebrow">On the market</p>
    <h2>My listings</h2>
    <div class="rail">
      @foreach ($listings as $l)
        <article class="home">
          <div class="ph">
            @if ($l->photo_path)<img src="{{ url('/media/'.$l->photo_path) }}" alt="{{ $l->title }}" loading="lazy">@else<div class="noimg">{!! $ico('home', 40) !!}</div>@endif
            <span class="tag">{{ $l->status === 'under_offer' ? 'Under offer' : ($types[$l->property_type] ?? 'For sale') }}</span>
          </div>
          <div class="in">
            <div class="price">{{ $money($l->price) }}</div>
            <div class="t">{{ $l->title }}</div>
            <div class="meta"><span>{!! $ico('pin', 15) !!} {{ $l->suburb }}</span>@if ($l->beds)<span>{!! $ico('bed', 15) !!} {{ $l->beds }}</span>@endif @if ($l->baths)<span>{!! $ico('bath', 15) !!} {{ $l->baths }}</span>@endif</div>
            <button class="ask" type="button" data-listing="{{ $l->id }}" data-title="{{ $l->title }}, {{ $l->suburb }}">I'm interested</button>
          </div>
        </article>
      @endforeach
    </div>
  </section>
  @endif

  @if ($r['testimonials'])
  <section class="block reveal">
    <p class="eyebrow">Kind words</p>
    <h2>What clients say</h2>
    <div class="rail">
      @foreach ($r['testimonials'] as $q)
        <figure class="quote" style="margin:0">
          <div class="stars" aria-label="{{ $q['rating'] ?? 5 }} out of 5">@for ($i = 0; $i < ($q['rating'] ?? 5); $i++)<svg viewBox="0 0 24 24"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>@endfor</div>
          <p>“{{ $q['text'] }}”</p>
          <figcaption class="by">{{ $q['name'] ?: 'A happy client' }}@if (! empty($q['role']))<small>{{ $q['role'] }}</small>@endif</figcaption>
        </figure>
      @endforeach
    </div>
  </section>
  @endif

  <section class="block reveal" id="enquire" style="scroll-margin-top:16px">
    <form id="leadForm" novalidate>
      <p class="eyebrow">How can I help?</p>
      <h2>Send {{ $r['first_name'] }} a message</h2>
      <div class="about-listing" id="aboutListing"><span id="aboutTitle"></span><button type="button" id="clearListing" aria-label="Remove">{!! $ico('x', 16) !!}</button></div>
      <input type="hidden" name="listing_id" id="listingId">
      <input type="hidden" name="t" value="{{ $formToken }}">
      <div class="hp" aria-hidden="true"><label>Company website <input type="text" name="company_url" tabindex="-1" autocomplete="off"></label></div>
      <label class="f">I'd like to…</label>
      <div class="intents">
        @foreach ($intents as $k => $label)
          <label><input type="radio" name="intent" value="{{ $k }}" @checked($loop->first)><span>{{ $label }}</span></label>
        @endforeach
      </div>
      <label class="f" for="fName">Your name</label>
      <input class="in" id="fName" name="name" autocomplete="name" required maxlength="120" placeholder="Full name">
      <div class="grid2">
        <div><label class="f" for="fPhone">Phone</label><input class="in" id="fPhone" name="phone" type="tel" autocomplete="tel" inputmode="tel" maxlength="30" placeholder="082 123 4567"></div>
        <div><label class="f" for="fEmail">Email</label><input class="in" id="fEmail" name="email" type="email" autocomplete="email" maxlength="255" placeholder="you@email.com"></div>
      </div>
      <div class="grid2" id="areaBudget">
        <div><label class="f" for="fArea">Area</label><input class="in" id="fArea" name="area" maxlength="120" placeholder="{{ $r['areas'][0] ?? 'e.g. Sandton' }}"></div>
        <div><label class="f" for="fBudget">Budget</label><input class="in" id="fBudget" name="budget" maxlength="60" placeholder="e.g. R2.5m"></div>
      </div>
      <label class="f" for="fMsg">Message <span style="font-weight:500">(optional)</span></label>
      <textarea class="in" id="fMsg" name="message" maxlength="2000" placeholder="Tell me a little about what you're looking for…"></textarea>
      <label class="f">Best way to reach you</label>
      <div class="seg">
        <label><input type="radio" name="contact_by" value="call"><span>Call</span></label>
        <label><input type="radio" name="contact_by" value="whatsapp" checked><span>WhatsApp</span></label>
        <label><input type="radio" name="contact_by" value="email"><span>Email</span></label>
      </div>
      <label class="consent"><input type="checkbox" name="marketing" value="1"> Send me new listings and market updates from {{ $r['company'] }}. I can unsubscribe at any time.</label>
      <p class="small" style="margin:10px 0 0">By sending this you agree that {{ $r['company'] }} may use your details to respond to your enquiry (POPIA).</p>
      <div class="err" id="formErr" role="alert"></div>
      <button class="btn btn-primary btn-block" type="submit" id="sendBtn" style="margin-top:16px">{!! $ico('send', 18) !!} Send message</button>
    </form>
    <div class="done" id="done" aria-live="polite">
      <div class="tick">{!! $ico('check', 38) !!}</div>
      <h2 id="doneMsg" style="margin-bottom:6px">Message sent!</h2>
      <p class="small" style="margin:0 0 16px">Want to hear back even faster?</p>
      <div style="display:grid;gap:10px">
        @if ($waIntl)<a class="btn btn-primary" id="doneWa" href="https://wa.me/{{ $waIntl }}" target="_blank" rel="noopener" data-track="whatsapp" style="background:#25d366;box-shadow:none">{!! $wa !!} Continue on WhatsApp</a>@endif
        <a class="btn btn-ghost" href="{{ url('/card/'.$card->slug.'/contact.vcf') }}">{!! $ico('user-plus', 18) !!} Save {{ $r['first_name'] }}'s contact</a>
      </div>
    </div>
  </section>

  <section class="block reveal">
    <details class="calc">
      <summary><span class="i">{!! $ico('calc', 22) !!}</span><span><b>What can I afford?</b><small>Quick bond repayment calculator</small></span></summary>
      <div style="margin-top:14px">
        <div class="grid2">
          <div><label class="f" for="cPrice">Property price (R)</label><input class="in" id="cPrice" type="number" inputmode="numeric" value="{{ (int) ($listings->first()->price ?? 2000000) }}"></div>
          <div><label class="f" for="cDep">Deposit (R)</label><input class="in" id="cDep" type="number" inputmode="numeric" value="0"></div>
          <div><label class="f" for="cRate">Interest (% p.a.)</label><input class="in" id="cRate" type="number" step="0.25" value="{{ $prime }}"></div>
          <div><label class="f" for="cYears">Term (years)</label><input class="in" id="cYears" type="number" value="20"></div>
        </div>
        <div class="result"><small>Estimated monthly repayment</small><b id="cOut">—</b><small id="cIncome"></small></div>
        <p class="small" style="margin:10px 0 0">An estimate only. {{ $r['first_name'] }} can put you in touch with a bond originator for pre-approval.</p>
      </div>
    </details>
  </section>

  @if ($r['socials'] || $r['website'] || $r['company_address'])
  <section class="block reveal">
    <p class="eyebrow">Connect</p>
    <h2>Find me online</h2>
    <div class="socials">
      @foreach ($r['socials'] as $k => $link)<a class="soc" href="{{ $link }}" target="_blank" rel="noopener" data-track="social">{!! $ico($socialIcon[$k] ?? 'globe', 18) !!} {{ $k === 'x' ? 'X' : $socialNames[$k] }}</a>@endforeach
      @if ($r['website'])<a class="soc" href="{{ $r['website'] }}" target="_blank" rel="noopener" data-track="website">{!! $ico('globe', 18) !!} {{ preg_replace('#^https?://(www\.)?#', '', rtrim($r['website'], '/')) }}</a>@endif
      @if ($r['company_address'])<a class="soc" href="https://www.google.com/maps/search/?api=1&query={{ rawurlencode($r['company'].', '.$r['company_address']) }}" target="_blank" rel="noopener">{!! $ico('pin', 18) !!} Directions to our office</a>@endif
    </div>
  </section>
  @endif

  <section class="block reveal">
    <p class="eyebrow">Share my card</p>
    <div class="qrbox">
      <div class="qr" id="qrSmall" aria-label="QR code for this card"></div>
      <div>
        <h2 style="margin-bottom:6px">Scan to save</h2>
        <p class="small" style="margin:0 0 12px">Point a phone camera at the code to open this card, or send it to someone who needs a great agent.</p>
        <button class="btn btn-ghost" type="button" data-share style="padding:10px 14px;font-size:14px">{!! $ico('share', 17) !!} Share</button>
      </div>
    </div>
  </section>

  <footer>
    <img src="/branding/logo" alt="{{ $r['company'] }}"><br>
    @if ($r['company_address']){{ $r['company_address'] }}<br>@endif
    @if ($r['office_phone'])Office {{ $r['office_phone'] }} · @endif
    @if ($r['website'])<a href="{{ $r['website'] }}" target="_blank" rel="noopener">{{ preg_replace('#^https?://(www\.)?#', '', rtrim($r['website'], '/')) }}</a>@else{{ $r['company'] }}@endif
    <div style="margin-top:8px;opacity:.75">Registered with the Property Practitioners Regulatory Authority.</div>
  </footer>
</div>
</div>

<nav class="dock" aria-label="Card actions">
  <a href="{{ url('/card/'.$card->slug.'/contact.vcf') }}" data-save>{!! $ico('user-plus', 21) !!}Save</a>
  <button type="button" data-share>{!! $ico('share', 21) !!}Share</button>
  <button type="button" data-open="qr">{!! $ico('qr', 21) !!}QR code</button>
  <a href="#enquire" class="main">{!! $ico('message', 21) !!}Enquire</a>
</nav>

<div class="sheet-bg" id="sheetBg"></div>
<div class="sheet" id="shareSheet" role="dialog" aria-modal="true" aria-labelledby="shareTitle">
  <div class="grab"></div>
  <h3 id="shareTitle">Share {{ $r['first_name'] }}'s card</h3>
  <p class="small" style="margin:0">Send it to a friend who's buying, selling or renting.</p>
  <div class="sharegrid">
    <a href="https://wa.me/?text={{ rawurlencode('Meet '.$r['name'].' from '.$r['company'].' — '.$url) }}" target="_blank" rel="noopener" data-track="share"><span class="i" style="color:#25d366">{!! $wa !!}</span>WhatsApp</a>
    <a href="https://www.facebook.com/sharer/sharer.php?u={{ rawurlencode($url) }}" target="_blank" rel="noopener" data-track="share"><span class="i" style="color:#1877f2">{!! $ico('facebook', 22) !!}</span>Facebook</a>
    <a href="https://www.linkedin.com/sharing/share-offsite/?url={{ rawurlencode($url) }}" target="_blank" rel="noopener" data-track="share"><span class="i" style="color:#0a66c2">{!! $ico('linkedin', 22) !!}</span>LinkedIn</a>
    <a href="https://twitter.com/intent/tweet?url={{ rawurlencode($url) }}&text={{ rawurlencode($r['name'].' — '.$r['job_title'].' at '.$r['company']) }}" target="_blank" rel="noopener" data-track="share"><span class="i">{!! $ico('x-social', 22) !!}</span>X</a>
    <a href="mailto:?subject={{ rawurlencode($r['name'].' — '.$r['company']) }}&body={{ rawurlencode('I can recommend '.$r['name'].', '.$r['job_title'].' at '.$r['company'].': '.$url) }}" data-track="share"><span class="i">{!! $ico('mail', 22) !!}</span>Email</a>
    <a href="sms:?&body={{ rawurlencode($r['name'].' — '.$url) }}" data-track="share"><span class="i">{!! $ico('sms', 22) !!}</span>SMS</a>
    <button type="button" data-open="qr"><span class="i">{!! $ico('qr', 22) !!}</span>QR code</button>
    <a href="{{ url('/card/'.$card->slug.'/contact.vcf') }}" data-save><span class="i">{!! $ico('user-plus', 22) !!}</span>Save</a>
  </div>
  <div class="linkrow"><span>{{ preg_replace('#^https?://#', '', $url) }}</span><button type="button" id="copyLink">{!! $ico('copy', 15) !!} Copy</button></div>
</div>
<div class="sheet" id="qrSheet" role="dialog" aria-modal="true" aria-labelledby="qrTitle" style="text-align:center">
  <div class="grab"></div>
  <h3 id="qrTitle">Scan to open my card</h3>
  <p class="small" style="margin:0">Hold this up for someone to scan with their phone camera.</p>
  <div class="bigqr" id="qrBig"></div>
  <div style="display:flex;gap:10px;justify-content:center">
    <button class="btn btn-ghost" type="button" id="qrDownload" style="padding:11px 16px;font-size:14px">{!! $ico('download', 17) !!} Download</button>
    <button class="btn btn-primary" type="button" data-close style="padding:11px 22px;font-size:14px">Done</button>
  </div>
</div>
<div class="toast" id="toast" role="status"></div>

<script src="/assets/vendor/qrcode.js" defer></script>
<script>
(function () {
  var SLUG = @json($card->slug), URL_ = @json($url), NAME = @json($r['name']), PREVIEW = @json($preview), WA = @json($waIntl);
  var $ = function (s, el) { return (el || document).querySelector(s); };
  var $$ = function (s, el) { return Array.prototype.slice.call((el || document).querySelectorAll(s)); };

  function track(e) {
    if (PREVIEW) return;
    try { navigator.sendBeacon('/card/' + SLUG + '/track', new Blob([e], { type: 'text/plain' })); } catch (_) {}
  }
  $$('[data-track]').forEach(function (a) { a.addEventListener('click', function () { track(a.getAttribute('data-track')); }); });

  function toast(msg) { var t = $('#toast'); t.textContent = msg; t.classList.add('on'); clearTimeout(toast.h); toast.h = setTimeout(function () { t.classList.remove('on'); }, 2200); }

  // Sheets (share / QR)
  var bg = $('#sheetBg');
  function open(id) { closeAll(); $(id).classList.add('open'); bg.classList.add('open'); }
  function closeAll() { $$('.sheet.open').forEach(function (s) { s.classList.remove('open'); }); bg.classList.remove('open'); }
  bg.addEventListener('click', closeAll);
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeAll(); });
  $$('[data-close]').forEach(function (b) { b.addEventListener('click', closeAll); });
  $$('[data-open="qr"]').forEach(function (b) { b.addEventListener('click', function () { open('#qrSheet'); }); });
  $$('[data-share]').forEach(function (b) {
    b.addEventListener('click', function () {
      if (navigator.share && /Android|iPhone|iPad|iPod/i.test(navigator.userAgent)) {
        navigator.share({ title: NAME, text: 'Meet ' + NAME + ' — ' + @json($r['job_title'].' at '.$r['company']), url: URL_ }).then(function () { track('share'); }).catch(function () {});
      } else open('#shareSheet');
    });
  });
  $('#copyLink').addEventListener('click', function () {
    (navigator.clipboard ? navigator.clipboard.writeText(URL_) : Promise.reject()).then(function () { toast('Link copied'); track('share'); }, function () { prompt('Copy this link', URL_); });
  });

  // QR codes (drawn on the phone — nothing is sent anywhere)
  var qrSvg = '';
  function drawQr() {
    if (!window.qrcode) return setTimeout(drawQr, 80);
    var q = window.qrcode(0, 'M'); q.addData(URL_ + '?src=qr'); q.make();
    qrSvg = q.createSvgTag({ cellSize: 6, margin: 1, scalable: true });
    $('#qrSmall').innerHTML = qrSvg; $('#qrBig').innerHTML = qrSvg;
  }
  window.addEventListener('load', drawQr);
  $('#qrDownload').addEventListener('click', function () {
    var img = new Image(), c = document.createElement('canvas'), size = 1024;
    img.onload = function () {
      c.width = c.height = size + 120; var x = c.getContext('2d');
      x.fillStyle = '#fff'; x.fillRect(0, 0, c.width, c.height); x.drawImage(img, 60, 60, size, size);
      var a = document.createElement('a'); a.download = SLUG + '-qr.png'; a.href = c.toDataURL('image/png'); a.click();
    };
    img.src = 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(qrSvg.replace('<svg ', '<svg width="' + size + '" height="' + size + '" '));
  });

  // Save contact
  $$('[data-save]').forEach(function (a) { a.addEventListener('click', function () { setTimeout(function () { toast('Contact downloaded — open it to add to your phone'); }, 400); }); });

  // Bio "read more"
  var bio = $('#bio'), more = $('#bioMore');
  if (bio && more) {
    requestAnimationFrame(function () { if (bio.scrollHeight > bio.clientHeight + 4) more.hidden = false; });
    more.addEventListener('click', function () { bio.classList.remove('clamp'); more.hidden = true; });
  }

  // Video: load the player only when tapped (keeps the card fast)
  var v = $('#video');
  if (v) v.addEventListener('click', function () {
    v.innerHTML = '<iframe src="' + v.getAttribute('data-src') + '" allow="autoplay; encrypted-media; picture-in-picture" allowfullscreen title="Intro video"></iframe>';
  }, { once: true });

  // "I'm interested" on a listing → enquiry form about that listing
  $$('[data-listing]').forEach(function (b) {
    b.addEventListener('click', function () {
      track('listing');
      $('#listingId').value = b.getAttribute('data-listing');
      $('#aboutTitle').textContent = 'About: ' + b.getAttribute('data-title');
      $('#aboutListing').classList.add('on');
      var buy = $('input[name="intent"][value="buy"]'); if (buy) buy.checked = true;
      $('#areaBudget').style.display = 'none';
      $('#enquire').scrollIntoView({ behavior: 'smooth' });
      setTimeout(function () { $('#fName').focus({ preventScroll: true }); }, 500);
    });
  });
  $('#clearListing').addEventListener('click', function () { $('#listingId').value = ''; $('#aboutListing').classList.remove('on'); $('#areaBudget').style.display = ''; });

  // Enquiry form → CRM lead
  var form = $('#leadForm'), err = $('#formErr'), btn = $('#sendBtn');
  form.addEventListener('submit', function (e) {
    e.preventDefault();
    err.style.display = 'none';
    var d = new FormData(form);
    if (!String(d.get('name') || '').trim()) return showErr('Please tell us your name.', '#fName');
    if (!String(d.get('phone') || '').trim() && !String(d.get('email') || '').trim()) return showErr('Please give a phone number or an email address so ' + @json($r['first_name']) + ' can get back to you.', '#fPhone');
    if (PREVIEW) return showErr('This is a preview — the form works on your live card.');
    btn.disabled = true; btn.style.opacity = .7; btn.lastChild.textContent = ' Sending…';
    fetch('/card/' + SLUG + '/lead', { method: 'POST', headers: { Accept: 'application/json' }, body: d })
      .then(function (res) { return res.json().then(function (j) { return { ok: res.ok, status: res.status, j: j }; }); })
      .then(function (r) {
        if (!r.ok) {
          var first = r.j && r.j.errors ? Object.values(r.j.errors)[0][0] : null;
          throw new Error(first || (r.status === 429 ? 'Too many messages — please try again in a minute.' : (r.j && r.j.message) || 'Something went wrong.'));
        }
        $('#doneMsg').textContent = r.j.message;
        var wa = $('#doneWa');
        if (wa) wa.href = 'https://wa.me/' + WA + '?text=' + encodeURIComponent('Hi, it\'s ' + String(d.get('name')).trim() + '. I just sent you an enquiry from your digital business card.');
        form.style.display = 'none'; $('#done').style.display = 'block';
        $('#enquire').scrollIntoView({ behavior: 'smooth', block: 'center' });
      })
      .catch(function (x) { showErr(x.message || 'Could not send — check your connection and try again.'); })
      .then(function () { btn.disabled = false; btn.style.opacity = 1; btn.lastChild.textContent = ' Send message'; });
  });
  function showErr(m, focus) { err.textContent = m; err.style.display = 'block'; if (focus) $(focus).focus(); }

  // Bond calculator
  function calc() {
    var p = +$('#cPrice').value || 0, dep = +$('#cDep').value || 0, r = (+$('#cRate').value || 0) / 1200, n = (+$('#cYears').value || 0) * 12, loan = Math.max(0, p - dep);
    var m = n ? (r ? loan * r / (1 - Math.pow(1 + r, -n)) : loan / n) : 0;
    var R = function (x) { return 'R ' + Math.round(x).toLocaleString('en-ZA').replace(/,/g, ' '); };
    $('#cOut').textContent = R(m) + ' pm';
    $('#cIncome').textContent = 'Gross household income needed: about ' + R(m / 0.3) + ' pm';
  }
  ['#cPrice', '#cDep', '#cRate', '#cYears'].forEach(function (s) { $(s).addEventListener('input', calc); }); calc();

  // Gentle reveal + count-up as sections scroll into view
  var io = 'IntersectionObserver' in window ? new IntersectionObserver(function (es) {
    es.forEach(function (e) {
      if (!e.isIntersecting) return;
      e.target.classList.add('in'); io.unobserve(e.target);
      $$('[data-count]', e.target).forEach(function (b) {
        var to = +b.getAttribute('data-count'), t0 = performance.now();
        (function step(t) { var k = Math.min(1, (t - t0) / 900); b.textContent = Math.round(to * (1 - Math.pow(1 - k, 3))); if (k < 1) requestAnimationFrame(step); })(t0);
      });
    });
  }, { threshold: .12 }) : null;
  $$('.reveal').forEach(function (el) { io ? io.observe(el) : el.classList.add('in'); });
})();
</script>
</body>
</html>
