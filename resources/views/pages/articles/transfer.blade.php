@extends('layouts.auth')

@section('title', 'Transférer l\'annonce')

@section('content')
<div>
    <h2 class="h5 mb-3">Transférer l'annonce</h2>
    <p class="text-muted small mb-3">{{ $article->titre }}</p>
    @if(session('error'))
        <div class="alert alert-danger">{{ session('error') }}</div>
    @endif
    <form method="POST" action="{{ route('articles.doTransfer', $article) }}">
        @csrf
        <div class="mb-3">
            <label for="email" class="form-label">Email du compte qui recevra l'annonce</label>
            <input type="email" name="email" id="email" class="form-control @error('email') is-invalid @enderror" value="{{ old('email') }}" required autocomplete="off">
            @error('email')<div class="invalid-feedback">{{ $message }}</div>@enderror
        </div>
        <div class="d-flex gap-2">
            <button type="submit" class="btn btn-primary">Transférer</button>
            <a href="{{ route('mes_annonces') }}" class="btn btn-outline-secondary">Annuler</a>
        </div>
    </form>
</div>
@endsection
