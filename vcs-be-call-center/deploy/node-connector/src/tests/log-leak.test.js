'use strict';

/**
 * Finding N15: runs both micti processes and checks what they really write to the log.
 */
const test = require('node:test');
const assert = require('node:assert');
const { INTERNAL_KEY, startConnector, startServer } = require('./fixtures/connector');

const API_KEY = 'FAKE-FRESHDESK-KEY';
const TENANT_SECRET = 'FAKE-TENANT-SECRET';
const PHONE = '0901234567';
const OTHER_PHONE = '0912345678';

/** Config API and Freshdesk in one: /reject/ refuses every request, /notes/ only refuses adding a note */
function replyTo(req, server) {
    const url = 'http://127.0.0.1:' + server.address().port;
    const config = (domain) => ({ domain: url + domain, apikey: API_KEY, queue_config: {}, fd_groupid: '1', fd_adminid: '1' });
    if (req.url === '/config') {
        return [200, {
            '20001-voice_server_1': config('/reject/'),
            '20002-voice_server_1': config('/notes/'),
            '2001-voice_server_1': config('/reject/'),
        }];
    }
    if (req.url.startsWith('/notes/') && !req.url.endsWith('/notes')) {
        return [200, req.method === 'GET' ? [{ id: 9, first_name: 'Customer', phone: PHONE }] : { id: 7, subject: 'Call from ' + PHONE }];
    }
    return [401, { code: 'invalid_credentials' }];
}

function assertNoLeak(log) {
    assert.ok(!log.includes(API_KEY), 'the Freshdesk API key is in the log');
    assert.ok(!log.includes(TENANT_SECRET), 'the tenant secret is in the log');
    assert.ok(!log.includes(INTERNAL_KEY), 'the internal key is in the log');
    assert.ok(!log.includes(PHONE.slice(1)) && !log.includes(OTHER_PHONE.slice(1)), 'a full phone number is in the log');
}

test('freshdesk_connector logs neither the Freshdesk API key nor full phone numbers', async function () {
    const freshdesk = await startServer(replyTo);
    const connector = await startConnector('freshdesk_connector.js', { BE_IMAGE: freshdesk.url + '/config' });
    const call = function (event, value) {
        const common = { connector_server: 'voice_server_1', starttime: '2026-12-25 10:05:00', duration: 9, callrefid: '1766640000.123', freshdesk: 'freshdesk' };
        return connector.request('POST', '/call', { body: { event: event, value: { ...common, ...value } } });
    };
    try {
        // The config is fetched at startup: repeat the first event until it has arrived
        await connector.waitFor(/EVENT ABANDON/, () => call('abandon', { queue: '20001', fromnumber: PHONE }));
        await call('abandon', { queue: '20002', fromnumber: PHONE, recording_file: 'x.wav' });
        await call('misscall', { extension: '2001', calltype: 'OutboundExtension', fromnumber: '2001', tonumber: OTHER_PHONE });

        await connector.waitFor(/SEARCH CONTACT +\+\*+567/);
        await connector.waitFor(/Error Search Contact 401 - .*invalid_credentials/);
        await connector.waitFor(/Error Create Contact 401 - .*invalid_credentials/);
        await connector.waitFor(/ERROR ADD VOICE MAIL RECORDING TO TICKET -+> 401 - .*invalid_credentials/);
        await connector.waitFor(/SEARCH CONTACT +\+\*+678[^]*Error Create Ticket 401 - .*invalid_credentials/);
        assertNoLeak(connector.log);
        assert.ok(connector.log.includes('1766640000.123'), 'the call id must stay readable');
    } finally {
        connector.stop();
        freshdesk.close();
    }
});

test('ami_for_connector logs neither the tenant secrets nor full phone numbers', async function () {
    const connector = await startConnector('ami_for_connector.js', { FAKE_TENANT_SECRET: TENANT_SECRET, FAKE_API_KEY: API_KEY }, { fakePbx: true });
    try {
        await connector.waitFor(/Webhook config loaded: webhook-1 .*2001,2002 .*20001/);
        connector.pbxEvent('queuememberadded', { event: 'QueueMemberAdded', queue: '20001', membername: PHONE });
        await connector.waitFor(/QueueMemberAdded/);

        assertNoLeak(connector.log);
    } finally {
        connector.stop();
    }
});
