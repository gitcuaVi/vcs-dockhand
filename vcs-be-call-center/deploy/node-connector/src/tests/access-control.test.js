'use strict';

/**
 * Runs both micti processes and checks what an outsider, another Agent and the app itself can do.
 * Agent A: Freshdesk user 100, extension 2001. Agent B: Freshdesk user 200, extension 2002.
 */
const test = require('node:test');
const assert = require('node:assert');
const { INTERNAL_KEY, startConnector, startServer, waitUntil } = require('./fixtures/connector');
const { accessToken } = require('./fixtures/cti-token');

const AGENT_A = accessToken({ uid: '100' });
const AGENT_B = accessToken({ uid: '200' });
const PHONE = '0901234567';

const REMOVED_ROUTES = [
    ['POST', '/addMemberToQueue'], ['POST', '/pauseQueueAgent'], ['POST', '/removeMemberInQueue'], ['POST', '/queueStatus'],
    ['POST', '/getstatus'], ['POST', '/transferCall'], ['POST', '/muteCall'], ['POST', '/hangup'], ['POST', '/holdCall'],
    ['POST', '/initCallEvent'], ['POST', '/getExtensionInQueue'], ['POST', '/click2call'], ['POST', '/callSurvey'],
];
const REMOVED_EVENTS = [
    'actionPeerStatus', 'reinitcall', 'getStatusExtension', 'reinitCoreShowChannel', 'initCallAction', 'initCallActionStatus',
    'click2call', 'hangupCall', 'transferCall', 'getExtensionInQueue', 'addMemberToQueue', 'removeMemberInQueue', 'loginQueue',
    'logoutQueue', 'pauseQueue', 'chanspy', 'eavesDropCall', 'pauseAgent', 'monitorAction', 'loginQueuev2', 'reloadQueuev2',
    'updateMisscall', 'loginQueueWithAgentId', 'logoutQueueWithAgentId', 'pauseQueueWithAgentId',
];

const wrongTokens = () => ({
    'no token': undefined,
    'forged token': accessToken({ uid: '100' }) + 'x',
    'expired token': accessToken({ exp: Math.floor(Date.now() / 1000) - 60 }),
    'refresh token': accessToken({ typ: 'refresh' }),
});

async function assertSocketsNeedToken(connector) {
    for (const [name, token] of Object.entries(wrongTokens())) {
        assert.deepEqual(await connector.connect(token), { refused: 'unauthorized' }, name);
    }
    const oldApp = await fetch(connector.url + '/socket.io/?EIO=3&transport=polling');
    assert.equal(oldApp.status, 400, 'the protocol of the old app cannot carry a token');
}

const decode = (payload) => JSON.parse(Buffer.from(payload, 'base64').toString());
const roomReplies = (socket) => socket.received.filter(([event]) => event === 'room').map(([, data]) => data.code);

test('port 3001: only cti-backend and micti itself can use HTTP, only a CTI account can open a socket', async function () {
    const freshdesk = await startServer(() => [200, []]);
    const connector = await startConnector('freshdesk_connector.js', { BE_IMAGE: freshdesk.url + '/config' }, { fakePbx: true });
    const ringing = (extension) => connector.request('POST', '/call', {
        body: { object: 'call', event: 'ringing', value: { extension: extension, calltype: 'InboundExtension', fromnumber: PHONE, tonumber: extension, callrefid: '1766640000.1' } },
    });
    try {
        for (const [method, route] of [['POST', '/call'], ['GET', '/reload-config'], ['GET', '/getlistagentconnect']]) {
            assert.equal((await connector.request(method, route, { key: null })).status, 401, route + ' without key');
            assert.equal((await connector.request(method, route, { key: 'wrong' })).status, 401, route + ' with a wrong key');
        }
        assert.equal((await connector.request('GET', '/reload-config')).status, 200);
        assert.equal((await connector.request('GET', '/getlistagentconnect')).status, 404);
        assert.equal((await connector.request('GET', '/js/socket.js')).status, 404, 'old scripts are no longer served');
        assert.equal((await connector.request('GET', '/', { key: null })).status, 200, 'health check stays open');
        assert.equal((await connector.request('POST', '/call', { body: { event: 'ringing' } })).status, 400, 'an event without value must not stop micti');
        await connector.waitFor(/Refused: HTTP GET \/getlistagentconnect/);
        await assertSocketsNeedToken(connector);

        const agentA = await connector.connect(AGENT_A);
        const agentB = await connector.connect(AGENT_B);
        const register = (extension) => ({ extension: extension, connector_server: 'voice_server_1', freshdesk_user_id: 1, api_domain: freshdesk.url + '/', api_key: 'x' });
        agentB.emit('userConnectv2', register('2002'));
        agentA.emit('userConnectv2', register('2002'));
        agentA.emit('userConnectv2', register('2001'));
        agentA.emit('logout', { extension: '2002', connector_server: 'voice_server_1' });
        agentA.emit('userConnectv2', { extension: '', connector_server: 'voice_server_1' });
        agentA.emit('userConnectv2', null);
        await waitUntil(() => roomReplies(agentA).length === 4 && roomReplies(agentB).length === 1, () => connector.log);
        assert.deepEqual(roomReplies(agentA), [403, 200, 403, 403], 'extension of Agent B refused, own extension accepted');
        assert.deepEqual(roomReplies(agentB), [200]);

        await ringing('2002');
        await ringing('2001');
        const calls = (socket) => socket.received.filter(([event]) => event === 'callEvent').map(([, data]) => decode(data).value.extension);
        await waitUntil(() => calls(agentA).length && calls(agentB).length, () => connector.log);
        assert.deepEqual(calls(agentA), ['2001'], 'Agent A only sees calls of extension 2001');
        assert.deepEqual(calls(agentB), ['2002']);
        assert.deepEqual(freshdesk.requests.filter((req) => req.url !== '/config'), [], 'the address sent by the client is never called');
    } finally {
        connector.stop();
        freshdesk.close();
    }
});

test('port 3002: HTTP needs the key, unused commands are gone, values cannot inject a PBX command', async function () {
    const connector = await startConnector('ami_for_connector.js', { FAKE_TENANT_SECRET: 's' }, { fakePbx: true });
    const blacklist = (route, item) => connector.request('POST', route, { body: { data: [item] } });
    const secretQueries = () => connector.queries.filter((query) => /secret\s*=/.test(query.sql));
    try {
        await connector.waitFor(/Webhook config loaded/);
        for (const [method, route] of [...REMOVED_ROUTES, ['POST', '/addBlacklist'], ['POST', '/removeBlacklist'], ['GET', '/restartWebhook?secret=s']]) {
            assert.equal((await connector.request(method, route, { key: null, body: method === 'POST' ? {} : undefined })).status, 401, route);
        }
        for (const [method, route] of REMOVED_ROUTES) {
            assert.equal((await connector.request(method, route, { body: { extension: '2001', queue: '20001', channel: 'x' } })).status, 404, route);
            await connector.waitFor(new RegExp('Refused: HTTP ' + method + ' ' + route + ' \\(route does not exist\\)'));
        }
        const injections = [{ caller: PHONE + ' "x"\r\nAction: Originate', reason: 'spam' }, { caller: PHONE, reason: 'a"\r\nAction: Originate' }, {}];
        for (const item of injections) {
            assert.deepEqual((await blacklist('/addBlacklist', item)).body.code, 400);
        }
        assert.equal((await blacklist('/removeBlacklist', injections[0])).body.code, 400);
        assert.equal((await connector.request('POST', '/addBlacklist', { body: { data: 'x' } })).body.code, 400);
        assert.equal((await blacklist('/addBlacklist', { caller: PHONE, reason: 'Khách quấy rối' })).body.code, 200);
        assert.equal((await blacklist('/removeBlacklist', { caller: PHONE })).body.code, 200);
        await waitUntil(() => connector.amiCommands.length >= 2, () => connector.log);
        assert.deepEqual(connector.amiCommands, [
            { action: 'command', command: 'database put blacklist ' + PHONE + ' "Khách quấy rối"' },
            { action: 'command', command: 'database del blacklist ' + PHONE },
        ], 'nothing refused reached the PBX');

        assert.equal((await connector.request('GET', '/restartWebhook?secret=' + encodeURIComponent("x' OR '1'='1"))).body.code, 200);
        await waitUntil(() => secretQueries().length, () => connector.log);
        assert.equal(secretQueries().length, 1);
        assert.deepEqual(secretQueries()[0].params, ["x' OR '1'='1"], 'the secret is a parameter, not part of the SQL');
        assert.ok(!secretQueries()[0].sql.includes("'1'"));
    } finally {
        connector.stop();
    }
});

test('port 3002: an Agent only controls the queues of the own extension and receives no data of other calls', async function () {
    const connector = await startConnector('ami_for_connector.js', { FAKE_TENANT_SECRET: 's' }, { fakePbx: true });
    try {
        await assertSocketsNeedToken(connector);
        const agent = await connector.connect(AGENT_A);
        REMOVED_EVENTS.forEach((event) => agent.emit(event, { extension: '2001', spyExten: '2002', queue: '20001', type: 'eavesDropCall', callInfo: { curExtension: '2001', spyExtension: '2002' } }));
        agent.emit('subscribeWallboard', {});
        agent.emit('userConnect', { accountId: 'user_2001', extension: '2001', queues: '' });
        for (const extension of ['2002', '2001 queue 20001', '', undefined]) {
            agent.emit('loginQueuev3', { extension: extension, queue: '20001', penalty: '0' });
            agent.emit('logoutQueuev2', { extension: extension, queue: '20001' });
            agent.emit('pauseQueuev2', { extension: extension, queue: '20001', paused: true });
        }
        agent.emit('pauseQueuev2', { extension: '2001', queue: '20001 reason "x"\r\nAction: Originate', paused: true });
        agent.emit('loginQueuev3', { extension: '2001', queue: '20001', penalty: '1\r\nAction: Originate' });
        agent.emit('pauseQueuev2', { extension: '2001', queue: '20001', paused: true });
        agent.emit('pauseQueuev2', { extension: '2001', queue: '20001', paused: false });
        agent.emit('logoutQueuev2', { extension: '2001', queue: '20001' });
        await waitUntil(() => connector.amiCommands.length >= 5, () => connector.log);

        const member = 'Local/2001@from-queue/n';
        assert.deepEqual(connector.amiCommands, [
            { action: 'queueadd', interface: member, queue: '20001', membername: '2001', stateinterface: 'hint:2001@ext-local', penalty: '0' },
            { action: 'queuelog', interface: member, queue: '20001', event: 'AGENTLOGIN', message: '2001' },
            { action: 'command', command: 'queue pause member ' + member + ' queue 20001 reason "ACW"' },
            { action: 'command', command: 'queue unpause member ' + member + ' queue 20001 reason "ACW"' },
            { action: 'queueremove', interface: member, queue: '20001' },
        ], 'only the valid commands, in the order they were sent');
        REMOVED_EVENTS.forEach((event) => assert.ok(connector.log.includes('Refused: event ' + event + ' '), event + ' must be written to the log'));
        assert.ok(!connector.log.includes('subscribeWallboard'), 'sent by the current app, nothing to report');

        const call = { event: 'DialBegin', context: 'macro-dial-one', channel: 'PJSIP/trunk-1', destchannel: 'PJSIP/2002-2', calleridnum: PHONE, destcalleridnum: '2002', uniqueid: '1766640000.1', destuniqueid: '1766640000.2', linkedid: '1766640000.1', destlinkedid: '1766640000.1' };
        connector.pbxEvent('dialbegin', call);
        connector.pbxEvent('extensionstatus', { event: 'ExtensionStatus', exten: '2002', statustext: 'Ringing', hint: 'PJSIP/2002' });
        connector.pbxEvent('dialend', { ...call, event: 'DialEnd', dialstatus: 'ANSWER' });
        connector.pbxEvent('hangup', { ...call, event: 'Hangup' });
        connector.pbxEvent('queuememberremoved', { event: 'QueueMemberRemoved', queue: '20001', membername: '2002' });
        await connector.waitFor(/QueueMemberRemoved/);
        assert.deepEqual(agent.received, [], 'calls of extension 2002 are not sent to extension 2001');
    } finally {
        connector.stop();
    }
});

test('port 3002: events of the tenant reach /call with the key, an external webhook never sees it', async function () {
    const callRoute = await startServer();
    const external = await startServer();
    const publicUrl = 'https://cti.example.test';
    const queueEvent = { event: 'QueueMemberAdded', queue: '20001', membername: '2001', stateinterface: 'hint:2001@ext-local' };
    const start = (webhookUrl) => startConnector('ami_for_connector.js', { FAKE_WEBHOOK_URL: webhookUrl, MICTI_PUBLIC_URL: publicUrl, SOCKET_FRESHDESK_PORT: String(callRoute.port), AMI_ALIAS: 'pbx01' }, { fakePbx: true });
    const [own, other] = await Promise.all([start(publicUrl + '/call'), start(external.url + '/call')]);
    try {
        await own.waitFor(/Webhook config loaded: webhook-1 .*internal/);
        await other.waitFor(/Webhook config loaded: webhook-1 .*external/);
        own.pbxEvent('queuememberadded', queueEvent);
        await waitUntil(() => callRoute.requests.length, () => own.log);
        assert.equal(callRoute.requests[0].url, '/call');
        assert.equal(callRoute.requests[0].headers['x-internal-key'], INTERNAL_KEY);
        assert.deepEqual(callRoute.requests[0].body, { event: 'monitor2', value: { ...queueEvent, connector_server: 'pbx01' }, Object: 'call' });

        other.pbxEvent('queuememberadded', queueEvent);
        await waitUntil(() => external.requests.length, () => other.log);
        assert.equal(callRoute.requests.length, 1);
        assert.ok(!JSON.stringify(external.requests).includes(INTERNAL_KEY));

        external.close();
        other.pbxEvent('queuememberremoved', { ...queueEvent, event: 'QueueMemberRemoved' });
        await other.waitFor(/Webhook error/);
        assert.equal((await other.request('GET', '/')).status, 200, 'an unreachable webhook does not stop micti');
    } finally {
        own.stop();
        other.stop();
        callRoute.close();
    }
});

test('the extension cannot be checked: the command is not run and the app reconnects by itself', async function () {
    const connector = await startConnector('ami_for_connector.js', { FAKE_DB_DOWN: '1' }, { fakePbx: true });
    try {
        const agent = await connector.connect(AGENT_A);
        const closed = new Promise((resolve) => agent.on('disconnect', resolve));
        agent.emit('loginQueuev3', { extension: '2001', queue: '20001' });
        assert.equal(await closed, 'transport close', 'a closed transport is what makes the client reconnect');
        assert.deepEqual(connector.amiCommands, []);
        await connector.waitFor(/Cannot check the owner of extension 2001/);
    } finally {
        connector.stop();
    }
});
