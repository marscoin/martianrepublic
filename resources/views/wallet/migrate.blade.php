{{-- Civic identity: moving it now happens in the app, confirmed by email (CivicMoveService). --}}
<html lang="en" class="no-js">
<head>
    <title>Civic Identity — Martian Republic</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css?family=Open+Sans:400,400italic,600,600italic,800,800italic">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css?family=Oswald:400,300,700">
    <link href="https://fonts.googleapis.com/css2?family=Courier+Prime:wght@700&family=Orbitron:wght@500&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/wallet/css/font-awesome.min.css">
    <link rel="stylesheet" href="/assets/wallet/css/bootstrap.min.css">
    <link rel="stylesheet" href="/assets/wallet/css/mvpready-admin.css?v=2">
    <link rel="stylesheet" href="/assets/wallet/css/mvpready-flat.css">
    <link rel="shortcut icon" href="/assets/favicon.ico">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" crossorigin="anonymous" referrerpolicy="no-referrer" />
    <style>
    body { background: var(--mr-void, #06060c) !important; color: var(--mr-text, #e0dfe6); }
    .migrate-page { min-height: 100vh; display: flex; flex-direction: column; }
    .migrate-page .content { flex: 1; }
    .migrate-steps { display: flex; gap: 4px; margin-bottom: 32px; }
    .migrate-step-dot { flex: 1; height: 4px; border-radius: 2px; background: var(--mr-border, rgba(255,255,255,0.06)); transition: background 0.4s; }
    .migrate-step-dot.active { background: var(--mr-mars, #c84125); }
    .migrate-step-dot.done { background: var(--mr-green, #34d399); }
    .migrate-card { background: var(--mr-surface, #12121e); border: 1px solid var(--mr-border, rgba(255,255,255,0.06)); border-radius: 12px; padding: 32px; max-width: 600px; margin: 0 auto 24px; animation: migrateFadeIn 0.4s ease-out both; }
    .migrate-title { font-family: 'Orbitron', sans-serif; font-size: 14px; font-weight: 700; letter-spacing: 1.5px; text-transform: uppercase; color: #fff; margin-bottom: 20px; }
    .migrate-label { font-family: 'JetBrains Mono', monospace; font-size: 10px; letter-spacing: 1.5px; text-transform: uppercase; color: var(--mr-text-dim, #8a8998); margin-bottom: 6px; }
    .migrate-addr { font-family: 'JetBrains Mono', monospace; font-size: 12px; color: var(--mr-cyan, #00e4ff); word-break: break-all; padding: 12px 16px; border-radius: 8px; background: var(--mr-dark, #0c0c16); border: 1px solid var(--mr-border, rgba(255,255,255,0.06)); margin-bottom: 16px; }
    .migrate-balance { font-family: 'Orbitron', sans-serif; font-size: 20px; font-weight: 700; color: #fff; }
    .migrate-balance .unit { font-size: 11px; font-weight: 400; color: var(--mr-text-dim, #8a8998); margin-left: 4px; }
    .migrate-warning { background: rgba(200,65,37,0.08); border: 1px solid rgba(200,65,37,0.2); border-radius: 8px; padding: 16px; margin: 16px 0; font-family: 'JetBrains Mono', monospace; font-size: 11px; line-height: 1.7; color: var(--mr-mars, #c84125); }
    .migrate-warning i { margin-right: 6px; }
    .migrate-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; width: 100%; padding: 14px 24px; border-radius: 8px; border: none; font-family: 'JetBrains Mono', monospace; font-size: 11px; font-weight: 500; letter-spacing: 1.5px; text-transform: uppercase; cursor: pointer; transition: all 0.2s; }
    .migrate-btn-primary { background: var(--mr-mars, #c84125); color: #fff; }
    .migrate-btn-primary:hover { background: #d94e30; box-shadow: 0 4px 20px rgba(200,65,37,0.35); }
    .migrate-btn-primary:disabled { opacity: 0.4; cursor: not-allowed; box-shadow: none; }
    .migrate-btn-secondary { background: transparent; color: var(--mr-text-dim, #8a8998); border: 1px solid var(--mr-border, rgba(255,255,255,0.06)); }
    .migrate-btn-secondary:hover { border-color: rgba(255,255,255,0.15); color: #fff; }
    .migrate-btn-success { background: var(--mr-green, #34d399); color: #06060c; }
    .migrate-btn-success:hover { background: #3ee8a8; }
    .seed-grid { display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px; margin: 16px 0; }
    .seed-word { background: var(--mr-dark, #0c0c16); border: 1px solid var(--mr-border, rgba(255,255,255,0.06)); border-radius: 6px; padding: 10px 8px; text-align: center; font-family: 'JetBrains Mono', monospace; font-size: 12px; color: #fff; }
    .seed-word .num { font-size: 9px; color: var(--mr-text-faint, #5a5968); margin-right: 4px; }
    .migrate-input { width: 100%; padding: 12px 16px; border-radius: 8px; background: var(--mr-dark, #0c0c16) !important; border: 1px solid rgba(255,255,255,0.1); color: #fff; font-family: 'JetBrains Mono', monospace; font-size: 13px; transition: border-color 0.2s; }
    .migrate-input:focus { border-color: var(--mr-cyan, #00e4ff); outline: none; box-shadow: 0 0 0 3px rgba(0,228,255,0.08); }
    .migrate-input::placeholder { color: var(--mr-text-faint, #5a5968); }
    .migrate-check { display: flex; align-items: center; gap: 10px; margin: 16px 0; font-family: 'JetBrains Mono', monospace; font-size: 11px; color: var(--mr-text-dim, #8a8998); cursor: pointer; }
    .migrate-check input[type="checkbox"] { width: 18px; height: 18px; accent-color: var(--mr-mars, #c84125); cursor: pointer; }
    .migrate-arrow { text-align: center; padding: 12px 0; font-size: 20px; color: var(--mr-mars, #c84125); }
    .migrate-error { color: var(--mr-mars, #c84125); font-family: 'JetBrains Mono', monospace; font-size: 11px; margin-top: 8px; display: none; }
    .migrate-spinner { display: none; text-align: center; padding: 20px; }
    .migrate-spinner i { font-size: 24px; color: var(--mr-mars, #c84125); }
    .migrate-spinner-text { font-family: 'JetBrains Mono', monospace; font-size: 10px; letter-spacing: 1.5px; text-transform: uppercase; color: var(--mr-text-dim, #8a8998); margin-top: 8px; }
    .migrate-success-icon { width: 80px; height: 80px; border-radius: 50%; margin: 0 auto 20px; background: rgba(52,211,153,0.12); border: 2px solid var(--mr-green, #34d399); display: flex; align-items: center; justify-content: center; font-size: 32px; color: var(--mr-green, #34d399); animation: migrateSuccessPop 0.5s ease-out both; }
    .migrate-history { margin-top: 24px; }
    .migrate-history-item { background: var(--mr-dark, #0c0c16); border: 1px solid var(--mr-border, rgba(255,255,255,0.06)); border-radius: 8px; padding: 12px 16px; margin-bottom: 8px; font-family: 'JetBrains Mono', monospace; font-size: 11px; }
    .footer { border-top: 1px solid var(--mr-border, rgba(255,255,255,0.06)); padding: 20px 0; background: var(--mr-void, #06060c); }
    @keyframes migrateFadeIn { from { opacity: 0; transform: translateY(12px); } to { opacity: 1; transform: translateY(0); } }
    @keyframes migrateSuccessPop { 0% { transform: scale(0.5); opacity: 0; } 60% { transform: scale(1.1); } 100% { transform: scale(1); opacity: 1; } }
    @media (max-width: 767px) { .migrate-card { padding: 20px; margin: 0 8px 24px; } .seed-grid { grid-template-columns: repeat(2, 1fr); } }
    </style>
    @livewireStyles
</head>
<body class="migrate-page">
    <div id="wrapper">
        <header class="navbar navbar-inverse" role="banner">
            <div class="container">
                <div class="navbar-header">@include('wallet.header')</div>
                <nav class="collapse navbar-collapse" role="navigation">
                    @include('wallet.navbarleft')
                    @include('wallet.navbarright')
                </nav>
            </div>
        </header>
        @include('wallet.mainnav', ['active' => 'wallet'])

        <div class="content">
            <div class="container">
                <div class="migrate-card" style="margin-top: 24px;">
                    <div class="migrate-title"><i class="fa fa-shield-halved" style="color: var(--mr-mars); margin-right: 8px;"></i> Your Civic Identity</div>
                    <div class="migrate-label">Current Civic Address</div>
                    <div class="migrate-addr" id="current-civic-addr">{{ $civic_wallet->public_addr ?? '—' }}</div>
                    <div class="migrate-label">Current Balance</div>
                    <div style="margin-bottom: 16px;">
                        <span class="migrate-balance" id="current-balance">—</span>
                        <span class="migrate-balance"><span class="unit">MARS</span></span>
                    </div>
                    @if (session('civic_notice'))
                    <div class="migrate-warning">
                        <i class="fa fa-exclamation-triangle"></i>
                        {{ session('civic_notice') }}
                    </div>
                    @endif
                    <div class="migrate-warning" style="color: var(--mr-text, #e0dfe6);">
                        <i class="fa fa-mobile-screen" style="color: var(--mr-mars, #c84125);"></i>
                        To move your civic identity to a new wallet, open the Martian Republic app and choose <strong>Move to a new wallet</strong>. The move takes effect only after you confirm it from a link we email to you. It can no longer be done on this website.
                    </div>
                    <a href="/wallet/dashboard/hd" class="migrate-btn migrate-btn-secondary" style="text-decoration: none;"><i class="fa fa-arrow-left"></i> Back to wallets</a>
                    @if ($migrations && count($migrations) > 0)
                    <div class="migrate-history">
                        <div class="migrate-label" style="margin-top: 16px;">Move History</div>
                        @foreach ($migrations as $m)
                        <div class="migrate-history-item">
                            <div style="color: var(--mr-text-faint);">{{ $m->created_at ? \Carbon\Carbon::parse($m->created_at)->format('Y-m-d H:i') : '' }} · {{ $m->status }}</div>
                            <div><span style="color: var(--mr-text-dim);">From:</span> <span style="color: var(--mr-cyan);">{{ \Illuminate\Support\Str::limit($m->old_address, 16) }}</span></div>
                            <div><span style="color: var(--mr-text-dim);">To:</span> <span style="color: var(--mr-green, #34d399);">{{ \Illuminate\Support\Str::limit($m->new_address, 16) }}</span></div>
                        </div>
                        @endforeach
                    </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
    <footer class="footer">@include('footer')</footer>

    <script src="/assets/wallet/js/dist/my_bundle.js"></script>
    @include('partials.mars-tx')
    <script src="/assets/wallet/js/libs/jquery-1.10.2.min.js"></script>
    <script src="/assets/wallet/js/libs/bootstrap.min.js"></script>
    <script src="/assets/wallet/js/mvpready-core.js"></script>
    <script src="/assets/wallet/js/mvpready-admin.js"></script>
    <script type="text/javascript">
    (function() {
        var civicAddr = @json($civic_wallet->public_addr ?? '');
        if (!civicAddr) return;
        fetch('/api/balance/' + encodeURIComponent(civicAddr))
            .then(function(r) { return r.json(); })
            .then(function(d) { document.getElementById('current-balance').textContent = parseFloat(d.balance || 0).toFixed(4); })
            .catch(function() {});
    })();
    </script>
    @livewireScripts
</body>
</html>
