<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Verify your SmartRental email</title></head>
<body style="margin:0;background:#f4f7f4;color:#19342f;font-family:Arial,sans-serif;padding:24px">
    <table role="presentation" style="max-width:560px;width:100%;margin:auto;background:white;border:1px solid #cde7df;border-radius:12px">
        <tr><td style="padding:32px">
            <p style="color:#1a535c;font-size:22px;font-weight:bold;margin-top:0">SmartRental</p>
            <h1 style="font-size:24px">Verify your email address</h1>
            <p>Hello {{ $recipientName }},</p>
            <p>Use this six-digit code to verify your email address:</p>
            <p style="font-size:32px;letter-spacing:8px;font-weight:bold;color:#1a535c;background:#e3f8f1;padding:20px;text-align:center">{{ $code }}</p>
            <p>This code expires in <strong>5 minutes</strong>. Only the latest code is valid.</p>
            <p>Never share this code with anyone. If you did not request it, you can ignore this email.</p>
            <p style="font-size:12px;color:#61716c;margin-bottom:0">Smart Rental Marketplace System with Liveability Score</p>
        </td></tr>
    </table>
</body>
</html>
