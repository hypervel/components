@props(['title' => 'default'])
<div {{ $attributes }}>{{ $title }}|{{ $slot }}|{{ $dataFoo ?? 'hidden' }}</div>
