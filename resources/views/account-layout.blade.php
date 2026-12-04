<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>@yield('title') · ElePHPant Tracks</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}">
    <link rel="stylesheet" href="{{ asset('vendor/bootstrap-5.3.9/bootstrap.min.css') }}">
    <link rel="stylesheet" href="{{ asset('tracks.css') }}?v={{ filemtime(public_path('tracks.css')) }}">
</head>
<body>
    <header class="container py-4">
        <a href="{{ route('home', absolute: false) }}"><img class="wordmark" src="{{ asset('elephpant-tracks-wordmark.png') }}" width="520" height="119" alt="ElePHPant Tracks"></a>
    </header>
    <main class="container pb-5" style="max-width: 740px">
        @if (session('status'))
            <p role="status" class="alert alert-success">{{ session('status') }}</p>
        @endif
        @foreach ($errors->all() as $error)
            <p role="alert" class="alert alert-danger">{{ $error }}</p>
        @endforeach
        @yield('content')
    </main>
    @if (request()->routeIs('login', 'account.confirm', 'account.trails'))
        @include('partials.human-dialog')
    @endif
</body>
</html>
