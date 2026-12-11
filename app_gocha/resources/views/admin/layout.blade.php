{{-- Base of every /admin page. Styles are inline with the request's CSP nonce: no asset files, no scripts. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title', 'Admin') · Gocha Admin</title>
    <style nonce="{{ $adminCspNonce ?? '' }}">
        :root { --primary: #1B00D8; --ink: #14142b; --muted: #5d5d78; --line: #dcdce8; --bg: #f5f5fa; --danger: #b3001b; --ok: #0a6b3d; }
        * { box-sizing: border-box; }
        body { margin: 0; font: 15px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: var(--ink); background: var(--bg); }
        a { color: var(--primary); }
        header.bar { background: var(--primary); color: #fff; display: flex; flex-wrap: wrap; align-items: center; gap: 8px 16px; padding: 10px 20px; }
        header.bar a { color: #fff; text-decoration: none; }
        header.bar a:hover, header.bar a.current { text-decoration: underline; }
        header.bar .brand { font-weight: 700; margin-right: 8px; }
        header.bar .spacer { flex: 1; }
        header.bar .soon { opacity: .55; }
        header.bar form { margin: 0; }
        header.bar .tag { background: rgba(255, 255, 255, .2); color: #fff; }
        main { max-width: 1100px; margin: 0 auto; padding: 24px 20px 60px; }
        main.narrow { max-width: 440px; }
        h1 { font-size: 22px; margin: 0 0 16px; }
        h2 { font-size: 17px; margin: 28px 0 10px; }
        .card { background: #fff; border: 1px solid var(--line); border-radius: 10px; padding: 18px; margin-bottom: 16px; }
        .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 12px; }
        .stat b { display: block; font-size: 26px; }
        .muted { color: var(--muted); }
        .small { font-size: 13px; }
        label { display: block; font-weight: 600; margin: 12px 0 4px; }
        input[type=text], input[type=email], input[type=password], input[type=date] { width: 100%; padding: 9px 10px; border: 1px solid var(--line); border-radius: 8px; font: inherit; background: #fff; }
        button { font: inherit; font-weight: 600; padding: 9px 16px; border: 0; border-radius: 8px; background: var(--primary); color: #fff; cursor: pointer; margin-top: 14px; }
        button.link { background: none; color: #fff; padding: 0; margin: 0; font-weight: 400; text-decoration: underline; }
        button.danger { background: var(--danger); }
        .notice, .error { border-radius: 8px; padding: 10px 12px; margin-bottom: 14px; }
        .notice { background: #e8f6ee; color: var(--ok); }
        .error { background: #fdecee; color: var(--danger); }
        table { width: 100%; border-collapse: collapse; background: #fff; border: 1px solid var(--line); }
        th, td { text-align: left; vertical-align: top; padding: 8px 10px; border-bottom: 1px solid var(--line); font-size: 14px; }
        th { background: #eeeef6; }
        code, pre, .mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 13px; }
        pre { white-space: pre-wrap; word-break: break-word; margin: 6px 0 0; }
        .codes { columns: 2; list-style: none; padding: 0; font-size: 16px; }
        .filters { display: grid; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 0 12px; align-items: end; }
        .pager { display: flex; justify-content: space-between; margin-top: 14px; }
        .num { text-align: right; font-variant-numeric: tabular-nums; }
        .tag.bad { background: #fdecee; color: var(--danger); }
        .tag.good { background: #e8f6ee; color: var(--ok); }
        .inline { display: flex; flex-wrap: wrap; gap: 10px; align-items: end; }
        .inline input[type=password] { width: 220px; }
        .tag { display: inline-block; padding: 1px 8px; border-radius: 99px; background: #eeeef6; font-size: 12px; }
        .tag.ok { background: #e8f6ee; color: var(--ok); }
        .tag.warn { background: #fff4dc; color: #7a4b00; }
        .tag.bad { background: #fdecee; color: var(--danger); }
        select, textarea, input[type=number] { width: 100%; padding: 9px 10px; border: 1px solid var(--line); border-radius: 8px; font: inherit; background: #fff; }
        textarea { min-height: 70px; resize: vertical; }
        .actions { display: grid; grid-template-columns: repeat(auto-fill, minmax(260px, 1fr)); gap: 12px; }
        .actions form { margin: 0; }
        .actions .card { margin: 0; }
        .inline-actions { display: flex; flex-wrap: wrap; gap: 8px; }
        .inline-actions form { margin: 0; }
        .inline-actions button { margin-top: 0; padding: 6px 12px; font-size: 13px; }
        .facts { display: grid; grid-template-columns: minmax(140px, 220px) 1fr; gap: 6px 16px; margin: 0; }
        .facts dt { color: var(--muted); }
        .facts dd { margin: 0; word-break: break-word; }
        .tabs { display: flex; flex-wrap: wrap; gap: 6px 14px; margin: 0 0 14px; }
        .tabs a.current { font-weight: 700; text-decoration: none; color: var(--ink); }
        .doc img { display: block; max-width: 100%; max-height: 720px; border: 1px solid var(--line); border-radius: 8px; background: #fff; }
        td.num, th.num { text-align: right; white-space: nowrap; }
        .warnbox { background: #fff4dc; color: #7a4b00; border-radius: 8px; padding: 10px 12px; margin-bottom: 14px; }
    </style>
</head>
<body>
<header class="bar">
    <span class="brand">Gocha Admin</span>
    @isset($adminAccount)
        <a href="{{ route('admin.dashboard') }}">Dashboard</a>
        @foreach (\App\Admin\AdminNav::for($adminAccount) as $page)
            @if ($page['ready'])
                <a href="{{ route($page['route']) }}">{{ $page['label'] }}</a>
            @else
                <span class="soon" title="Not built yet">{{ $page['label'] }}</span>
            @endif
        @endforeach
        <span class="spacer"></span>
        <a href="{{ route('admin.account') }}">{{ $adminAccount->email }}</a>
        <span class="tag">{{ $adminAccount->role }}</span>
        <form method="post" action="{{ route('admin.logout') }}">
            @csrf
            <button type="submit" class="link">Sign out</button>
        </form>
    @endisset
</header>
<main class="@yield('main-class')">
    @if (session('admin_notice'))
        <div class="notice" role="status">{{ session('admin_notice') }}</div>
    @endif
    @if ($errors->any())
        <div class="error" role="alert">
            @foreach ($errors->all() as $message)
                <div>{{ $message }}</div>
            @endforeach
        </div>
    @endif
    @yield('content')
</main>
</body>
</html>
