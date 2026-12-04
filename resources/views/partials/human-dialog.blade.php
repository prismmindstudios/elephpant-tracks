<dialog id="human-dialog" class="human-dialog" aria-labelledby="human-title"
        data-url="{{ route('human.show', absolute: false) }}"
        data-verified="{{ session(\App\Http\Middleware\RequireHuman::SESSION_KEY) === true ? 'yes' : 'no' }}">
    <h2 id="human-title" class="h5">Verify you’re human</h2>
    <p class="small text-secondary">One check covers uploads and account changes for this session.</p>
    <div class="human-frame"></div>
    <form method="dialog"><button class="btn btn-outline-secondary" type="submit">Cancel</button></form>
</dialog>
@if (session(\App\Http\Middleware\RequireHuman::SESSION_KEY) !== true)
    <noscript><p class="container">Enable JavaScript to verify uploads and account changes.</p></noscript>
@endif
<script defer src="{{ asset('human-check.js') }}?v={{ filemtime(public_path('human-check.js')) }}"></script>
