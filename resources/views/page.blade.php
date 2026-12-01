{{-- The full-screen terminal (PageController@index): tabs of live sessions, or command mode where the host allows no background shell. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="dark">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('Terminal') }} · {{ request()->getHost() }}</title>
    <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' rx='7' fill='%230b0d12'/%3E%3Cpath d='M8 11l6 5-6 5' stroke='%237aa2ff' stroke-width='3' fill='none' stroke-linecap='round' stroke-linejoin='round'/%3E%3Cpath d='M16 22h8' stroke='%23e6e8ee' stroke-width='3' stroke-linecap='round'/%3E%3C/svg%3E">
</head>
<body class="atx-page">
    <x-terminal :tabs="true" :fill="true" />
</body>
</html>
