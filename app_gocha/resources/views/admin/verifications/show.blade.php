@extends('admin.layout')
@section('title', 'Verification #'.$submission->id)
@section('content')
    <p class="small"><a href="{{ route('admin.verifications') }}">← Verifications</a></p>
    <h1>Verification #{{ $submission->id }} @include('admin.partials.status', ['status' => $submission->status])</h1>

    <div class="card">
        <dl class="facts">
            <dt>Type</dt><dd>{{ $submission->type === 'business_listing' ? 'Business document (3-03)' : 'Identity document' }}</dd>
            @if ($submission->type === 'business_listing')
                <dt>Business</dt>
                <dd>@if ($submission->businessListing)<a href="{{ route('admin.businesses.show', $submission->businessListing) }}">{{ $submission->businessListing->name }}</a> @include('admin.partials.status', ['status' => $submission->businessListing->status])@else deleted @endif</dd>
                <dt>Owner</dt>
                <dd>@if ($submission->businessListing?->owner)<a href="{{ route('admin.users.show', $submission->businessListing->owner->id) }}">{{ $submission->businessListing->owner->username ?? $submission->businessListing->owner->email ?? '#'.$submission->businessListing->owner->id }}</a>@else — @endif</dd>
            @else
                <dt>Person</dt>
                <dd>@if ($submission->user)<a href="{{ route('admin.users.show', $submission->user->id) }}">{{ $submission->user->username ?? $submission->user->email ?? $submission->user->phone ?? '#'.$submission->user->id }}</a>@else deleted @endif</dd>
            @endif
            <dt>Sent</dt><dd class="mono">{{ $submission->created_at?->format('Y-m-d H:i') }} UTC</dd>
            @if ($submission->reviewed_at)
                <dt>Decided</dt><dd>{{ $submission->reviewed_at->format('Y-m-d H:i') }} UTC @if ($submission->reviewer) by {{ $submission->reviewer->email ?? $submission->reviewer->username }}@endif</dd>
            @endif
            @if ($submission->rejection_reason)<dt>Reason</dt><dd>{{ $submission->rejection_reason }}</dd>@endif
        </dl>
    </div>

    <h2>Document</h2>
    <div class="card doc">
        @if (! $documentUrl)
            <p class="muted">No document file is stored for this request.</p>
        @elseif ($isImage)
            <img src="{{ $documentUrl }}" alt="Verification document {{ $submission->id }}">
        @elseif ($isPdf)
            <p><a href="{{ $documentUrl }}" target="_blank" rel="noopener noreferrer">Open the PDF</a> (opens in a new tab).</p>
        @else
            <p><a href="{{ $documentUrl }}">Download the document</a> ({{ $contentType }}: the browser cannot show it in the page).</p>
        @endif
        <p class="muted small">Private file. The link works for {{ $ttlMinutes }} minutes and only for a signed-in admin. Each opening is in the audit log.</p>
    </div>

    @if ($submission->status === 'pending')
        <h2>Decision</h2>
        <div class="actions">
            <form method="post" action="{{ route('admin.verifications.approve', $submission) }}" class="card">
                @csrf
                <b>Approve</b>
                <p class="muted small">Marks the {{ $submission->type === 'business_listing' ? 'business' : 'person' }} as verified.</p>
                <button type="submit">Approve</button>
            </form>
            <form method="post" action="{{ route('admin.verifications.reject', $submission) }}" class="card">
                @csrf
                <label for="reason">Reject: reason (they see it and can send a new document)</label>
                <textarea id="reason" name="reason" required maxlength="1000">{{ old('reason') }}</textarea>
                <button type="submit" class="danger">Reject</button>
            </form>
        </div>
    @endif
@endsection
