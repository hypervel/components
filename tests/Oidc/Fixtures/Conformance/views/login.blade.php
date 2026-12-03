<!doctype html>
<html lang="en"><head><title>Sign in</title></head><body>
<h1>Sign in</h1>
<form method="post" action="{{ route('login') }}">
    @csrf
    <label>Email <input name="email" type="email" required></label>
    <label>Password <input name="password" type="password" required></label>
    <button id="login" type="submit">Sign in</button>
</form>
</body></html>
