'use strict';

/**
 * Preloaded into ami_for_connector.js by log-leak.test.js: replaces the PBX and the database.
 * The parent process sends { event, data } messages to emit AMI events.
 */
const Module = require('node:module');
const { EventEmitter } = require('node:events');

const ami = Object.assign(new EventEmitter(), {
    keepConnected: function () {},
    action: function (request, callback) {
        if (callback) callback(null, { response: 'Success' });
    },
});

const tenant = {
    id: 1,
    did: null,
    secret: process.env.FAKE_TENANT_SECRET,
    config: JSON.stringify({ domain: 'fake.freshdesk.com', api_key: process.env.FAKE_API_KEY }),
    webhook_info: '{}',
    webhook_external: '{}',
    webhook_url: '{}',
    webhook_type: '{}',
    hl_exts_queues: '2001,2002##20001',
};

const fakes = {
    'asterisk-manager': function () { return ami; },
    mysql: {
        createConnection: function () {
            return {
                connect: function (callback) { callback(null); },
                query: function (sql, callback) { callback(null, [tenant], []); },
                end: function (callback) { callback(null); },
            };
        },
    },
};

const load = Module._load;
Module._load = function (request, ...rest) {
    return Object.hasOwn(fakes, request) ? fakes[request] : load.call(this, request, ...rest);
};

process.on('message', function (message) {
    ami.emit(message.event, message.data);
});
