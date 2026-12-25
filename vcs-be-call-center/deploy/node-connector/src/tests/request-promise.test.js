'use strict';

const test = require('node:test');
const assert = require('node:assert');
const http = require('node:http');
const requestPromise = require('../request-promise');

function startServer(handler) {
    return new Promise(function (resolve) {
        const server = http.createServer(handler).listen(0, '127.0.0.1', function () {
            resolve({ server: server, url: 'http://127.0.0.1:' + server.address().port });
        });
    });
}

test('resolves with the parsed JSON body on a 2xx response', async function () {
    const { server, url } = await startServer(function (req, res) {
        let raw = '';
        req.on('data', function (c) { raw += c; });
        req.on('end', function () {
            res.writeHead(201, { 'Content-Type': 'application/json' });
            res.end(JSON.stringify({ id: 7, echo: JSON.parse(raw) }));
        });
    });
    try {
        const body = await requestPromise({ url: url + '/api/v2/tickets', method: 'post', json: true, body: { subject: 'x' } });
        assert.deepStrictEqual(body, { id: 7, echo: { subject: 'x' } });
    } finally {
        server.close();
    }
});

test('rejects with a StatusCodeError carrying the status and body on a non-2xx response', async function () {
    const { server, url } = await startServer(function (req, res) {
        res.writeHead(429, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ description: 'rate limited' }));
    });
    try {
        await assert.rejects(requestPromise({ url: url, method: 'get', json: true }), function (e) {
            assert.strictEqual(e.name, 'StatusCodeError');
            assert.strictEqual(e.statusCode, 429);
            assert.deepStrictEqual(e.error, { description: 'rate limited' });
            return true;
        });
    } finally {
        server.close();
    }
});

test('rejects with a RequestError when the host cannot be reached', async function () {
    const { server, url } = await startServer(function () {});
    server.close();
    await assert.rejects(requestPromise({ url: url, method: 'get', json: true }), function (e) {
        assert.strictEqual(e.name, 'RequestError');
        assert.match(e.message, /ECONNREFUSED/);
        return true;
    });
});

test('never puts the request (Authorization header) in the error', async function () {
    const { server, url } = await startServer(function (req, res) {
        res.writeHead(401, { 'Content-Type': 'application/json' });
        res.end(JSON.stringify({ code: 'invalid_credentials' }));
    });
    const options = { url: url, method: 'get', json: true, headers: { Authorization: 'Basic FAKE-KEY' } };
    const hasNoKey = function (e) {
        assert.ok(!JSON.stringify(e).includes('FAKE-KEY'));
        return true;
    };
    try {
        await assert.rejects(requestPromise(options), hasNoKey);
    } finally {
        server.close();
    }
    await assert.rejects(requestPromise(options), hasNoKey);
});
