{{-- Halaman admin kini di tampilan Next.js (/app). Lihat App\View\PageViewFinder. --}}
@php(\App\Http\Middleware\NextFrontendResponses::carryFlashToApp(request()))
@php($target = \App\Http\Controllers\Frontend\AppShellController::appUrlFor(request()->path(), request()->query()))
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="robots" content="noindex">
    <meta http-equiv="refresh" content="0;url={{ $target }}">
    <title>{{ config('app.name') }}</title>
</head>
<body>
    <p>Membuka <a href="{{ $target }}">{{ $target }}</a></p>
</body>
</html>
