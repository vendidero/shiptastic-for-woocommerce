/**
 * Item check list shared by steps verifying items (pick, pack): counts per order item in `state.form.counted`,
 * changed by scanning (SKU/GTIN, keyboard wedge scanners), swiping (right: +1, left: -1), steppers or "all".
 * The list items are `state.view.items` (id, name, sku, gtin, quantity, location).
 *
 * Steps using the list validate it via callbacks.validateChecklist( message ), e.g. as callbacks.validate_pick.
 */
import { store, getContext, getConfig, getElement, withSyncEvent } from '@wordpress/interactivity';
import { formatWeight, itemWeightText } from './weight.js';

const NAMESPACE = 'shiptastic/fulfillment';

/*
 * Keyboard wedge scanners (hand scanners acting as keyboard) outside the scan field: characters typed in a fast burst
 * (< 50ms apart), finished with Enter, count as a scan.
 */
const WEDGE_MAX_INTERVAL = 50;
const WEDGE_MIN_LENGTH = 3;
let wedge = { code: '', last: 0 };

/**
 * Codes are compared case-insensitively, numeric codes without leading zeros: scanners send a UPC-A (12 digits) as
 * EAN-13 with a leading 0.
 *
 * @param {string} code
 * @return {string}
 */
const normalizeCode = ( code ) => {
    const value = String( code || '' ).trim().toLowerCase();

    return /^\d+$/.test( value ) ? value.replace( /^0+(?=\d)/, '' ) : value;
};

const isEditable = ( element ) => !! element && ( element.isContentEditable || [ 'INPUT', 'TEXTAREA', 'SELECT' ].includes( element.tagName ) );

// Haptic feedback (devices supporting it, e.g. Android scanners/phones).
const vibrate = ( pattern ) => {
    if ( navigator.vibrate ) {
        try {
            navigator.vibrate( pattern );
        } catch ( error ) {}
    }
};

const { state, actions, callbacks } = store( NAMESPACE, {
    state: {
        checklist: {
            get count() {
                const { item } = getContext();
                return state.form.counted && state.form.counted[ item.id ] ? state.form.counted[ item.id ] : 0;
            },
            // The item just scanned (flash).
            get isItemScanned() {
                const { item } = getContext();
                return state.checklist.scanned === String( item.id );
            },
            // Items matching an ambiguous scan (several items share the code): the user picks the right one.
            get isItemAmbiguous() {
                const { item } = getContext();
                return ( state.checklist.ambiguous || [] ).includes( String( item.id ) );
            },
            get isItemComplete() {
                const { item } = getContext();
                return state.checklist.count >= item.quantity;
            },
            get isComplete() {
                return ( state.view.items || [] ).every( ( item ) => ( state.form.counted[ item.id ] || 0 ) >= item.quantity );
            },
            get isItemMissing() {
                return state.showValidation && ! state.checklist.isItemComplete;
            },
            get checked() {
                return ( state.view.items || [] ).reduce( ( sum, item ) => sum + Math.min( item.quantity, state.form.counted[ item.id ] || 0 ), 0 );
            },
            get total() {
                return ( state.view.items || [] ).reduce( ( sum, item ) => sum + item.quantity, 0 );
            },
            // Item meta: SKU + weight of the counted units (follows the count), as chosen within the app settings.
            get itemMeta() {
                const { item } = getContext();
                const parts = [ state.itemDisplay.sku ? item.sku : '', state.itemDisplay.weight ? itemWeightText( item.weight, state.checklist.count ) : '' ];

                return parts.filter( Boolean ).join( ' · ' );
            },
            // Weight of the units counted so far.
            get weightText() {
                const weight = ( state.view.items || [] ).reduce( ( sum, item ) => sum + ( parseFloat( item.weight ) || 0 ) * ( state.form.counted[ item.id ] || 0 ), 0 );
                return weight > 0 ? formatWeight( weight ) : '';
            },
            get progressText() {
                return getConfig( NAMESPACE ).i18n.checklistProgress.replace( '%1$d', state.checklist.checked ).replace( '%2$d', state.checklist.total );
            },
            get progressStyle() {
                return 'width: ' + ( state.checklist.total ? Math.round( ( state.checklist.checked / state.checklist.total ) * 100 ) : 0 ) + '%';
            },
        },
    },
    callbacks: {
        /**
         * @param {string} message Message containing %s for the list of missing items.
         * @return {string} The error message, empty in case all items are checked.
         */
        validateChecklist( message ) {
            const missing = ( state.view.items || [] )
                .filter( ( item ) => ( state.form.counted[ item.id ] || 0 ) < item.quantity )
                .map( ( item ) => ( state.form.counted[ item.id ] || 0 ) + '/' + item.quantity + ' × ' + item.name );

            return missing.length > 0 ? message.replace( '%s', missing.join( ', ' ) ) : '';
        },
    },
    actions: {
        checklist: {
            set( item, quantity ) {
                state.checklist.ambiguous = [];
                state.form.counted = { ...state.form.counted, [ item.id ]: Math.max( 0, Math.min( item.quantity, quantity ) ) };
            },
            increment() {
                const { item } = getContext();
                actions.checklist.set( item, state.checklist.count + 1 );
            },
            decrement() {
                const { item } = getContext();
                actions.checklist.set( item, state.checklist.count - 1 );
            },
            onSwipe( event ) {
                const { item } = getContext();
                actions.checklist.set( item, state.checklist.count + ( 'right' === event.detail.direction ? 1 : -1 ) );
            },
            all() {
                ( state.view.items || [] ).forEach( ( item ) => actions.checklist.set( item, item.quantity ) );
            },
            /**
             * Counts the item matching a scanned code (SKU/GTIN), with feedback: the item flashes (+ short vibration),
             * unknown codes and items counted completely already are pointed out.
             *
             * @param {string} scanned
             */
            scan( scanned ) {
                const code = normalizeCode( scanned );
                const i18n = getConfig( NAMESPACE ).i18n;

                if ( ! code ) {
                    return;
                }

                const matches = ( state.view.items || [] ).filter( ( item ) => [ item.sku, item.gtin ].filter( Boolean ).map( normalizeCode ).includes( code ) );
                const open = matches.filter( ( candidate ) => ( state.form.counted[ candidate.id ] || 0 ) < candidate.quantity );
                const item = open[ 0 ] || matches[ 0 ];

                if ( ! item ) {
                    vibrate( [ 80, 40, 80 ] );
                    actions.notify( i18n.unknownCode.replace( '%s', String( scanned ).trim() ), 'error', 3000 );
                    return;
                }

                /*
                 * Several open items share the code (e.g. variations inheriting the parent's SKU, inner boxes of a
                 * product): counting the first one could verify the wrong item. The user picks the item instead.
                 */
                if ( open.length > 1 ) {
                    vibrate( [ 80, 40, 80 ] );
                    actions.notify( i18n.ambiguousCode.replace( '%s', open.map( ( candidate ) => candidate.name ).join( ', ' ) ), 'error', 5000 );
                    state.checklist.ambiguous = open.map( ( candidate ) => String( candidate.id ) );
                    return;
                }

                if ( ( state.form.counted[ item.id ] || 0 ) >= item.quantity ) {
                    vibrate( [ 80, 40, 80 ] );
                    actions.notify( i18n.alreadyComplete.replace( '%s', item.name ), 'error', 3000 );
                    return;
                }

                actions.checklist.set( item, ( state.form.counted[ item.id ] || 0 ) + 1 );
                vibrate( 30 );

                // Flash the item (restarted for repeated scans of the same item).
                state.checklist.scanned = '';
                window.requestAnimationFrame( () => {
                    state.checklist.scanned = String( item.id );
                } );
            },
            onScanKeydown: withSyncEvent( ( event ) => {
                if ( 'Enter' !== event.key ) {
                    return;
                }

                event.preventDefault();

                const code = event.target.value;
                event.target.value = '';
                actions.checklist.scan( code );
            } ),
            // Keyboard wedge scanners while the focus is not within a field (only the visible check list reacts).
            onDocumentKeydown: withSyncEvent( ( event ) => {
                const { ref } = getElement();

                if ( ! ref || ! ref.offsetParent || isEditable( event.target ) || event.ctrlKey || event.metaKey || event.altKey ) {
                    return;
                }

                const now = Date.now();

                if ( now - wedge.last > WEDGE_MAX_INTERVAL ) {
                    wedge.code = '';
                }

                wedge.last = now;

                if ( 'Enter' === event.key ) {
                    if ( wedge.code.length >= WEDGE_MIN_LENGTH ) {
                        event.preventDefault();
                        actions.checklist.scan( wedge.code );
                    }

                    wedge = { code: '', last: 0 };
                } else if ( 1 === event.key.length ) {
                    wedge.code += event.key;
                }
            } ),
        },
    },
} );

export { callbacks };
