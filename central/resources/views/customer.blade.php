{{-- T-19 customer panel as a page (no-JavaScript fallback for GET /conversations/{id}/customer). No inline script or style (CSP). --}}
@extends('layouts.app', ['active' => 'inbox'])
@section('title', 'Customer · '.$title)
@section('body') data-page="customer" @endsection
@section('content')
<div class="container-narrow customer-page">
    <header class="conv-header">
        <a href="{{ route('conversations.show', $conversation->id) }}" class="btn btn-secondary btn-icon back-btn" title="Back to conversation"><x-icon name="arrow-left" label="Back to conversation" /></a>
        <div class="conv-title"><h1>{{ $title }}</h1><span class="muted">Customer information</span></div>
        <a class="btn btn-secondary" href="{{ route('conversations.customer', ['conversation' => $conversation->id, 'refresh' => 1]) }}"><x-icon name="refresh" /> Refresh from WHMCS</a>
    </header>
    <section class="customer-panel">
        <div data-panel-content>
            @include('partials.customer-panel', ['panel' => $panel])
        </div>
    </section>
</div>
@endsection
