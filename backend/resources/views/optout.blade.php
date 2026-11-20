<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Email preferences · {{ $company }}</title>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;700&display=swap" rel="stylesheet">
<style>
  body { margin: 0; background: #faf8f6; color: #1c1a19; font-family: 'Plus Jakarta Sans', 'Segoe UI', sans-serif; }
  .wrap { max-width: 480px; margin: 0 auto; padding: 48px 16px; }
  .card { background: #fff; border: 1px solid #e8e3e0; border-radius: 14px; padding: 28px; }
  img { width: 180px; max-width: 60%; height: auto; display: block; margin: 0 auto 24px; }
  h1 { font-size: 20px; margin: 0 0 10px; }
  p { font-size: 14.5px; line-height: 1.6; color: #3f3b38; margin: 0 0 14px; }
  textarea { width: 100%; box-sizing: border-box; border: 1px solid #e8e3e0; border-radius: 8px; padding: 10px 12px; font: inherit; font-size: 14px; min-height: 80px; }
  button { margin-top: 14px; width: 100%; padding: 12px; border: 0; border-radius: 10px; background: {{ $bp['primary'] }}; color: #fff; font: inherit; font-weight: 700; font-size: 15px; cursor: pointer; }
  .muted { font-size: 12.5px; color: #6b6660; margin-top: 16px; }
</style>
</head>
<body>
<div class="wrap">
  <img src="/branding/logo" alt="{{ $company }}">
  <div class="card">
    @if (! $client && ! $test)
      <h1>Link not recognised</h1>
      <p>This opt-out link isn't valid any more. To stop receiving our messages, reply "STOP" to any email from us and we'll remove you.</p>
    @elseif ($done)
      <h1>You've been unsubscribed</h1>
      <p>{{ $test ? 'This was a test link — nothing was changed.' : 'You will no longer receive marketing messages from '.$company.'. Thank you for letting us know.' }}</p>
      <p>We'll still contact you about any property transaction you're busy with.</p>
    @else
      <h1>Stop marketing messages?</h1>
      <p>Hi {{ $client->firstName() }}, click below and {{ $company }} will stop sending you marketing emails (new listings, newsletters, birthday and anniversary messages).</p>
      <form method="post">
        @csrf
        <label for="reason" style="font-size:13px;font-weight:600;color:#6b6660">Anything you'd like to tell us? (optional)</label>
        <textarea id="reason" name="reason" maxlength="500"></textarea>
        <button type="submit">Unsubscribe me</button>
      </form>
      <p class="muted">Under the Protection of Personal Information Act (POPIA) you may opt out at any time. Your request is recorded and actioned immediately.</p>
    @endif
  </div>
</div>
</body>
</html>
