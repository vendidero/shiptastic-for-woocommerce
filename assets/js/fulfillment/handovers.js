/**
 * Handovers within the fulfillment app (overview): the open handovers (parcels handed over to a shipping provider at an
 * address on a day) and the ones closed today. Staff books pickups and closes handovers (incl. the manifest) here.
 * Needs the connection - the actions are disabled while offline.
 */
import { store, getContext, getConfig } from '@wordpress/interactivity';
import * as api from './api.js';
import { plural } from './plural.js';

const NAMESPACE = 'shiptastic/fulfillment';
const i18n = () => getConfig( NAMESPACE ).i18n.handovers;
const format = ( text, ...values ) => {
    let index = 0;
    return plural( text, values ).replace( /%(\d+\$)?[sd]/g, ( match, position ) => String( position ? values[ parseInt( position, 10 ) - 1 ] : values[ index++ ] ) );
};

/**
 * Replaces a handover within the list (e.g. after booking a pickup).
 *
 * @param {Object} handover
 */
function replace( handover ) {
    state.handovers.items = state.handovers.items.map( ( item ) => ( item.id === handover.id ? handover : item ) );
}

const { state, actions } = store( NAMESPACE, {
    state: {
        get showHandovers() {
            return state.handovers.enabled && ( state.handovers.loading || state.handovers.items.length > 0 );
        },
        get showHandoversEmpty() {
            return ! state.handovers.loading && 0 === state.handovers.items.length;
        },
        get showHandoversSkeleton() {
            return state.handovers.loading && 0 === state.handovers.items.length;
        },
        get handoverShipmentsText() {
            return format( i18n().shipments, getContext().handover.shipment_count );
        },
        /**
         * Only exceptional states are badged: closed or open although the day has passed.
         *
         * @return {boolean}
         */
        get showHandoverStatus() {
            const handover = getContext().handover;

            return 'closed' === handover.status || handover.is_past;
        },
        get handoverStatusClass() {
            const handover = getContext().handover;

            return 'stc-badge ' + ( 'closed' === handover.status ? 'is-success' : 'is-warning' );
        },
        get handoverStatusText() {
            const handover = getContext().handover;

            return handover.is_past ? i18n().notClosed : handover.status_title;
        },
        get isConfirmingCancel() {
            return getContext().handover.id === state.handovers.confirm;
        },
        get cancelConfirmText() {
            const shared = getContext().handover.pickup ? parseInt( getContext().handover.pickup.shared, 10 ) || 0 : 0;

            if ( shared > 1 ) {
                return format( i18n().sharedMany, shared );
            }

            return 1 === shared ? i18n().sharedOne : i18n().confirm;
        },
        get canHandoverActions() {
            return state.online && ! state.handovers.sheet.saving;
        },
        /**
         * The handover the sheet is open for.
         *
         * @return {Object}
         */
        get handoverSheetItem() {
            const sheet = state.handovers.sheet;

            return state.handovers.items.find( ( item ) => item.id === sheet.id ) || { title: '', booking: { dates: [], locations: [] }, manifest: {} };
        },
        get isHandoverSheetOpen() {
            return state.handovers.sheet.open;
        },
        get isHandoverPickupSheet() {
            return 'pickup' === state.handovers.sheet.mode;
        },
        get isHandoverCloseSheet() {
            return 'close' === state.handovers.sheet.mode;
        },
        get hasHandoverLocations() {
            return state.handoverSheetItem.booking.locations && state.handoverSheetItem.booking.locations.length > 0;
        },
        get isHandoverDateSelected() {
            return getContext().pickup_date.value === state.handovers.sheet.form.date;
        },
        get isHandoverLocationSelected() {
            return getContext().pickup_location.value === state.handovers.sheet.form.location;
        },
        get canSubmitHandoverSheet() {
            const sheet = state.handovers.sheet;

            if ( ! state.online || sheet.saving ) {
                return false;
            }

            return 'pickup' !== sheet.mode || '' !== sheet.form.date;
        },
    },
    actions: {
        handovers: {
            *load() {
                if ( ! state.handovers.enabled || ! state.online ) {
                    state.handovers.loading = false;
                    return;
                }

                state.handovers.loading = true;

                try {
                    state.handovers.items = yield api.request( 'handovers' );
                } catch ( error ) {
                    // Not critical for the overview.
                } finally {
                    state.handovers.loading = false;
                }
            },
            openPickup() {
                const handover = getContext().handover;
                const booking = handover.booking || {};

                state.handovers.notice = '';
                state.handovers.sheet = {
                    open: true,
                    mode: 'pickup',
                    id: handover.id,
                    saving: false,
                    error: '',
                    form: {
                        date: booking.date || '',
                        ready_time: booking.ready_time || '',
                        close_time: booking.close_time || '',
                        location: booking.location || '',
                        instructions: booking.instructions || '',
                        manifest: false,
                    },
                };
            },
            openClose() {
                const handover = getContext().handover;

                state.handovers.notice = '';
                state.handovers.sheet = {
                    open: true,
                    mode: 'close',
                    id: handover.id,
                    saving: false,
                    error: '',
                    form: { date: '', ready_time: '', close_time: '', location: '', instructions: '', manifest: !! ( handover.manifest && handover.manifest.default ) },
                };
            },
            closeSheet() {
                if ( state.handovers.sheet.saving ) {
                    return;
                }

                state.handovers.sheet.open = false;
            },
            setField( event ) {
                const field = event.target.dataset.field;

                if ( field ) {
                    state.handovers.sheet.form[ field ] = 'checkbox' === event.target.type ? event.target.checked : event.target.value;
                }
            },
            *submit() {
                const sheet = state.handovers.sheet;

                if ( ! state.canSubmitHandoverSheet ) {
                    return;
                }

                sheet.saving = true;
                sheet.error = '';

                try {
                    let handover;

                    if ( 'pickup' === sheet.mode ) {
                        const { date, ready_time, close_time, location, instructions } = sheet.form;

                        handover = yield api.request( 'handovers/' + sheet.id + '/pickup', { method: 'POST', body: { date, ready_time, close_time, location, instructions } } );
                        state.handovers.notice = i18n().booked;
                        state.handovers.error = false;
                    } else {
                        handover = yield api.request( 'handovers/' + sheet.id + '/close', { method: 'POST', body: { manifest: !! sheet.form.manifest } } );
                        state.handovers.notice = i18n().closed;
                        state.handovers.error = false;
                    }

                    replace( handover );
                    sheet.saving = false;
                    sheet.open = false;
                } catch ( error ) {
                    sheet.error = error.message;
                    sheet.saving = false;
                }
            },
            // Asks to confirm first (naming the handovers sharing the pickup), see confirmCancelPickup.
            cancelPickup() {
                if ( ! state.canHandoverActions ) {
                    return;
                }

                state.handovers.notice = '';
                state.handovers.confirm = getContext().handover.id;
            },
            keepPickup() {
                state.handovers.confirm = 0;
            },
            *confirmCancelPickup() {
                const handover = getContext().handover;

                if ( ! state.canHandoverActions || handover.id !== state.handovers.confirm ) {
                    return;
                }

                state.handovers.sheet.saving = true;
                state.handovers.notice = '';
                state.handovers.error = false;

                try {
                    yield api.request( 'handovers/' + handover.id + '/pickup', { method: 'DELETE' } );
                    // Pickups sharing the confirmation (e.g. UPS) are cancelled as well: reload all handovers.
                    yield actions.handovers.load();
                    state.handovers.notice = i18n().cancelled;
                } catch ( error ) {
                    state.handovers.notice = error.message;
                    state.handovers.error = true;
                } finally {
                    state.handovers.confirm = 0;
                    state.handovers.sheet.saving = false;
                }
            },
        },
    },
} );
