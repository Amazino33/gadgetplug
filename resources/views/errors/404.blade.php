@extends('errors.layout')

@section('title', 'Page not found')
@section('code', '404 · Not found')
@section('icon')
    <svg width="38" height="38" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 2v6M15 2v6M6 8h12v3a6 6 0 0 1-12 0V8zM12 17v5"/></svg>
@endsection
@section('heading', "This page isn't plugged in")
@section('message', "We couldn't find what you were looking for. It may have moved, sold out, or the link has a typo.")

@section('body')
    <a class="btn" href="/">Go to homepage</a>
    <button type="button" class="btn ghost" onclick="history.length > 1 ? history.back() : location.assign('/')">Go back</button>
@endsection
