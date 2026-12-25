'use strict';

const test = require('node:test');
const assert = require('node:assert');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { maskPhones } = require('../safe-log');

test('masks customer phone numbers and keeps the last 3 digits', function () {
    assert.strictEqual(maskPhones('0901234567'), '*******567');
    assert.strictEqual(maskPhones('+84901234567'), '+********567');
    assert.strictEqual(maskPhones('901234567'), '******567');
    assert.strictEqual(maskPhones('{"fromnumber":"0901234567","tonumber":"2001"}'), '{"fromnumber":"*******567","tonumber":"2001"}');
    assert.strictEqual(maskPhones('contacts?phone=%2B84901234567&x=0912345678'), 'contacts?phone=%2B********567&x=*******678');
});

test('keeps call ids, extensions, dates and IP addresses readable', function () {
    const text = 'callrefid 1766640000.123 ext 2001 queue 20001 PJSIP/2001-0000001a 10:05 25-12-2026 192.168.10.25:5038';
    assert.strictEqual(maskPhones(text), text);
    assert.strictEqual(
        maskPhones('q-20001-0901234567-20261225-100500-1766640000.123.wav'),
        'q-20001-*******567-20261225-100500-1766640000.123.wav'
    );
});

test('formats arguments like console, then masks them', function () {
    const script = "const safeLog = require('./safe-log');"
        + "safeLog.log('call %s', 'in', { from: '0901234567', callid: '1766640000.123' }, 100);"
        + "safeLog.error('to', '0912345678');";
    const result = spawnSync(process.execPath, ['-e', script], { cwd: path.join(__dirname, '..'), encoding: 'utf8' });
    assert.strictEqual(result.stdout, "call in { from: '*******567', callid: '1766640000.123' } 100\n");
    assert.strictEqual(result.stderr, 'to *******678\n');
});
