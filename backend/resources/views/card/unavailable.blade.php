<!DOCTYPE html>
<html lang="en-ZA">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Card not available · {{ $company->company_name }}</title>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700&display=swap" rel="stylesheet">
<style>
  body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; background: linear-gradient(160deg, #1c1a19, {{ $bp['primary'] }}); font-family: 'Plus Jakarta Sans', system-ui, sans-serif; color: #1c1a19; padding: 16px; box-sizing: border-box; }
  .card { background: #fff; border-radius: 22px; padding: 32px 26px; max-width: 400px; width: 100%; text-align: center; box-shadow: 0 30px 80px rgba(0,0,0,.3); }
  img { width: 170px; height: auto; margin-bottom: 20px; }
  h1 { font-size: 20px; margin: 0 0 8px; }
  p { color: #6b6660; font-size: 14.5px; line-height: 1.6; margin: 0 0 18px; }
  a.btn { display: inline-block; background: {{ $bp['primary'] }}; color: #fff; text-decoration: none; font-weight: 700; padding: 12px 20px; border-radius: 12px; margin: 4px; }
</style>
</head>
<body>
  <div class="card">
    <img src="/branding/logo" alt="{{ $company->company_name }}">
    <h1>This business card isn't available</h1>
    <p>The agent may have moved on or changed their link. Our team will gladly help you with buying, selling or renting.</p>
    @if ($company->company_website)<a class="btn" href="{{ $company->company_website }}">Visit {{ $company->company_name }}</a>@endif
    @if ($company->company_phone)<a class="btn" href="tel:{{ preg_replace('/[^0-9+]/', '', $company->company_phone) }}" style="background:#1c1a19">Call the office</a>@endif
  </div>
</body>
</html>
