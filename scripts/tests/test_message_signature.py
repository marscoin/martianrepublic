"""
Message signatures as the app makes them (bitcoinjs-message, "Bitcoin Signed
Message" prefix) and the website checks them (MarscoinECDSA).

The vectors below were signed with the app's own library, bitcoinjs-message,
from fixed test keys (sha256 of "martian republic test key <label>").

Run from the repository root:
    python3 -m unittest discover -s scripts/tests -v
"""
import base64
import hashlib
import os
import sys
import unittest

sys.path.insert(0, os.path.join(os.path.dirname(__file__), '..'))

import message_signature as ms  # noqa: E402

OLD = 'MUJpLbcZoAwjnnVubfA2hTxApj6eNtcnhi'
NEW = 'MES1Zv7BG4XRr2N4qxDNVZv46JVD3mPGrg'
LEGACY = 'MABbiKTXkxsV7guPwahbGbgzqgcVMQrMuC'  # uncompressed key
MESSAGE = f'Martian Republic civic move: {OLD} -> {NEW} at 1795200000'
SIG_OLD = 'IAsCeNp0kGnOs0EnTu5FxPIgmcCBTso8/yqBSzwVcw0VSIsrqkAPW6N/eStWr/Bm2B30IzVLunEMHuqq68xd8Mk='
SIG_NEW = 'IH1kpFEt7cCH+UqZa/NyL5VtqpfM7axHFjitlelLcAZmeEfRRGgTn93qjWiBJMkYAI0PCQO0xIuaULjuNbsw6rg='
SIG_LEGACY = 'HOF8KbKR53n+2hXRrQpgAbxfi0O+f0BmS0labftW+cdLbktQy0ulVy7goqsr7ACoDdQycaH5W0UMRIsgMlXqU9s='


class Ripemd160(unittest.TestCase):
    def test_the_pure_implementation_matches_the_reference_vectors(self):
        vectors = {
            b'': '9c1185a5c5e9fc54612808977ee8f548b2258d31',
            b'a': '0bdc9d2d256b3ee9daae347be6f4dc835a467ffe',
            b'abc': '8eb208f7e05d987a9b044a8e98c6b087f15a0bfc',
            b'message digest': '5d0689ef49d2fae572b881b123a85ffa21595f36',
            b'abcdefghijklmnopqrstuvwxyz': 'f71c27109c692c1b56bbdceb5b9d2865b3708dbc',
            b'abcdbcdecdefdefgefghfghighijhijkijkljklmklmnlmnomnopnopq': '12a053384a9c0c88e405a06c27dcf49ada62eb2b',
            b'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789': 'b0e20b6e3116640286ed3a87a5713079b21f5189',
            b'1234567890' * 8: '9b752e45573d4b39f4dbd3323cab82bf63326bfb',
        }
        for data, digest in vectors.items():
            self.assertEqual(ms.ripemd160_pure(data).hex(), digest, data[:20])


class Addresses(unittest.TestCase):
    def test_marscoin_addresses_are_recognised(self):
        for address in (OLD, NEW, LEGACY):
            self.assertTrue(ms.is_marscoin_address(address))

    def test_anything_else_is_not(self):
        for address in (None, '', 42, OLD[:-1] + ('j' if OLD[-1] != 'j' else 'k'), '1BvBMSEYstWetqTFn5Au4m4GFg7xJaNVN2',
                        'M' + 'x' * 33, OLD + ' ', 'MUJpLbcZoAwjnnVubfA2hTxApj6eNtcnh0'):
            self.assertFalse(ms.is_marscoin_address(address), address)


class Signatures(unittest.TestCase):
    def test_signatures_made_by_the_app_verify(self):
        self.assertTrue(ms.verify_message(OLD, SIG_OLD, MESSAGE))
        self.assertTrue(ms.verify_message(NEW, SIG_NEW, MESSAGE))
        self.assertTrue(ms.verify_message(LEGACY, SIG_LEGACY, 'hello mars'))

    def test_a_signature_proves_nothing_for_another_address_or_other_words(self):
        self.assertFalse(ms.verify_message(NEW, SIG_OLD, MESSAGE))
        self.assertFalse(ms.verify_message(OLD, SIG_OLD, MESSAGE.replace('1795200000', '1795200001')))
        self.assertFalse(ms.verify_message(LEGACY, SIG_LEGACY, 'hello mars!'))

    def test_malformed_signatures_are_refused(self):
        raw = base64.b64decode(SIG_OLD)
        tampered = base64.b64encode(raw[:40] + bytes([raw[40] ^ 1]) + raw[41:]).decode()
        wrong_header = base64.b64encode(bytes([45]) + raw[1:]).decode()
        for signature in (None, '', 'not base64!', SIG_OLD[:-4], SIG_OLD + 'AAAA', tampered, wrong_header, 'A' * 300, 12):
            self.assertFalse(ms.verify_message(OLD, signature, MESSAGE), signature)

    def test_signatures_verify_where_openssl_offers_no_ripemd160(self):
        # As on the server: Python 3.10 with OpenSSL 3.
        real = hashlib.new

        def without_ripemd160(name, *args, **kwargs):
            if name.lower() == 'ripemd160':
                raise ValueError('unsupported hash type ripemd160')
            return real(name, *args, **kwargs)

        hashlib.new = without_ripemd160
        try:
            self.assertTrue(ms.verify_message(OLD, SIG_OLD, MESSAGE))
            self.assertFalse(ms.verify_message(NEW, SIG_OLD, MESSAGE))
        finally:
            hashlib.new = real

    def test_the_signed_words_hash_as_bitcoin_signed_messages(self):
        data = MESSAGE.encode()
        expected = hashlib.sha256(hashlib.sha256(b'\x18Bitcoin Signed Message:\n' + bytes([len(data)]) + data).digest()).digest()
        self.assertEqual(ms.message_hash(MESSAGE), expected)


if __name__ == '__main__':
    unittest.main()
