/**
 * Unit tests for the unit formatting (assets/js/fulfillment/units.js).
 *
 * Run: npm run test:js (node --test, no browser or WordPress required).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { formatPounds } from '../../assets/js/fulfillment/units.js';

// The decimal separator follows the locale.
const formatPoundsEn = ( pounds ) => formatPounds( pounds ).replace( ',', '.' );

test( 'pounds are shown as pounds and ounces', () => {
    assert.equal( formatPoundsEn( 2.21875 ), '2 lb 3.5 oz' );
    assert.equal( formatPoundsEn( 2 ), '2 lb' );
    assert.equal( formatPoundsEn( 0.75 ), '12 oz' );
    assert.equal( formatPoundsEn( 0 ), '0 oz' );
    // Rounded to 16 oz: the next pound.
    assert.equal( formatPoundsEn( 1.9999 ), '2 lb' );
} );
