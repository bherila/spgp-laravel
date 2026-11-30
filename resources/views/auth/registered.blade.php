@extends('layouts.app')

@section('title', 'Account created')

@section('content')
  <div class="mx-auto max-w-md px-4 py-16 text-center">
    <h1 class="text-2xl font-semibold">Your account is created</h1>
    @if ($ready)
      <p class="mt-4 text-muted-foreground">
        Sign in with the email address and password you just chose. We'll email you a code to confirm it's you.
      </p>
      <a href="{{ route('login') }}" class="mt-8 inline-block rounded-md bg-primary px-4 py-2 text-primary-foreground">Continue to sign in</a>
    @else
      <p class="mt-4 text-muted-foreground">
        We're still finishing setting up your sign-in. Please try signing in again in a few minutes.
      </p>
      <a href="{{ route('login') }}" class="mt-8 inline-block rounded-md border px-4 py-2">Sign in</a>
    @endif
  </div>
@endsection
