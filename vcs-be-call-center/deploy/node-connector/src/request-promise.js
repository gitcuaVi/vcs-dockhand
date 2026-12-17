'use strict';

/**
 * Minimal replacement for the 'request-promise' package (default "simple" mode),
 * built on @cypress/request so the deprecated 'request' tree is not installed.
 * Resolves with the response body on a 2xx status, rejects with the network
 * error or with a StatusCodeError-like object for any other status.
 */
const request = require('@cypress/request');

function requestPromise(options) {
    return new Promise(function (resolve, reject) {
        request(options, function (err, res, body) {
            if (err) {
                reject({ name: 'RequestError', message: String(err), cause: err, error: err, options: options });
                return;
            }
            if (res.statusCode < 200 || res.statusCode >= 300) {
                reject({ name: 'StatusCodeError', statusCode: res.statusCode, message: res.statusCode + ' - ' + JSON.stringify(body), error: body, options: options });
                return;
            }
            resolve(body);
        });
    });
}

module.exports = requestPromise;
