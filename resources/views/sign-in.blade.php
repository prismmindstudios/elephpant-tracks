@extends('account-layout')
@section('title', 'Sign up or sign in')
@section('content')
    <h1>Sign up or sign in</h1>
    <p>Keep your trails beyond 72 hours and manage their photos from your account.</p>
    @if (config('services.google.client_id') && config('services.google.client_secret') && config('services.google.redirect'))
        <form data-human-check method="get" action="{{ route('account.google', absolute: false) }}"><button type="submit" class="btn btn-outline-secondary mb-4">Continue with Google</button></form>
    @endif
    <form data-human-check method="post" action="{{ route('account.email', absolute: false) }}" class="d-grid gap-3">
        @csrf
        <div>
            <label class="form-label" for="email">Email address</label>
            <input class="form-control" id="email" name="email" type="email" autocomplete="email" value="{{ old('email') }}" maxlength="254" required>
        </div>
        <div><button class="btn btn-brand" type="submit">Email me a sign-in link</button></div>
    </form>
@endsection
