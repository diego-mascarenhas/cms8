@extends('emails.layouts.humano')

@section('title', __('Reset Password Notification'))

@section('content')
    <h1>{{ __('Hello!') }}</h1>
    <p class="center">{{ __('You are receiving this email because we received a password reset request for your account.') }}</p>
    <div class="btn-wrap">
        <a href="{{ $resetUrl }}" class="btn btn-secondary">{{ __('Reset Password') }}</a>
    </div>
    <p class="muted">{{ __('This password reset link will expire in :count minutes.', ['count' => $expireMinutes]) }}</p>
    <p class="muted">{{ __('If you did not request a password reset, no further action is required.') }}</p>
    <hr class="divider">
    <p class="muted" style="word-break: break-all; white-space: pre-line;">
        {{ __('If you\'re having trouble clicking the ":actionText" button, copy and paste the URL below
into your web browser:', ['actionText' => __('Reset Password')]) }}
        <br>
        <a href="{{ $resetUrl }}" style="color: #2563eb;">{{ $resetUrl }}</a>
    </p>
@endsection
