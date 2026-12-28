'use strict';

/**
 * Checks of values received from outside before they are placed in an AMI action, an Asterisk CLI command
 * or an API path: a space, quote, slash or line break in one of them would change the command or add a second one.
 */
const MAX_REASON_LENGTH = 255;

const isDigits = (value, maxLength) =>
    (typeof value === 'string' || typeof value === 'number') && new RegExp('^[0-9]{1,' + maxLength + '}$').test(String(value));

const isExtension = (value) => isDigits(value, 10);
const isQueue = (value) => isDigits(value, 10);
const isPenalty = (value) => isDigits(value, 3);
const isPhone = (value) => isDigits(value, 20);
/** Part of a Freshdesk API path */
const isTicketId = (value) => isDigits(value, 20);

/** Text placed between double quotes in a CLI command */
function isReason(value) {
    if (typeof value !== 'string' || /["\\\p{Cc}]/u.test(value)) return false;
    const length = [...value].length;
    return length > 0 && length <= MAX_REASON_LENGTH;
}

module.exports = { isExtension, isQueue, isPenalty, isPhone, isTicketId, isReason };
