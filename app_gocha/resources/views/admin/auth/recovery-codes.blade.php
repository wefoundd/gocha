@extends('admin.layout')
@section('title', 'Recovery codes')
@section('main-class', 'narrow')
@section('content')
    <h1>Save your recovery codes</h1>
    <div class="card">
        <p><b>These are shown only now.</b> Keep them in a password manager. Each one signs you in once if you lose your phone.</p>
        <ul class="codes mono">
            @foreach ($codes as $code)
                <li>{{ $code }}</li>
            @endforeach
        </ul>
        <p><a href="{{ route('admin.dashboard') }}">I saved them. Continue</a></p>
    </div>
@endsection
