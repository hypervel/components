<!doctype html>
<html lang="en"><head><title>Authorize application</title></head><body>
<h1>Authorize {{ $client->name }}</h1>
<p>Signed in as {{ $user->email }}. Return to {{ $redirectUri }}.</p>
<ul>@foreach ($scopes as $scope)<li>{{ $scope->description }}</li>@endforeach</ul>
<form method="post" action="{{ route('passport.authorizations.approve') }}">
    @csrf
    <input type="hidden" name="auth_token" value="{{ $authToken }}">
    <button id="approve" type="submit">Approve</button>
</form>
<form method="post" action="{{ route('passport.authorizations.deny') }}">
    @csrf
    @method('DELETE')
    <input type="hidden" name="auth_token" value="{{ $authToken }}">
    <button id="deny" type="submit">Deny</button>
</form>
</body></html>
