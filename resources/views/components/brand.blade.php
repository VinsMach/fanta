@props(['href' => '/'])
<a href="{{ $href }}" {{ $attributes->class('brand-lockup') }}>
  <img src="{{ asset('img/logo.svg') }}?v=2" alt="" width="36" height="36" />
  <span>Astario</span>
</a>
