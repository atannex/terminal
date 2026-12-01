{{-- Before the terminal opens (PageController@confirm): the account's password, as the terminal can change anything on this server. --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="dark">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ __('Confirm your password') }} · {{ __('Terminal') }}</title>
    <link rel="stylesheet" href="{{ \Atannex\Terminal\View\Components\Terminal::assetUrl('terminal.css') }}">
</head>
<body class="atx-page atx-page--center">
    <form method="POST" action="{{ route('terminal.confirm.store') }}" class="atx-card">
        @csrf
        <div class="atx-card__icon" aria-hidden="true">&gt;_</div>
        <h1>{{ __('Confirm your password') }}</h1>
        <p>{{ __('The terminal runs commands on :host. Enter your password to open it.', ['host' => request()->getHost()]) }}</p>
        <label for="password">{{ __('Password') }}</label>
        <input id="password" name="password" type="password" autocomplete="current-password" required autofocus @error('password') aria-invalid="true" aria-describedby="password-error" @enderror>
        @error('password')<p id="password-error" class="atx-error">{{ $message }}</p>@enderror
        <button type="submit">{{ __('Open the terminal') }}</button>
    </form>
</body>
</html>
