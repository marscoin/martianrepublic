<script>
    // The unlocked wallet's secret, for this tab, shared with this user's
    // other tabs on request.
    //
    // It is kept in sessionStorage: it lives while this tab is open, is not
    // written to localStorage (which stays on disk after the browser closes)
    // or to a cookie, and is cleared on lock, on logout, and whenever a page
    // is shown to a signed-out visitor (App\Http\Middleware\ClearWalletStorage).
    //
    // A tab without it asks the site's other open tabs over a BroadcastChannel
    // (same origin only). A tab that has it answers only a request naming the
    // same signed-in user as its own page. Locking or logging out tells every
    // tab to forget it. With no unlocked tab open, ready() resolves to null
    // and the page asks for the password as before.
    //
    // A script running on this origin can still read it while the wallet is
    // unlocked; the content security policy and output escaping are the
    // defence against that.
    window.WalletKey = window.WalletKey || (function() {
        const KEY = "key";
        const ALL = "_allMnemonics";
        const USER = @json(auth()->check() ? (string) auth()->id() : null);
        const CHANNEL = "mr-wallet-key";
        const WAIT_MS = 600;
        // Kept in localStorage by earlier versions of the site.
        const LEGACY = ["key", "Key", "wk_enc", "_walletHashedPw", "_walletHashedPwLegacy", "_allMnemonics"];
        const waiting = {};

        function store() {
            try { return window.sessionStorage; } catch (e) { return null; }
        }
        function clearLegacy() {
            try { LEGACY.forEach(function(k) { window.localStorage.removeItem(k); }); } catch (e) {}
        }
        function forget() {
            const s = store();
            if (s) { s.removeItem(KEY); s.removeItem(ALL); }
            // A key handed over after this must not bring it back.
            Object.keys(waiting).forEach(function(id) { waiting[id](null); });
        }
        clearLegacy();

        let channel = null;
        try { channel = typeof BroadcastChannel === "function" ? new BroadcastChannel(CHANNEL) : null; } catch (e) { channel = null; }

        function getKey() {
            const s = store();
            return s ? s.getItem(KEY) : null;
        }
        function getAll() {
            const s = store();
            try { return JSON.parse((s && s.getItem(ALL)) || "[]"); } catch (e) { return []; }
        }

        if (channel) {
            channel.onmessage = function(event) {
                const m = event.data || {};
                if (m.type === "lock") {
                    forget();
                    return;
                }
                if (!USER || m.user !== USER) {
                    return;
                }
                if (m.type === "request" && typeof m.id === "string") {
                    const key = getKey();
                    if (key) {
                        channel.postMessage({ type: "key", user: USER, to: m.id, mnemonic: key, all: getAll() });
                    }
                } else if (m.type === "key" && waiting[m.to] && typeof m.mnemonic === "string" && m.mnemonic) {
                    const s = store();
                    if (s) {
                        s.setItem(KEY, m.mnemonic);
                        s.setItem(ALL, JSON.stringify(Array.isArray(m.all) ? m.all : []));
                    }
                    waiting[m.to](m.mnemonic);
                }
            };
        }

        // This tab's key, or one handed over by another unlocked tab of the
        // same user, or null after a short wait.
        let pending = null;
        function ready() {
            const key = getKey();
            if (key) return Promise.resolve(key);
            if (!channel || !USER) return Promise.resolve(null);
            if (pending) return pending;
            const id = Math.random().toString(36).slice(2) + Date.now().toString(36);
            pending = new Promise(function(resolve) {
                const done = function(value) {
                    delete waiting[id];
                    pending = null;
                    resolve(value);
                };
                waiting[id] = done;
                setTimeout(function() { if (waiting[id]) done(getKey()); }, WAIT_MS);
                channel.postMessage({ type: "request", user: USER, id: id });
            });
            return pending;
        }

        const api = {
            set: function(mnemonic) {
                const s = store();
                if (s) s.setItem(KEY, mnemonic);
            },
            get: getKey,
            ready: ready,
            // Every mnemonic decrypted at unlock, for multi-wallet discovery.
            setAllMnemonics: function(list) {
                const s = store();
                if (s) s.setItem(ALL, JSON.stringify(list || []));
            },
            getAllMnemonics: getAll,
            // This tab only (for example before unlocking another wallet).
            clear: function() {
                forget();
                clearLegacy();
            },
            // Lock or log out: every tab forgets the key.
            lockAll: function() {
                forget();
                clearLegacy();
                if (channel) channel.postMessage({ type: "lock" });
            },
            has: function() {
                return !!getKey();
            }
        };
        // Start asking at once, so the key is usually here before the page needs it.
        ready();
        return api;
    })();
</script>
