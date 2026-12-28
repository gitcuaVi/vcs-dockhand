'use strict';

/**
 * Starts one micti process on a free port, with or without the fake PBX, and gives the tests its log,
 * the PBX commands and SQL queries it sent, HTTP calls and real Socket.IO clients.
 */
const assert = require('node:assert');
const http = require('node:http');
const path = require('node:path');
const { fork } = require('node:child_process');
const { SECRET } = require('./cti-token');

/** Same file the app loads from cdnjs */
const io = require(path.join(path.dirname(require.resolve('socket.io/package.json')), 'client-dist', 'socket.io.js'));

const INTERNAL_KEY = 'FAKE-INTERNAL-KEY';
/** Generous on purpose: loading node_modules from a bind mount can take several seconds */
const TIMEOUT_MS = 30000;

const PORT_VARIABLES = { 'freshdesk_connector.js': 'SOCKET_FRESHDESK_PORT', 'ami_for_connector.js': 'SOCKET_CTI_PORT' };

async function waitUntil(isDone, describe) {
    const deadline = Date.now() + TIMEOUT_MS;
    while (!(await isDone())) {
        assert.ok(Date.now() < deadline, describe());
        await new Promise((resolve) => setTimeout(resolve, 20));
    }
}

function freePort() {
    return new Promise(function (resolve) {
        const server = http.createServer().listen(0, '127.0.0.1', function () {
            const port = server.address().port;
            server.close(() => resolve(port));
        });
    });
}

/** HTTP server that records every request; answer(req) returns [status, body] */
function startServer(answer = () => [200, {}]) {
    const requests = [];
    return new Promise(function (resolve) {
        const server = http.createServer(function (req, res) {
            let text = '';
            req.on('data', (chunk) => { text += chunk; });
            req.on('end', function () {
                requests.push({ url: req.url, headers: req.headers, body: text ? JSON.parse(text) : null });
                const [status, body] = answer(req, server);
                res.writeHead(status, { 'Content-Type': 'application/json' });
                res.end(JSON.stringify(body));
            });
        }).listen(0, '127.0.0.1', function () {
            resolve({ requests: requests, port: server.address().port, url: 'http://127.0.0.1:' + server.address().port, close: () => server.close() });
        });
    });
}

async function startConnector(script, env, { fakePbx = false } = {}) {
    const port = await freePort();
    const child = fork(script, [], {
        cwd: path.join(__dirname, '..', '..'),
        env: { ...process.env, API_KEY_INTERNAL: INTERNAL_KEY, CTI_JWT_SECRET: SECRET, [PORT_VARIABLES[script]]: String(port), ...env },
        execArgv: fakePbx ? ['--require', path.join(__dirname, 'fake-pbx.js')] : [],
        silent: true,
    });
    const sockets = [];
    const connector = { url: 'http://127.0.0.1:' + port, log: '', amiCommands: [], queries: [] };
    child.stdout.on('data', (chunk) => { connector.log += chunk; });
    child.stderr.on('data', (chunk) => { connector.log += chunk; });
    child.on('message', (message) => connector[message.list].push(message.item));

    connector.waitFor = (pattern, retry) => waitUntil(async function () {
        assert.ok(child.exitCode === null, 'micti stopped:\n' + connector.log);
        if (pattern.test(connector.log)) return true;
        if (retry) await retry();
        return false;
    }, () => 'no ' + pattern + ' in the log:\n' + connector.log);

    /** @returns {Promise<{status: number, body: any}>} */
    connector.request = async function (method, route, { body, key = INTERNAL_KEY } = {}) {
        const headers = { 'Content-Type': 'application/json', ...(key === null ? {} : { 'X-Internal-Key': key }) };
        const response = await fetch(connector.url + route, { method: method, headers: headers, body: body && JSON.stringify(body) });
        const text = await response.text();
        return { status: response.status, body: text.startsWith('{') ? JSON.parse(text) : text };
    };

    /** Resolves with the connected client, or with { refused: message } */
    connector.connect = (token) => new Promise(function (resolve) {
        const socket = io(connector.url, { transports: ['websocket'], forceNew: true, reconnection: false, auth: token === undefined ? {} : { token: token } });
        socket.received = [];
        socket.onAny((event, data) => socket.received.push([event, data]));
        sockets.push(socket);
        socket.on('connect', () => resolve(socket));
        socket.on('connect_error', (err) => resolve({ refused: err.message }));
    });

    /** Emits an event the way Asterisk would (fake PBX only) */
    connector.pbxEvent = (event, data) => child.send({ event: event, data: data });

    connector.stop = function () {
        sockets.forEach((socket) => socket.disconnect());
        child.kill();
    };

    await connector.waitFor(/listening on/);
    return connector;
}

module.exports = { INTERNAL_KEY, startConnector, startServer, waitUntil };
