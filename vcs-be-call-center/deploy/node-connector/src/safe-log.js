'use strict';

/**
 * Console that masks customer phone numbers before writing (finding N15), used as:
 *   const console = require('./safe-log');
 * Same rule as App\Services\PhoneMask in cti-backend: only the last 3 digits stay visible, 0901234567 -> *******567.
 * Asterisk call ids such as 1733812345.123 are left as they are, they are needed to trace a call.
 */
const util = require('util');

const VISIBLE_DIGITS = 3;

/** 9 to 15 digits, optional leading +, not part of a longer number or of a call id */
const PHONE_IN_TEXT = /(?<![0-9.])[0-9]{9,15}(?![0-9]|\.[0-9])/g;

function maskPhones(text) {
    return text.replace(PHONE_IN_TEXT, function (digits) {
        return '*'.repeat(digits.length - VISIBLE_DIGITS) + digits.slice(-VISIBLE_DIGITS);
    });
}

function masked(write) {
    return function (...args) {
        write(maskPhones(util.format(...args)));
    };
}

module.exports = {
    log: masked(console.log),
    info: masked(console.info),
    warn: masked(console.warn),
    error: masked(console.error),
    maskPhones: maskPhones,
};
