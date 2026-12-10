/**
 * Order shipments (edit order screen), see Admin\OrderShipments\App. The state is rendered on the server.
 *
 * Field changes are kept locally (state.changes, keyed by shipment id) until saved: via the app's save button
 * (REST) or by saving the order (hidden input stc_order_shipments, see MetaBox::save()). Actions changing the
 * shipments' structure (create/delete shipments, add items, returns) are executed immediately, the
 * unsaved changes are sent (and saved) along with them. Each response contains the new state.
 *
 * Moving units (steppers, swipe, drag & drop) changes the state right away (applyMove()): the moves are queued
 * (state.queuedMoves) and sent at once after a short pause or along with the next request. Units of items not yet in
 * a shipment added to new shipments are put together locally (state.drafts, several at once) and sent by creating them (or
 * saving the order).
 */
import * as interactivity from '@wordpress/interactivity';
// Swipe and drag & drop of the fulfillment app (pointer events: touch, pen and mouse), see App::register_assets().
import { init as initGestures } from 'shiptastic/gestures';

const { store, getContext, getConfig, getElement } = interactivity;
// WordPress < 6.8: events are passed synchronously.
const withSyncEvent = interactivity.withSyncEvent || ( ( callback ) => callback );

const NAMESPACE = 'shiptastic/order-shipments';

/**
 * Fields of the app => props of the shipment (Editor::FIELDS) and the option list of selects.
 */
const FIELDS = {
    status: { prop: 'status', options: 'statuses' },
    shippingMethod: { prop: 'shipping_method', options: 'shippingMethods' },
    provider: { prop: 'shipping_provider', options: 'providers' },
    trackingId: { prop: 'tracking_id' },
    inboundLabelType: { prop: 'inbound_label_type', options: 'inboundLabelTypes' },
    packagingId: { prop: 'packaging_id', options: 'packagingOptions' },
    weightValue: { prop: 'weight' },
    lengthValue: { prop: 'length' },
    widthValue: { prop: 'width' },
    heightValue: { prop: 'height' },
};

// Woo order item actions changing the order's items: editable shipments are synced, new order items are added (see validate).
const ORDER_ITEM_ACTIONS = [ 'woocommerce_save_order_items', 'woocommerce_remove_order_item', 'woocommerce_add_order_item', 'woocommerce_delete_refund' ];

let isSubmittingOrder = false;

// Moves made in a row are sent at once (ms after the last move).
const MOVE_DELAY = 700;
let moveTimer = null;
// Incremented whenever the state is replaced by a response.
let stateRevision = 0;
// The new shipments put together are being created: the response contains them (no longer drafts).
let isSubmittingDraft = false;
let draftCounter = 0;

const selectOption = ( options, value ) => {
    ( options || [] ).forEach( ( option ) => {
        option.selected = String( option.value ) === String( value );
    } );

    return ( options || [] ).find( ( option ) => option.selected );
};

const getShipmentChanges = ( shipment ) => {
    if ( ! state.changes[ shipment.id ] ) {
        state.changes[ shipment.id ] = {};
    }

    return state.changes[ shipment.id ];
};

const markDirty = () => {
    state.isDirty = Object.keys( state.changes ).length > 0;
};

const setChange = ( shipment, prop, value ) => {
    getShipmentChanges( shipment )[ prop ] = value;
    markDirty();
};

const setItemChange = ( shipment, item, prop, value ) => {
    const changes = getShipmentChanges( shipment );

    changes.items = changes.items || {};
    changes.items[ item.id ] = { ...( changes.items[ item.id ] || {} ), [ prop ]: value };
    markDirty();
};

const parseDecimal = ( value ) => {
    const separator = getConfig( NAMESPACE ).decimalSeparator || '.';
    const number = parseFloat( String( value ).trim().split( separator ).join( '.' ) );

    return isNaN( number ) ? null : number;
};

const formatDecimal = ( value ) => String( Number( value.toFixed( 4 ) ) ).replace( '.', getConfig( NAMESPACE ).decimalSeparator || '.' );

/**
 * Total weight of a shipment while changing its weight or packaging (like Shipment::get_total_weight()): the weight
 * typed (the content's weight otherwise) and the packaging's weight. Replaced by the server's once saved.
 *
 * @param {Object} shipment
 */
const updateTotalWeight = ( shipment ) => {
    const data = shipment.totalWeight;

    if ( ! data ) {
        return;
    }

    const typed = '' === String( shipment.weightValue || '' ).trim() ? null : parseDecimal( shipment.weightValue );
    const option = ( shipment.packagingOptions || [] ).find( ( current ) => String( current.value ) === String( shipment.packagingId || '' ) );
    // The weight stored for the packaging of the shipment, the packaging's weight for another one.
    const packaging = String( shipment.packagingId || '' ) === data.packagingId ? data.packaging : ( option ? option.weight || 0 : 0 );
    const total = ( null === typed ? data.content : typed ) + packaging;

    shipment.weight = total > 0 ? `${ formatDecimal( total ) } ${ shipment.weightUnit }` : '';
};

/**
 * The label of the provider chosen (not saved yet): shown with its title and marked as unsaved. Creating it saves the
 * changes first (see createLabel()), the server decides afterwards. Existing labels stay as they are.
 *
 * @param {Object}      shipment
 * @param {string}      provider
 * @param {Object|null} option   Provider option (title, labels: whether labels are supported).
 */
const updatePendingLabel = ( shipment, provider, option ) => {
    const label = shipment.label;

    if ( ! label || label.exists ) {
        return;
    }

    if ( ! label.saved ) {
        label.saved = { title: label.title, isSupported: label.isSupported, canCreate: label.canCreate };
    }

    label.isPending = String( provider || '' ) !== String( label.provider || '' );

    if ( ! label.isPending ) {
        Object.assign( label, label.saved );
        return;
    }

    const supported = !! ( option && option.value && option.labels );

    label.isSupported = supported;
    label.canCreate = supported;
    label.title = supported ? getConfig( NAMESPACE ).i18n.labelTitle.replace( '%s', option.title ) : '';
};

/**
 * Sets a field of a shipment and the data depending on it (titles, locks, dimensions, total weight).
 *
 * @param {Object}  shipment
 * @param {string}  field    See FIELDS.
 * @param {string}  value
 * @param {boolean} track    Whether to track the dimensions reset by the packaging as changes (false: re-applying).
 */
const applyField = ( shipment, field, value, track ) => {
    const definition = FIELDS[ field ];

    shipment[ field ] = value;

    const option = definition.options ? selectOption( shipment[ definition.options ], value ) : null;

    if ( 'status' === field ) {
        shipment.statusTitle = option ? option.title : value;
        shipment.isLocked = ! shipment.isEditable && ! getConfig( NAMESPACE ).editableStatuses.includes( value );
        shipment.dimensionsLocked = shipment.isLocked || !! shipment.packagingId;
    } else if ( 'provider' === field ) {
        shipment.providerTitle = value && option ? option.title : '';
        shipment.showTracking = ! shipment.hasLabel || ! option || option.isManual;
        updatePendingLabel( shipment, value, option );
    } else if ( 'packagingId' === field ) {
        const changes = track ? getShipmentChanges( shipment ) : {};

        // The packaging defines the dimensions. Removing it resets the dimensions (calculated from the items).
        [ 'length', 'width', 'height' ].forEach( ( dimension ) => {
            shipment[ `${ dimension }Value` ] = option && value ? option[ dimension ] : '';

            if ( value ) {
                delete changes[ dimension ];
            } else {
                changes[ dimension ] = '';
            }
        } );

        shipment.dimensionsLocked = shipment.isLocked || !! value;
    }

    if ( 'weightValue' === field || 'packagingId' === field ) {
        updateTotalWeight( shipment );
    }
};

/**
 * Unsaved changes stay while the state is replaced in the background (moves): applied to the new state again.
 *
 * @param {Object} changes shipment id => props (see FIELDS), items (item id => quantity, return_reason_code)
 */
const reapplyChanges = ( changes ) => {
    const fieldOfProp = {};

    Object.keys( FIELDS ).forEach( ( field ) => {
        fieldOfProp[ FIELDS[ field ].prop ] = field;
    } );

    const kept = {};

    Object.keys( changes ).forEach( ( id ) => {
        const shipment = findShipment( parseInt( id, 10 ) );

        if ( ! shipment ) {
            return;
        }

        kept[ id ] = changes[ id ];

        // The packaging first: removing it resets the dimensions shown (entered afterwards).
        Object.keys( changes[ id ] ).sort( ( a, b ) => ( 'packaging_id' === b ) - ( 'packaging_id' === a ) ).forEach( ( prop ) => {
            const value = changes[ id ][ prop ];

            if ( 'items' === prop ) {
                Object.keys( value || {} ).forEach( ( itemId ) => {
                    const item = ( shipment.items || [] ).find( ( current ) => String( current.id ) === String( itemId ) );
                    const itemChanges = value[ itemId ] || {};

                    if ( ! item ) {
                        return;
                    }

                    if ( undefined !== itemChanges.quantity ) {
                        item.quantity = String( itemChanges.quantity );
                    }

                    if ( undefined !== itemChanges.return_reason_code ) {
                        item.returnReasonCode = itemChanges.return_reason_code;
                        selectOption( item.returnReasons, itemChanges.return_reason_code );
                    }
                } );
            } else if ( fieldOfProp[ prop ] ) {
                applyField( shipment, fieldOfProp[ prop ], value, false );
            } else if ( [ 'length', 'width', 'height' ].includes( prop ) ) {
                shipment[ `${ prop }Value` ] = value;
            }
        } );
    } );

    state.changes = kept;
    markDirty();
};

const allShipments = () => [ ...( state.shipments || [] ), ...( state.returns || [] ), ...( state.inbound || [] ) ];

/**
 * Replaces the state by the state of a response. Expanded shipments stay expanded, new shipments are expanded.
 */
/**
 * Changes of the order made while changing shipments (e.g. the order is completed once shipped): the order status
 * select (saved with the order - a stale value would revert the status) and WooCommerce's badges of the order header.
 *
 * @param {Object}      order    New order data (status, headerHtml).
 * @param {Object|null} previous Order data before.
 */
const syncOrderScreen = ( order, previous ) => {
    if ( ! order ) {
        return;
    }

    if ( previous && order.status && order.status !== previous.status ) {
        const select = document.getElementById( 'order_status' );
        const input = document.querySelector( 'input[name="post_status"]' );

        if ( select && select.querySelector( `option[value="${ order.status }"]` ) ) {
            select.value = order.status;

            if ( window.jQuery ) {
                window.jQuery( select ).trigger( 'change' );
            }
        }

        // HPOS: the status without the wc- prefix.
        if ( input ) {
            input.value = 0 === input.value.indexOf( 'wc-' ) ? order.status : order.status.replace( /^wc-/, '' );
        }
    }

    const badges = document.querySelector( '.wc-order-fulfillment-badges' );

    if ( badges && order.headerHtml ) {
        const fresh = new window.DOMParser().parseFromString( order.headerHtml, 'text/html' ).querySelector( '.wc-order-fulfillment-badges' );

        if ( fresh && fresh.innerHTML !== badges.innerHTML ) {
            badges.innerHTML = fresh.innerHTML;
        }
    }
};

const applyState = ( newState, keepChanges = false ) => {
    const changes = keepChanges ? JSON.parse( JSON.stringify( state.changes || {} ) ) : {};

    stateRevision++;

    const previousOrder = state.order ? { ...state.order } : null;

    const known = allShipments().map( ( shipment ) => shipment.key );
    const expanded = allShipments().filter( ( shipment ) => shipment.isExpanded ).map( ( shipment ) => shipment.key );

    [ ...( newState.shipments || [] ), ...( newState.returns || [] ), ...( newState.inbound || [] ) ].forEach( ( shipment ) => {
        shipment.isExpanded = expanded.includes( shipment.key ) || ! known.includes( shipment.key );
    } );

    Object.keys( newState ).forEach( ( key ) => {
        if ( 'notices' !== key ) {
            state[ key ] = newState[ key ];
        }
    } );

    state.changes = {};
    state.isDirty = false;

    // Moves not sent yet and the new shipment put together stay (based on the new state).
    state.queuedMoves = ( state.queuedMoves || [] ).filter( ( move ) => applyMove( move ) );
    state.drafts = isSubmittingDraft ? [] : ( state.drafts || [] ).filter( ( draft ) => {
        draft.items = draft.items.filter( ( item ) => {
            const poolItem = findPoolItem( item.orderItemId );
            const quantity = poolItem ? Math.min( item.quantity, poolItem.left ) : 0;

            if ( quantity > 0 ) {
                poolItem.left -= quantity;
                poolItem.assigned += quantity;
                item.quantity = quantity;
            }

            return quantity > 0;
        } );

        return draft.items.length > 0 || draft.key === state.activeDraft;
    } );

    // Changes made meanwhile (requests in the background, e.g. moves).
    if ( Object.keys( changes ).length ) {
        reapplyChanges( changes );
    }

    refreshItems();
    syncOrderScreen( state.order, previousOrder );
};

const findPoolItem = ( orderItemId ) => ( state.items || [] ).find( ( item ) => String( item.id ) === String( orderItemId ) );

/**
 * @param {Object} shipment
 * @param {Object} move     item_id (shipment item) or order_item_id (item without inner box, e.g. added by a move).
 *
 * @return {Object|undefined} The (movable) item of the shipment.
 */
const findShipmentItem = ( shipment, move ) => ( shipment.items || [] ).find( ( item ) => item.isMovable && (
    move.item_id ? String( item.id ) === String( move.item_id ) : item.orderItemId === move.order_item_id && ! item.innerBox
) );

/**
 * Derived data of the items after moving units locally: items left (pool), progress and the limits of the items.
 */
const refreshItems = () => {
    const config = getConfig( NAMESPACE );
    const items = state.items || [];
    let total = 0;
    let assigned = 0;

    items.forEach( ( item ) => {
        total += item.quantity;
        assigned += item.assigned;
    } );

    const percent = total > 0 ? Math.floor( Math.min( assigned, total ) / total * 100 ) : 0;

    state.itemsLeft = items.filter( ( item ) => item.left > 0 );
    state.hasItemsLeft = state.itemsLeft.length > 0;
    state.showEmpty = ! ( state.shipments || [] ).length && ! state.hasItemsLeft && ! state.drafts.length;
    state.progress = {
        total,
        assigned,
        percent,
        style: `width: ${ percent }%`,
        text: ( config.i18n.progress || '%1$d / %2$d' ).replace( '%1$d', assigned ).replace( '%2$d', total ),
    };

    ( state.shipments || [] ).forEach( ( shipment ) => {
        // Units of the shipment (like Shipment::get_item_count()), changed by moves before they are saved.
        const units = ( shipment.items || [] ).reduce( ( sum, item ) => sum + ( parseInt( item.quantity, 10 ) || 0 ), 0 );

        if ( shipment.dropKey && config.i18n.itemCountPlural ) {
            shipment.itemCountText = ( 1 === units ? config.i18n.itemCountSingular : config.i18n.itemCountPlural ).replace( '%d', units );
        }

        ( shipment.items || [] ).forEach( ( item ) => {
            if ( ! item.isMovable ) {
                return;
            }

            const poolItem = findPoolItem( item.orderItemId );
            const left = poolItem ? poolItem.left : 0;

            item.max = ( parseInt( item.quantity, 10 ) || 0 ) + left;
            item.canIncrement = left > 0;
        } );
    } );

    const i18n = config.i18n;

    state.drafts.forEach( ( draft, index ) => {
        const units = draft.items.reduce( ( sum, item ) => sum + item.quantity, 0 );

        draft.isActive = draft.key === state.activeDraft;
        draft.title = 1 === state.drafts.length ? i18n.newShipment : i18n.newShipmentNumber.replace( '%d', index + 1 );
        draft.countText = ( 1 === units ? i18n.itemCountSingular : i18n.itemCountPlural ).replace( '%d', units );

        draft.items.forEach( ( item ) => {
            const poolItem = findPoolItem( item.orderItemId );

            item.canIncrement = !! poolItem && poolItem.left > 0;
        } );
    } );
};

/**
 * Moves units locally (the state is replaced by the response once the move is sent): between the pool and editable
 * shipments. Items added to a shipment are shown based on the pool item until then.
 *
 * @param {Object} move from, to (pool or a shipment id), item_id, order_item_id, quantity (> 0)
 *
 * @return {boolean} Whether the units are available (the move is valid).
 */
const applyMove = ( move ) => {
    const source = 'pool' === move.from ? null : findShipment( parseInt( move.from, 10 ) );
    const target = 'pool' === move.to ? null : findShipment( parseInt( move.to, 10 ) );
    const sourceItem = source ? findShipmentItem( source, move ) : null;
    const poolItem = findPoolItem( sourceItem ? sourceItem.orderItemId : move.order_item_id );
    const available = sourceItem ? parseInt( sourceItem.quantity, 10 ) || 0 : ( poolItem ? poolItem.left : 0 );

    if ( ! poolItem || ( source && ! sourceItem ) || ( 'pool' !== move.to && ! target ) || move.quantity < 1 || move.quantity > available ) {
        return false;
    }

    if ( sourceItem ) {
        sourceItem.quantity = String( available - move.quantity );

        if ( available <= move.quantity ) {
            source.items = source.items.filter( ( item ) => item !== sourceItem );
        }
    } else {
        poolItem.left -= move.quantity;
        poolItem.assigned += move.quantity;
    }

    if ( target ) {
        const targetItem = findShipmentItem( target, { order_item_id: parseInt( poolItem.id, 10 ) } );

        if ( targetItem ) {
            targetItem.quantity = String( ( parseInt( targetItem.quantity, 10 ) || 0 ) + move.quantity );
        } else {
            target.items = [ ...target.items, {
                id: `pending-${ poolItem.id }`,
                name: poolItem.name,
                sku: poolItem.sku,
                image: poolItem.image,
                quantity: String( move.quantity ),
                max: move.quantity,
                isChild: false,
                isReadonly: false,
                isMovable: true,
                orderItemId: parseInt( poolItem.id, 10 ),
                innerBox: '',
                canIncrement: false,
                returnReasonCode: '',
                returnReasons: [],
                slots: {},
            } ];
        }
    } else {
        poolItem.left += move.quantity;
        poolItem.assigned -= move.quantity;
    }

    return true;
};

/**
 * Queues a move (applied locally), sent at once with the moves following within MOVE_DELAY or along with the next
 * request. Moves in a row of the same units are merged.
 *
 * @param {Object} move
 */
const queueMove = ( move ) => {
    if ( ! applyMove( move ) ) {
        return;
    }

    const moves = state.queuedMoves;
    const last = moves[ moves.length - 1 ];

    if ( last && last.from === move.from && last.to === move.to && last.item_id === move.item_id && last.order_item_id === move.order_item_id ) {
        state.queuedMoves = [ ...moves.slice( 0, -1 ), { ...last, quantity: last.quantity + move.quantity } ];
    } else {
        state.queuedMoves = [ ...moves, move ];
    }

    refreshItems();
    scheduleMoves();
};

const scheduleMoves = () => {
    window.clearTimeout( moveTimer );

    moveTimer = window.setTimeout( () => {
        // Sent along with the action running otherwise (see request()).
        if ( state.queuedMoves.length && ! state.isBusy ) {
            request( 'items/move', 'POST', {}, { background: true } );
        }
    }, MOVE_DELAY );
};

/**
 * @return {Object[]} Moves creating the new shipments put together (state.drafts): one new shipment per draft.
 */
const getDraftMoves = () => state.drafts.flatMap( ( draft ) => draft.items.map( ( item ) => (
    { from: 'pool', to: `new:${ draft.key }`, order_item_id: item.orderItemId, quantity: item.quantity }
) ) );

/**
 * Adds a new shipment to put together (the target of items added afterwards).
 *
 * @return {Object} The draft.
 */
const addDraft = () => {
    draftCounter++;

    const key = String( draftCounter );

    state.drafts = [ ...state.drafts, { key, dropKey: `new:${ key }`, items: [], isActive: true, title: '', countText: '' } ];
    state.activeDraft = key;

    return state.drafts[ state.drafts.length - 1 ];
};

/**
 * Adds units of an item not yet in a shipment to a new shipment put together (or removes them).
 *
 * @param {number} orderItemId
 * @param {number} delta       Units to add (negative: remove), 0 adds all units left.
 * @param {string} key         Draft, the active one by default (a new one if none exists).
 */
const changeDraft = ( orderItemId, delta, key = '' ) => {
    const poolItem = findPoolItem( orderItemId );

    if ( ! poolItem || state.isBusy ) {
        return;
    }

    let draft = state.drafts.find( ( current ) => current.key === ( key || state.activeDraft ) );

    if ( ! draft ) {
        if ( delta <= 0 && 0 !== delta ) {
            return;
        }

        draft = addDraft();
    }

    const item = draft.items.find( ( current ) => current.orderItemId === orderItemId );

    if ( 0 === delta ) {
        delta = poolItem.left;
    }

    delta = delta > 0 ? Math.min( delta, poolItem.left ) : Math.max( delta, -( item ? item.quantity : 0 ) );

    if ( ! delta ) {
        refreshItems();
        return;
    }

    if ( item ) {
        item.quantity += delta;
    } else {
        draft.items = [ ...draft.items, { id: String( orderItemId ), orderItemId, name: poolItem.name, image: poolItem.image, sku: poolItem.sku, quantity: delta, canIncrement: false } ];
    }

    poolItem.left -= delta;
    poolItem.assigned += delta;
    draft.items = draft.items.filter( ( current ) => current.quantity > 0 );

    // Empty drafts are removed (except the only one being filled).
    if ( ! draft.items.length ) {
        removeDraft( draft.key );
    }

    refreshItems();
};

/**
 * Removes a new shipment put together, its units are returned to the pool.
 *
 * @param {string} key
 */
const removeDraft = ( key ) => {
    const draft = state.drafts.find( ( current ) => current.key === key );

    if ( ! draft ) {
        return;
    }

    draft.items.forEach( ( item ) => {
        const poolItem = findPoolItem( item.orderItemId );

        if ( poolItem ) {
            poolItem.left += item.quantity;
            poolItem.assigned -= item.quantity;
        }
    } );

    state.drafts = state.drafts.filter( ( current ) => current.key !== key );

    if ( state.activeDraft === key ) {
        state.activeDraft = state.drafts.length ? state.drafts[ state.drafts.length - 1 ].key : '';
    }

    refreshItems();
};

const addNotice = ( message, type = 'error' ) => {
    state.notices = [ ...state.notices, { message, type, key: `${ Date.now() }-${ state.notices.length }` } ];
};

// Requests are sent one after another (in the order of the actions).
let requestChain = Promise.resolve();
let backgroundRequests = 0;

/**
 * @param {string} path    Relative to the order's REST endpoint, e.g. shipments/12/items.
 * @param {string} method
 * @param {Object} data
 * @param {Object} options background: sends the moves queued without blocking the app (no unsaved changes sent, they
 *                         stay), e.g. after changing quantities. Otherwise the app is busy until the response is shown.
 *
 * @return {Promise<Object|null>} The response data, null in case of errors (shown as notice).
 */
/**
 * Receiving: sends the decisions per issue of a shipment on hold (the context is read before, not after a yield).
 *
 * @param {Object} shipment
 */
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
 * Receiving: issues of a shipment (beneath its items and the unexpected items).
 *
 * @param {Object} shipment
 * @return {Object[]}
 */
const receivingIssues = ( shipment ) => [ ...shipment.receiving.items.flatMap( ( item ) => item.issues || [] ), ...( shipment.receiving.unexpectedIssues || [] ) ];

const isIssueDecided = ( issue ) => !! issue.decision && ( 'other_order' !== issue.decision || !! issue.otherOrder );

function* resolveDecisions( shipment ) {
    const decisions = {};

    receivingIssues( shipment ).forEach( ( issue ) => {
        decisions[ issue.key ] = { decision: issue.decision, deduction: issue.deduction || 0, other_order: issue.otherOrder || '' };
    } );

    state.busyAction = `resolve-${ shipment.id }`;

    try {
        yield request( `shipments/${ shipment.id }/resolve`, 'POST', { decisions, note: shipment.receiving.resolveNote } );
    } finally {
        state.busyAction = '';
    }
}

const request = ( path, method = 'POST', data = {}, options = {} ) => {
    const background = !! options.background;

    if ( background ) {
        backgroundRequests++;
        state.isSyncing = true;
    } else {
        state.isBusy = true;
        // Notices refer to the last action.
        state.notices = [];
    }

    const sent = requestChain.then( () => send( path, method, data, background ) );

    requestChain = sent.catch( () => null );

    return sent;
};

const send = async ( path, method, data, background ) => {
    const config = getConfig( NAMESPACE );
    // Uploads (multipart): unsaved changes are saved before, see ensureSaved().
    const isUpload = data instanceof window.FormData;
    const body = isUpload ? data : { ...data };

    if ( state.isDirty && ! isUpload && ! background ) {
        body.changes = state.changes;
        body.version = state.version;
    }

    // Moves not sent yet are executed first (GET: sent as a move request returning the state too). Taken when sending:
    // moves made while waiting for the requests before are included.
    const moves = isUpload ? [] : state.queuedMoves;

    if ( moves.length ) {
        if ( 'GET' === method ) {
            path = 'items/move';
            method = 'POST';
        }

        body.moves = [ ...moves, ...( body.moves || [] ) ];
        state.queuedMoves = [];
        window.clearTimeout( moveTimer );
    }

    try {
        // Sent along with a request before.
        if ( background && ! moves.length ) {
            return null;
        }

        // REST endpoints dispatched within the admin (App::ajax_request()): extensions render with their admin hooks.
        const url = `${ config.ajaxUrl }&method=${ encodeURIComponent( method ) }&path=${ encodeURIComponent( path ) }`;
        const response = await window.fetch( url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: isUpload ? { 'X-WP-Nonce': config.nonce } : {
                'Content-Type': 'application/json',
                'X-WP-Nonce': config.nonce,
            },
            body: isUpload ? body : JSON.stringify( 'GET' === method ? {} : body ),
        } );

        const json = await response.json().catch( () => null );

        if ( ! response.ok ) {
            if ( json && json.data && json.data.state ) {
                applyState( json.data.state, background );
            }

            addNotice( ( json && json.message ) || config.i18n.error );

            return null;
        }

        applyState( json.state, background );
        ( json.notices || [] ).forEach( ( notice ) => addNotice( notice.message, notice.type ) );

        return json;
    } catch ( e ) {
        // Not sent: kept for the next request.
        state.queuedMoves = [ ...moves, ...state.queuedMoves ];
        addNotice( config.i18n.error );

        return null;
    } finally {
        if ( background ) {
            backgroundRequests--;
            state.isSyncing = backgroundRequests > 0;
        } else {
            state.isBusy = false;
        }

        // Moves made meanwhile (or not sent due to an error).
        if ( state.queuedMoves.length ) {
            scheduleMoves();
        }
    }
};

/**
 * Saves unsaved changes (if any), e.g. before creating a label based on the shipment.
 *
 * @return {Promise<boolean>} Whether there are no unsaved changes (left).
 */
const ensureSaved = async () => {
    if ( ! state.isDirty && ! state.queuedMoves.length ) {
        return true;
    }

    return !! ( await request( 'shipments', 'PUT' ) );
};

/**
 * @param {Event} event Click on a document card.
 *
 * @return {boolean} Whether a control of the card (button, link, upload, actions of extensions) has been clicked.
 */
const isCardControl = ( event ) => !! ( event.target && event.target.closest( 'button, a, label, input, select, .stc-os-slot, .stc-os-confirm' ) );

const findShipment = ( id ) => allShipments().find( ( shipment ) => shipment.id === id );

let activeShipmentId = 0;

/**
 * Target of items added from the pool (+ button, swipe right): the new shipment being put together, the shipment
 * expanded last (if editable), the first editable shipment otherwise or a new shipment.
 *
 * @return {string} Shipment id or "new".
 */
const getTargetKey = () => {
    // New shipments are being put together: the active one.
    if ( state.drafts.length ) {
        return `new:${ state.activeDraft }`;
    }

    const editable = ( state.shipments || [] ).filter( ( shipment ) => shipment.dropKey );
    const active = editable.find( ( shipment ) => shipment.id === activeShipmentId && shipment.isExpanded ) ||
        editable.find( ( shipment ) => shipment.isExpanded ) ||
        editable[ 0 ];

    return active ? active.dropKey : 'new';
};

/**
 * Moves units between the pool (items not yet in a shipment), shipments and a new shipment. Unsaved changes are sent
 * (and saved) along with it.
 *
 * @param {Object} data from, to, item_id (shipment item) or order_item_id (pool), quantity (0: all units)
 */
const moveItem = ( data ) => {
    const move = {
        from: String( data.from ),
        to: String( data.to ),
        // Items added by moves not sent yet are identified by the order item.
        item_id: parseInt( data.item_id, 10 ) || 0,
        order_item_id: parseInt( data.order_item_id, 10 ) || 0,
        quantity: parseInt( data.quantity, 10 ) || 0,
    };

    // No changes while saving (the state is replaced by the response).
    if ( state.isBusy || move.from === move.to ) {
        return null;
    }

    if ( /^\d+$/.test( move.to ) ) {
        activeShipmentId = parseInt( move.to, 10 );
    }

    // Units not yet in a shipment are put together locally to create new shipments: "new" (the active or a new draft)
    // or "new:<key>" (a draft, e.g. dropped on it).
    if ( /^new(:|$)/.test( move.to ) && 'pool' === move.from ) {
        const key = move.to.split( ':' )[ 1 ] || '';

        if ( key ) {
            state.activeDraft = key;
        }

        changeDraft( move.order_item_id, move.quantity, key );
        return null;
    }

    // Units of a shipment moved to a new shipment put together: returned to the pool (sent with the moves in a row),
    // added to the draft.
    if ( /^new(:|$)/.test( move.to ) && ( state.drafts.length || move.to.includes( ':' ) ) ) {
        const source = findShipment( parseInt( move.from, 10 ) );
        const item = source ? findShipmentItem( source, move ) : null;
        const key = move.to.split( ':' )[ 1 ] || '';
        const quantity = move.quantity || ( item ? parseInt( item.quantity, 10 ) || 0 : 0 );

        if ( ! item || ! quantity ) {
            return null;
        }

        if ( key ) {
            state.activeDraft = key;
        }

        queueMove( { ...move, to: 'pool', quantity } );
        changeDraft( item.orderItemId || move.order_item_id, quantity, key );

        return null;
    }

    // Moving units of a shipment to a new shipment creates it right away.
    if ( /^new(:|$)/.test( move.to ) ) {
        move.to = 'new';

        return state.isBusy ? null : request( 'items/move', 'POST', { moves: [ move ] } );
    }

    // All units.
    if ( ! move.quantity ) {
        const source = 'pool' === move.from ? null : findShipment( parseInt( move.from, 10 ) );
        const item = source ? findShipmentItem( source, move ) : findPoolItem( move.order_item_id );

        move.quantity = source ? parseInt( item && item.quantity, 10 ) || 0 : ( item ? item.left : 0 );
    }

    queueMove( move );

    return null;
};

/**
 * Steppers and swipe: moves units between the pool and the shipment (saved immediately, keeps the pool in sync).
 * Returns have no pool: the quantity is changed locally (unsaved), below 1 the item is removed.
 *
 * @param {Object} shipment
 * @param {Object} item
 * @param {number} delta E.g. 1 or -1.
 */
const changeQuantity = ( shipment, item, delta ) => {
    const quantity = ( parseInt( item.quantity, 10 ) || 0 ) + delta;

    if ( item.isReadonly ) {
        return null;
    }

    if ( item.isMovable ) {
        if ( delta > 0 ) {
            return item.canIncrement ? moveItem( { from: 'pool', to: shipment.dropKey, order_item_id: item.orderItemId, quantity: delta } ) : null;
        }

        return moveItem( { from: String( shipment.id ), to: 'pool', item_id: item.id, order_item_id: item.orderItemId, quantity: -delta } );
    }

    if ( quantity < 1 ) {
        return state.isBusy ? null : request( `shipments/${ shipment.id }/items/${ item.id }`, 'DELETE' );
    }

    item.quantity = String( Math.min( quantity, item.max ) );
    setItemChange( shipment, item, 'quantity', parseInt( item.quantity, 10 ) );

    return null;
};

/**
 * Opens a modal of the shipment modal script (admin-shipment-modal.js), e.g. to create a label. The form fields
 * (and scripts) of providers and extensions depend on it. The trigger is created based on the attributes passed
 * (data-id, data-reference, ...), the modal templates of the shipment are added to the page.
 *
 * @param {Object} shipment
 * @param {Object} attributes
 */
const openModal = ( shipment, attributes ) => {
    const jQuery = window.jQuery;

    if ( ! jQuery || ! jQuery.fn.wc_shiptastic_admin_shipment_modal ) {
        addNotice( getConfig( NAMESPACE ).i18n.error );
        return;
    }

    let container = document.getElementById( 'stc-os-modals' );

    if ( ! container ) {
        container = document.createElement( 'div' );
        container.id = 'stc-os-modals';
        container.hidden = true;
        document.body.appendChild( container );
    }

    // Templates (and triggers) of former modals are replaced.
    container.innerHTML = shipment.modalTemplates || '';

    const trigger = document.createElement( 'a' );

    trigger.href = '#';
    Object.keys( attributes ).forEach( ( name ) => trigger.setAttribute( name, attributes[ name ] ) );
    container.appendChild( trigger );

    jQuery( trigger ).wc_shiptastic_admin_shipment_modal();
    jQuery( trigger ).trigger( 'click' );
};

/**
 * Creates the label of a shipment within the label modal (unsaved changes are saved before).
 *
 * @param {number} id Shipment id.
 */
const createLabel = async ( id ) => {
    if ( ! ( await ensureSaved() ) ) {
        return;
    }

    // The state (and the shipment) might have been replaced while saving.
    const current = findShipment( id );

    if ( current && current.label.canCreate ) {
        openModal( current, current.label.modal );
    } else if ( current ) {
        // E.g. the provider saved supports no labels (for this shipment).
        addNotice( getConfig( NAMESPACE ).i18n.labelNotAvailable );
    }
};

/**
 * Creates (or refreshes) an attachment, within the extension's modal if needed.
 *
 * @param {number} id   Shipment id.
 * @param {string} type Attachment type.
 */
const createAttachment = async ( id, type ) => {
    if ( ! ( await ensureSaved() ) ) {
        return;
    }

    const current = findShipment( id );
    const attachment = current ? current.attachments.find( ( item ) => item.type === type ) : null;

    if ( ! attachment ) {
        return;
    }

    if ( attachment.createModal && Object.keys( attachment.createModal ).length ) {
        openModal( current, attachment.createModal );
    } else {
        await request( `shipments/${ id }/attachments/${ type }/create`, 'POST' );
    }
};

const uploadAttachment = async ( shipment, attachment, file ) => {
    if ( ! file || ! ( await ensureSaved() ) ) {
        return;
    }

    const data = new window.FormData();

    data.append( 'file', file );

    await request( `shipments/${ shipment.id }/attachments/${ attachment.type }`, 'POST', data );
};

/**
 * Marks the app while an item is dragged (gestures.js), e.g. to show the pool as drop target even if empty.
 */
const initDragState = () => {
    const root = document.querySelector( '.stc-os' );

    if ( ! root ) {
        return;
    }

    root.addEventListener( 'pointerdown', ( event ) => {
        if ( event.target.closest( '[data-stc-drag-handle]' ) ) {
            root.classList.add( 'is-dragging-item' );
        }
    } );

    [ 'pointerup', 'pointercancel' ].forEach( ( type ) => {
        document.addEventListener( type, () => root.classList.remove( 'is-dragging-item' ) );
    } );
};

const { state } = store( NAMESPACE, {
    state: {
        // Saving the order saves the changes, the moves not sent yet and the new shipment put together.
        get pendingJson() {
            const moves = [ ...state.queuedMoves, ...getDraftMoves() ];

            return state.isDirty || moves.length ? JSON.stringify( { version: state.version, changes: state.isDirty ? state.changes : {}, moves } ) : '';
        },
        get hasDraft() {
            return state.drafts.length > 0;
        },
        get hasSeveralDrafts() {
            return state.drafts.length > 1;
        },
        // Units of the new shipments put together (creating them is possible).
        get canCreateDrafts() {
            return ! state.isBusy && state.drafts.some( ( draft ) => draft.items.length > 0 );
        },
        get createDraftsText() {
            const i18n = getConfig( NAMESPACE ).i18n;
            const count = state.drafts.filter( ( draft ) => draft.items.length > 0 ).length;

            return count > 1 ? i18n.createShipmentsNumber.replace( '%d', count ) : i18n.createShipment;
        },
        // Creating a label saves unsaved changes first (see createLabel()).
        get createLabelTitle() {
            const i18n = getConfig( NAMESPACE ).i18n;

            return state.isDirty ? i18n.saveAndCreateLabel : i18n.createLabel;
        },
        // Drop target (and the button creating shipments) once items are left, e.g. after reducing a quantity.
        get showNewShipment() {
            return state.hasItemsLeft || state.drafts.length > 0;
        },
        // Loading state of the button clicked (spinner), see the actions setting busyAction.
        // Receiving: the refundable amount of the unit, updated with the deduction (e.g. 80,00 € → 60,00 €).
        get issueAmountText() {
            const { shipment, issue } = getContext();

            if ( ! issue.unitTotalValue ) {
                return issue.unitTotal || '';
            }

            const deduction = issue.hasDeduction ? parsePrice( issue.deduction, shipment.receiving.priceFormat ) : 0;

            if ( deduction <= 0 ) {
                return issue.unitTotal;
            }

            return issue.unitTotal + ' → ' + formatPrice( Math.max( 0, issue.unitTotalValue - deduction ), shipment.receiving.priceFormat );
        },
        // Receiving: decisions per issue (unit).
        get isIssueChoiceSelected() {
            return getContext().choice.value === getContext().issue.decision;
        },
        get isDecisionComplete() {
            return receivingIssues( getContext().shipment ).every( isIssueDecided );
        },
        get statusLockedHintId() {
            const { shipment } = getContext();

            return shipment.receiving.isOnHold ? `stc-os-status-locked-${ shipment.id }` : null;
        },
        // Validation on submit: shown once an incomplete decision was saved, until it is complete.
        get showDecisionError() {
            const { shipment } = getContext();

            return !! shipment.receiving.showDecisionError && ! state.isDecisionComplete;
        },
        get isIssueIncomplete() {
            const { shipment, issue } = getContext();

            return !! shipment.receiving.showDecisionError && shipment.receiving.isDeciding && ! isIssueDecided( issue );
        },
        get isDecisionForbidden() {
            const { shipment } = getContext();

            return shipment.receiving.isOnHold && ! shipment.receiving.canDecide;
        },
        // Receiving: shipments on hold are decided on (accept, reject, still expected, not returned).
        get canStartDecision() {
            const { shipment } = getContext();

            return shipment.receiving.isOnHold && shipment.receiving.canDecide && ! shipment.receiving.isDeciding;
        },
        isLoading: {
            get draft() {
                return 'draft' === state.busyAction;
            },
            get createShipments() {
                return 'createShipments' === state.busyAction;
            },
            get createReturn() {
                return 'createReturn' === state.busyAction;
            },
            get createInbound() {
                return 'createInbound' === state.busyAction;
            },
            get shipNow() {
                return 'shipNow' === state.busyAction;
            },
            get resolve() {
                return `resolve-${ getContext().shipment.id }` === state.busyAction;
            },
            get save() {
                return 'save' === state.busyAction;
            },
            get addItem() {
                return `addItem-${ getContext().shipment.id }` === state.busyAction;
            },
        },

    },
    actions: {
        toggleShipment() {
            const { shipment } = getContext();

            shipment.isExpanded = ! shipment.isExpanded;

            if ( shipment.isExpanded ) {
                activeShipmentId = shipment.id;
            }
        },
        // Items not yet in a shipment (pool): + adds one unit to the target shipment, drag & drop moves all units.
        *poolAdd() {
            const { item } = getContext();

            yield moveItem( { from: 'pool', to: getTargetKey(), order_item_id: parseInt( item.id, 10 ), quantity: 1 } );
        },
        *poolSwipe( event ) {
            if ( 'right' === event.detail.direction ) {
                const { item } = getContext();

                yield moveItem( { from: 'pool', to: getTargetKey(), order_item_id: parseInt( item.id, 10 ), quantity: 1 } );
            }
        },
        *poolDrop( event ) {
            const { item } = getContext();

            yield moveItem( { from: 'pool', to: event.detail.target, order_item_id: parseInt( item.id, 10 ), quantity: 0 } );
        },
        // Items of a shipment: steppers and swipe change the quantity, drag & drop moves all units.
        *increment() {
            const { shipment, item } = getContext();

            yield changeQuantity( shipment, item, 1 );
        },
        *decrement() {
            const { shipment, item } = getContext();

            yield changeQuantity( shipment, item, -1 );
        },
        *itemSwipe( event ) {
            const { shipment, item } = getContext();

            yield changeQuantity( shipment, item, 'right' === event.detail.direction ? 1 : -1 );
        },
        *itemDrop( event ) {
            const { shipment, item } = getContext();

            if ( item.isMovable ) {
                yield moveItem( { from: String( shipment.id ), to: event.detail.target, item_id: item.id, order_item_id: item.orderItemId, quantity: 0 } );
            }
        },
        setField( event ) {
            const { shipment } = getContext();
            const field = event.target.dataset.field;
            const definition = FIELDS[ field ];

            if ( ! definition ) {
                return;
            }

            applyField( shipment, field, event.target.value, true );
            setChange( shipment, definition.prop, event.target.value );
        },
        setQuantity( event ) {
            const { shipment, item } = getContext();
            const value = event.target.value;

            if ( '' === value || item.isReadonly ) {
                return;
            }

            // Saving: the value typed is reset (the state is replaced by the response).
            if ( state.isBusy ) {
                event.target.value = item.quantity;
                return;
            }

            const quantity = Math.min( Math.max( parseInt( value, 10 ) || 1, 1 ), item.max );

            if ( String( quantity ) !== value ) {
                event.target.value = String( quantity );
            }

            // Units of shipments are moved from/to the pool (sent with the moves in a row).
            if ( item.isMovable ) {
                const delta = quantity - ( parseInt( item.quantity, 10 ) || 0 );

                if ( delta > 0 ) {
                    moveItem( { from: 'pool', to: shipment.dropKey, order_item_id: item.orderItemId, quantity: delta } );
                } else if ( delta < 0 ) {
                    moveItem( { from: String( shipment.id ), to: 'pool', item_id: item.id, order_item_id: item.orderItemId, quantity: -delta } );
                }

                return;
            }

            item.quantity = String( quantity );
            setItemChange( shipment, item, 'quantity', quantity );
        },
        setReturnReason( event ) {
            const { shipment, item } = getContext();

            item.returnReasonCode = event.target.value;
            selectOption( item.returnReasons, event.target.value );
            setItemChange( shipment, item, 'return_reason_code', event.target.value );
        },
        dismissNotice() {
            const { notice } = getContext();

            state.notices = state.notices.filter( ( current ) => current.key !== notice.key );
        },
        toggleAddItem() {
            const { shipment } = getContext();

            shipment.isAdding = ! shipment.isAdding;
            shipment.addItemId = '';
            shipment.addItemQuantity = '1';
            ( shipment.addableItems || [] ).forEach( ( item ) => {
                item.selected = false;
            } );
        },
        setAddItem( event ) {
            const { shipment } = getContext();

            shipment.addItemId = event.target.value;
            ( shipment.addableItems || [] ).forEach( ( item ) => {
                item.selected = item.id === event.target.value;
            } );
        },
        setAddItemQuantity( event ) {
            const { shipment } = getContext();

            shipment.addItemQuantity = event.target.value;
        },
        *addItem() {
            const { shipment } = getContext();

            if ( ! shipment.addItemId ) {
                addNotice( getConfig( NAMESPACE ).i18n.chooseItem );
                return;
            }

            state.busyAction = `addItem-${ shipment.id }`;

            yield request( `shipments/${ shipment.id }/items`, 'POST', {
                order_item_id: parseInt( shipment.addItemId, 10 ),
                quantity: parseInt( shipment.addItemQuantity, 10 ) || 0,
            } );

            state.busyAction = '';
        },
        confirmDelete() {
            const { shipment } = getContext();

            shipment.isConfirmingDelete = ! shipment.isConfirmingDelete;
        },
        *deleteShipment() {
            const { shipment } = getContext();

            yield request( `shipments/${ shipment.id }`, 'DELETE' );
        },
        *createShipments() {
            state.busyAction = 'createShipments';
            yield request( 'shipments', 'POST' );
            state.busyAction = '';
        },
        // New shipments put together from items not yet in a shipment: created at once (a single request).
        *createDraft() {
            const moves = getDraftMoves();

            if ( ! moves.length || state.isBusy ) {
                return;
            }

            // Shown (loading) until the response replaces them by the shipments created.
            const drafts = state.drafts.map( ( draft ) => ( { key: draft.key, items: draft.items.map( ( item ) => ( { ...item } ) ) } ) );
            const revision = stateRevision;

            isSubmittingDraft = true;
            state.busyAction = 'draft';

            const response = yield request( 'items/move', 'POST', { moves } );

            isSubmittingDraft = false;
            state.busyAction = '';

            // Not created, but the state has been replaced: the units are taken from the pool again.
            if ( ! response && revision !== stateRevision ) {
                state.drafts = [];
                drafts.forEach( ( draft ) => {
                    addDraft();
                    draft.items.forEach( ( item ) => changeDraft( item.orderItemId, item.quantity ) );
                } );
            }
        },
        discardDraft() {
            [ ...state.drafts ].forEach( ( draft ) => removeDraft( draft.key ) );
        },
        // Another new shipment: items added afterwards go into it.
        addDraft() {
            addDraft();
            refreshItems();
        },
        removeDraft() {
            const { draft } = getContext();

            removeDraft( draft.key );
        },
        // Items added (+, swipe) go into the new shipment chosen.
        selectDraft() {
            const { draft } = getContext();

            // E.g. removed by the click (remove button, last unit removed).
            if ( ! state.drafts.some( ( current ) => current.key === draft.key ) ) {
                return;
            }

            state.activeDraft = draft.key;
            refreshItems();
        },
        draftIncrement() {
            const { draft, item } = getContext();

            changeDraft( item.orderItemId, 1, draft.key );
        },
        draftDecrement() {
            const { draft, item } = getContext();

            changeDraft( item.orderItemId, -1, draft.key );
        },
        toggleAddReturn() {
            state.isAddingReturn = ! state.isAddingReturn;
        },
        setReturnQuantity( event ) {
            const { item } = getContext();

            item.quantity = event.target.value;
        },
        *createReturn() {
            const items = {};

            state.returnableItems.forEach( ( item ) => {
                const quantity = Math.min( parseInt( item.quantity, 10 ) || 0, item.max );

                if ( quantity > 0 ) {
                    items[ item.id ] = quantity;
                }
            } );

            if ( ! Object.keys( items ).length ) {
                addNotice( getConfig( NAMESPACE ).i18n.chooseReturns );
                return;
            }

            state.busyAction = 'createReturn';

            const response = yield request( 'returns', 'POST', { items } );

            state.busyAction = '';

            if ( response ) {
                state.isAddingReturn = false;
            }
        },
        // Ships the other items right away instead of along with the items sent back (e.g. repairs).
        *shipNow() {
            state.busyAction = 'shipNow';

            yield request( 'inbound/ship-now', 'POST' );

            state.busyAction = '';
        },
        // Receiving: decision on an incoming shipment on hold.
        toggleDecision() {
            const { shipment } = getContext();

            shipment.receiving.isDeciding = ! shipment.receiving.isDeciding;
            shipment.receiving.showDecisionError = false;
        },
        setIssueDecision( event ) {
            const { issue } = getContext();

            issue.decision = event.target.value;
            issue.hasDeduction = ! getContext().shipment.receiving.isInbound && [ 'accept', 'accept_restock' ].includes( issue.decision );
            issue.hasOtherOrder = 'other_order' === issue.decision;
        },
        // Receiving: still expected items the customer keeps (confirmed by a second click).
        *markNotReturned( event ) {
            const { shipment } = getContext();

            if ( ! shipment.receiving.isConfirmingNotReturned ) {
                shipment.receiving.isConfirmingNotReturned = true;
                return;
            }

            // The confirm button replaces the button clicked: the second click of a double click never confirms.
            if ( event && event.detail > 1 ) {
                return;
            }

            state.busyAction = `notReturned-${ shipment.id }`;

            try {
                yield request( `shipments/${ shipment.id }/not-returned`, 'POST' );
            } finally {
                state.busyAction = '';
            }
        },
        cancelNotReturned() {
            getContext().shipment.receiving.isConfirmingNotReturned = false;
        },
        setIssueOtherOrder( event ) {
            getContext().issue.otherOrder = event.target.value;
        },
        setIssueDeduction( event ) {
            getContext().issue.deduction = event.target.value;
        },
        setDecisionNote( event ) {
            getContext().shipment.receiving.resolveNote = event.target.value;
        },
        // Lifts the hold: issues without a decision are accepted (damaged units refunded, not restocked).
        *acceptAll() {
            const { shipment } = getContext();
            const defaults = { damaged: 'accept', missing: 'expected', unexpected: 'keep' };

            receivingIssues( shipment ).forEach( ( issue ) => {
                if ( ! issue.decision ) {
                    issue.decision = defaults[ issue.type ];
                }
            } );

            yield* resolveDecisions( shipment );
        },
        *resolve() {
            const { shipment } = getContext();

            if ( ! receivingIssues( shipment ).every( isIssueDecided ) ) {
                shipment.receiving.showDecisionError = true;
                return;
            }

            yield* resolveDecisions( shipment );
        },
        toggleAddInbound() {
            state.isAddingInbound = ! state.isAddingInbound;
        },
        setInboundQuantity( event ) {
            const { item } = getContext();

            item.quantity = event.target.value;
        },
        setInboundReceived( event ) {
            state.inboundReceived = event.target.checked;
        },
        // Inbound shipment for the items the customer sends in (e.g. for repair), received already if checked.
        *createInbound() {
            const items = {};

            state.inboundItems.forEach( ( item ) => {
                const quantity = Math.min( parseInt( item.quantity, 10 ) || 0, item.max );

                if ( quantity > 0 ) {
                    items[ item.id ] = quantity;
                }
            } );

            if ( ! Object.keys( items ).length ) {
                addNotice( getConfig( NAMESPACE ).i18n.chooseItem );
                return;
            }

            state.busyAction = 'createInbound';

            const response = yield request( 'inbound', 'POST', { items, received: !! state.inboundReceived } );

            state.busyAction = '';

            if ( response ) {
                state.isAddingInbound = false;
                state.inboundReceived = false;
            }
        },
        *createLabel() {
            const { shipment } = getContext();

            yield createLabel( shipment.id );
        },
        // The title of a missing label creates it (an existing label is opened by the link).
        *labelTitleClick() {
            const { shipment } = getContext();

            if ( ! shipment.label.downloadUrl && shipment.label.canCreate ) {
                yield createLabel( shipment.id );
            }
        },
        // The whole document card (except its buttons and links): opens the file, creates a missing document.
        *labelCardClick( event ) {
            const { shipment } = getContext();

            if ( isCardControl( event ) || shipment.label.isConfirmingDelete ) {
                return;
            }

            if ( shipment.label.downloadUrl ) {
                window.open( shipment.label.downloadUrl, '_blank', 'noopener' );
            } else if ( shipment.label.canCreate ) {
                yield createLabel( shipment.id );
            }
        },
        confirmDeleteLabel() {
            const { shipment } = getContext();

            shipment.label.isConfirmingDelete = ! shipment.label.isConfirmingDelete;
        },
        *deleteLabel() {
            const { shipment } = getContext();

            yield request( `shipments/${ shipment.id }/label`, 'DELETE' );
        },
        *createAttachment() {
            const { shipment, attachment } = getContext();

            yield createAttachment( shipment.id, attachment.type );
        },
        // The title of a missing attachment creates it (an existing attachment is opened by the link).
        *attachmentTitleClick() {
            const { shipment, attachment } = getContext();

            if ( ! attachment.downloadUrl && attachment.canCreate ) {
                yield createAttachment( shipment.id, attachment.type );
            }
        },
        *attachmentCardClick( event ) {
            const { shipment, attachment } = getContext();

            if ( isCardControl( event ) || attachment.isConfirmingDelete ) {
                return;
            }

            if ( attachment.downloadUrl ) {
                window.open( attachment.downloadUrl, '_blank', 'noopener' );
            } else if ( attachment.canCreate ) {
                yield createAttachment( shipment.id, attachment.type );
            }
        },
        *uploadAttachment( event ) {
            const { shipment, attachment } = getContext();
            const file = event.target.files && event.target.files[ 0 ];

            event.target.value = '';

            yield uploadAttachment( shipment, attachment, file );
        },
        dragAttachment: withSyncEvent( ( event ) => {
            const { attachment } = getContext();

            if ( ! attachment.canUpload || state.isBusy ) {
                return;
            }

            // Allows dropping (instead of opening the file within the browser).
            event.preventDefault();
            attachment.isDragging = true;
        } ),
        dragAttachmentLeave() {
            const { attachment } = getContext();

            attachment.isDragging = false;
        },
        dropAttachment: withSyncEvent( ( event ) => {
            const { shipment, attachment } = getContext();

            if ( ! attachment.canUpload ) {
                return;
            }

            event.preventDefault();
            attachment.isDragging = false;

            if ( state.isBusy ) {
                return;
            }

            uploadAttachment( shipment, attachment, event.dataTransfer && event.dataTransfer.files[ 0 ] );
        } ),
        confirmDeleteAttachment() {
            const { attachment } = getContext();

            attachment.isConfirmingDelete = ! attachment.isConfirmingDelete;
        },
        *deleteAttachment() {
            const { shipment, attachment } = getContext();

            yield request( `shipments/${ shipment.id }/attachments/${ attachment.type }`, 'DELETE' );
        },
        *save() {
            if ( ! state.isDirty ) {
                return;
            }

            state.busyAction = 'save';
            yield request( 'shipments', 'PUT' );
            state.busyAction = '';
        },
    },
    callbacks: {
        /**
         * Renders the output of a template action of the former meta box (e.g. actions of extensions) into a slot:
         * data-slot (name) and data-slot-scope (app, shipment, item, label or attachment, default: shipment).
         * Extensions bind their scripts to the document (delegated events) or listen to
         * wc_shiptastic_order_shipments_slot_rendered (jQuery, document.body).
         */
        renderSlot() {
            const { ref } = getElement();
            const context = getContext();
            const scope = ref.dataset.slotScope || 'shipment';
            let source = state;

            if ( 'item' === scope || 'attachment' === scope ) {
                source = context[ scope ];
            } else if ( 'shipment' === scope ) {
                source = context.shipment;
            } else if ( 'label' === scope ) {
                source = context.shipment ? context.shipment.label : null;
            }

            const html = ( source && source.slots && source.slots[ ref.dataset.slot ] ) || '';

            if ( ref.stcSlotHtml === html ) {
                return;
            }

            ref.stcSlotHtml = html;
            ref.innerHTML = html;
            ref.hidden = ! html;

            if ( html && window.jQuery ) {
                const $body = window.jQuery( document.body );

                // Help tips and enhanced selects of fields rendered by extensions (like the former meta box).
                $body.trigger( 'init_tooltips' );
                $body.trigger( 'wc-enhanced-select-init' );
                $body.trigger( 'wc_shiptastic_order_shipments_slot_rendered', [ ref, ref.dataset.slot, scope ] );
            }
        },
        init() {
            state.changes = {};
            state.queuedMoves = [];
            state.drafts = [];
            state.activeDraft = '';
            state.busyAction = '';
            state.isSyncing = false;

            initGestures();
            initDragState();

            const jQuery = window.jQuery;

            // Order items changed within the order items meta box: sync the shipments.
            if ( jQuery ) {
                jQuery( document ).ajaxComplete( ( e, xhr, settings ) => {
                    const data = settings && 'string' === typeof settings.data ? new URLSearchParams( settings.data ) : null;

                    if ( data && ORDER_ITEM_ACTIONS.includes( data.get( 'action' ) ) ) {
                        // Units added since (new order items, increased quantities) are added to the shipment
                        // in case there is only one editable shipment.
                        const knownItems = {};

                        ( state.items || [] ).forEach( ( item ) => {
                            knownItems[ item.id ] = item.quantity;
                        } );

                        request( 'shipments/validate', 'POST', { known_items: knownItems } );
                    }
                } );
            }

            // Labels and attachments created within modals (see openModal()): refresh the state.
            if ( jQuery ) {
                jQuery( document.body ).on( 'wc_shiptastic_admin_shipment_modal_after_submit_success', ( e, data, modal ) => {
                    if ( modal && modal.$modalTrigger && modal.$modalTrigger.closest( '#stc-os-modals' ).length ) {
                        request( 'shipments', 'GET' );
                    }
                } );
            }

            const form = document.querySelector( '.stc-os' )?.closest( 'form' );

            if ( form ) {
                form.addEventListener( 'submit', () => {
                    isSubmittingOrder = true;
                } );
            }

            window.addEventListener( 'beforeunload', ( event ) => {
                if ( ( state.isDirty || state.queuedMoves.length || state.drafts.length ) && ! isSubmittingOrder ) {
                    event.preventDefault();
                    event.returnValue = getConfig( NAMESPACE ).i18n.unsavedLeave;
                }
            } );
        },
    },
} );
