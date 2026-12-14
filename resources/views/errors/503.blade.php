@extends('errors.layout')

@section('title', 'Be right back')
@section('code', '503 · Service unavailable')
@section('icon')
    <svg width="38" height="38" viewBox="0 0 24 24" fill="currentColor"><path d="M13 2 4.5 13.5H11L10 22l8.5-11.5H12L13 2z"/></svg>
@endsection
@section('heading', "We're plugging back in")
@section('message', "We're doing some quick work behind the scenes. Your cart and account are safe, and this page will reload on its own.")

@section('body')
    <div class="retry" role="status" aria-live="polite">
        <span id="retry-text">Trying again shortly…</span>
        <div class="bar"><span id="retry-bar"></span></div>
    </div>
    <button type="button" class="btn" onclick="location.replace(location.href)">Try now</button>
    @if ($wa = preg_replace('/\D+/', '', (string) config('app.support_whatsapp')))
        <a class="help" href="https://wa.me/{{ $wa }}" target="_blank" rel="noopener">Need help? Chat with us on WhatsApp →</a>
    @endif
@endsection

@push('scripts')
    @include('errors.partials.retry-script')
@endpush
