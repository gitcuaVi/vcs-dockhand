'use strict';

/**
 * Socket commands carrying an extension: the extension must be the one assigned in freshdesk_config
 * to the account of the token, whatever the client declares.
 */
const mysql = require('mysql');
const console = require('./safe-log');
const { logRefusal } = require('./access-guard');
const { isExtension } = require('./pbx-input');

const MAX_CONNECTIONS = 5;
const OWNER_SQL = "SELECT 1 FROM freshdesk_config WHERE groupId = ? AND fd_userId = ? AND extension = ? AND status = 'active' LIMIT 1";

let pool = null;

function getPool() {
    if (pool === null) {
        pool = mysql.createPool({
            connectionLimit: MAX_CONNECTIONS,
            host: process.env.DB_HOST,
            port: process.env.DB_PORT,
            user: process.env.DB_USER,
            password: process.env.DB_PASS,
            database: process.env.DB_DATABASE,
        });
    }
    return pool;
}

/** @returns {Promise<boolean>} */
function ownsExtension(account, extension) {
    return new Promise(function (resolve, reject) {
        const params = [String(account.tenantId), String(account.userId), String(extension)];
        getPool().query(OWNER_SQL, params, (err, rows) => (err ? reject(err) : resolve(rows.length > 0)));
    });
}

async function runForOwnExtension(socket, data, run, onRefused) {
    const extension = data === null || typeof data !== 'object' ? undefined : data.extension;
    let isOwner = false;
    try {
        isOwner = isExtension(extension) && await ownsExtension(socket.data.account, extension);
    } catch (err) {
        console.log('Cannot check the owner of extension ' + extension + ':', err.message);
        // Closing the transport makes the app reconnect and register again, which is the retry
        socket.conn.close();
        return;
    }
    if (isOwner) {
        run({ ...data, extension: String(extension) });
        return;
    }
    logRefusal('extension ' + extension + ' (not assigned to Freshdesk user ' + socket.data.account.userId + ')');
    if (onRefused) onRefused();
}

/**
 * Registers a command that only runs for the own extension. Commands of one socket run one after the other,
 * in the order received (the check reads the database, a login followed by a pause must stay in this order).
 */
function onOwnExtension(socket, event, run, onRefused) {
    socket.on(event, function (data) {
        const previous = socket.data.lastCommand || Promise.resolve();
        socket.data.lastCommand = previous
            .then(() => runForOwnExtension(socket, data, run, onRefused))
            .catch((err) => console.log('Error ' + event, err));
    });
}

module.exports = { onOwnExtension };
