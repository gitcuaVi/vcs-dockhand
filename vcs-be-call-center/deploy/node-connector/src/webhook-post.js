'use strict';

/**
 * Posts call events to the webhook of a tenant (address entered in the Tenant screen).
 * For the app, that webhook is the /call route of micti itself under its public address: those events stay inside the
 * container and carry the internal key. Any other address belongs to an external system and never receives the key.
 */
const request = require('@cypress/request');
const console = require('./safe-log');
const { INTERNAL_KEY_HEADER } = require('./access-guard');

/** Host and path only: http and https of the same address are the same webhook */
function addressOf(url) {
    try {
        const { host, pathname } = new URL(url);
        return host + pathname.replace(/\/+$/, '');
    } catch {
        return null;
    }
}

/**
 * @param {{ publicUrl: string, port: number|string, key: string, request?: Function }} options
 *        publicUrl: address of port 3001 as the app uses it, port: local port of the /call route
 */
function createWebhookPost({ publicUrl, port, key, request: send = request }) {
    const ownAddress = addressOf(String(publicUrl || '').replace(/\/+$/, '') + '/call');
    if (ownAddress === null) console.error('MICTI_PUBLIC_URL is missing or invalid: call events cannot reach the app');

    const isOwnWebhook = (url) => ownAddress !== null && addressOf(url) === ownAddress;

    function postWebhook(url, body, callback) {
        const options = { method: 'POST', body: body, json: true, url: url, rejectUnauthorized: false };
        const target = isOwnWebhook(url)
            ? { ...options, url: 'http://127.0.0.1:' + port + '/call', headers: { [INTERNAL_KEY_HEADER]: key } }
            : options;
        send(target, function (err, res, responseBody) {
            if (err) console.log('Webhook error', body.event, err.message);
            if (callback) callback(err, responseBody);
        });
    }

    return { postWebhook, isOwnWebhook };
}

module.exports = { createWebhookPost };
