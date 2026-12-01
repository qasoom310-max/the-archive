<!doctype html>
<html lang="en">
<body style="margin:0;padding:24px;background:#f4f4f5;font-family:Arial,Helvetica,sans-serif;color:#18181b">
<div style="max-width:560px;margin:0 auto;background:#fff;border-radius:10px;padding:24px">
    <p style="margin:0 0 12px;font-size:15px">{{ $intro }}</p>
    @if (trim($summary) !== '')
        <p style="margin:0 0 6px;font-size:13px;color:#71717a;text-transform:uppercase;letter-spacing:.04em">Summary</p>
        <p style="margin:0 0 16px;font-size:14px;white-space:pre-line;background:#fafafa;border-radius:8px;padding:12px">{{ $summary }}</p>
    @endif
    <table style="width:100%;border-collapse:collapse;font-size:14px">
        @foreach ($facts as $label => $value)
            <tr><td style="padding:6px 0;color:#71717a;width:35%">{{ $label }}</td><td style="padding:6px 0">{{ $value }}</td></tr>
        @endforeach
    </table>
    @if ($url !== '')
        <p style="margin:20px 0 0"><a href="{{ $url }}" style="display:inline-block;background:#f5ef1a;color:#18181b;text-decoration:none;font-weight:bold;padding:10px 16px;border-radius:8px">Open in the ERP</a></p>
    @endif
</div>
</body>
</html>
