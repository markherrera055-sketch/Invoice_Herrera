@php
    use App\Services\Ops\OpsAccess;
    $can = fn ($a) => in_array($a, $opsAbilities ?? [], true);
    $is = fn (...$patterns) => request()->routeIs(...$patterns) ? 'active' : '';
    $nav = [
        'Overview' => [
            ['Billing Dashboard', 'ops.dashboard', 'ops.dashboard', 'dashboard.view'],
        ],
        'Customers' => [
            ['Customer Accounts', 'ops.customers.index', ['ops.customers.index', 'ops.customers.show'], 'customers.view'],
            ['Register Customer', 'ops.customers.create', 'ops.customers.create', 'customers.manage'],
        ],
        'Quotations' => [
            ['Billing Jobs', 'ops.jobs.index', 'ops.jobs.*', 'billing.view'],
            ['Quotation Templates', 'ops.templates.index', 'ops.templates.*', 'templates.manage'],
        ],
        'Invoices & Payments' => [
            ['Payment Monitoring', 'ops.billing.index', 'ops.billing.*', 'billing.view'],
            ['Official Receipts', 'ops.receipts.index', 'ops.receipts.*', 'billing.view'],
        ],
        'Integration' => [
            ['Integration Events', 'ops.integrations.index', ['ops.integrations.index', 'ops.integrations.show'], 'integrations.view'],
            ['Akaunting Sync', 'ops.akaunting.index', 'ops.akaunting.*', 'integrations.view'],
            ['API Reference', 'ops.integrations.api', 'ops.integrations.api', 'integrations.view'],
        ],
        'Administration' => [
            ['Users & Roles', 'ops.admin.users', 'ops.admin.users', 'admin.users'],
            ['Settings', 'ops.admin.settings', 'ops.admin.settings', 'admin.users'],
            ['Audit Log', 'ops.admin.audit', 'ops.admin.audit', 'audit.view'],
        ],
    ];
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('title', 'Billing') · PCFix Billing</title>
    <link rel="stylesheet" href="{{ asset('css/pcfix-ops.css') }}?v=1">
</head>
<body>
<input type="checkbox" id="nav-toggle" hidden>
<div class="shell">
    <aside class="sidebar" aria-label="Main navigation">
        <div class="brand">
            <span class="brand-mark" aria-hidden="true">PC</span>
            <span>PCFix Billing<small>{{ $opsCompany->present()->name() }}</small></span>
        </div>
        <nav class="nav">
            @foreach ($nav as $group => $items)
                @php $visible = array_filter($items, fn ($i) => collect((array) $i[3])->contains(fn ($a) => $can($a))); @endphp
                @if ($visible)
                    <div class="nav-group">{{ $group }}</div>
                    @foreach ($visible as [$label, $route, $pattern])
                        <a href="{{ route($route) }}" class="{{ $is(...(array) $pattern) }}">{{ $label }}</a>
                    @endforeach
                @endif
            @endforeach
            <div class="nav-group">Invoice Ninja</div>
            <a href="{{ url('/') }}" target="_blank" rel="noopener">Open main admin app ↗</a>
        </nav>
        <div class="nav-foot">
            <div>{{ $opsUser->present()->name() }}</div>
            <div class="muted" style="color:#8b93a3">{{ OpsAccess::roleLabel($opsCompanyUser) }}</div>
        </div>
    </aside>

    <div class="main">
        <header class="topbar">
            <label for="nav-toggle" class="btn btn-sm menu-toggle" aria-label="Open menu">☰</label>
            @if (in_array('billing.view', $opsAbilities ?? [], true))
            <form method="GET" action="{{ route('ops.billing.index') }}" class="no-print" role="search" style="flex:0 1 320px">
                <input type="hidden" name="bucket" value="unpaid">
                <input type="search" name="q" placeholder="Search invoice no., job ref, customer…" aria-label="Search open invoices">
            </form>
            @endif
            <div class="spacer"></div>
            @if (($opsCompanies ?? collect())->count() > 1)
                <form method="POST" action="{{ route('ops.company.switch') }}">
                    @csrf
                    <select name="company_id" onchange="this.form.submit()" aria-label="Switch company">
                        @foreach ($opsCompanies as $c)
                            <option value="{{ $c->id }}" @selected($c->id === $opsCompany->id)>{{ $c->present()->name() }}</option>
                        @endforeach
                    </select>
                </form>
            @endif
            <details class="bell">
                <summary aria-label="Notifications">🔔 @if ($opsUnread)<span class="dot">{{ $opsUnread }}</span>@endif</summary>
                <div class="panel">
                    @forelse ($opsNotifications as $n)
                        <a class="item {{ $n->read_at ? '' : 'unread' }}" href="{{ $n->url ?: route('ops.notifications') }}">
                            <strong>{{ $n->title }}</strong><br><small>{{ \Illuminate\Support\Str::limit($n->body, 110) }} · {{ $n->created_at->diffForHumans() }}</small>
                        </a>
                    @empty
                        <div class="empty">No notifications yet.</div>
                    @endforelse
                    <div style="display:flex;justify-content:space-between;padding:8px 14px">
                        <a href="{{ route('ops.notifications') }}">View all</a>
                        <form method="POST" action="{{ route('ops.notifications.read') }}">@csrf<button class="btn btn-sm">Mark all read</button></form>
                    </div>
                </div>
            </details>
            <form method="POST" action="{{ route('ops.logout') }}">@csrf<button class="btn btn-sm">Sign out</button></form>
        </header>

        <main class="content">
            @if (session('ops_success'))
                <div class="alert alert-success" role="status">{{ session('ops_success') }}</div>
            @endif
            @if ($errors->any())
                <div class="alert alert-error" role="alert">
                    <ul>@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                </div>
            @endif
            @yield('content')
        </main>
    </div>
</div>
<div class="chart-tip" id="chart-tip" role="tooltip"></div>
<script>
// Shared hover tooltip for SVG / bar charts (elements with data-tip).
(function () {
  var tip = document.getElementById('chart-tip');
  document.addEventListener('mousemove', function (e) {
    var el = e.target.closest('[data-tip]');
    if (!el) { tip.style.display = 'none'; return; }
    tip.textContent = el.getAttribute('data-tip');
    tip.style.display = 'block';
    var x = e.clientX + 14, y = e.clientY + 14;
    if (x + tip.offsetWidth > window.innerWidth - 8) x = e.clientX - tip.offsetWidth - 14;
    tip.style.left = x + 'px'; tip.style.top = y + 'px';
  });
  document.addEventListener('mouseleave', function () { tip.style.display = 'none'; });
  // Confirm destructive / irreversible actions.
  document.addEventListener('submit', function (e) {
    var msg = e.target.getAttribute('data-confirm');
    if (msg && !window.confirm(msg)) e.preventDefault();
  });
})();
</script>
@stack('scripts')
</body>
</html>
