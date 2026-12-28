'use strict';

/**
 * Preloaded into a micti process by connector.js: replaces the PBX and the database.
 * The parent process sends { event, data } messages to emit AMI events, and receives every AMI command and SQL query.
 */
const Module = require('node:module');
const { EventEmitter } = require('node:events');

const report = (list, item) => process.send({ list: list, item: item });

const ami = Object.assign(new EventEmitter(), {
    keepConnected: function () {},
    action: function (request, callback) {
        report('amiCommands', request);
        if (callback) callback(null, { response: 'Success' });
    },
});

const tenant = {
    id: 1,
    did: null,
    secret: process.env.FAKE_TENANT_SECRET,
    config: JSON.stringify({ domain: 'fake.freshdesk.com', api_key: process.env.FAKE_API_KEY }),
    webhook_info: JSON.stringify({ call: ['QueueSummary', 'ringing_in', 'abandon'] }),
    webhook_external: '{}',
    webhook_url: JSON.stringify({ callcenter: process.env.FAKE_WEBHOOK_URL }),
    webhook_type: JSON.stringify({ callcenter: 'default' }),
    webhook_custom_var: null,
    hl_exts_queues: '2001,2002##20001',
};

/** Accounts of freshdesk_config: Freshdesk user 100 uses extension 2001, user 200 uses 2002 */
const EXTENSIONS = [['1', '100', '2001'], ['1', '200', '2002']];

function rowsOf(sql, params) {
    if (!sql.includes('freshdesk_config')) return [tenant];
    if (process.env.FAKE_DB_DOWN) throw new Error('connect ECONNREFUSED');
    return EXTENSIONS.filter((row) => row.every((value, i) => value === String(params[i])));
}

const connection = {
    connect: function (callback) { callback(null); },
    query: function (sql, params, callback) {
        const done = callback || params;
        const values = callback ? params : [];
        report('queries', { sql: sql, params: values });
        try {
            done(null, rowsOf(sql, values), []);
        } catch (err) {
            done(err);
        }
    },
    end: function (callback) { if (callback) callback(null); },
};

const fakes = {
    'asterisk-manager': function () { return ami; },
    mysql: { createConnection: () => connection, createPool: () => connection },
};

const load = Module._load;
Module._load = function (request, ...rest) {
    return Object.hasOwn(fakes, request) ? fakes[request] : load.call(this, request, ...rest);
};

process.on('message', function (message) {
    ami.emit('managerevent', message.data);
    ami.emit(message.event, message.data);
});
