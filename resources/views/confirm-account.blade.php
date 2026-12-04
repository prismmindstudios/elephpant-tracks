@extends('account-layout')
@section('title', 'Confirm your email')
@section('content')
    <h1>Confirm your email</h1>
    <p>Continue to sign in as <strong>{{ $email }}</strong>.</p>
    <form data-human-check method="post" action="{{ route('account.activate', $token, false) }}">
        @csrf
        <button class="btn btn-brand" type="submit">Verify email and sign in</button>
    </form>
@endsection
