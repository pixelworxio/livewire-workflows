<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Log in</title>
</head>
<body>
    <form method="post" action="/login">
        @csrf
        <button type="submit">Log in</button>
    </form>
</body>
</html>
