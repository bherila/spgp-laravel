@extends('layouts.app')

@section('title', 'Confidentiality agreement')

@section('content')
  <div class="mx-auto max-w-md px-4 py-16">
    <h1 class="text-2xl font-semibold">Before you continue</h1>
    <form method="POST" action="{{ route('agreement.accept') }}" class="mt-6 space-y-6">
      @csrf
      <label class="flex items-start gap-3 text-sm">
        <input type="checkbox" name="agreement" value="1" required class="mt-1">
        <span>I agree to keep the details of this program confidential. It may be shared privately with friends and family but must never be shared publicly or posted on social media.</span>
      </label>
      @error('agreement')
        <p class="text-sm text-destructive">{{ $message }}</p>
      @enderror
      <button type="submit" class="rounded-md bg-primary px-4 py-2 text-primary-foreground">Continue</button>
    </form>
  </div>
@endsection
