<!DOCTYPE html>
<html lang="en">
<head>
  <title>Martian Republic - Civic identity move</title>
  <meta name="robots" content="noindex, nofollow">
  <meta name="referrer" content="no-referrer">
  @include('partials.public-head')
  <style>
    .cm-label { font-family: var(--mr-font-display); font-size: 12px; letter-spacing: 1px; text-transform: uppercase; color: var(--mr-text-faint); margin: 0 0 4px; }
    .cm-addr { font-family: var(--mr-font-mono); font-size: 15px; color: var(--mr-text); word-break: break-all; margin: 0 0 18px; }
    .cm-addr.cm-new { color: var(--mr-cyan); }
    .cm-meta { font-size: 14px; color: var(--mr-text-dim); margin: 0 0 6px; word-break: break-word; }
    .cm-actions { display: flex; gap: 12px; margin-top: 28px; flex-wrap: wrap; }
    .cm-actions form { flex: 1 1 220px; margin: 0; }
  </style>
</head>

<body class="mr-theme">

  @include('partials.public-nav')

  <div class="mr-page-header">
    <div class="container">
      <h1>
        @switch($state)
          @case('open') Confirm your civic move @break
          @case('confirmed') Your civic identity has moved @break
          @case('cancelled') Nothing was moved @break
          @default Civic identity move
        @endswitch
      </h1>
    </div>
  </div>

  <div class="mr-content">
    <div class="container">
      <div class="mr-form-card" style="max-width: 680px; margin: 0 auto;">

        @if ($state === 'invalid')
          <div class="mr-alert mr-alert-error">This link is not valid.</div>
          <p>Check that you opened the whole link from the email. If you need help, write to <a href="mailto:hello@marscoinfoundation.org">hello@marscoinfoundation.org</a>.</p>
        @else

          @if ($state === 'open')
            <p>A request was made in the Martian Republic app to move the civic identity of your account to a new address. Check that the new address below is the one your app shows.</p>
          @elseif ($state === 'confirmed')
            <div class="mr-alert mr-alert-success">Done. Your civic identity now lives at the new address.</div>
            <p>Every app sign-in to your account has been ended. Sign in again in the app with your new wallet. We have sent you an email about the change.</p>
          @elseif ($state === 'cancelled')
            <div class="mr-alert mr-alert-error">Your civic identity was <strong>not</strong> moved.</div>
            <p>We have ended every app sign-in to your account. Someone may hold the key of your old wallet. Please write to the Marscoin Foundation at <a href="mailto:hello@marscoinfoundation.org">hello@marscoinfoundation.org</a> so we can help you secure your account.</p>
          @elseif ($state === 'expired')
            <div class="mr-alert mr-alert-error">This link has expired. Nothing was moved.</div>
            <p>If you still want to move your civic identity, start again in the app. If you did not ask for this, press <em>This wasn't me</em> below.</p>
          @elseif ($state === 'confirmed_before')
            <div class="mr-alert mr-alert-success">This move was already confirmed.</div>
            <p>If you did not confirm it, write to <a href="mailto:hello@marscoinfoundation.org">hello@marscoinfoundation.org</a> right away.</p>
          @elseif ($state === 'unavailable')
            <div class="mr-alert mr-alert-error">The move could not be completed. Nothing was changed.</div>
            <p>Your account or the new address changed since the request was made. Start again in the app, or write to <a href="mailto:hello@marscoinfoundation.org">hello@marscoinfoundation.org</a>.</p>
          @else
            <div class="mr-alert mr-alert-error">This request is no longer open. Nothing was moved by this link.</div>
            <p>It was cancelled, or replaced by a newer request. If you did not ask for any of this, write to <a href="mailto:hello@marscoinfoundation.org">hello@marscoinfoundation.org</a>.</p>
          @endif

          <div style="margin-top: 24px;">
            <p class="cm-label">{{ $state === 'confirmed' || $state === 'confirmed_before' ? 'Old address' : 'Current civic address' }}</p>
            <p class="cm-addr">{{ $move->old_address }}</p>
            <p class="cm-label">New address</p>
            <p class="cm-addr cm-new">{{ $move->new_address }}</p>
            <p class="cm-meta">Requested {{ $move->created_at->utc()->format('j M Y, H:i') }} UTC</p>
            @if ($move->requested_user_agent)
              <p class="cm-meta">Device: {{ \Illuminate\Support\Str::limit($move->requested_user_agent, 120) }}</p>
            @endif
            @if ($move->requested_ip)
              <p class="cm-meta">Network address: {{ $move->requested_ip }}</p>
            @endif
          </div>

          @if ($state === 'open')
            <p style="margin-top: 20px;">Confirming makes the new address your civic identity and signs you out of the app everywhere. It does not move any coins. If you did not ask for this, do not confirm.</p>
            <div class="cm-actions">
              <form method="POST" action="/civic/move/{{ $token }}/confirm">
                @csrf
                <button type="submit" class="mr-btn mr-btn-primary">Confirm move</button>
              </form>
              <form method="POST" action="/civic/move/{{ $token }}/cancel">
                @csrf
                <button type="submit" class="mr-btn mr-btn-outline">This wasn't me</button>
              </form>
            </div>
          @elseif ($state === 'expired')
            <div class="cm-actions">
              <form method="POST" action="/civic/move/{{ $token }}/cancel">
                @csrf
                <button type="submit" class="mr-btn mr-btn-outline">This wasn't me</button>
              </form>
            </div>
          @endif

        @endif

      </div>
    </div>
  </div>

  @include('partials.public-footer')

</body>
</html>
