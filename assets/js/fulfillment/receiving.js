/**
 * Receiving within the fulfillment app (overview): incoming shipments (returns, inbound shipments) expected, arrived
 * and on hold. Staff scans a parcel (tracking, return or order number), checks its items (OK/damaged units, unexpected
 * items) and finishes: checked (all OK, missing units stay expected as a shipment of their own) or on hold (a decision
 * is made within the order, wp-admin). Admins/shop managers refund checked returns right afterwards.
 *
 * Needs the connection - finding parcels is a server search, the actions are disabled while offline.
 */
import { store, getContext, getConfig, withSyncEvent } from '@wordpress/interactivity';
import * as api from './api.js';
import * as dialog from './dialog.js';
import * as outbox from './outbox.js';
import * as offline from './receiving-offline.js';
import { plural } from './plural.js';

const NAMESPACE = 'shiptastic/fulfillment';
const i18n = () => getConfig( NAMESPACE ).i18n.receiving;
const format = ( text, ...values ) => {
    let index = 0;
    return plural( text, values ).replace( /%(\d+\$)?[sd]/g, ( match, position ) => String( position ? values[ parseInt( position, 10 ) - 1 ] : values[ index++ ] ) );
};

// Codes are compared case-insensitively, numeric codes without leading zeros (UPC-A sent as EAN-13).
const normalizeCode = ( code ) => {
    const value = String( code || '' ).trim().toLowerCase();

    return /^\d+$/.test( value ) ? value.replace( /^0+(?=\d)/, '' ) : value;
};

const vibrate = ( pattern ) => {
    if ( navigator.vibrate ) {
        try {
            navigator.vibrate( pattern );
        } catch ( error ) {}
    }
};

const emptySheet = () => ( {
    open: false,
    mode: '',
    saving: false,
    error: '',
    shipment: { items: [], check: {} },
    counts: {},
    scanned: '',
    unexpected: [],
    unexpected_name: '',
    photos: [],
    uploading: false,
    // Details of damaged units (issue key => note) and decisions on hold (issue key => decision, deduction).
    issueNotes: {},
    // Missing units per item: still expected (default) or not returned (line id => decision).
    missingDecisions: {},
    decisions: {},
    resolve_note: '',
    note: '',
    received_with: '',
    hold_reason: '',
    restock: true,
    result: null,
    refund: null,
    refundLoading: false,
    refunded: null,
    requestKey: '',
    // Request key of the check (retries, replays of checks made offline).
    checkKey: '',
    create: {},
} );

/**
 * Focuses an element by id or selector (after rendering), e.g. the scan field or the sheet's Done button.
 *
 * @param {string} target Element id or selector (starting with "." or "[").
 */
const focus = ( target ) => {
    window.setTimeout( () => {
        const element = /^[.\[]/.test( target ) ? document.querySelector( target ) : document.getElementById( target );

        if ( element && ! element.disabled && null !== element.offsetParent ) {
            element.focus();
        }
    }, 50 );
};

/*
 * Keyboard wedge scanners (hand scanners acting as keyboard) outside the scan fields: characters typed in a fast burst
 * (< 50ms apart), finished with Enter, count as a scan. The Enter never triggers the button focused (e.g. a refund).
 */
const WEDGE_MAX_INTERVAL = 50;
const WEDGE_MIN_LENGTH = 3;
let wedge = { code: '', last: 0 };

const isEditable = ( element ) => !! element && ( element.isContentEditable || [ 'INPUT', 'TEXTAREA', 'SELECT' ].includes( element.tagName ) );

const errorMessage = ( error ) => ( error && error.message ? error.message : i18n().error );

// Decisions of "Accept all" (lifting the hold), see Receiving::get_default_decision().
const DEFAULT_DECISIONS = { damaged: 'accept', missing: 'expected', unexpected: 'keep' };

/**
 * Amounts in the shop's price format (see Receiving::get_price_format()).
 *
 * @param {string|number} value E.g. "20,50" (decimal comma).
 * @param {Object}        format  decimals, decimal, thousand, format (%1$s symbol, %2$s amount), symbol
 * @return {number}
 */
const parsePrice = ( value, format ) => {
    let text = String( value || '' ).trim();

    if ( format && format.thousand && format.thousand !== format.decimal ) {
        text = text.split( format.thousand ).join( '' );
    }

    const number = parseFloat( text.replace( ( format && format.decimal ) || '.', '.' ) );

    return isNaN( number ) ? 0 : number;
};

/**
 * @param {number} amount
 * @param {Object} format
 * @return {string} E.g. 60,00 €
 */
const formatPrice = ( amount, format ) => {
    const decimals = format ? parseInt( format.decimals, 10 ) : 2;
    const parts = Math.abs( amount ).toFixed( decimals ).split( '.' );

    parts[ 0 ] = parts[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, ( format && format.thousand ) || '' );

    const number = ( amount < 0 ? '-' : '' ) + parts.join( ( format && format.decimal ) || '.' );

    // WooCommerce's price format: %1$s currency symbol, %2$s amount (e.g. "%2$s %1$s").
    return ( ( format && format.format ) || '%1$s%2$s' ).replace( '%1$s', ( format && format.symbol ) || '' ).replace( '%2$s', number );
};

/**
 * @param {number} total
 * @param {number} deduction
 * @param {Object} priceFormat
 * @return {string} The refund of a unit (e.g. 80,00 € or 80,00 € → 60,00 €).
 */
const refundText = ( total, deduction, priceFormat ) => {
    const refund = Math.max( 0, total - deduction );

    return deduction > 0 ? formatPrice( total, priceFormat ) + ' → ' + formatPrice( refund, priceFormat ) : formatPrice( total, priceFormat );
};

// Issue key of a damaged unit (shipment item, number of the unit).
const unitKey = ( itemId, index ) => 'i' + itemId + 'x' + index;

/*
 * Offline (see receiving-offline.js): the shipments stored on the device (lists, details of arrived and expected
 * shipments) and the photos taken offline (key => blob) until the check is stored within the outbox.
 */
let cache = null;
const localPhotos = new Map();
// Details stored on the device are refreshed at most every few minutes.
const CACHE_TTL = 5 * 60 * 1000;
const userId = () => getConfig( NAMESPACE ).userId || 0;
const isNetworkError = ( error ) => ! error || ! error.status;

const ensureCache = async () => {
    if ( ! cache ) {
        cache = await offline.loadCache( userId() );
    }

    return cache;
};

const discardLocalPhotos = ( photos ) => {
    ( photos || [] ).filter( ( photo ) => photo.local ).forEach( ( photo ) => {
        localPhotos.delete( photo.key );
        window.URL.revokeObjectURL( photo.url );
    } );
};

// Photos stored on the device: within the outbox (not uploaded yet) and taken within the sheet.
const storedPhotoCount = () => outbox.all().filter( ( entry ) => 'receiving-photo' === entry.type ).length + localPhotos.size;

/**
 * Shrinks a photo (max. 1600px, JPEG) before uploading: less data via mobile connections. The original is used in case
 * the browser cannot decode it.
 *
 * @param {File} file
 * @return {Promise<Blob>}
 */
const shrinkImage = ( file ) => new Promise( ( resolve ) => {
    const MAX = 1600;
    const url = window.URL.createObjectURL( file );
    const image = new window.Image();

    image.onload = () => {
        const scale = Math.min( 1, MAX / Math.max( image.width, image.height ) );
        const canvas = document.createElement( 'canvas' );

        canvas.width = Math.round( image.width * scale );
        canvas.height = Math.round( image.height * scale );
        canvas.getContext( '2d' ).drawImage( image, 0, 0, canvas.width, canvas.height );
        window.URL.revokeObjectURL( url );
        canvas.toBlob( ( blob ) => resolve( blob || file ), 'image/jpeg', 0.82 );
    };
    image.onerror = () => {
        window.URL.revokeObjectURL( url );
        resolve( file );
    };
    image.src = url;
} );

const { state, actions } = store( NAMESPACE, {
    state: {
        // Lists (arrived, expected, on hold): the list of the context.
        get isReceivingListActive() {
            return getContext().receiving_list === state.receiving.list;
        },
        // Count of a list (tab), none while loading (not 0).
        get receivingListCount() {
            if ( ! state.receiving.loaded ) {
                return '';
            }

            return ( ( state.receiving.lists || {} )[ getContext().receiving_list ] || [] ).length;
        },
        // Items not part of the shipment: wording of returns or other incoming shipments (inbound).
        get receivingNotPartTitle() {
            return state.isReceivingInbound ? i18n().notPartOfShipment : i18n().notPartOfReturn;
        },
        // Labels of the fields of a unit/issue (screen readers), e.g. "Decision for Unit 1 of Running Shoe".
        get receivingUnitFieldName() {
            const { line, unit } = getContext();

            return format( i18n().unitOf, unit.label, line.name );
        },
        get receivingUnitDecisionLabel() {
            return format( i18n().decisionFor, state.receivingUnitFieldName );
        },
        get receivingUnitDeductionLabel() {
            return format( i18n().deductionFor, state.receivingUnitFieldName );
        },
        get receivingUnexpectedDecisionLabel() {
            return format( i18n().decisionFor, getContext().unexpected.name );
        },
        get receivingIssueFieldName() {
            const { line, issue } = getContext();

            return line && issue.label ? format( i18n().unitOf, issue.label, line.name ) : ( state.receivingIssueName || issue.name || '' );
        },
        get receivingIssueDecisionLabel() {
            return format( i18n().decisionFor, state.receivingIssueFieldName );
        },
        get receivingIssueDeductionLabel() {
            return format( i18n().deductionFor, state.receivingIssueFieldName );
        },
        get showReceivingAcceptAll() {
            return state.isReceivingDetails && state.receiving.canDecide;
        },
        get receivingItems() {
            return ( state.receiving.lists || {} )[ state.receiving.list ] || [];
        },
        // Checked on this device, waiting for the connection (stored within the outbox).
        get isReceivingItemPending() {
            return ( state.receiving.pending || [] ).includes( getContext().receiving_item.id );
        },
        get hasReceivingPending() {
            return ( state.receiving.pending || [] ).length > 0;
        },
        get receivingPendingText() {
            return format( i18n().pending, ( state.receiving.pending || [] ).length );
        },
        get receivingConflicts() {
            return ( state.sync.conflicts || [] ).filter( ( conflict ) => conflict.receiving );
        },
        get hasReceivingConflicts() {
            return state.receivingConflicts.length > 0;
        },
        get receivingFooterHint() {
            return 'check' === state.receiving.sheet.mode ? i18n().offlineCheck : i18n().offlineOther;
        },
        get showReceivingSkeleton() {
            return state.receiving.loading && 0 === state.receivingItems.length;
        },
        get showReceivingEmpty() {
            return ! state.receiving.loading && 0 === state.receivingItems.length;
        },
        get receivingEmptyText() {
            return i18n().empty[ state.receiving.list ] || '';
        },
        get hasReceivingResults() {
            return state.receiving.results.length > 0 || !! state.receiving.order;
        },
        get receivingItemMeta() {
            const item = getContext().receiving_item;

            return [ item.customer, item.order_number ? '#' + item.order_number : '', item.tracking_id, item.date ].filter( Boolean ).join( ' · ' );
        },
        get receivingHoldText() {
            const item = getContext().receiving_item;

            return format( i18n().holdReason, item.check.hold_title );
        },
        get receivingOrderTitle() {
            return state.receiving.order ? format( i18n().order, state.receiving.order.number ) : '';
        },
        get receivingOrderHasItems() {
            return !! state.receiving.order && state.receiving.order.items.length > 0;
        },
        get canReceivingSearch() {
            return ! state.receiving.searching && '' !== state.receiving.code.trim();
        },
        get isReceivingLoading() {
            return 'loading' === state.receiving.sheet.mode;
        },
        // Decisions made right while checking (admins/shop managers), see actions.receiving.setCheckDecision().
        get receivingUnitChoices() {
            const decision = ( state.receiving.sheet.decisions[ getContext().unit.key ] || {} ).decision || '';

            return ( state.receiving.decisionOptions.damaged || [] ).map( ( option ) => ( { ...option, selected: option.value === decision } ) );
        },
        get receivingUnitUndecided() {
            return ! ( state.receiving.sheet.decisions[ getContext().unit.key ] || {} ).decision;
        },
        get receivingUnitHasDeduction() {
            const decision = ( state.receiving.sheet.decisions[ getContext().unit.key ] || {} ).decision || '';

            return 'return' === state.receiving.sheet.shipment.type && [ 'accept', 'accept_restock' ].includes( decision );
        },
        get receivingZeroPrice() {
            return i18n().zeroPrice;
        },
        // The refund of the unit, updated with the deduction (e.g. 80,00 € → 60,00 €).
        get receivingUnitRefundText() {
            const { line, unit } = getContext();
            const deduction = parsePrice( ( state.receiving.sheet.decisions[ unit.key ] || {} ).deduction, state.receiving.sheet.shipment.price_format );

            return line.unit_total ? format( i18n().unitRefund, refundText( line.unit_total, deduction, state.receiving.sheet.shipment.price_format ) ) : '';
        },
        get receivingIssueRefundText() {
            const { issue } = getContext();
            const deduction = parsePrice( ( state.receiving.sheet.decisions[ issue.key ] || {} ).deduction, state.receiving.sheet.shipment.price_format );

            return issue.unit_total ? format( i18n().unitRefund, refundText( issue.unit_total, deduction, state.receiving.sheet.shipment.price_format ) ) : '';
        },
        // A decision made right within the check (admins/shop managers): "Problem with this parcel?" is not needed then.
        get isReceivingDecidingInApp() {
            const sheet = state.receiving.sheet;

            return state.receiving.canDecide && ( Object.values( sheet.decisions ).some( ( decision ) => decision && decision.decision ) || Object.values( sheet.missingDecisions ).some( ( decision ) => 'not_returned' === decision ) );
        },
        get receivingUnitDeduction() {
            return ( state.receiving.sheet.decisions[ getContext().unit.key ] || {} ).deduction || '';
        },
        get receivingUnexpectedChoices() {
            const decision = ( state.receiving.sheet.decisions[ getContext().unexpected.key ] || {} ).decision || '';

            return ( state.receiving.decisionOptions.unexpected || [] ).map( ( option ) => ( { ...option, selected: option.value === decision } ) );
        },
        get receivingUnexpectedUndecided() {
            return ! ( state.receiving.sheet.decisions[ getContext().unexpected.key ] || {} ).decision;
        },
        get receivingUnexpectedHasOtherOrder() {
            return 'other_order' === ( state.receiving.sheet.decisions[ getContext().unexpected.key ] || {} ).decision;
        },
        get receivingUnexpectedOtherOrder() {
            return ( state.receiving.sheet.decisions[ getContext().unexpected.key ] || {} ).other_order || '';
        },
        /**
         * Keys of the issues of the check (damaged units, unexpected items) and whether each one is decided on.
         *
         * @return {boolean}
         */
        get isReceivingCheckDecided() {
            const sheet = state.receiving.sheet;
            const keys = [];

            ( sheet.shipment.items || [] ).forEach( ( line ) => {
                const counts = Object.assign( { ok: 0, damaged: 0, missing: 0 }, sheet.counts[ line.id ] );

                for ( let index = 0; index < counts.damaged; index++ ) {
                    keys.push( unitKey( line.id, index ) );
                }
            } );

            sheet.unexpected.forEach( ( entry ) => keys.push( entry.key ) );

            return keys.length > 0 && keys.every( ( key ) => {
                const decision = sheet.decisions[ key ] || {};

                return !! decision.decision && ( 'other_order' !== decision.decision || !! decision.other_order );
            } );
        },
        get canReceivingMarkNotReturned() {
            const shipment = state.receiving.sheet.shipment;

            // Shortcut before counting: hidden once units are marked missing (decided within the row then).
            return state.receiving.canDecide && state.online && !! shipment.is_expected && 0 === state.receivingTotals.ok + state.receivingTotals.damaged + state.receivingTotals.marked;
        },
        get isReceivingCheck() {
            return 'check' === state.receiving.sheet.mode;
        },
        get isReceivingCreate() {
            return 'create' === state.receiving.sheet.mode;
        },
        get isReceivingDetails() {
            return 'details' === state.receiving.sheet.mode;
        },
        get isReceivingResult() {
            return 'result' === state.receiving.sheet.mode || 'refund' === state.receiving.sheet.mode;
        },
        get isReceivingRefund() {
            return 'refund' === state.receiving.sheet.mode;
        },
        get isReceivingReturn() {
            return 'return' === state.receiving.sheet.shipment.type;
        },
        get isReceivingInbound() {
            return 'inbound' === state.receiving.sheet.shipment.type;
        },
        get receivingSheetTitle() {
            if ( state.isReceivingCreate ) {
                return state.receivingOrderTitle;
            }

            return state.receiving.sheet.shipment.title || '';
        },
        get receivingSheetMeta() {
            const shipment = state.isReceivingCreate ? state.receiving.order || {} : state.receiving.sheet.shipment;

            return [ shipment.customer, shipment.order_number ? '#' + shipment.order_number : '', shipment.tracking_id ].filter( Boolean ).join( ' · ' );
        },
        /**
         * Units of the shipment's items: ok, damaged and missing (the rest).
         *
         * @return {Object}
         */
        // Progress like the check list of the steps: units counted (OK, damaged or marked missing) of all units.
        get receivingProgress() {
            const totals = state.receivingTotals;
            const total = ( state.receiving.sheet.shipment.items || [] ).reduce( ( sum, item ) => sum + item.quantity, 0 );

            return { checked: Math.min( total, totals.ok + totals.damaged + totals.marked ), total };
        },
        get receivingProgressText() {
            const progress = state.receivingProgress;

            return getConfig( NAMESPACE ).i18n.checklistProgress.replace( '%1$d', progress.checked ).replace( '%2$d', progress.total );
        },
        get receivingProgressStyle() {
            const progress = state.receivingProgress;

            return 'width: ' + ( progress.total ? Math.round( ( progress.checked / progress.total ) * 100 ) : 0 ) + '%';
        },
        get receivingTotals() {
            // missing: units not OK or damaged (marked missing or not counted), marked: units marked missing explicitly.
            const totals = { ok: 0, damaged: 0, missing: 0, marked: 0, notReturned: 0 };

            ( state.receiving.sheet.shipment.items || [] ).forEach( ( item ) => {
                const counts = Object.assign( { ok: 0, damaged: 0, missing: 0 }, state.receiving.sheet.counts[ item.id ] );
                const missing = Math.max( 0, item.quantity - counts.ok - counts.damaged );

                totals.ok += counts.ok;
                totals.damaged += counts.damaged;
                totals.missing += missing;
                totals.marked += counts.missing;

                if ( state.receiving.canDecide && 'not_returned' === state.receiving.sheet.missingDecisions[ item.id ] ) {
                    totals.notReturned += missing;
                }
            } );

            return totals;
        },
        // All units counted, all of them OK or damaged (the "All OK" toggle is pressed).
        get isReceivingAllOk() {
            const items = state.receiving.sheet.shipment.items || [];

            return items.length > 0 && items.every( ( line ) => {
                const counts = Object.assign( { ok: 0, damaged: 0, missing: 0 }, state.receiving.sheet.counts[ line.id ] );

                return counts.ok > 0 && counts.ok + counts.damaged + counts.missing >= line.quantity;
            } );
        },
        // None of the items arrived (all units missing), nothing else within the parcel.
        get isReceivingNothingArrived() {
            const totals = state.receivingTotals;

            return totals.ok + totals.damaged === 0 && ! state.hasReceivingUnexpected;
        },
        get hasReceivingUnexpected() {
            return state.receiving.sheet.unexpected.length > 0;
        },
        // Damaged units, unexpected items or a reason chosen: the shipment is put on hold.
        get isReceivingHold() {
            return '' !== state.receivingHoldReason;
        },
        get isReceivingHoldReasonSelected() {
            return getContext().hold_reason.value === state.receivingHoldReason;
        },
        // Damaged units or unexpected items always put the shipment on hold ("No problem" is not available then).
        get isReceivingHoldForced() {
            return ( state.receivingTotals.damaged > 0 || state.hasReceivingUnexpected ) && ! ( state.receiving.canDecide && state.isReceivingCheckDecided );
        },
        get isReceivingNoHoldSelected() {
            return '' === state.receivingHoldReason;
        },
        get receivingHoldReason() {
            if ( '' !== state.receiving.sheet.hold_reason ) {
                return state.receiving.sheet.hold_reason;
            }

            // Everything decided right away (admins/shop managers): not put on hold.
            if ( state.receiving.canDecide && state.isReceivingCheckDecided ) {
                return '';
            }

            if ( state.receivingTotals.damaged > 0 ) {
                return 'damaged';
            }

            return state.hasReceivingUnexpected ? 'unexpected' : '';
        },
        get isReceivingCardOpening() {
            return getContext().receiving_item.id === state.receiving.opening;
        },
        get isReceivingRefundEmpty() {
            const refund = state.receiving.sheet.refund;

            return !! refund && ! ( refund.total > 0 );
        },
        get receivingSummary() {
            const totals = state.receivingTotals;
            const parts = [ format( i18n().ok, totals.ok ) ];

            if ( totals.damaged > 0 ) {
                parts.push( format( i18n().damaged, totals.damaged ) );
            }

            if ( totals.missing > 0 ) {
                parts.push( format( i18n().missing, totals.missing ) );
            }

            let text = parts.join( ' · ' );

            if ( state.isReceivingNothingArrived && ( totals.marked > 0 || totals.notReturned > 0 ) ) {
                return text + ' - ' + ( totals.notReturned > 0 ? i18n().nothingNotReturned : i18n().nothingArrived );
            }

            if ( state.isReceivingHold ) {
                text += ' - ' + i18n().holdHint;
            } else if ( totals.missing > 0 ) {
                text += ' - ' + ( totals.notReturned >= totals.missing ? i18n().notReturnedHint : i18n().missingHint );
            }

            return text;
        },
        receivingLine: {
            get counts() {
                const { line } = getContext();

                return Object.assign( { ok: 0, damaged: 0, missing: 0 }, state.receiving.sheet.counts[ line.id ] );
            },
            get ok() {
                return state.receivingLine.counts.ok;
            },
            get damaged() {
                return state.receivingLine.counts.damaged;
            },
            get missing() {
                return state.receivingLine.counts.missing;
            },
            // All units counted (OK, damaged or missing).
            get isFull() {
                const { line } = getContext();
                const counts = state.receivingLine.counts;

                return counts.ok + counts.damaged + counts.missing >= line.quantity;
            },
            get isMissingMin() {
                return state.receivingLine.counts.missing <= 0;
            },
            get isMissingMax() {
                return state.receivingLine.counts.missing >= getContext().line.quantity;
            },
            get missingMoreLabel() {
                return format( i18n().missingMore, getContext().line.name );
            },
            get missingLessLabel() {
                return format( i18n().missingLess, getContext().line.name );
            },
            get missingDecisionLabel() {
                return format( i18n().missingDecision, getContext().line.name );
            },
            // Units of the item not OK or damaged (marked missing or not counted).
            get missingTotal() {
                const counts = state.receivingLine.counts;

                return Math.max( 0, getContext().line.quantity - counts.ok - counts.damaged );
            },
            // The decision on missing units (admins/shop managers) once units are marked missing or counting started.
            get showMissingDecision() {
                const totals = state.receivingTotals;

                return state.receiving.canDecide && state.receivingLine.missingTotal > 0 && ( state.receivingLine.counts.missing > 0 || totals.ok + totals.damaged + totals.marked > 0 );
            },
            get isMissingNotReturned() {
                return 'not_returned' === state.receiving.sheet.missingDecisions[ getContext().line.id ];
            },
            // All units OK (green).
            get isComplete() {
                return state.receivingLine.counts.ok >= getContext().line.quantity;
            },
            get isOkMin() {
                return state.receivingLine.counts.ok <= 0;
            },
            get isDamagedMin() {
                return state.receivingLine.counts.damaged <= 0;
            },
            get isDamagedMax() {
                return state.receivingLine.counts.damaged >= getContext().line.quantity;
            },
            get okMoreLabel() {
                return format( i18n().okMore, getContext().line.name );
            },
            get okLessLabel() {
                return format( i18n().okLess, getContext().line.name );
            },
            get damagedMoreLabel() {
                return format( i18n().damagedMore, getContext().line.name );
            },
            get damagedLessLabel() {
                return format( i18n().damagedLess, getContext().line.name );
            },
            get hasDamage() {
                return state.receivingLine.counts.damaged > 0;
            },
            // One entry per damaged unit: details (note, photos) per unit.
            get damagedUnits() {
                const { line } = getContext();
                const units = [];

                for ( let index = 0; index < state.receivingLine.counts.damaged; index++ ) {
                    units.push( { key: unitKey( line.id, index ), label: format( i18n().damagedUnit, index + 1, line.name ) } );
                }

                return units;
            },
            get isScanned() {
                return String( getContext().line.id ) === state.receiving.sheet.scanned;
            },
            get metaText() {
                const { line } = getContext();
                const parts = [ format( i18n().expected, line.quantity ) ];
                const counts = state.receivingLine.counts;

                if ( line.sku ) {
                    parts.push( line.sku );
                }

                // Not by color only.
                if ( counts.damaged > 0 ) {
                    parts.push( format( i18n().damaged, counts.damaged ) );
                }

                // Units not counted (OK or damaged) are missing: shown once counting started.
                const missing = line.quantity - counts.ok - counts.damaged;

                if ( missing > 0 && state.receivingTotals.ok + state.receivingTotals.damaged > 0 ) {
                    parts.push( format( i18n().missing, missing ) );
                }

                return parts.join( ' · ' );
            },
            // On hold (details): the units recorded when checking.
            get resultText() {
                const { line } = getContext();
                const check = line.check || { ok: 0, damaged: 0, missing: 0 };
                const parts = [ format( i18n().ok, check.ok ) ];

                if ( check.damaged > 0 ) {
                    parts.push( format( i18n().damaged, check.damaged ) );
                }

                if ( check.missing > 0 ) {
                    parts.push( format( i18n().missing, check.missing ) );
                }

                return parts.join( ' · ' );
            },
        },
        get receivingUnitNote() {
            return state.receiving.sheet.issueNotes[ getContext().unit.key ] || '';
        },
        get receivingUnitPhotos() {
            const key = getContext().unit.key;

            return state.receiving.sheet.photos.filter( ( photo ) => photo.issue === key );
        },
        get receivingParcelPhotos() {
            return state.receiving.sheet.photos.filter( ( photo ) => ! photo.issue );
        },
        // Issues beneath their item are named by the item already: unexpected items only.
        get receivingIssueName() {
            const { issue } = getContext();

            if ( issue.item_id ) {
                return '';
            }

            return issue.quantity > 1 ? issue.quantity + ' × ' + issue.name : issue.name;
        },
        get receivingIssueChoices() {
            const { issue } = getContext();
            const decision = ( state.receiving.sheet.decisions[ issue.key ] || {} ).decision || '';

            return Object.keys( issue.options || {} ).map( ( value ) => ( {
                name: 'stc-decision-' + issue.key,
                value,
                label: issue.options[ value ],
                checked: value === decision,
            } ) );
        },
        // Issues of the item of the context (beneath it) and the items not part of the return.
        get receivingLineIssues() {
            const { line } = getContext();

            // Numbered per item (several damaged units of an item).
            return ( ( state.receiving.sheet.shipment.check || {} ).issues || [] ).filter( ( issue ) => issue.item_id === line.id ).map( ( issue, index ) => ( { ...issue, label: format( i18n().unit, index + 1 ) } ) );
        },
        get receivingUnexpectedIssues() {
            return ( ( state.receiving.sheet.shipment.check || {} ).issues || [] ).filter( ( issue ) => ! issue.item_id );
        },
        get receivingIssueHasOtherOrder() {
            return state.receiving.canDecide && 'other_order' === ( state.receiving.sheet.decisions[ getContext().issue.key ] || {} ).decision;
        },
        get receivingIssueOtherOrder() {
            return ( state.receiving.sheet.decisions[ getContext().issue.key ] || {} ).other_order || '';
        },
        get receivingIssueUndecided() {
            return ! ( state.receiving.sheet.decisions[ getContext().issue.key ] || {} ).decision;
        },
        get receivingIssueHasDeduction() {
            const { issue } = getContext();
            const decision = ( state.receiving.sheet.decisions[ issue.key ] || {} ).decision || '';

            return state.receiving.canDecide && 'return' === state.receiving.sheet.shipment.type && [ 'accept', 'accept_restock' ].includes( decision );
        },
        get receivingIssueDeduction() {
            return ( state.receiving.sheet.decisions[ getContext().issue.key ] || {} ).deduction || '';
        },
        // Every issue has a decision (damaged units need an explicit one).
        get isReceivingDecisionComplete() {
            const issues = ( state.receiving.sheet.shipment.check || {} ).issues || [];

            return issues.every( ( issue ) => {
                const decision = state.receiving.sheet.decisions[ issue.key ] || {};

                return !! decision.decision && ( 'other_order' !== decision.decision || !! decision.other_order );
            } );
        },
        get receivingRefundLineDeduction() {
            const line = getContext().refund_line;

            return line.deduction ? '- ' + line.deduction_formatted : '';
        },
        get receivingHoldTitle() {
            const check = state.receiving.sheet.shipment.check || {};

            return check.hold_title ? format( i18n().holdReason, check.hold_title ) : '';
        },
        get receivingCreateQuantity() {
            const { line } = getContext();
            const value = state.receiving.sheet.create[ line.id ];

            return undefined === value ? line.quantity : value;
        },
        get isReceivingCreateMax() {
            return state.receivingCreateQuantity >= getContext().line.quantity;
        },
        get receivingResultLines() {
            const result = state.receiving.sheet.result || {};
            const lines = [];

            if ( result.restocked_count > 0 ) {
                lines.push( { key: 'restocked', text: format( i18n().restocked, result.restocked_count ) } );
            }

            if ( result.not_restocked_count > 0 ) {
                lines.push( { key: 'not_restocked', text: format( i18n().notRestocked, result.not_restocked_count ) } );
            }

            if ( result.split ) {
                lines.push( { key: 'split', text: format( i18n().split, result.split.title ) } );
            }

            if ( result.rejected ) {
                lines.push( { key: 'rejected', text: format( i18n().decisionRejected, result.rejected.title ) } );
            }

            if ( result.expected ) {
                lines.push( { key: 'expected', text: format( i18n().decisionExpected, result.expected.title ) } );
            }

            if ( 'on-hold' === state.receiving.sheet.shipment.status ) {
                lines.push( { key: 'hold', text: i18n().onHold } );
            }

            if ( state.receiving.sheet.shipment.auto_refund ) {
                lines.push( { key: 'auto_refund', text: i18n().autoRefund } );
            }

            return lines;
        },
        get receivingRefundLines() {
            return state.receiving.sheet.refund ? state.receiving.sheet.refund.lines : [];
        },
        get receivingRefundLineName() {
            const line = getContext().refund_line;

            return line.quantity + ' × ' + line.name;
        },
        get hasReceivingReturnCosts() {
            return !! state.receiving.sheet.refund && state.receiving.sheet.refund.return_costs > 0;
        },
        get receivingReturnCostsText() {
            return state.receiving.sheet.refund ? '- ' + state.receiving.sheet.refund.return_costs_formatted : '';
        },
        get receivingRefundMethodText() {
            const refund = state.receiving.sheet.refund;

            if ( ! refund ) {
                return '';
            }

            return refund.gateway_refunds ? format( i18n().refundGateway, refund.gateway ) : i18n().refundManual;
        },
        get receivingRefundedText() {
            const refunded = state.receiving.sheet.refunded;

            if ( ! refunded ) {
                return '';
            }

            return format( refunded.refunded_payment ? i18n().refundedGateway : i18n().refunded, refunded.amount_formatted );
        },
        // The refund step follows a check for admins/shop managers (online) in case the return needs a refund (not refunded automatically).
        get canReceivingOfferRefund() {
            const shipment = state.receiving.sheet.shipment;

            return state.receiving.canRefund && state.online && 'return' === shipment.type && shipment.needs_refund && ! shipment.auto_refund;
        },
        get receivingCancelText() {
            const mode = state.receiving.sheet.mode;

            if ( 'result' === mode || ( 'details' === mode && ! state.receiving.canDecide ) || ( 'refund' === mode && state.receiving.sheet.refunded ) ) {
                return i18n().done;
            }

            return 'refund' === mode ? i18n().later : i18n().cancel;
        },
        get showReceivingPrimary() {
            const mode = state.receiving.sheet.mode;

            if ( 'loading' === mode ) {
                return false;
            }

            if ( 'details' === mode ) {
                return state.receiving.canDecide;
            }

            if ( 'result' === mode ) {
                return state.canReceivingOfferRefund;
            }

            if ( 'refund' === mode ) {
                return ! state.receiving.sheet.refunded;
            }

            return true;
        },
        get receivingPrimaryText() {
            const mode = state.receiving.sheet.mode;

            if ( 'create' === mode ) {
                return i18n().createReturn;
            } else if ( 'details' === mode ) {
                return i18n().saveDecision;
            } else if ( 'result' === mode ) {
                return i18n().refundNow;
            } else if ( 'refund' === mode ) {
                if ( state.isReceivingRefundEmpty ) {
                    return i18n().noRefund;
                }

                return state.receiving.sheet.refund ? format( i18n().refundAmount, state.receiving.sheet.refund.total_formatted ) : i18n().refundNow;
            }

            const totals = state.receivingTotals;

            if ( state.isReceivingNothingArrived && totals.notReturned > 0 ) {
                return i18n().notReturnedYes;
            }

            if ( state.isReceivingHold ) {
                return i18n().putOnHold;
            }

            // Nothing counted yet: the button is disabled.
            // Missing units staying expected (not the ones not returned).
            const open = totals.missing - totals.notReturned;

            return open > 0 && totals.ok > 0 ? format( i18n().checkedRest, totals.ok, open ) : i18n().checked;
        },
        get canReceivingPrimary() {
            const sheet = state.receiving.sheet;

            // Checks are stored on the device while offline, anything else needs the connection.
            if ( sheet.saving || ( ! state.online && 'check' !== sheet.mode ) ) {
                return false;
            }

            if ( 'check' === sheet.mode ) {
                const totals = state.receivingTotals;

                // Nothing arrived: only in case the missing items are not returned (the shipment is closed).
                if ( state.isReceivingNothingArrived ) {
                    return totals.notReturned > 0;
                }

                return totals.ok + totals.damaged > 0 || state.hasReceivingUnexpected;
            }

            if ( 'refund' === sheet.mode ) {
                return !! sheet.refund && sheet.refund.total > 0;
            }

            if ( 'details' === sheet.mode ) {
                return state.receiving.canDecide;
            }

            if ( 'create' === sheet.mode ) {
                return ( state.receiving.order.items || [] ).some( ( item ) => ( undefined === sheet.create[ item.id ] ? item.quantity : sheet.create[ item.id ] ) > 0 );
            }

            return true;
        },
    },
    actions: {
        receiving: {
            *load() {
                if ( ! state.receiving.enabled ) {
                    state.receiving.loading = false;
                    return;
                }

                yield ensureCache();
                actions.receiving.updatePending();

                // Offline: the lists stored on the device.
                if ( ! state.online ) {
                    if ( cache.lists ) {
                        state.receiving.lists = cache.lists;
                        state.receiving.loaded = true;
                    }

                    state.receiving.loading = false;
                    return;
                }

                state.receiving.loading = true;

                try {
                    state.receiving.lists = yield api.request( 'receiving' );
                    state.receiving.loaded = true;
                    cache.lists = state.receiving.lists;
                    yield offline.saveCache( userId(), cache );
                } catch ( error ) {
                    // Not critical for the overview.
                } finally {
                    state.receiving.loading = false;
                }

                yield actions.receiving.refreshCache();
            },
            /**
             * Stores the details of the arrived and expected shipments on the device (checking them offline).
             *
             * @param {boolean} force Refresh even if stored recently.
             */
            *refreshCache( force = false ) {
                yield ensureCache();

                if ( ! state.online || ( ! force && Date.now() - cache.time < CACHE_TTL ) ) {
                    return;
                }

                try {
                    const data = yield api.request( 'receiving/offline' );

                    cache.shipments = Object.fromEntries( ( data.shipments || [] ).map( ( shipment ) => [ shipment.id, shipment ] ) );
                    cache.time = Date.now();
                    yield offline.saveCache( userId(), cache );
                } catch ( error ) {
                    // Checking offline uses the details stored before.
                }
            },
            // Shipments checked on this device, waiting for the connection (outbox).
            updatePending() {
                const ids = outbox.all().filter( offline.isReceivingEntry ).map( ( entry ) => entry.shipmentId );

                state.receiving.pending = Array.from( new Set( ids ) );
            },
            /**
             * An outbox entry of receiving was synced (see actions.applySynced in app.js) or removed (conflict).
             *
             * @param {Object} entry
             */
            *synced( entry ) {
                actions.receiving.updatePending();

                if ( entry && ! outbox.hasItem( offline.itemKey( entry.shipmentId ) ) ) {
                    yield ensureCache();
                    delete cache.shipments[ entry.shipmentId ];
                    yield offline.saveCache( userId(), cache );

                    if ( state.online && state.isReceivingTab ) {
                        yield actions.receiving.load();
                    }
                }
            },
            dismissConflicts() {
                state.sync.conflicts = state.sync.conflicts.filter( ( conflict ) => ! conflict.receiving );
            },
            setList() {
                state.receiving.list = getContext().receiving_list;
            },
            setCode( event ) {
                state.receiving.code = event.target.value;
            },
            onScanKeydown: withSyncEvent( ( event ) => {
                if ( 'Enter' !== event.key ) {
                    return;
                }

                event.preventDefault();
                state.receiving.code = event.target.value;
                actions.receiving.search();
            } ),
            clearResults() {
                state.receiving.results = [];
                state.receiving.order = null;
                state.receiving.notice = '';
                focus( 'stc-receiving-code' );
            },
            *search() {
                const code = state.receiving.code.trim();

                if ( '' === code ) {
                    return;
                }

                if ( ! state.online ) {
                    yield actions.receiving.searchOffline( code );
                    return;
                }

                state.receiving.searching = true;
                state.receiving.notice = '';
                state.receiving.error = false;
                state.receiving.results = [];
                state.receiving.order = null;

                try {
                    const found = yield api.request( 'receiving/find', { query: { code } } );
                    const shipments = found.shipments || [];
                    const open = shipments.filter( ( shipment ) => ! shipment.is_checked );

                    state.receiving.code = '';

                    // A single open shipment: check it right away.
                    if ( 1 === open.length && ( ! found.order || 0 === found.order.items.length ) ) {
                        yield actions.receiving.openShipment( open[ 0 ] );
                        return;
                    }

                    if ( 0 === shipments.length && ! found.order ) {
                        state.receiving.notice = format( i18n().notFound, code );
                        state.receiving.error = true;
                        vibrate( [ 80, 60, 80 ] );
                        focus( 'stc-receiving-code' );
                        return;
                    }

                    // Already checked shipments only, e.g. the label of a parcel scanned twice.
                    if ( 0 === open.length && shipments.length > 0 && ( ! found.order || 0 === found.order.items.length ) ) {
                        state.receiving.notice = shipments[ 0 ].checked_text;
                    }

                    state.receiving.results = shipments;
                    state.receiving.order = found.order;
                } catch ( error ) {
                    state.receiving.notice = errorMessage( error );
                    state.receiving.error = true;
                } finally {
                    state.receiving.searching = false;
                }
            },
            /**
             * Offline: shipments stored on the device matching the code (tracking, shipment or order number).
             *
             * @param {string} code
             */
            *searchOffline( code ) {
                yield ensureCache();

                const pending = state.receiving.pending || [];
                const matches = offline.matchShipments( Object.values( cache.shipments ), code );
                const open = matches.filter( ( shipment ) => ! pending.includes( shipment.id ) );

                state.receiving.code = '';
                state.receiving.order = null;
                state.receiving.error = false;
                state.receiving.notice = '';

                if ( 1 === open.length ) {
                    state.receiving.results = [];
                    yield actions.receiving.openShipment( open[ 0 ] );
                    return;
                }

                if ( 0 === matches.length ) {
                    state.receiving.results = [];
                    state.receiving.notice = format( i18n().offlineNotFound, code );
                    state.receiving.error = true;
                    vibrate( [ 80, 60, 80 ] );
                    focus( 'stc-receiving-code' );
                    return;
                }

                state.receiving.results = matches;
            },
            *open() {
                yield actions.receiving.openShipment( getContext().receiving_item );
            },
            /**
             * Opens the sheet for a shipment: check (expected, arrived), details (on hold) or a notice (checked).
             *
             * @param {Object} item Shipment (list data).
             */
            *openShipment( item ) {
                // Checked on this device already (waiting for the connection): never checked twice.
                if ( ( state.receiving.pending || [] ).includes( item.id ) ) {
                    state.receiving.notice = i18n().pendingShipment;
                    state.receiving.error = false;
                    return;
                }

                if ( ! state.online ) {
                    yield ensureCache();

                    const stored = cache.shipments[ item.id ];

                    if ( ! stored || stored.is_on_hold || stored.is_checked ) {
                        // Deep link opened offline (sheet loading): back to the overview.
                        if ( 'loading' === state.receiving.sheet.mode ) {
                            state.receiving.sheet = emptySheet();
                        }

                        state.receiving.notice = i18n().offlineUnavailable;
                        state.receiving.error = true;
                        return;
                    }

                    actions.receiving.showShipment( JSON.parse( JSON.stringify( stored ) ) );
                    return;
                }

                if ( item.is_checked ) {
                    state.receiving.notice = item.checked_text;
                    state.receiving.error = false;
                    return;
                }

                if ( state.receiving.opening ) {
                    return;
                }

                state.receiving.notice = '';
                state.receiving.opening = item.id;

                try {
                    const shipment = yield api.request( 'receiving/' + item.id );

                    actions.receiving.showShipment( shipment );
                } catch ( error ) {
                    // E.g. a deep link to a shipment which does not exist (anymore).
                    if ( 'loading' === state.receiving.sheet.mode ) {
                        state.receiving.sheet = emptySheet();
                    }

                    state.receiving.notice = errorMessage( error );
                    state.receiving.error = true;
                } finally {
                    state.receiving.opening = 0;
                }
            },
            showShipment( shipment ) {
                const counts = {};

                // E.g. a deep link to a shipment checked in the meantime.
                if ( shipment.is_checked ) {
                    state.receiving.sheet = emptySheet();
                    state.receiving.notice = shipment.checked_text;
                    state.receiving.error = false;
                    return;
                }

                shipment.items.forEach( ( line ) => {
                    counts[ line.id ] = { ok: 0, damaged: 0 };
                } );

                state.receiving.sheet = Object.assign( emptySheet(), {
                    open: true,
                    mode: shipment.is_on_hold ? 'details' : 'check',
                    shipment,
                    counts,
                    photos: ( shipment.check && shipment.check.photos ) || [],
                    // Decided before or obvious (missing: still expected, unexpected: noted), damaged units need a decision.
                    decisions: Object.fromEntries( ( ( shipment.check && shipment.check.issues ) || [] ).map( ( issue ) => [ issue.key, {
                        decision: issue.decision || ( 'missing' === issue.type ? DEFAULT_DECISIONS.missing : '' ),
                        deduction: issue.deduction ? String( issue.deduction ) : '',
                        other_order: '',
                    } ] ) ),
                    restock: state.receiving.restockDefault,
                } );

                if ( ! shipment.is_on_hold ) {
                    focus( 'stc-receiving-item-code' );
                }
            },
            openCreate() {
                state.receiving.sheet = Object.assign( emptySheet(), {
                    open: true,
                    mode: 'create',
                } );
            },
            *closeSheet() {
                const sheet = state.receiving.sheet;

                // Counted items are not discarded by accident (backdrop, Escape, Cancel).
                if ( 'check' === sheet.mode && ! sheet.saving && ( state.receivingTotals.ok + state.receivingTotals.damaged > 0 || sheet.unexpected.length > 0 ) ) {
                    const discard = yield dialog.confirm( { message: i18n().discard, confirmLabel: i18n().discardConfirm, destructive: true } );

                    if ( ! discard ) {
                        return;
                    }
                }

                const reload = state.receiving.sheet.result || state.receiving.sheet.refunded;

                // Photos taken offline and not stored with a check are discarded.
                discardLocalPhotos( sheet.photos );
                state.receiving.sheet = emptySheet();

                if ( reload ) {
                    state.receiving.results = [];
                    state.receiving.order = null;
                    actions.receiving.load();
                }

                focus( 'stc-receiving-code' );
            },
            increment( event ) {
                const { line } = getContext();
                const key = event.target.closest( '[data-count]' ).dataset.count;
                const counts = Object.assign( { ok: 0, damaged: 0, missing: 0 }, state.receiving.sheet.counts[ line.id ] );

                if ( counts.ok + counts.damaged + counts.missing < line.quantity ) {
                    counts[ key ]++;
                } else if ( 'ok' !== key && counts.ok > 0 ) {
                    // All units counted (e.g. "All OK"): a damaged/missing unit is one of the OK ones.
                    counts.ok--;
                    counts[ key ]++;
                } else {
                    return;
                }

                state.receiving.sheet.counts = Object.assign( {}, state.receiving.sheet.counts, { [ line.id ]: counts } );
            },
            // Swipe (like the check list of the steps): right +1 OK, left -1 OK.
            onSwipe( event ) {
                const { line } = getContext();
                const counts = Object.assign( { ok: 0, damaged: 0, missing: 0 }, state.receiving.sheet.counts[ line.id ] );

                if ( 'right' === event.detail.direction ) {
                    if ( counts.ok + counts.damaged + counts.missing >= line.quantity ) {
                        return;
                    }

                    counts.ok++;
                } else if ( counts.ok > 0 ) {
                    counts.ok--;
                } else {
                    return;
                }

                state.receiving.sheet.counts = Object.assign( {}, state.receiving.sheet.counts, { [ line.id ]: counts } );
            },
            decrement( event ) {
                const { line } = getContext();
                const key = event.target.closest( '[data-count]' ).dataset.count;
                const counts = Object.assign( { ok: 0, damaged: 0, missing: 0 }, state.receiving.sheet.counts[ line.id ] );

                if ( counts[ key ] > 0 ) {
                    counts[ key ]--;
                    state.receiving.sheet.counts = Object.assign( {}, state.receiving.sheet.counts, { [ line.id ]: counts } );
                }
            },
            // Toggle: every unit not counted otherwise is OK, pressed again the OK units are reset (damaged units are kept).
            allOk() {
                const counts = {};
                const reset = state.isReceivingAllOk;

                state.receiving.sheet.shipment.items.forEach( ( line ) => {
                    const current = Object.assign( { ok: 0, damaged: 0, missing: 0 }, state.receiving.sheet.counts[ line.id ] );

                    counts[ line.id ] = { ok: reset ? 0 : line.quantity - current.damaged - current.missing, damaged: current.damaged, missing: current.missing };
                } );

                state.receiving.sheet.counts = counts;
            },
            onItemScanKeydown: withSyncEvent( ( event ) => {
                if ( 'Enter' !== event.key ) {
                    return;
                }

                event.preventDefault();

                const input = event.target;
                const code = normalizeCode( input.value );

                input.value = '';

                if ( '' === code ) {
                    return;
                }

                actions.receiving.scanItem( code );
            } ),
            /**
             * A scanned code: one OK unit of the first matching item not yet complete, an unexpected item otherwise.
             *
             * @param {string} code Normalized code.
             */
            scanItem( code ) {
                const sheet = state.receiving.sheet;
                const matches = sheet.shipment.items.filter( ( line ) => [ line.sku, line.gtin ].some( ( value ) => value && normalizeCode( value ) === code ) );
                const line = matches.find( ( match ) => {
                    const counts = Object.assign( { ok: 0, damaged: 0, missing: 0 }, sheet.counts[ match.id ] );

                    return counts.ok + counts.damaged + counts.missing < match.quantity;
                } );

                if ( line ) {
                    const counts = Object.assign( { ok: 0, damaged: 0, missing: 0 }, sheet.counts[ line.id ] );

                    counts.ok++;
                    sheet.counts = Object.assign( {}, sheet.counts, { [ line.id ]: counts } );
                    sheet.error = '';
                    // Flash the row again on repeated scans.
                    sheet.scanned = '';
                    window.requestAnimationFrame( () => {
                        state.receiving.sheet.scanned = String( line.id );
                    } );
                    vibrate( 30 );
                    return;
                }

                // More units than expected or an item which is not part of the shipment (key: lowercase letters/digits only, see sanitize_key()).
                const name = matches.length > 0 ? matches[ 0 ].name : code;
                const key = 'u' + code.replace( /[^a-z0-9]/g, '' );
                const existing = sheet.unexpected.find( ( entry ) => entry.key === key );

                if ( existing ) {
                    sheet.unexpected = sheet.unexpected.map( ( entry ) => ( entry.key === key ? Object.assign( {}, entry, { quantity: entry.quantity + 1 } ) : entry ) );
                } else {
                    sheet.unexpected = [ ...sheet.unexpected, { key, name, quantity: 1 } ];
                }

                actions.notify( format( matches.length > 0 ? i18n().alreadyComplete : i18n().unexpectedScan, name ), 'error', 6000 );
                vibrate( [ 80, 60, 80 ] );
            },
            /**
             * Photos chosen or taken: shrunk (max. 1600px, JPEG) and uploaded one after another.
             *
             * @param {Event} event
             */
            *addPhotos( event ) {
                const input = event.target;
                const files = Array.from( input.files || [] );
                const sheet = state.receiving.sheet;

                input.value = '';

                if ( 0 === files.length ) {
                    return;
                }

                sheet.uploading = true;
                sheet.error = '';

                try {
                    for ( const file of files ) {
                        const blob = yield shrinkImage( file );
                        const name = ( file.name || 'photo' ).replace( /\.[^.]+$/, '' );
                        // Photos of a damaged unit (issue) or of the whole parcel.
                        const issue = input.dataset.issue || '';
                        let photo = null;

                        if ( state.online ) {
                            const body = new window.FormData();

                            body.append( 'photo', blob, name + '.jpg' );

                            if ( issue ) {
                                body.append( 'issue', issue );
                            }

                            try {
                                photo = yield api.request( 'receiving/' + sheet.shipment.id + '/photos', { method: 'POST', body } );
                            } catch ( error ) {
                                // Connection lost: kept on the device instead.
                                if ( ! isNetworkError( error ) ) {
                                    throw error;
                                }
                            }
                        }

                        // Offline: kept on the device, stored with the check and uploaded once online.
                        if ( ! photo ) {
                            if ( storedPhotoCount() >= offline.PHOTO_LIMIT ) {
                                sheet.error = i18n().photoLimit;
                                break;
                            }

                            const key = offline.randomKey();

                            localPhotos.set( key, blob );
                            photo = { key, issue, name, url: window.URL.createObjectURL( blob ), local: true };
                        }

                        sheet.photos = [ ...sheet.photos, photo ];
                    }
                } catch ( error ) {
                    sheet.error = errorMessage( error );
                } finally {
                    sheet.uploading = false;
                }
            },
            *removePhoto() {
                const key = getContext().photo.key;
                const sheet = state.receiving.sheet;
                const local = sheet.photos.find( ( photo ) => photo.key === key && photo.local );

                if ( local ) {
                    discardLocalPhotos( [ local ] );
                    sheet.photos = sheet.photos.filter( ( photo ) => photo.key !== key );
                    return;
                }

                try {
                    yield api.request( 'receiving/' + sheet.shipment.id + '/photos/' + key, { method: 'DELETE' } );
                    sheet.photos = sheet.photos.filter( ( photo ) => photo.key !== key );
                } catch ( error ) {
                    sheet.error = errorMessage( error );
                }
            },
            // Decisions right while checking: per damaged unit / unexpected item (issue key within data-issue).
            setCheckDecision( event ) {
                actions.receiving.updateDecision( event.target.dataset.issue, { decision: event.target.value } );
            },
            setCheckDeduction( event ) {
                actions.receiving.updateDecision( event.target.dataset.issue, { deduction: event.target.value } );
            },
            setCheckOtherOrder( event ) {
                actions.receiving.updateDecision( event.target.dataset.issue, { other_order: event.target.value } );
            },
            updateDecision( key, data ) {
                const current = state.receiving.sheet.decisions[ key ] || {};

                state.receiving.sheet.decisions = Object.assign( {}, state.receiving.sheet.decisions, { [ key ]: Object.assign( {}, current, data ) } );
            },
            // Still expected items the customer keeps (e.g. the missing units of a parcel checked before).
            *markNotReturned() {
                const sheet = state.receiving.sheet;
                const confirmed = yield dialog.confirm( { message: i18n().notReturned, confirmLabel: i18n().notReturnedYes, destructive: true } );

                if ( ! confirmed ) {
                    return;
                }

                sheet.saving = true;
                sheet.error = '';

                try {
                    yield api.request( 'receiving/' + sheet.shipment.id + '/not-returned', { method: 'POST' } );
                    actions.notify( i18n().notReturnedDone, 'success', 4000 );
                    state.receiving.sheet = emptySheet();
                    state.receiving.results = [];
                    actions.receiving.load();
                } catch ( error ) {
                    sheet.error = errorMessage( error );
                    sheet.saving = false;
                }
            },
            setMissingDecision( event ) {
                const { line } = getContext();

                state.receiving.sheet.missingDecisions = Object.assign( {}, state.receiving.sheet.missingDecisions, { [ line.id ]: event.target.value } );
            },
            setUnitNote( event ) {
                state.receiving.sheet.issueNotes = Object.assign( {}, state.receiving.sheet.issueNotes, { [ event.target.dataset.issue ]: event.target.value } );
            },
            setDecision( event ) {
                const key = getContext().issue.key;
                const current = state.receiving.sheet.decisions[ key ] || {};

                state.receiving.sheet.decisions = Object.assign( {}, state.receiving.sheet.decisions, { [ key ]: Object.assign( {}, current, { decision: event.target.value } ) } );
            },
            setOtherOrder( event ) {
                const key = getContext().issue.key;
                const current = state.receiving.sheet.decisions[ key ] || {};

                state.receiving.sheet.decisions = Object.assign( {}, state.receiving.sheet.decisions, { [ key ]: Object.assign( {}, current, { other_order: event.target.value } ) } );
            },
            setDeduction( event ) {
                const key = getContext().issue.key;
                const current = state.receiving.sheet.decisions[ key ] || {};

                state.receiving.sheet.decisions = Object.assign( {}, state.receiving.sheet.decisions, { [ key ]: Object.assign( {}, current, { deduction: event.target.value } ) } );
            },
            // Lifts the hold: issues without a decision are accepted (damaged units refunded, not restocked).
            *acceptAll() {
                const sheet = state.receiving.sheet;
                const decisions = Object.assign( {}, sheet.decisions );

                ( sheet.shipment.check.issues || [] ).forEach( ( issue ) => {
                    if ( ! ( decisions[ issue.key ] || {} ).decision ) {
                        decisions[ issue.key ] = Object.assign( {}, decisions[ issue.key ], { decision: DEFAULT_DECISIONS[ issue.type ] } );
                    }
                } );

                sheet.decisions = decisions;
                yield actions.receiving.submitDecision();
            },
            *submitDecision() {
                const sheet = state.receiving.sheet;

                if ( sheet.saving ) {
                    return;
                }

                if ( ! state.isReceivingDecisionComplete ) {
                    sheet.error = i18n().decisionMissing;
                    return;
                }

                sheet.saving = true;
                sheet.error = '';

                try {
                    const result = yield api.request( 'receiving/' + sheet.shipment.id + '/resolve', {
                        method: 'POST',
                        body: { decisions: sheet.decisions, note: sheet.resolve_note },
                    } );

                    sheet.shipment = result.shipment;
                    sheet.result = { rejected: result.rejected, expected: result.expected };
                    sheet.mode = 'result';
                    focus( '.stc-receiving-sheet .stc-sheet-cancel' );
                } catch ( error ) {
                    sheet.error = errorMessage( error );
                } finally {
                    sheet.saving = false;
                }
            },
            // An item typed by name (e.g. without a barcode).
            addUnexpected() {
                const name = state.receiving.sheet.unexpected_name.trim();

                if ( '' !== name ) {
                    state.receiving.sheet.unexpected = [ ...state.receiving.sheet.unexpected, { key: 'm' + Date.now(), name, quantity: 1 } ];
                    state.receiving.sheet.unexpected_name = '';
                }
            },
            onUnexpectedKeydown: withSyncEvent( ( event ) => {
                if ( 'Enter' === event.key ) {
                    event.preventDefault();
                    state.receiving.sheet.unexpected_name = event.target.value;
                    actions.receiving.addUnexpected();
                }
            } ),
            removeUnexpected() {
                const key = getContext().unexpected.key;

                state.receiving.sheet.unexpected = state.receiving.sheet.unexpected.filter( ( entry ) => entry.key !== key );
                state.receiving.sheet.error = '';
            },
            // Keyboard wedge scanners while the focus is not within a field (receiving tab or sheet shown).
            onDocumentKeydown: withSyncEvent( ( event ) => {
                if ( ! state.isReceivingTab && ! state.receiving.sheet.open ) {
                    return;
                }

                if ( isEditable( event.target ) || event.ctrlKey || event.metaKey || event.altKey || dialog.isOpen() ) {
                    return;
                }

                const now = Date.now();

                if ( now - wedge.last > WEDGE_MAX_INTERVAL ) {
                    wedge.code = '';
                }

                wedge.last = now;

                if ( 'Enter' === event.key ) {
                    if ( wedge.code.length >= WEDGE_MIN_LENGTH ) {
                        // Not the focused button (e.g. Refund now).
                        event.preventDefault();
                        actions.receiving.routeScan( wedge.code );
                    }

                    wedge = { code: '', last: 0 };
                } else if ( 1 === event.key.length ) {
                    wedge.code += event.key;
                }
            } ),
            /**
             * A code scanned outside the scan fields: an item while checking, the next parcel otherwise.
             *
             * @param {string} code
             */
            *routeScan( code ) {
                const mode = state.receiving.sheet.mode;

                if ( state.receiving.sheet.open && 'check' === mode ) {
                    actions.receiving.scanItem( normalizeCode( code ) );
                    return;
                }

                if ( state.receiving.sheet.open ) {
                    if ( state.receiving.sheet.saving ) {
                        return;
                    }

                    yield actions.receiving.closeSheet();
                }

                state.receiving.code = code;
                yield actions.receiving.search();
            },
            setField( event ) {
                const field = event.target.dataset.field;

                state.receiving.sheet[ field ] = 'checkbox' === event.target.type ? event.target.checked : event.target.value;
            },
            createIncrement() {
                const { line } = getContext();
                const value = state.receivingCreateQuantity;

                if ( value < line.quantity ) {
                    state.receiving.sheet.create = Object.assign( {}, state.receiving.sheet.create, { [ line.id ]: value + 1 } );
                }
            },
            createDecrement() {
                const { line } = getContext();
                const value = state.receivingCreateQuantity;

                if ( value > 0 ) {
                    state.receiving.sheet.create = Object.assign( {}, state.receiving.sheet.create, { [ line.id ]: value - 1 } );
                }
            },
            *primary() {
                const mode = state.receiving.sheet.mode;

                // Double taps: the button is disabled with the next render only.
                if ( state.receiving.sheet.saving || ! state.canReceivingPrimary ) {
                    return;
                }

                if ( 'check' === mode ) {
                    yield actions.receiving.submitCheck();
                } else if ( 'create' === mode ) {
                    yield actions.receiving.submitCreate();
                } else if ( 'details' === mode ) {
                    yield actions.receiving.submitDecision();
                } else if ( 'result' === mode ) {
                    yield actions.receiving.loadRefund();
                } else if ( 'refund' === mode ) {
                    yield actions.receiving.submitRefund();
                }
            },
            *submitCheck() {
                const sheet = state.receiving.sheet;
                const items = {};
                const issues = [];

                sheet.shipment.items.forEach( ( line ) => {
                    const lineCounts = Object.assign( { ok: 0, damaged: 0, missing: 0 }, sheet.counts[ line.id ] );

                    items[ line.id ] = {
                        ok: lineCounts.ok,
                        damaged: lineCounts.damaged,
                        missing_decision: sheet.missingDecisions[ line.id ] || 'expected',
                    };

                    for ( let index = 0; index < items[ line.id ].damaged; index++ ) {
                        const key = unitKey( line.id, index );

                        issues.push( { key, item_id: line.id, note: sheet.issueNotes[ key ] || '' } );
                    }
                } );

                sheet.saving = true;
                sheet.error = '';

                // The same key for retries: the server saves the check once (e.g. replayed after being offline).
                sheet.checkKey = sheet.checkKey || offline.randomKey( 24 );

                const body = JSON.parse( JSON.stringify( {
                    items,
                    unexpected: sheet.unexpected.map( ( entry ) => ( { key: entry.key, name: entry.name, quantity: entry.quantity } ) ),
                    // Decisions made right away (admins/shop managers).
                    decisions: state.receiving.canDecide ? sheet.decisions : {},
                    note: sheet.note,
                    received_with: sheet.received_with,
                    hold_reason: state.isReceivingHold ? state.receivingHoldReason : '',
                    restock: 'return' === sheet.shipment.type ? sheet.restock : false,
                    issues,
                    request_key: sheet.checkKey,
                } ) );

                if ( ! state.online ) {
                    yield actions.receiving.queueCheck( body );
                    return;
                }

                try {
                    let result = null;

                    try {
                        result = yield api.request( 'receiving/' + sheet.shipment.id + '/check', { method: 'POST', body } );
                    } catch ( error ) {
                        // Connection lost while sending: stored on the device instead (the request key dedupes).
                        if ( isNetworkError( error ) ) {
                            yield actions.receiving.queueCheck( body );
                            return;
                        }

                        throw error;
                    }

                    // Photos taken while offline (connection back meanwhile): uploaded via the outbox.
                    if ( sheet.photos.some( ( photo ) => photo.local ) ) {
                        yield actions.receiving.queuePhotos( sheet.shipment, sheet.photos );
                        actions.sync();
                    }

                    const restocked = Object.values( result.restocked || {} ).reduce( ( sum, quantity ) => sum + quantity, 0 );

                    sheet.shipment = result.shipment;
                    sheet.result = {
                        split: result.split,
                        restocked_count: restocked,
                        not_restocked_count: sheet.restock ? Object.keys( result.skipped || {} ).length : 0,
                    };
                    sheet.mode = 'result';
                    vibrate( 30 );

                    // Nothing to do afterwards (no refund offered, no split, not on hold): back to scanning.
                    if ( ! result.split && 'checked' === result.shipment.status && ! state.canReceivingOfferRefund ) {
                        const summary = state.receivingResultLines.map( ( entry ) => entry.text ).join( '. ' );

                        actions.notify( format( i18n().checkedToast, result.shipment.title, summary ).trim(), 'success', 4000 );
                        sheet.saving = false;
                        yield actions.receiving.closeSheet();
                        return;
                    }

                    // Never the primary button (e.g. Refund now): the Enter of a scanner would trigger it.
                    focus( '.stc-receiving-sheet .stc-sheet-cancel' );
                } catch ( error ) {
                    sheet.error = errorMessage( error );
                } finally {
                    sheet.saving = false;
                }
            },
            /**
             * Offline: stores the check (and its photos) within the outbox, synced once online. The sheet closes, the
             * next parcel may be checked.
             *
             * @param {Object} body
             */
            *queueCheck( body ) {
                const sheet = state.receiving.sheet;
                const shipment = sheet.shipment;

                yield outbox.add( {
                    id: body.request_key,
                    itemId: offline.itemKey( shipment.id ),
                    shipmentId: shipment.id,
                    type: 'receiving-check',
                    path: 'receiving/' + shipment.id + '/check',
                    body,
                    title: shipment.title,
                } );

                yield actions.receiving.queuePhotos( shipment, sheet.photos );

                state.sync.pending = outbox.count();
                actions.receiving.updatePending();
                actions.notify( format( i18n().savedOffline, shipment.title ), 'info', 4000 );
                vibrate( 30 );

                sheet.saving = false;
                state.receiving.sheet = emptySheet();
                state.receiving.results = [];
                focus( 'stc-receiving-code' );
            },
            /**
             * Photos taken offline: stored on the device (blob) and within the outbox, after the check.
             *
             * @param {Object}   shipment
             * @param {Object[]} photos
             */
            *queuePhotos( shipment, photos ) {
                for ( const photo of photos.filter( ( candidate ) => candidate.local ) ) {
                    const blob = localPhotos.get( photo.key );

                    if ( ! blob ) {
                        continue;
                    }

                    yield offline.storePhoto( photo.key, blob );
                    yield outbox.add( {
                        id: 'photo-' + photo.key,
                        itemId: offline.itemKey( shipment.id ),
                        shipmentId: shipment.id,
                        type: 'receiving-photo',
                        path: 'receiving/' + shipment.id + '/photos',
                        body: { key: photo.key, issue: photo.issue || '', name: photo.name || 'photo' },
                        photoKey: photo.key,
                        title: shipment.title,
                    } );

                    localPhotos.delete( photo.key );
                    window.URL.revokeObjectURL( photo.url );
                }

                state.sync.pending = outbox.count();
            },
            *submitCreate() {
                const sheet = state.receiving.sheet;
                const items = {};

                state.receiving.order.items.forEach( ( line ) => {
                    const quantity = undefined === sheet.create[ line.id ] ? line.quantity : sheet.create[ line.id ];

                    if ( quantity > 0 ) {
                        items[ line.id ] = quantity;
                    }
                } );

                sheet.saving = true;
                sheet.error = '';

                try {
                    sheet.requestKey = sheet.requestKey || api.uuid();

                    const shipment = yield api.request( 'receiving/orders/' + state.receiving.order.id + '/return', {
                        method: 'POST',
                        body: { items, request_key: sheet.requestKey },
                    } );

                    state.receiving.order = null;
                    actions.receiving.showShipment( shipment );
                } catch ( error ) {
                    sheet.error = errorMessage( error );
                    sheet.saving = false;
                }
            },
            *loadRefund() {
                const sheet = state.receiving.sheet;

                sheet.mode = 'refund';
                sheet.refundLoading = true;
                sheet.error = '';
                sheet.requestKey = api.uuid();

                try {
                    sheet.refund = yield api.request( 'receiving/' + sheet.shipment.id + '/refund' );

                    if ( sheet.refund.error ) {
                        sheet.error = sheet.refund.error;
                    }
                } catch ( error ) {
                    sheet.error = errorMessage( error );
                } finally {
                    sheet.refundLoading = false;
                }
            },
            *submitRefund() {
                const sheet = state.receiving.sheet;

                sheet.saving = true;
                sheet.error = '';

                try {
                    const result = yield api.request( 'receiving/' + sheet.shipment.id + '/refund', {
                        method: 'POST',
                        body: { request_key: sheet.requestKey },
                    } );

                    sheet.refunded = result.refund;
                    sheet.shipment = result.shipment;
                } catch ( error ) {
                    sheet.error = errorMessage( error );
                } finally {
                    sheet.saving = false;
                }
            },
        },
    },
} );

export { state, actions };
