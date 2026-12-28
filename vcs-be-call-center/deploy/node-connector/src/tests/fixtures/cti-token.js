'use strict';

/** Signs tokens the way App\Services\CtiAuth\CtiTokenService does, so tests can also forge wrong ones. */
const crypto = require('node:crypto');

const SECRET = 'test-secret-'.repeat(4);
const CLAIMS = { sub: 1, gid: 1, em: 'agent.a@example.test', uid: '100', role: 'cti_agent', iss: 'mibe-cti', typ: 'access' };

const HASHES = { HS256: 'sha256', HS512: 'sha512' };

function signToken(claims, { secret = SECRET, alg = 'HS256' } = {}) {
    const encode = (value) => Buffer.from(JSON.stringify(value)).toString('base64url');
    const body = encode({ typ: 'JWT', alg: alg }) + '.' + encode(claims);
    const signature = HASHES[alg] ? crypto.createHmac(HASHES[alg], secret).update(body).digest('base64url') : '';
    return body + '.' + signature;
}

/** Token valid now, for the account described by the changes */
function accessToken(changes) {
    const now = Math.floor(Date.now() / 1000);
    return signToken({ ...CLAIMS, iat: now, nbf: now, exp: now + 1800, ...changes });
}

module.exports = { SECRET, CLAIMS, signToken, accessToken };
