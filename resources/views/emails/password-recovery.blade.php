<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><title>{{ $subject }}</title></head>
<body style="background:#f7fff7;color:#173c42;font:16px/1.6 Arial,sans-serif;padding:24px">
    <main style="max-width:540px;margin:auto;background:#fff;padding:24px;border-radius:12px">
        <strong style="color:#1a535c">SmartRental</strong>
        <h1 style="font-size:24px">{{ $subject }}</h1>
        <p>{{ $message }}</p>
        @if ($link)
            <p><a href="{{ $link }}" style="display:inline-block;padding:10px 16px;background:#1a535c;color:#fff;border-radius:6px">Reset Password</a></p>
            <p>This link expires in {{ $minutes }} minutes.</p>
        @endif
        <p>{{ $guidance }}</p>
    </main>
</body>
</html>
