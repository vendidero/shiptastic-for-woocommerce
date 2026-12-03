/**
 * Unit tests for the step settings of the workflow editor (assets/js/fulfillment/step-settings.js).
 *
 * Run: npm run test:js (node --test, no browser or WordPress required).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { isSettingShown } from '../../assets/js/fulfillment/step-settings.js';

const settings = [
    { key: 'close', type: 'checkbox', default: false },
    { key: 'manifest', type: 'checkbox', default: false, show_if: { close: true } },
    { key: 'mode', type: 'select', default: 'a' },
    { key: 'extra', type: 'text', default: '', show_if: { mode: [ 'b', 'c' ] } },
];

test( 'settings without conditions are always shown', () => {
    assert.equal( isSettingShown( { settings: {} }, settings[ 0 ], settings ), true );
} );

test( 'checkbox conditions follow the value, the default otherwise', () => {
    assert.equal( isSettingShown( { settings: {} }, settings[ 1 ], settings ), false );
    assert.equal( isSettingShown( { settings: { close: true } }, settings[ 1 ], settings ), true );
    assert.equal( isSettingShown( { settings: { close: 'yes' } }, settings[ 1 ], settings ), true );
    assert.equal( isSettingShown( { settings: { close: false } }, settings[ 1 ], settings ), false );
} );

test( 'a list of values matches any of them', () => {
    assert.equal( isSettingShown( { settings: {} }, settings[ 3 ], settings ), false );
    assert.equal( isSettingShown( { settings: { mode: 'c' } }, settings[ 3 ], settings ), true );
} );
