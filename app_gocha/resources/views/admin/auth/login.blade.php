@extends('admin.layout')
@section('title', 'Sign in')
@section('main-class', 'narrow')
@section('content')
    <h1>Sign in</h1>
    <form method="post" action="{{ route('admin.login.store') }}" class="card" autocomplete="off">
        @csrf
        <label for="email">Email</label>
        <input id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="username">
        <label for="password">Password</label>
        <input id="password" name="password" type="password" required autocomplete="current-password">
        <button type="submit">Continue</button>
    </form>
    <p class="muted small">Staff only. Every sign-in and action is recorded.</p>
@endsection
