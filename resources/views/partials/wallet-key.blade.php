<script>
    // The unlocked wallet's secret, for this tab only.
    //
    // It is kept in sessionStorage: it lives while this tab is open, is not
    // shared with other tabs, is not written to localStorage (which stays on
    // disk after the browser closes), and is cleared on lock, on logout, and
    // whenever a page is shown to a signed-out visitor
    // (App\Http\Middleware\ClearWalletStorage). A script running on this
    // origin can still read it while the wallet is unlocked; the content
    // security policy and output escaping are the defence against that.
    window.WalletKey = window.WalletKey || (function() {
        const KEY = "key";
        const ALL = "_allMnemonics";
        // Kept in localStorage by earlier versions of the site.
        const LEGACY = ["key", "Key", "wk_enc", "_walletHashedPw", "_walletHashedPwLegacy", "_allMnemonics"];

        function store() {
            try { return window.sessionStorage; } catch (e) { return null; }
        }
        function clearLegacy() {
            try { LEGACY.forEach(function(k) { window.localStorage.removeItem(k); }); } catch (e) {}
        }
        clearLegacy();

        return {
            set: function(mnemonic) {
                const s = store();
                if (s) s.setItem(KEY, mnemonic);
            },
            get: function() {
                const s = store();
                return s ? s.getItem(KEY) : null;
            },
            // Every mnemonic decrypted at unlock, for multi-wallet discovery.
            setAllMnemonics: function(list) {
                const s = store();
                if (s) s.setItem(ALL, JSON.stringify(list || []));
            },
            getAllMnemonics: function() {
                const s = store();
                try { return JSON.parse((s && s.getItem(ALL)) || "[]"); } catch (e) { return []; }
            },
            clear: function() {
                const s = store();
                if (s) { s.removeItem(KEY); s.removeItem(ALL); }
                clearLegacy();
            },
            has: function() {
                return !!this.get();
            }
        };
    })();
</script>
