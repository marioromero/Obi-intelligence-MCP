<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Authorize OBI MCP pilot client</title>
</head>
<body>
<main>
    <h1>Authorize {{ $client->name }}</h1>
    <p>Signed in as: {{ $user->email }}</p>

    <h2>Requested permission</h2>
    <ul>
        @foreach ($scopes as $scope)
            <li>{{ $scope->description }} ({{ $scope->id }})</li>
        @endforeach
    </ul>

    <form method="POST" action="{{ route('passport.authorizations.deny') }}">
        @csrf
        @method('DELETE')
        <input type="hidden" name="state" value="">
        <input type="hidden" name="client_id" value="{{ $client->id }}">
        <input type="hidden" name="auth_token" value="{{ $authToken }}">
        <button type="submit">Deny</button>
    </form>

    <form method="POST" action="{{ route('passport.authorizations.approve') }}">
        @csrf
        <input type="hidden" name="state" value="">
        <input type="hidden" name="client_id" value="{{ $client->id }}">
        <input type="hidden" name="auth_token" value="{{ $authToken }}">
        <button type="submit">Approve</button>
    </form>
</main>
</body>
</html>
