<!doctype html>
<html lang="en"><head><title>Choose account</title></head><body>
<h1>Choose account</h1>
<form method="post" action="{{ route('passport.authorizations.account.continue') }}">
    @csrf
    <input type="hidden" name="auth_token" value="{{ $authToken }}">
    <button id="continue" type="submit">Continue as {{ $user->email }}</button>
</form>
<form method="post" action="{{ route('passport.authorizations.account.switch') }}">
    @csrf
    <input type="hidden" name="auth_token" value="{{ $authToken }}">
    <button id="switch" type="submit">Use another account</button>
</form>
</body></html>
