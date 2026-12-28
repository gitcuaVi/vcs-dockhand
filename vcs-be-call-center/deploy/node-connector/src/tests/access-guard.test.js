'use strict';

/**
 * Rules of access-guard.js, pbx-input.js and webhook-post.js, without starting micti.
 */
const test = require('node:test');
const assert = require('node:assert');
const guard = require('../access-guard');
const input = require('../pbx-input');
const { createWebhookPost } = require('../webhook-post');
const { SECRET, CLAIMS, signToken } = require('./fixtures/cti-token');

const NOW = 1800000000;
const claims = (changes) => ({ ...CLAIMS, iat: NOW, nbf: NOW, exp: NOW + 1800, ...changes });
const verify = (token, secret = SECRET) => guard.verifyAccessToken(token, secret, NOW);

test('a valid CTI access token is accepted', function () {
    assert.equal(verify(signToken(claims())).uid, CLAIMS.uid);
    assert.ok(verify(signToken(claims({ exp: NOW - 29 }))), 'within the 30 seconds of clock difference');
});

test('missing, forged, expired and refresh tokens are refused', function () {
    const [header, payload, signature] = signToken(claims()).split('.');
    const refused = {
        missing: undefined,
        'not a string': { token: 1 },
        'not a token': 'abc',
        'other secret': signToken(claims(), { secret: 'y'.repeat(40) }),
        'payload changed': [header, Buffer.from(JSON.stringify(claims({ uid: '999' }))).toString('base64url'), signature].join('.'),
        'no signature': [header, payload, ''].join('.'),
        'alg none': signToken(claims(), { alg: 'none' }),
        'alg HS512': signToken(claims(), { alg: 'HS512' }),
        expired: signToken(claims({ exp: NOW - 31 })),
        'no expiry': signToken(claims({ exp: undefined })),
        'not valid yet': signToken(claims({ nbf: NOW + 31 })),
        'other issuer': signToken(claims({ iss: 'someone' })),
        'refresh token': signToken(claims({ typ: 'refresh' })),
        'no account': signToken(claims({ uid: '' })),
        'no tenant': signToken(claims({ gid: undefined })),
    };
    for (const [name, token] of Object.entries(refused)) {
        assert.equal(verify(token), null, name);
    }
    assert.equal(verify(signToken(claims(), { secret: '' }), ''), null, 'no secret configured');
    assert.equal(verify(signToken(claims(), { secret: 'short' }), 'short'), null, 'secret too short');
});

/** Calls the middleware the way express does and returns the status, or 'next' when the request goes through */
function httpStatus(key, header) {
    let result = null;
    const res = { status: function (code) { result = code; return this; }, send: function () { return this; } };
    guard.requireInternalKey(key)({ method: 'POST', path: '/call', get: () => header }, res, () => { result = 'next'; });
    return result;
}

test('HTTP requests need the exact internal key', function () {
    assert.equal(httpStatus('the-key', 'the-key'), 'next');
    for (const header of [undefined, '', 'the-kez', 'the-key ', 'THE-KEY']) {
        assert.equal(httpStatus('the-key', header), 401, String(header));
    }
    assert.equal(httpStatus('', ''), 401, 'no key configured refuses everything');
    assert.equal(httpStatus(undefined, 'undefined'), 401);
});

test('values placed in PBX commands cannot carry a second command', function () {
    for (const value of ['2001', 20001]) assert.ok(input.isExtension(value) && input.isQueue(value));
    for (const value of ['', null, undefined, '2001 queue 1', '20\r\nAction: Originate', '2001"', '*97', {}, ['2001'], '1'.repeat(11), 1.5, -5]) {
        assert.ok(!input.isExtension(value) && !input.isQueue(value), JSON.stringify(value));
    }
    assert.ok(input.isPhone('0901234567'));
    for (const value of ['', '0901234567 "x"', '09\n01', '+84901234567', null, ['0901234567']]) assert.ok(!input.isPhone(value), JSON.stringify(value));
    assert.ok(input.isTicketId(21) && input.isTicketId('21'));
    for (const value of ['21/../../agents', null, undefined]) assert.ok(!input.isTicketId(value), String(value));
    assert.ok(input.isReason('Khách quấy rối, gọi nhiều lần'));
    assert.ok(input.isReason('x'.repeat(255)));
    for (const value of ['', 'a"b', 'a\\b', 'a\r\nAction: Command', 'a\u0000', 'x'.repeat(256), null, 5]) assert.ok(!input.isReason(value), JSON.stringify(value));
});

test('the internal key goes to the /call route of micti only, never to an external webhook', function () {
    const sent = [];
    const { postWebhook, isOwnWebhook } = createWebhookPost({
        publicUrl: 'https://cti.example.test/', port: 3001, key: 'the-key',
        request: (options, callback) => { sent.push(options); callback(null, {}, 'ok'); },
    });

    postWebhook('https://CTI.example.test/call', { event: 'ringing' });
    assert.equal(sent[0].url, 'http://127.0.0.1:3001/call');
    assert.deepEqual(sent[0].headers, { 'X-Internal-Key': 'the-key' });

    const external = ['https://crm.example.test/call', 'https://cti.example.test.evil.test/call', 'https://cti.example.test/call/other', 'https://cti.example.test:8443/call', 'https://cti.example.test@evil.test/call'];
    for (const url of external) {
        assert.equal(isOwnWebhook(url), false, url);
        postWebhook(url, { event: 'ringing' });
        const options = sent.at(-1);
        assert.equal(options.url, url);
        assert.ok(!JSON.stringify(options).includes('the-key'), url);
    }
});

test('a webhook error is reported, it does not stop micti', function () {
    const { postWebhook } = createWebhookPost({
        publicUrl: '', port: 3001, key: 'the-key',
        request: (options, callback) => callback(new Error('connect ECONNREFUSED')),
    });
    let received = null;
    assert.doesNotThrow(() => postWebhook('https://crm.example.test/call', { event: 'ringing' }, (err) => { received = err; }));
    assert.match(received.message, /ECONNREFUSED/);
    assert.doesNotThrow(() => postWebhook('https://crm.example.test/call', { event: 'ringing' }));
});
