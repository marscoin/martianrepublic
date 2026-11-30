<!DOCTYPE html>
<html lang="en">
<head>
  <title>Martian Republic - Login</title>
  @include('partials.public-head')
  @livewireStyles
  <style>
    .mr-qr-toggle-btn {
      position: absolute;
      top: 16px;
      right: 16px;
      background: rgba(255,255,255,0.04);
      border: 1px solid var(--mr-border-bright);
      border-radius: 8px;
      width: 40px;
      height: 40px;
      display: flex;
      align-items: center;
      justify-content: center;
      cursor: pointer;
      color: var(--mr-text-dim);
      transition: all 0.25s ease;
      padding: 0;
      font-size: 16px;
    }
    .mr-qr-toggle-btn:hover {
      color: var(--mr-cyan);
      border-color: rgba(0,228,255,0.3);
      background: var(--mr-cyan-dim);
    }
    .mr-form-card { position: relative; }
    .mr-form-check {
      display: flex;
      align-items: center;
      gap: 8px;
      color: var(--mr-text-dim);
      font-size: 14px;
    }
    .mr-form-check input[type="checkbox"] {
      width: 16px;
      height: 16px;
      accent-color: var(--mr-mars);
      cursor: pointer;
    }
    /* Footer should reach the bottom: drop the 48px tail padding and let the
       footer take up any slack so it sits flush even when the card is short. */
    .mr-auth-page { padding-bottom: 0; }
    .mr-auth-page > .mr-footer { margin-top: auto; }
    /* "or" divider between the email sign-in and the wallet-login button. */
    .mr-login-or {
      display: flex;
      align-items: center;
      gap: 12px;
      margin: 18px 0;
      color: var(--mr-text-faint, #5a5968);
      font-size: 12px;
      letter-spacing: 0.5px;
      text-transform: uppercase;
    }
    .mr-login-or::before,
    .mr-login-or::after {
      content: "";
      flex: 1;
      height: 1px;
      background: var(--mr-border-bright, rgba(255,255,255,0.1));
    }
    /* Tint the outline button cyan to match the QR/secure accent. */
    .mr-wallet-login-btn {
      color: var(--mr-cyan, #00e4ff);
      border-color: rgba(0,228,255,0.35);
      text-transform: none;
    }
    .mr-wallet-login-btn:hover {
      color: var(--mr-cyan, #00e4ff);
      border-color: var(--mr-cyan, #00e4ff);
      background: var(--mr-cyan-dim, rgba(0,228,255,0.08));
      box-shadow: 0 0 24px rgba(0,228,255,0.15);
    }
  </style>
</head>

<body class="mr-theme">

  @include('partials.public-nav')

  <div class="mr-auth-page">
    <div class="mr-auth-content">
      <div style="width: 100%; max-width: 480px;">

        <form method="POST" action="{{ route('login') }}">
          @csrf

          {{-- ===== LOGIN FORM CARD (Front) ===== --}}
          <div id="cardFront" class="mr-form-card">
            <h2>Welcome Back</h2>
            <p class="mr-form-sub">Sign in to the Martian Republic</p>

            @if(Session::has('message'))
              <div class="mr-alert mr-alert-success">
                <strong>{{ Session::get('message') }}</strong>
              </div>
            @endif

            <x-auth-validation-errors class="mr-alert mr-alert-error" :errors="$errors" />

            <div class="mr-form-group">
              <label for="login-email">Email</label>
              <input type="text" name="email" id="login-email" placeholder="Enter your email" tabindex="1">
            </div>

            <div class="mr-form-group">
              <label for="login-password">Password</label>
              <input type="password" name="password" id="login-password" placeholder="Enter your password" tabindex="2">
            </div>

            <div class="mr-form-row">
              <label class="mr-form-check">
                <input type="checkbox" name="remember" tabindex="3"> Remember me
              </label>
              <a href="{{ route('password.request') }}">Forgot Password?</a>
            </div>

            <button type="submit" class="mr-btn mr-btn-primary" tabindex="4">
              Sign In <i class="fa fa-arrow-right"></i>
            </button>

            <div class="mr-login-or"><span>or</span></div>

            <button type="button" id="flip-btn" class="mr-btn mr-btn-outline mr-wallet-login-btn" tabindex="5">
              <i class="fa fa-qrcode"></i> Log in with your Martian wallet
            </button>

            <div class="mr-form-footer">
              Don't have an account? <a href="{{ route('register') }}">Create an account</a>
            </div>
          </div>

        </form>

        {{-- ===== QR LOGIN CARD (Back) ===== --}}
        <div id="cardBack" class="mr-qr-card" style="display:none;">
          <button type="button" id="flip-btn4" class="mr-qr-toggle-btn" title="Back to login form">
            <i class="fa fa-arrow-left"></i>
          </button>

          <h2>QR Login</h2>
          <p class="mr-qr-desc">
            Scan with the Martian Republic Mobile App to securely log in.
          </p>

          <div class="mr-qr-wrap">
            @livewire('q-r-login')
          </div>

          <div class="mr-qr-secured">
            <img src="/assets/landing/img/secured.avif" alt="Secured">
            <span>Biometrically &amp;<br>Cryptographically Secured</span>
          </div>

          <div style="margin-top:18px;">
            <div style="font-family:'JetBrains Mono',monospace; font-size:11px; letter-spacing:0.5px; color:var(--mr-text-faint,#5a5968); text-align:center; margin-bottom:10px;">
              NEED THE APP? SCAN THE CODE WITH IT, OR GET IT HERE
            </div>
            <div style="display:flex; gap:8px;">
              <a href="https://apps.apple.com/us/app/martianrepublic/id6480416861" target="_blank" rel="noopener"
                 style="flex:1; display:flex; align-items:center; justify-content:center; gap:8px; padding:10px 12px; background:var(--mr-dark,#0c0c16); border:1px solid var(--mr-border-bright,rgba(255,255,255,0.1)); border-radius:6px; text-decoration:none;">
                <i class="fa-brands fa-apple" style="font-size:18px; color:#fff;"></i>
                <div>
                  <div style="font-family:'JetBrains Mono',monospace; font-size:8px; color:var(--mr-text-faint,#5a5968); letter-spacing:0.5px;">Download on</div>
                  <div style="font-family:'Orbitron',sans-serif; font-size:10px; font-weight:600; color:#fff;">App Store</div>
                </div>
              </a>
              <a href="https://play.google.com/store/apps/details?id=io.bytewallet.bytewallet" target="_blank" rel="noopener"
                 style="flex:1; display:flex; align-items:center; justify-content:center; gap:8px; padding:10px 12px; background:var(--mr-dark,#0c0c16); border:1px solid var(--mr-border-bright,rgba(255,255,255,0.1)); border-radius:6px; text-decoration:none;">
                <i class="fa-brands fa-android" style="font-size:18px; color:var(--mr-green,#34d399);"></i>
                <div>
                  <div style="font-family:'JetBrains Mono',monospace; font-size:8px; color:var(--mr-text-faint,#5a5968); letter-spacing:0.5px;">Get it on</div>
                  <div style="font-family:'Orbitron',sans-serif; font-size:10px; font-weight:600; color:#fff;">Google Play</div>
                </div>
              </a>
            </div>
          </div>

          <div class="mr-form-footer">
            No account yet? <a href="{{ route('register') }}">Sign up with MartianRepublic Mobile App</a>
          </div>
        </div>

      </div>
    </div>

    @include('partials.public-footer')
  </div>

  <script src="https://cdnjs.cloudflare.com/ajax/libs/jquery/3.7.1/jquery.min.js"></script>
  @livewireScripts

  <script>
    const front = document.getElementById('cardFront');
    const back = document.getElementById('cardBack');
    const btn = document.getElementById('flip-btn');
    const btn4 = document.getElementById('flip-btn4');

    function handleFlip() {
      // Toggle the cards explicitly. The back card carries an inline
      // display:none, which a class alone can't override, so set display
      // directly or the flip lands on an empty screen.
      const goingToBack = (front.style.display !== 'none');
      front.style.display = goingToBack ? 'none' : '';
      back.style.display = goingToBack ? '' : 'none';
      back.classList.toggle('visible', goingToBack);
    }

    if (btn) btn.addEventListener('click', handleFlip);
    if (btn4) btn4.addEventListener('click', handleFlip);
  </script>

  <script>
    let currentSid = '';

    document.addEventListener('DOMContentLoaded', () => {
      window.Livewire && window.Livewire.on('sidUpdated', (data) => {
        currentSid = data[0].sid;
      });

      const checkAuthStatus = () => {
        if (!currentSid) return;

        // The code is bound to this browser's session; no sid in the URL.
        fetch('/api/checkauth', { credentials: 'same-origin' })
          .then(response => response.json())
          .then(data => {
            if (data.authenticated) {
              window.location.href = '/api/wauth';
            }
          })
          .catch(error => console.error('Error checking authentication status:', error));
      };

      setInterval(checkAuthStatus, 5000);
    });
  </script>

</body>
</html>
