<html lang="en" class="no-js">
<head>
    <title>Marscoin Wallet</title>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="">
    <meta name="author" content="">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <link rel="stylesheet"
        href="https://fonts.googleapis.com/css?family=Open+Sans:400,400italic,600,600italic,800,800italic">
    <link rel="stylesheet" href="https://fonts.googleapis.com/css?family=Oswald:400,300,700">
    <link href="https://fonts.googleapis.com/css2?family=Courier+Prime:wght@700&family=Orbitron:wght@500&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="/assets/wallet/css/font-awesome.min.css">
    <link rel="stylesheet" href="/assets/wallet/css/bootstrap.min.css">
    <link rel="stylesheet" href="/assets/wallet/css/mvpready-admin.css">
    <link rel="stylesheet" href="/assets/wallet/css/mvpready-flat.css">
    <link rel="shortcut icon" href="/assets/favicon.ico">
    @livewireStyles
</head>

<body onload="close()" class=" ">
    <div id="wrapper">
        <header class="navbar navbar-inverse" role="banner">
            <div class="container">
                <div class="navbar-header">
                    @include('wallet.header')
                </div> <!-- /.navbar-header -->
                <nav class="collapse navbar-collapse" role="navigation">
                    @include('wallet.navbarleft')
                    @include('wallet.navbarright')
                </nav>
            </div> <!-- /.container -->
        </header>
        @include('wallet.mainnav', array('active'=>'wallet'))
        <div class="content">
            <div class="container">

                <?php if($wallet_open){ ?>
                <div class="portlet">
                    <div class="portlet-body">
                        <h3>
                            Your wallet was disconnected from this browser.
                        </h3>
                    </div>
                </div>
                 <?php }else{ ?>
                <div class="portlet" style="text-align: center; padding: 40px 20px;">
                    <i class="fa fa-lock" style="font-size: 48px; color: var(--mr-text-secondary, #8a8998); margin-bottom: 16px; display: block;"></i>
                    <h3 style="margin-bottom: 12px;">Wallet Required</h3>
                    <p style="color: var(--mr-text-secondary, #8a8998); margin-bottom: 20px;">Please unlock your civic wallet to continue.</p>
                    <a href="/wallet/dashboard/hd" class="btn btn-lg btn-primary"><i class="fa fa-unlock-alt"></i> Unlock Wallet</a>
                </div>
            <?php } ?>    

            </div> <!-- /.container -->
        </div> <!-- .content -->
    </div> <!-- /#wrapper -->
    <footer class="footer">
        @include('footer')
    </footer>
    <script src="/assets/wallet/js/libs/jquery-1.10.2.min.js"></script>
    <script src="/assets/wallet/js/libs/bootstrap.min.js"></script>
    <script src="/assets/wallet/js/mvpready-core.js"></script>
    <script src="/assets/wallet/js/mvpready-admin.js"></script>

    <script>

    $.ajaxSetup({
        headers: {
            'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
        }
    });  

    function close()
    {
        // Clear keys immediately: in every open tab when the user locked,
        // in this tab only when it had no key to begin with.
        if (typeof WalletKey !== 'undefined') {
            @if (($lock_scope ?? 'all') === 'tab')
            WalletKey.clear();
            @else
            WalletKey.lockAll();
            @endif
        }
        try { sessionStorage.removeItem("key"); sessionStorage.removeItem("_allMnemonics"); } catch (e) {}
        localStorage.removeItem("key");
        localStorage.removeItem("Key");
        localStorage.removeItem("wk_enc");

        // Notify server, then redirect
        $.post("/api/closewallet", {}).always(function() {
            window.location.href = "/wallet/dashboard/hd";
        });

        // Fallback redirect if AJAX takes too long
        setTimeout(function() {
            window.location.href = "/wallet/dashboard/hd";
        }, 3000);
    }     


    </script>
    @livewireScripts
</body>

</html>
