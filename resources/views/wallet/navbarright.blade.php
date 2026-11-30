<ul class="nav navbar-nav navbar-right">
  <li>
    <a target="_blank" href="http://marscoin.org/">About Marscoin</a>
  </li>
  <li>
    <a target="_blank" href="/forum/c/1-public-square">Discussion</a>
  </li>
  <li>
    <a href="/academy" target="_blank">Academy</a>
  </li>
  <li class="dropdown">
            <a class="dropdown-toggle" data-toggle="dropdown" href="javascript:;">
             Fund <i class="mainnav-caret"></i> 
             <i class="fa fa-caret-down"></i>
            </a>

                    <ul class="dropdown-menu" role="menu">
                    <li>
                            <a target="_blank" href="https://www.lbank.info/exchange/mars/usdt">
                                <i class="fa fa-area-chart"></i>
                                LBank
                            </a>
                        </li>
                        <li>
                            <a target="_blank" href="https://dex-trade.com/spot/trading/MARSUSDT">
                                <i class="fa fa-area-chart"></i>
                                Dex-Trade
                            </a>
                        </li>
                        <li>
                            <a target="_blank" href="https://www.finexbox.com/market/pair/MARS-BTC.html">
                                <i class="fa fa-area-chart"></i>
                                FinexBox
                            </a>
                        </li>

                    </ul>
                </li>


  @auth
  <li class="dropdown navbar-profile">
    <a class="dropdown-toggle" data-toggle="dropdown" href="javascript:;">
      @php
          $avatarLink = Auth::user()->citizen->avatar_link ?? 'https://martianrepublic.org/assets/citizen/generic_profile.jpg';
      @endphp
      <img src="{{ $avatarLink }}" class="navbar-profile-avatar" alt="">
      <span class="navbar-profile-label">{{ Auth::user()->email }} &nbsp;</span>
      <i class="fa fa-caret-down"></i>
  </a>
    <ul class="dropdown-menu" role="menu">
      <li>
        <a href="#" onclick="event.preventDefault(); document.getElementById('lock-wallet-form').submit();">
          <i class="fa fa-window-close-o"></i>
          &nbsp;&nbsp;Lock Wallet
        </a>
        <form id="lock-wallet-form" method="POST" action="/wallet/dashboard/hd-close" style="display:none">@csrf<input type="hidden" name="scope" id="lock-wallet-scope" value="all"></form>
      </li>
      <li>
        <a href="/logout" onclick="flushLocalStorage();">
          <i class="fa fa-sign-out"></i>
          &nbsp;&nbsp;Logout
        </a>
      </li>
    </ul>
  </li>
  @else
  <li>
    <a href="/login">Sign In</a>
  </li>
  <li>
    <a href="/signup" style="color: #e74c3c;">Become a Citizen</a>
  </li>
  @endauth

</ul>

<script type="text/javascript">
  function flushLocalStorage () {


      // The unlocked wallet, in every open tab, and any copy an earlier
      // version left in localStorage.
      WalletKey.lockAll();

      return
  }
</script>