@extends('admin.layout')
@section('title', 'Dashboard')
@section('content')
    <h1>Dashboard</h1>
    <div class="grid">
        @foreach ($counts as $label => $value)
            <div class="card stat"><b>{{ number_format($value) }}</b><span class="muted">{{ $label }}</span></div>
        @endforeach
    </div>

    <h2>Pages</h2>
    <div class="grid">
        @foreach ($pages as $page)
            <div class="card">
                @if ($page['ready'])
                    <a href="{{ route($page['route']) }}"><b>{{ $page['label'] }}</b></a>
                @else
                    <b>{{ $page['label'] }}</b> <span class="tag">not built yet</span>
                @endif
                <div class="muted small">{{ $page['about'] }}</div>
            </div>
        @endforeach
    </div>
@endsection
