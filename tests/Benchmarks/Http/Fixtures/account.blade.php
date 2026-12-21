<h1>{{ session('name') }}</h1>
<form method="post" action="{{ request()->url() }}">
    @csrf
    @error('name')<p>{{ $message }}</p>@enderror
</form>
