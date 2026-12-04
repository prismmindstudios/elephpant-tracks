@extends('account-layout')
@section('title', 'My trails')
@section('content')
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
        <h1>My trails</h1>
        <form method="post" action="{{ route('logout', absolute: false) }}">
            @csrf
            <button class="btn btn-outline-secondary" type="submit">Sign out</button>
        </form>
    </div>
    <div class="d-flex flex-wrap gap-3">
        <a href="{{ route('home', absolute: false) }}">Create a trail</a>
        @if (!auth()->user()->google_subject && config('services.google.client_id') && config('services.google.client_secret') && config('services.google.redirect'))
            <form data-human-check method="get" action="{{ route('account.google', absolute: false) }}"><button type="submit" class="btn btn-link p-0">Connect Google</button></form>
        @endif
    </div>
    @forelse ($saved as $code => $trail)
        <section class="card my-3">
            <div class="card-body">
                <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
                    <h2 class="h5 mb-0"><a href="{{ route('trails.show', (string) $code, false) }}">Trail {{ $code }}</a></h2>
                    <a class="btn btn-sm btn-outline-primary" href="{{ route('trails.photos.add', (string) $code, false) }}">Add photos</a>
                    @include('partials.trail-visibility', ['private' => ($trail['visibility'] ?? 'public') === 'private'])
                </div>
                <div class="d-flex flex-wrap gap-2 mb-2 align-items-end justify-content-between">
                    <form data-human-check method="post" action="{{ route('trails.visibility', (string) $code, false) }}" class="d-flex flex-wrap gap-2 align-items-end">
                        @csrf
                        @method('PATCH')
                        <div>
                            <label class="form-label small mb-1" for="visibility-{{ $code }}">Visibility</label>
                            <select class="form-select form-select-sm" id="visibility-{{ $code }}" name="visibility">
                                <option value="public" @selected(($trail['visibility'] ?? 'public') === 'public')>Public (anyone with the link)</option>
                                <option value="private" @selected(($trail['visibility'] ?? 'public') === 'private')>Private (only you)</option>
                            </select>
                        </div>
                        <button class="btn btn-sm btn-outline-secondary" type="submit">Save visibility</button>
                    </form>
                    <form data-human-check method="post" action="{{ route('trails.delete', (string) $code, false) }}" onsubmit="return confirm('Permanently delete this trail and its photos?')">
                        @csrf
                        @method('DELETE')
                        <button class="btn btn-sm btn-outline-danger" type="submit">Delete trail</button>
                    </form>
                </div>
                <ul class="list-group list-group-flush">
                    @forelse ($trail['photos'] as $photo)
                        <li class="list-group-item d-flex justify-content-between align-items-center gap-3">
                            <a class="text-break" href="{{ route('trails.photo', [(string) $code, $photo['index']], false) }}">{{ $photo['name'] }}</a>
                            <form data-human-check method="post" action="{{ route('trails.photos.delete', [(string) $code, $photo['index']], false) }}" onsubmit="return confirm('Delete this photo from the trail?')">
                                @csrf
                                @method('DELETE')
                                <button class="btn btn-sm btn-outline-danger" type="submit">Delete photo</button>
                            </form>
                        </li>
                    @empty
                        <li class="list-group-item">No photos remain on this trail.</li>
                    @endforelse
                </ul>
            </div>
        </section>
    @empty
        <p class="mt-3">You don’t have any saved trails yet.</p>
    @endforelse
    <section class="border-top mt-4 pt-4">
        <h2 class="h5">Delete account</h2>
        <p>This permanently deletes your account, all saved trails, and their photos.</p>
        <form data-human-check method="post" action="{{ route('account.delete', absolute: false) }}" class="d-flex gap-2 flex-wrap align-items-end">
            @csrf
            @method('DELETE')
            <div>
                <label class="form-label" for="delete-confirmation">Type DELETE to confirm</label>
                <input class="form-control" id="delete-confirmation" name="confirmation" required pattern="DELETE" autocomplete="off">
            </div>
            <button class="btn btn-danger" type="submit">Delete account</button>
        </form>
    </section>
@endsection
