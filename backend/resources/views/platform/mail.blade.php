<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="color-scheme" content="light"><title>{{ $heading }}</title></head>
<body style="margin:0;padding:0;background:#f5f4f1;font-family:'Segoe UI',Helvetica,Arial,sans-serif;color:#18181b">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f5f4f1">
  <tr><td align="center" style="padding:28px 12px">
    <table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width:100%;max-width:600px;background:#fff;border-radius:12px;border:1px solid #e7e5e0">
      @php($logo = is_file(public_path('assets/logo.png')) ? (isset($message) ? $message->embed(public_path('assets/logo.png')) : url('/assets/logo.png')) : null)
      <tr><td style="padding:24px 32px 10px;font-size:15px;font-weight:800;color:#7a1528;border-top:4px solid #7a1528;border-radius:12px 12px 0 0">@if ($logo)<img src="{{ $logo }}" alt="{{ config('platform.product_name') }}" width="190" style="display:block;width:190px;max-width:60%;height:auto;border:0">@else{{ config('platform.product_name') }}@endif</td></tr>
      <tr><td style="padding:6px 32px 8px">
        <h1 style="margin:0 0 14px;font-size:20px;line-height:1.3">{{ $heading }}</h1>
        @foreach ($lines as $line)
          <p style="margin:0 0 12px;font-size:15px;line-height:1.6">{{ $line }}</p>
        @endforeach
        @if ($actionUrl)
          <table role="presentation" cellpadding="0" cellspacing="0" style="margin:18px 0 8px"><tr><td style="background:#7a1528;border-radius:8px">
            <a href="{{ $actionUrl }}" style="display:inline-block;padding:12px 22px;color:#fff;font-weight:700;font-size:15px;text-decoration:none">{{ $actionText ?? 'Open' }}</a>
          </td></tr></table>
          <p style="margin:8px 0 0;font-size:12px;color:#6b6b72;word-break:break-all">{{ $actionUrl }}</p>
        @endif
      </td></tr>
      <tr><td style="padding:18px 32px 24px;font-size:12px;line-height:1.5;color:#6b6b72;border-top:1px solid #f0efeb">
        {{ config('platform.billing.legal_name') }}@if(config('platform.billing.vat_number')) · VAT {{ config('platform.billing.vat_number') }}@endif · {{ config('platform.billing.email') }}
      </td></tr>
    </table>
  </td></tr>
</table>
</body>
</html>
