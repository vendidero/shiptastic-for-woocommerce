/**
 * Unit tests for receiving while offline (assets/js/fulfillment/receiving-offline.js). IndexedDB is not available in
 * node: storage resolves gracefully.
 *
 * Run: npm run test:js
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';

globalThis.window = globalThis.window || {};

const offline = await import( '../../assets/js/fulfillment/receiving-offline.js' );

const shipments = [
    { id: 1, number: '5323', order_number: '9331', tracking_id: 'TESTRCV0004' },
    { id: 2, number: '5302', order_number: '9311', tracking_id: '996019611600000001' },
    { id: 3, number: '5330', order_number: '9311', tracking_id: '' },
];

test( 'shipments are found by tracking, shipment and order number', () => {
    assert.deepEqual( offline.matchShipments( shipments, 'testrcv0004' ).map( ( shipment ) => shipment.id ), [ 1 ] );
    assert.deepEqual( offline.matchShipments( shipments, ' 5302 ' ).map( ( shipment ) => shipment.id ), [ 2 ] );
    // Several returns of an order.
    assert.deepEqual( offline.matchShipments( shipments, '#9311' ).map( ( shipment ) => shipment.id ), [ 2, 3 ] );
} );

test( 'empty values never match', () => {
    assert.deepEqual( offline.matchShipments( shipments, '' ), [] );
    assert.deepEqual( offline.matchShipments( shipments, 'unknown' ), [] );
    assert.deepEqual( offline.matchShipments( null, '5323' ), [] );
} );

test( 'receiving entries are told apart from the ones of runs', () => {
    assert.equal( offline.isReceivingEntry( { type: 'receiving-check' } ), true );
    assert.equal( offline.isReceivingEntry( { type: 'receiving-photo' } ), true );
    assert.equal( offline.isReceivingEntry( { type: 'step' } ), false );
    assert.equal( offline.isReceivingEntry( null ), false );
    assert.equal( offline.itemKey( 5323 ), 'receiving-5323' );
} );

test( 'random keys match the keys accepted by the server', () => {
    const key = offline.randomKey();

    assert.match( key, /^[a-z0-9]{16}$/ );
    assert.notEqual( key, offline.randomKey() );
    assert.match( offline.randomKey( 24 ), /^[a-z0-9]{24}$/ );
} );

test( 'stored photos of entries removed after a conflict are cleaned up', async () => {
    // Without IndexedDB nothing is stored, cleaning up resolves anyway.
    await offline.cleanup( [ { type: 'receiving-check' }, { type: 'receiving-photo', photoKey: 'abcdefgh12345678' } ] );
} );
