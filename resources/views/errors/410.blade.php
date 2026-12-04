@extends('account-layout')
@section('title', 'Trail expired')
@section('content')
    <h1>This trail has expired</h1>
    <p>Guest trails are available for 72 hours.</p>
    <a class="btn btn-brand" href="{{ route('home', absolute: false) }}">Create a new trail</a>
@endsection
