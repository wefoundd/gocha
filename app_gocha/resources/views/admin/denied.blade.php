@extends('admin.layout')
@section('title', 'Not allowed')
@section('content')
    <h1>Not allowed</h1>
    <div class="card">
        <p>Your role cannot open this page or do this action.</p>
        <p class="muted small">Needed: <code>{{ $permission }}</code>. This attempt was recorded.</p>
        <p><a href="{{ route('admin.dashboard') }}">Back to the dashboard</a></p>
    </div>
@endsection
