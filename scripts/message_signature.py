"""
Checks Bitcoin-style message signatures made by Marscoin addresses.

The app signs with bitcoinjs-message and the website checks with
MarscoinECDSA::checkSignatureForMessage; both use the "Bitcoin Signed Message"
prefix, so this does too. (The node's verifymessage uses its own prefix and
cannot check these signatures.)

Pure Python with no dependencies: the server's Python (3.10 with OpenSSL 3)
has no RIPEMD-160 in hashlib, so a small implementation is included.
"""
import base64
import binascii
import hashlib
import struct

# secp256k1
P = 0xFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFEFFFFFC2F
N = 0xFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFEBAAEDCE6AF48A03BBFD25E8CD0364141
G = (0x79BE667EF9DCBBAC55A06295CE870B07029BFCDB2DCE28D959F2815B16F81798,
     0x483ADA7726A3C4655DA4FBFC0E1108A8FD17B448A68554199C47D08FFB10D4B8)

MESSAGE_PREFIX = b'\x18Bitcoin Signed Message:\n'
MARSCOIN_P2PKH_VERSION = 0x32  # addresses starting with "M"
BASE58 = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz'
MAX_SIGNATURE_LENGTH = 200


# ------------------------------------------------------------------ hashing

def sha256(data):
    return hashlib.sha256(data).digest()


def double_sha256(data):
    return sha256(sha256(data))


_RL = [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15,
       7, 4, 13, 1, 10, 6, 15, 3, 12, 0, 9, 5, 2, 14, 11, 8,
       3, 10, 14, 4, 9, 15, 8, 1, 2, 7, 0, 6, 13, 11, 5, 12,
       1, 9, 11, 10, 0, 8, 12, 4, 13, 3, 7, 15, 14, 5, 6, 2,
       4, 0, 5, 9, 7, 12, 2, 10, 14, 1, 3, 8, 11, 6, 15, 13]
_RR = [5, 14, 7, 0, 9, 2, 11, 4, 13, 6, 15, 8, 1, 10, 3, 12,
       6, 11, 3, 7, 0, 13, 5, 10, 14, 15, 8, 12, 4, 9, 1, 2,
       15, 5, 1, 3, 7, 14, 6, 9, 11, 8, 12, 2, 10, 0, 4, 13,
       8, 6, 4, 1, 3, 11, 15, 0, 5, 12, 2, 13, 9, 7, 10, 14,
       12, 15, 10, 4, 1, 5, 8, 7, 6, 2, 13, 14, 0, 3, 9, 11]
_SL = [11, 14, 15, 12, 5, 8, 7, 9, 11, 13, 14, 15, 6, 7, 9, 8,
       7, 6, 8, 13, 11, 9, 7, 15, 7, 12, 15, 9, 11, 7, 13, 12,
       11, 13, 6, 7, 14, 9, 13, 15, 14, 8, 13, 6, 5, 12, 7, 5,
       11, 12, 14, 15, 14, 15, 9, 8, 9, 14, 5, 6, 8, 6, 5, 12,
       9, 15, 5, 11, 6, 8, 13, 12, 5, 12, 13, 14, 11, 8, 5, 6]
_SR = [8, 9, 9, 11, 13, 15, 15, 5, 7, 7, 8, 11, 14, 14, 12, 6,
       9, 13, 15, 7, 12, 8, 9, 11, 7, 7, 12, 7, 6, 15, 13, 11,
       9, 7, 15, 11, 8, 6, 6, 14, 12, 13, 5, 14, 13, 13, 7, 5,
       15, 5, 8, 11, 14, 14, 6, 14, 6, 9, 12, 9, 12, 5, 15, 8,
       8, 5, 12, 9, 12, 5, 14, 6, 8, 13, 6, 5, 15, 13, 11, 11]
_KL = [0x00000000, 0x5A827999, 0x6ED9EBA1, 0x8F1BBCDC, 0xA953FD4E]
_KR = [0x50A28BE6, 0x5C4DD124, 0x6D703EF3, 0x7A6D76E9, 0x00000000]
_MASK = 0xFFFFFFFF


def _rol(x, n):
    return ((x << n) | (x >> (32 - n))) & _MASK


def _f(j, x, y, z):
    if j < 16:
        return x ^ y ^ z
    if j < 32:
        return (x & y) | (~x & z & _MASK)
    if j < 48:
        return (x | (~y & _MASK)) ^ z
    if j < 64:
        return (x & z) | (y & ~z & _MASK)
    return x ^ (y | (~z & _MASK))


def ripemd160_pure(data):
    """RIPEMD-160 in Python, for systems whose OpenSSL no longer offers it."""
    h = [0x67452301, 0xEFCDAB89, 0x98BADCFE, 0x10325476, 0xC3D2E1F0]
    message = bytes(data) + b'\x80' + b'\x00' * ((55 - len(data)) % 64) + struct.pack('<Q', (8 * len(data)) & 0xFFFFFFFFFFFFFFFF)
    for offset in range(0, len(message), 64):
        x = struct.unpack('<16L', message[offset:offset + 64])
        al, bl, cl, dl, el = h
        ar, br, cr, dr, er = h
        for j in range(80):
            t = (_rol((al + _f(j, bl, cl, dl) + x[_RL[j]] + _KL[j // 16]) & _MASK, _SL[j]) + el) & _MASK
            al, el, dl, cl, bl = el, dl, _rol(cl, 10), bl, t
            t = (_rol((ar + _f(79 - j, br, cr, dr) + x[_RR[j]] + _KR[j // 16]) & _MASK, _SR[j]) + er) & _MASK
            ar, er, dr, cr, br = er, dr, _rol(cr, 10), br, t
        t = (h[1] + cl + dr) & _MASK
        h[1] = (h[2] + dl + er) & _MASK
        h[2] = (h[3] + el + ar) & _MASK
        h[3] = (h[4] + al + br) & _MASK
        h[4] = (h[0] + bl + cr) & _MASK
        h[0] = t
    return struct.pack('<5L', *h)


def ripemd160(data):
    try:
        return hashlib.new('ripemd160', data).digest()
    except (ValueError, TypeError):
        return ripemd160_pure(data)


def hash160(data):
    return ripemd160(sha256(data))


# ------------------------------------------------------------------ addresses

def base58check_decode(text):
    """The payload of a Base58Check string, or None when it is not one."""
    if not isinstance(text, str) or not text or any(ch not in BASE58 for ch in text):
        return None
    number = 0
    for ch in text:
        number = number * 58 + BASE58.index(ch)
    body = number.to_bytes((number.bit_length() + 7) // 8, 'big') if number else b''
    raw = b'\x00' * (len(text) - len(text.lstrip('1'))) + body
    if len(raw) < 5:
        return None
    payload, checksum = raw[:-4], raw[-4:]
    if double_sha256(payload)[:4] != checksum:
        return None
    return payload


def base58check_encode(payload):
    raw = payload + double_sha256(payload)[:4]
    number = int.from_bytes(raw, 'big')
    text = ''
    while number:
        number, rest = divmod(number, 58)
        text = BASE58[rest] + text
    return '1' * (len(raw) - len(raw.lstrip(b'\x00'))) + text


def address_hash(address):
    """The 20-byte key hash of a Marscoin pay-to-public-key-hash address, or None."""
    if not isinstance(address, str) or not 26 <= len(address) <= 35 or not address.startswith('M'):
        return None
    payload = base58check_decode(address)
    if payload is None or len(payload) != 21 or payload[0] != MARSCOIN_P2PKH_VERSION:
        return None
    return payload[1:]


def is_marscoin_address(address):
    return address_hash(address) is not None


def address_for_public_key(public_key):
    return base58check_encode(bytes([MARSCOIN_P2PKH_VERSION]) + hash160(public_key))


# ------------------------------------------------------------------ the curve

def _add(a, b):
    if a is None:
        return b
    if b is None:
        return a
    if a[0] == b[0]:
        if (a[1] + b[1]) % P == 0:
            return None
        slope = 3 * a[0] * a[0] * pow(2 * a[1], -1, P) % P
    else:
        slope = (b[1] - a[1]) * pow(b[0] - a[0], -1, P) % P
    x = (slope * slope - a[0] - b[0]) % P
    return x, (slope * (a[0] - x) - a[1]) % P


def _multiply(point, k):
    result = None
    while k:
        if k & 1:
            result = _add(result, point)
        point = _add(point, point)
        k >>= 1
    return result


def _encode_point(point, compressed):
    x, y = point
    if compressed:
        return bytes([2 + (y & 1)]) + x.to_bytes(32, 'big')
    return b'\x04' + x.to_bytes(32, 'big') + y.to_bytes(32, 'big')


def _varint(n):
    if n < 0xFD:
        return bytes([n])
    if n <= 0xFFFF:
        return b'\xFD' + struct.pack('<H', n)
    if n <= 0xFFFFFFFF:
        return b'\xFE' + struct.pack('<I', n)
    return b'\xFF' + struct.pack('<Q', n)


def message_hash(message):
    data = message.encode('utf-8')
    return double_sha256(MESSAGE_PREFIX + _varint(len(data)) + data)


def recover_public_key(signature, message):
    """The public key (encoded as the signer's wallet encodes it) that made a signature, or None."""
    if not isinstance(signature, str) or not signature or len(signature) > MAX_SIGNATURE_LENGTH:
        return None
    try:
        raw = base64.b64decode(signature, validate=True)
    except (binascii.Error, ValueError):
        return None
    if len(raw) != 65 or not 27 <= raw[0] <= 34:
        return None
    recid = (raw[0] - 27) & 3
    compressed = raw[0] >= 31
    r = int.from_bytes(raw[1:33], 'big')
    s = int.from_bytes(raw[33:65], 'big')
    if not (0 < r < N and 0 < s < N):
        return None
    x = r + (recid >> 1) * N
    if x >= P:
        return None
    alpha = (pow(x, 3, P) + 7) % P
    beta = pow(alpha, (P + 1) // 4, P)
    if beta * beta % P != alpha:
        return None
    y = beta if (beta & 1) == (recid & 1) else P - beta
    e = int.from_bytes(message_hash(message), 'big')
    r_inverse = pow(r, -1, N)
    point = _add(_multiply((x, y), s * r_inverse % N), _multiply(G, (-e * r_inverse) % N))
    if point is None:
        return None
    return _encode_point(point, compressed)


def verify_message(address, signature, message):
    """True when `signature` (base64) over `message` was made by the key of `address`."""
    expected = address_hash(address)
    if expected is None or not isinstance(message, str):
        return False
    try:
        public_key = recover_public_key(signature, message)
    except (ValueError, ZeroDivisionError):
        return False
    return public_key is not None and hash160(public_key) == expected
