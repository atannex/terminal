{{-- <x-terminal />: atannex/terminal's screen. resources/js builds it inside the div from data-terminal. --}}
@if ($assets)
<link rel="stylesheet" href="{{ \Atannex\Terminal\View\Components\Terminal::assetUrl('terminal.css') }}">
<script type="module" src="{{ \Atannex\Terminal\View\Components\Terminal::assetUrl('terminal.js') }}"></script>
@endif
<div {{ $attributes->class(['atx-terminal', 'atx-terminal--fill' => $fill]) }}
    style="{{ $fill ? '' : '--atx-height: '.$height.';' }}"
    data-terminal="{{ json_encode($payload, JSON_UNESCAPED_SLASHES) }}">
    <noscript>{{ __('The terminal needs JavaScript.') }}</noscript>
</div>
