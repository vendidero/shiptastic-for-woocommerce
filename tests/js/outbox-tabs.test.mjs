/**
 * The outbox (assets/js/fulfillment/outbox.js) used by two tabs at once: changes of one tab must not overwrite the
 * entries of the other one. Uses a minimal in-memory IndexedDB (transactions run one after another, like IndexedDB's
 * readwrite transactions on the same store).
 *
 * Run: npm run test:js
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';

const data = new Map();
let chain = Promise.resolve();

/*
 * Transactions run one after another: a transaction's requests (incl. the ones made within onsuccess callbacks) run
 * during its turn, it completes once no requests are left.
 */
const fakeDb = {
    objectStoreNames: { contains: () => true },
    transaction() {
        const transaction = {};
        const pending = [];

        const request = ( run ) => {
            const req = {};

            pending.push( () => {
                req.result = run();

                if ( req.onsuccess ) {
                    req.onsuccess();
                }
            } );

            return req;
        };

        const objectStore = {
            get: ( key ) => request( () => ( data.has( key ) ? JSON.parse( data.get( key ) ) : undefined ) ),
            put: ( value, key ) => request( () => data.set( key, JSON.stringify( value ) ) ),
            delete: ( key ) => request( () => data.delete( key ) ),
        };

        transaction.objectStore = () => objectStore;

        chain = chain.then( async () => {
            // Give the caller the chance to make its first request.
            await new Promise( ( resolve ) => setTimeout( resolve, 1 ) );

            while ( pending.length ) {
                pending.shift()();
                await new Promise( ( resolve ) => setTimeout( resolve, 1 ) );
            }

            if ( transaction.oncomplete ) {
                transaction.oncomplete();
            }
        } );

        return transaction;
    },
};

globalThis.window = {
    indexedDB: {
        open() {
            const req = {};

            queueMicrotask( () => {
                req.result = fakeDb;
                req.onsuccess();
            } );

            return req;
        },
    },
};

// Two tabs: separate module instances (own in-memory copies) sharing the same database.
const tabA = await import( '../../assets/js/fulfillment/outbox.js?tab=a' );
const tabB = await import( '../../assets/js/fulfillment/outbox.js?tab=b' );

test( 'entries of other tabs are kept', async () => {
    await tabA.load( 7 );
    await tabB.load( 7 );

    await Promise.all( [
        tabA.add( { id: 'a1', itemId: 1, type: 'step' } ),
        tabB.add( { id: 'b1', itemId: 2, type: 'step' } ),
    ] );
    await tabA.add( { id: 'a2', itemId: 1, type: 'release' } );

    assert.deepEqual( ( await tabB.reload() ).map( ( entry ) => entry.id ).sort(), [ 'a1', 'a2', 'b1' ] );

    await tabB.remove( 'a1' );
    await tabA.removeItem( 2 );

    assert.deepEqual( ( await tabA.reload() ).map( ( entry ) => entry.id ), [ 'a2' ] );
    assert.deepEqual( ( await tabB.reload() ).map( ( entry ) => entry.id ), [ 'a2' ] );
} );
