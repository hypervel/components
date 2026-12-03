<!doctype html>
<html lang="en"><head><title>Confirm password</title></head><body>
<h1 id="authentication-required">Confirm password</h1>
<form method="post" action="{{ route('password.confirm') }}">
    @csrf
    <label>Password <input name="password" type="password" required></label>
    <button id="confirm" type="submit">Confirm</button>
</form>
</body></html>
