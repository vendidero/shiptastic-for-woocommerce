/**
 * Unit tests for the plural forms of the app's texts (assets/js/fulfillment/plural.js).
 *
 * Run: npm run test:js
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { plural } from '../../assets/js/fulfillment/plural.js';

test( 'the form follows the first number', () => {
    const forms = [ '%d order', '%d orders' ];

    assert.equal( plural( forms, [ 1 ] ), '%d order' );
    assert.equal( plural( forms, [ 0 ] ), '%d orders' );
    assert.equal( plural( forms, [ 2 ] ), '%d orders' );
    assert.equal( plural( forms, [ '1' ] ), '%d order' );
    assert.equal( plural( forms, [ 'Shirt', 1 ] ), '%d order' );
} );

test( 'texts without forms are kept', () => {
    assert.equal( plural( 'Download files (%d)', [ 3 ] ), 'Download files (%d)' );
} );
