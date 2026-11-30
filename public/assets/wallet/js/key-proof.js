/*
 * MarsKeyProof: prove to the server that this browser holds the key of a
 * wallet address before the address is recorded as the user's wallet.
 *
 *   const signature = await MarsKeyProof.prove(mnemonic, address);
 *   // post { public_addr: address, key_signature: signature, ... }
 *
 * prove() asks the server for a one-time challenge (POST
 * /wallet/key-challenge), signs it with the key at m/44'/2'/0'/0/0 of the
 * mnemonic, the address the wallet pages show, and returns the signature in
 * the usual "signed message" form (base64 of a 65-byte compact recoverable
 * signature over "\x18Bitcoin Signed Message:\n" + length + message), which
 * App\Includes\MarscoinECDSA::checkSignatureForMessage verifies.
 *
 * Needs my_bundle (bitcoinjs-lib, bip39). The recovery id, which bitcoinjs
 * does not return, is worked out here with secp256k1 arithmetic on BigInt.
 */
(function (global) {
    'use strict';

    var P = BigInt('0xFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFEFFFFFC2F');
    var N = BigInt('0xFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFEBAAEDCE6AF48A03BBFD25E8CD0364141');
    var G = [
        BigInt('0x79BE667EF9DCBBAC55A06295CE870B07029BFCDB2DCE28D959F2815B16F81798'),
        BigInt('0x483ADA7726A3C4655DA4FBFC0E1108A8FD17B448A68554199C47D08FFB10D4B8'),
        BigInt(1),
    ];
    var MARSCOIN = {
        messagePrefix: '\x18Bitcoin Signed Message:\n',
        bech32: 'M',
        bip32: { public: 0x043587cf, private: 0x04358394 },
        pubKeyHash: 0x32,
        scriptHash: 0x32,
        wif: 0x80,
    };
    var PATH = "m/44'/2'/0'/0/0";

    function mod(a, m) { var r = a % m; return r < 0n ? r + m : r; }
    function pow(b, e, m) {
        var r = 1n; b = mod(b, m);
        while (e > 0n) { if (e & 1n) r = r * b % m; b = b * b % m; e >>= 1n; }
        return r;
    }
    function inv(a, m) { return pow(a, m - 2n, m); }

    // Jacobian coordinates; null is the point at infinity.
    function dbl(p) {
        if (!p || p[1] === 0n) return null;
        var X = p[0], Y = p[1], Z = p[2];
        var A = X * X % P, B = Y * Y % P, C = B * B % P;
        var D = mod(2n * (mod((X + B) * (X + B) - A - C, P)), P);
        var E = 3n * A % P, F = E * E % P;
        var X3 = mod(F - 2n * D, P);
        var Y3 = mod(E * (D - X3) - 8n * C, P);
        var Z3 = 2n * Y * Z % P;
        return [X3, Y3, Z3];
    }
    function add(p, q) {
        if (!p) return q;
        if (!q) return p;
        var Z1Z1 = p[2] * p[2] % P, Z2Z2 = q[2] * q[2] % P;
        var U1 = p[0] * Z2Z2 % P, U2 = q[0] * Z1Z1 % P;
        var S1 = p[1] * q[2] % P * Z2Z2 % P, S2 = q[1] * p[2] % P * Z1Z1 % P;
        if (U1 === U2) return S1 === S2 ? dbl(p) : null;
        var H = mod(U2 - U1, P), I = 4n * H * H % P, J = H * I % P;
        var r = mod(2n * (S2 - S1), P), V = U1 * I % P;
        var X3 = mod(r * r - J - 2n * V, P);
        var Y3 = mod(r * (V - X3) - 2n * S1 * J, P);
        var Z3 = mod((p[2] + q[2]) * (p[2] + q[2]) - Z1Z1 - Z2Z2, P) * H % P;
        return [X3, Y3, Z3];
    }
    function mul(k, p) {
        var r = null;
        for (var i = BigInt(k.toString(2).length) - 1n; i >= 0n; i--) {
            r = dbl(r);
            if ((k >> i) & 1n) r = add(r, p);
        }
        return r;
    }
    function affine(p) {
        var zi = inv(p[2], P), zi2 = zi * zi % P;
        return [p[0] * zi2 % P, p[1] * zi2 % P * zi % P];
    }
    function hex(buf) { return BigInt('0x' + buf.toString('hex')); }
    function decompress(pub) {
        var x = hex(pub.slice(1, 33));
        var y = pow((x * x % P * x + 7n) % P, (P + 1n) / 4n, P);
        if ((y & 1n) !== BigInt(pub[0] & 1)) y = P - y;
        return [x, y, 1n];
    }

    function bundle() {
        if (!global.my_bundle) throw new Error('Wallet library not loaded.');
        return global.my_bundle;
    }

    function keyFor(mnemonic) {
        var b = bundle();
        var seed = b.bip39.mnemonicToSeedSync(String(mnemonic).trim());
        var node = b.bitcoin.bip32.fromSeed(seed, MARSCOIN).derivePath(PATH);
        var address = b.bitcoin.payments.p2pkh({ pubkey: node.publicKey, network: MARSCOIN }).address;
        return { node: node, address: address };
    }

    function messageHash(message) {
        var b = bundle();
        var Buffer = b.Buffer;
        var body = Buffer.from(String(message), 'utf8');
        var len = body.length;
        var varint;
        if (len < 0xfd) varint = Buffer.from([len]);
        else if (len <= 0xffff) varint = Buffer.from([0xfd, len & 0xff, len >> 8]);
        else throw new Error('Message too long.');
        var prefix = Buffer.from('\x18Bitcoin Signed Message:\n', 'latin1');
        return b.bitcoin.crypto.hash256(Buffer.concat([prefix, varint, body]));
    }

    /** Sign the message with the mnemonic's wallet key; returns base64. */
    function signMessage(mnemonic, message, expectedAddress) {
        var b = bundle();
        var key = keyFor(mnemonic);
        if (expectedAddress && key.address !== expectedAddress) {
            throw new Error('This seed phrase is not the key of ' + expectedAddress + '.');
        }
        var hash = messageHash(message);
        var pair = b.bitcoin.ECPair.fromPrivateKey(key.node.privateKey, { network: MARSCOIN, compressed: true });
        var sig = pair.sign(hash);
        var r = hex(sig.slice(0, 32)), s = hex(sig.slice(32, 64));

        // R = (e/s)G + (r/s)Q gives the signature's nonce point, whose y
        // parity (and x overflow) is the recovery id.
        var e = hex(hash), sInv = inv(s, N);
        var R = add(mul(mod(e * sInv, N), G), mul(mod(r * sInv, N), decompress(key.node.publicKey)));
        if (!R) throw new Error('Signing failed.');
        var Ra = affine(R);
        if (mod(Ra[0], N) !== r) throw new Error('Signing failed.');
        var recid = Number(Ra[1] & 1n) | (Ra[0] >= N ? 2 : 0);

        return b.Buffer.concat([b.Buffer.from([27 + 4 + recid]), sig]).toString('base64');
    }

    function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        if (meta) return meta.getAttribute('content');
        var input = document.querySelector('input[name="_token"]');
        return input ? input.value : '';
    }

    /** Fetch a challenge for the address and sign it; resolves to the signature. */
    function prove(mnemonic, address) {
        var key = keyFor(mnemonic);
        if (key.address !== address) {
            return Promise.reject(new Error('This seed phrase is not the key of ' + address + '.'));
        }
        return fetch('/wallet/key-challenge', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken() },
            body: JSON.stringify({ address: address }),
        }).then(function (response) {
            if (!response.ok) throw new Error('Could not get a challenge from the server (' + response.status + ').');
            return response.json();
        }).then(function (challenge) {
            return signMessage(mnemonic, challenge.message, address);
        });
    }

    global.MarsKeyProof = { addressOf: function (m) { return keyFor(m).address; }, signMessage: signMessage, prove: prove };
})(typeof window !== 'undefined' ? window : globalThis);
