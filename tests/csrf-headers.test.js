import test from 'node:test';
import assert from 'node:assert/strict';
import { xsrfHeaders } from '../resources/js/lib/csrf.js';

test('reads the current XSRF cookie for each request', () => {
    globalThis.document = { cookie: 'other=value;XSRF-TOKEN=first%3D' };
    assert.deepEqual(xsrfHeaders(), { 'X-XSRF-TOKEN': 'first=' });

    document.cookie = 'other=value; XSRF-TOKEN=second%2Fvalue';
    assert.deepEqual(xsrfHeaders(), { 'X-XSRF-TOKEN': 'second/value' });
});

test('reports a missing XSRF cookie', () => {
    globalThis.document = { cookie: 'other=value' };
    assert.throws(() => xsrfHeaders(), /No se encontró el token de seguridad/);
});
