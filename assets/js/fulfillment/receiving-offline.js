/**
 * Receiving while offline (see receiving.js): incoming shipments stored on the device for checking them without a
 * connection, checks and photos stored within the outbox (outbox.js) and replayed once online (see actions.sync in
 * app.js).
 *
 * Outbox entries of a shipment share the item id `receiving-{id}`: the check (type receiving-check, its request key
 * dedupes replays) followed by its photos (type receiving-photo, the photo's key dedupes replays). Photos are stored
 * as blobs within IndexedDB (`receiving-photo-{key}`) until uploaded.
 */
import * as api from './api.js';
import * as db from './db.js';

// Photos stored on the device (not uploaded yet), e.g. ~300 KB each after shrinking.
export const PHOTO_LIMIT = 50;

export const itemKey = ( shipmentId ) => 'receiving-' + shipmentId;

export const isReceivingEntry = ( entry ) => !! entry && 'string' === typeof entry.type && 0 === entry.type.indexOf( 'receiving-' );

const photoStoreKey = ( key ) => 'receiving-photo-' + key;

/**
 * @param {number} length
 * @return {string} Random key (a-z, 0-9), e.g. for photos and request keys.
 */
export function randomKey( length = 16 ) {
    const chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
    const values = new Uint8Array( length );

    if ( globalThis.crypto && globalThis.crypto.getRandomValues ) {
        globalThis.crypto.getRandomValues( values );
    } else {
        values.forEach( ( value, index ) => {
            values[ index ] = Math.floor( Math.random() * 256 );
        } );
    }

    return Array.from( values, ( value ) => chars[ value % chars.length ] ).join( '' );
}

const normalize = ( value ) => String( null === value || undefined === value ? '' : value ).trim().toLowerCase().replace( /^#/, '' );

/**
 * Shipments stored on the device matching a scanned/typed code: tracking number, shipment number or order number
 * (like Receiving::find() on the server, without search).
 *
 * @param {Object[]} shipments
 * @param {string}   code
 * @return {Object[]}
 */
export function matchShipments( shipments, code ) {
    const needle = normalize( code );

    if ( '' === needle ) {
        return [];
    }

    return ( shipments || [] ).filter( ( shipment ) => [ shipment.tracking_id, shipment.number, shipment.order_number ].some( ( value ) => '' !== normalize( value ) && normalize( value ) === needle ) );
}

/**
 * @param {number} userId
 * @return {string}
 */
const cacheKey = ( userId ) => 'receiving-' + userId;

/**
 * @param {number} userId
 * @return {Promise<Object>} lists (overview), shipments (id => details), time (fetched, ms)
 */
export async function loadCache( userId ) {
    const stored = await db.get( cacheKey( userId ) );

    return Object.assign( { lists: null, shipments: {}, time: 0 }, stored && 'object' === typeof stored ? stored : {} );
}

export function saveCache( userId, cache ) {
    return db.set( cacheKey( userId ), cache );
}

/**
 * @param {string} key
 * @param {Blob}   blob
 * @return {Promise}
 */
export function storePhoto( key, blob ) {
    return db.setRaw( photoStoreKey( key ), blob );
}

export function removePhoto( key ) {
    return db.remove( photoStoreKey( key ) );
}

/**
 * Removes the stored photos of outbox entries, e.g. entries removed after a conflict.
 *
 * @param {Object[]} entries
 * @return {Promise}
 */
export function cleanup( entries ) {
    return Promise.all( ( entries || [] ).filter( ( entry ) => 'receiving-photo' === entry.type && entry.photoKey ).map( ( entry ) => removePhoto( entry.photoKey ) ) );
}

/**
 * Sends a stored outbox entry of receiving (see actions.sync in app.js): checks as JSON, photos as upload.
 *
 * @param {Object} entry
 * @return {Promise<Object>}
 */
export async function replay( entry ) {
    if ( 'receiving-photo' !== entry.type ) {
        return api.request( entry.path, { method: 'POST', body: entry.body } );
    }

    const blob = await db.get( photoStoreKey( entry.photoKey ) );

    // Lost (e.g. storage cleared by the browser): nothing to upload.
    if ( ! blob ) {
        return {};
    }

    const body = new window.FormData();

    body.append( 'photo', blob, ( entry.body.name || 'photo' ) + '.jpg' );
    body.append( 'key', entry.body.key );

    if ( entry.body.issue ) {
        body.append( 'issue', entry.body.issue );
    }

    const photo = await api.request( entry.path, { method: 'POST', body } );

    await removePhoto( entry.photoKey );

    return photo;
}
