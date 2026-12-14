@extends('errors.layout')

@section('title', 'Something went wrong')
@section('code', '500 · Server error')
@section('icon')
    <svg width="38" height="38" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 9v4M12 17h.01"/><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/></svg>
@endsection
@section('heading', 'Something short-circuited')
@section('message', "That one's on us, not you. We've logged the problem. Please give it another try in a moment.")

@section('body')
    <button type="button" class="btn" onclick="location.replace(location.href)">Try again</button>
    <a class="btn ghost" href="/">Go to homepage</a>
@endsection
