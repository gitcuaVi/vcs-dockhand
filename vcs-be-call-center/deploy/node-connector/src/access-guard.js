'use strict';

/**
 * Access control of micti, shared by both processes (ports 3001 and 3002):
 * - HTTP: every route except the health check needs the internal key, sent by cti-backend and by the internal webhook
 * - Socket.IO: a connection needs the CTI access token the app already uses for cti-backend
 *   (same rules as App\Services\CtiAuth\CtiTokenService)
 */
const crypto = require('node:crypto');
const console = require('./safe-log');

const INTERNAL_KEY_HEADER = 'X-Internal-Key';

const TOKEN_ALGORITHM = 'HS256';
const TOKEN_ISSUER = 'mibe-cti';
const TOKEN_TYPE = 'access';
const TOKEN_IDENTITY = ['sub', 'gid', 'em', 'uid', 'role'];
const MIN_SECRET_LENGTH = 32;
const CLOCK_LEEWAY_SECONDS = 30;

/** Each refusal is logged once per hour, so that an outsider cannot fill the log */
const REFUSAL_LOG_WINDOW_MS = 60 * 60 * 1000;
const MAX_REFUSALS_PER_WINDOW = 200;
const MAX_REFUSAL_LENGTH = 120;

/** Sent by the current app to both ports although only one of them, or none, handles them: nothing to report */
const IGNORED_EVENTS = new Set(['joinRoom', 'subscribeWallboard', 'loginQueuev3', 'logoutQueuev2', 'pauseQueuev2']);

/** engine.io error code of a client speaking the protocol of socket.io 2.x */
const UNSUPPORTED_PROTOCOL_VERSION = 5;

const loggedRefusals = new Set();
let refusalWindowStart = Date.now();

function logRefusal(text) {
    if (Date.now() - refusalWindowStart > REFUSAL_LOG_WINDOW_MS) {
        loggedRefusals.clear();
        refusalWindowStart = Date.now();
    }
    const line = String(text).replace(/[^\w /:.()-]/g, '?').slice(0, MAX_REFUSAL_LENGTH);
    if (loggedRefusals.has(line) || loggedRefusals.size >= MAX_REFUSALS_PER_WINDOW) return;
    loggedRefusals.add(line);
    console.log('Refused: ' + line);
}

function isSameSecret(given, expected) {
    const digest = (value) => crypto.createHash('sha256').update(value).digest();
    return crypto.timingSafeEqual(digest(given), digest(expected));
}

/** Express middleware: refuses every request without the internal key (also when no key is configured) */
function requireInternalKey(key) {
    return function (req, res, next) {
        const given = req.get(INTERNAL_KEY_HEADER);
        if (key && given && isSameSecret(given, key)) return next();
        logRefusal('HTTP ' + req.method + ' ' + req.path + (given ? ' (wrong internal key)' : ' (no internal key)'));
        res.status(401).send({ code: 401, message: 'unauthorized' });
    };
}

/** Last Express handler: tells which removed route is still being called */
function refuseUnknownRoute(req, res) {
    logRefusal('HTTP ' + req.method + ' ' + req.path + ' (route does not exist)');
    res.status(404).send({ code: 404, message: 'not found' });
}

function decodeTokenPart(part) {
    try {
        const value = JSON.parse(Buffer.from(part, 'base64url').toString('utf8'));
        return value !== null && typeof value === 'object' ? value : null;
    } catch {
        return null;
    }
}

function hasValidSignature(header, payload, signature, secret) {
    const expected = crypto.createHmac('sha256', secret).update(header + '.' + payload).digest();
    const given = Buffer.from(signature, 'base64url');
    return given.length === expected.length && crypto.timingSafeEqual(given, expected);
}

function areClaimsValid(claims, nowSeconds) {
    if (claims.iss !== TOKEN_ISSUER || claims.typ !== TOKEN_TYPE) return false;
    if (typeof claims.exp !== 'number' || nowSeconds - CLOCK_LEEWAY_SECONDS >= claims.exp) return false;
    if (typeof claims.nbf === 'number' && claims.nbf > nowSeconds + CLOCK_LEEWAY_SECONDS) return false;
    return TOKEN_IDENTITY.every((key) => claims[key] !== undefined && claims[key] !== null && claims[key] !== '');
}

/** @returns {object|null} claims of a valid CTI access token, null otherwise */
function verifyAccessToken(token, secret, nowSeconds = Math.floor(Date.now() / 1000)) {
    if (typeof token !== 'string' || typeof secret !== 'string' || secret.length < MIN_SECRET_LENGTH) return null;
    const parts = token.split('.');
    if (parts.length !== 3 || !hasValidSignature(parts[0], parts[1], parts[2], secret)) return null;
    const header = decodeTokenPart(parts[0]);
    const claims = decodeTokenPart(parts[1]);
    if (!header || header.alg !== TOKEN_ALGORITHM || !claims || !areClaimsValid(claims, nowSeconds)) return null;
    return claims;
}

/**
 * Socket.IO server that only accepts CTI accounts; socket.data.account holds the account of the token.
 *
 * @param {import('socket.io').Server} io
 * @param {string} secret CTI_JWT_SECRET
 * @param {string[]} handledEvents events with a handler on this port, any other one is written to the log
 */
function protectSockets(io, secret, handledEvents) {
    io.use(function (socket, next) {
        const token = socket.handshake.auth.token;
        const claims = verifyAccessToken(token, secret);
        if (!claims) {
            logRefusal(token ? 'socket (invalid or expired token)' : 'socket (no token)');
            return next(new Error('unauthorized'));
        }
        socket.data.account = { tenantId: claims.gid, userId: claims.uid };
        next();
    });
    io.engine.on('connection_error', function (err) {
        if (err.code === UNSUPPORTED_PROTOCOL_VERSION) logRefusal('socket (old app version, the page must be reloaded)');
    });
    io.on('connection', function (socket) {
        socket.onAny(function (event) {
            if (!handledEvents.includes(event) && !IGNORED_EVENTS.has(event)) logRefusal('event ' + event + ' (not supported)');
        });
    });
}

module.exports = { INTERNAL_KEY_HEADER, requireInternalKey, refuseUnknownRoute, verifyAccessToken, protectSockets, logRefusal };
