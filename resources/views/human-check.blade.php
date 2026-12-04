<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <meta name="robots" content="noindex,nofollow">
    <title>Human verification · ElePHPant Tracks</title>
    <style>body { margin: .25rem; font: 1rem system-ui, sans-serif; color: #23143c; } p { margin: .25rem 0 .7rem; } a { color: #553294; }</style>
</head>
<body>
    @if ($verified)
        <p>Verification complete.</p>
        <script>window.parent.postMessage('tracks:human-verified', window.location.origin);</script>
    @else
        @if ($message)
            <p role="alert">{{ $message }}</p>
        @endif
        @if ($ready)
            <form method="post" action="{{ route('human.verify', absolute: false) }}" id="human-form">
                @csrf
                <div id="human-widget" data-key="{{ config('services.recaptcha.site_key') }}"></div>
                <p id="human-status" role="status">Loading the checkbox…</p>
            </form>
            <script>
                const statusText = document.getElementById('human-status');
                function checkUnavailable() {
                    statusText.textContent = 'The checkbox could not load. Check your connection and try again.';
                }
                const loadTimer = setTimeout(checkUnavailable, 12000);
                function showCheckbox() {
                    clearTimeout(loadTimer);
                    statusText.textContent = '';
                    const widget = document.getElementById('human-widget');
                    grecaptcha.render(widget, {
                        sitekey: widget.dataset.key,
                        size: window.innerWidth < 316 ? 'compact' : 'normal',
                        callback() {
                            statusText.textContent = 'Checking your response…';
                            document.getElementById('human-form').requestSubmit();
                        },
                        'expired-callback'() { statusText.textContent = 'The checkbox expired. Please complete it again.'; },
                        'error-callback': checkUnavailable,
                    });
                }
            </script>
            <script src="https://www.google.com/recaptcha/api.js?onload=showCheckbox&amp;render=explicit" async defer onerror="checkUnavailable()"></script>
            <noscript>Enable JavaScript to complete the check.</noscript>
        @endif
        <a href="{{ route('human.show', absolute: false) }}">Reload check</a>
    @endif
</body>
</html>
