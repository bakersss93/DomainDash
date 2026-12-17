<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Opening {{ $label }}…</title>
</head>
<body style="font-family: system-ui, sans-serif; padding: 2rem;">
    {{-- A page's form-action CSP also covers the redirects after a form submission, so the sign-in URL is opened by navigation, not by a redirect. --}}
    <p>Opening {{ $label }}… If nothing happens, <a href="{{ $url }}" rel="noopener noreferrer">continue here</a>.</p>
    <script @nonce>location.replace({!! \Illuminate\Support\Js::from($url) !!});</script>
</body>
</html>
