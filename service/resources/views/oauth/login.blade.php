<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>OBI MCP pilot login</title>
</head>
<body>
<main>
    <h1>OBI MCP synthetic pilot</h1>
    <p>Sign in with the isolated synthetic pilot identity.</p>

    @if ($errors->any())
        <ul role="alert">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif

    <form method="POST" action="{{ route('login.store') }}">
        @csrf
        <p>
            <label for="email">Email</label>
            <input id="email" name="email" type="email" value="{{ old('email') }}" required autocomplete="username">
        </p>
        <p>
            <label for="password">Password</label>
            <input id="password" name="password" type="password" required autocomplete="current-password">
        </p>
        <button type="submit">Sign in</button>
    </form>
</main>
</body>
</html>
