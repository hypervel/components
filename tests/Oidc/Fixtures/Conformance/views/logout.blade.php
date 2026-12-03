<!doctype html>
<html lang="en"><head><title>Sign out</title></head><body>
<h1>Sign out</h1>
@if ($error)
    <p role="alert">Invalid logout request: {{ $error }}</p>
@else
<form method="post" action="{{ route('oidc.logout.confirm') }}">
    @csrf
    @foreach ($parameters as $name => $value)
        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
    @endforeach
    <button id="logout" type="submit">Sign out</button>
</form>
@endif
</body></html>
