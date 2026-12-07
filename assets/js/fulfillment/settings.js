/**
 * Settings of the app which are not specific to a workflow (see AppSettings): global for the shop, changed by managers
 * within the settings sheet (gear of the overview header), e.g. how items are shown (product images, SKU, weight).
 *
 * - state.appSettings: the saved values (id => value), applied right away (state.itemDisplay).
 * - state.settingsSheet: the sheet's form (a copy of the values), saved via PUT settings.
 */
import { store, getContext, getConfig } from '@wordpress/interactivity';
import * as api from './api.js';
import { confirm } from './dialog.js';

const NAMESPACE = 'shiptastic/fulfillment';
const i18n = () => getConfig( NAMESPACE ).i18n.settings;

const { state, actions } = store( NAMESPACE, {
    state: {
        // How items are shown (pick, pack, shipments), defaults in case a value is missing.
        itemDisplay: {
            get images() {
                return false !== ( state.appSettings || {} ).item_images;
            },
            get largeImages() {
                return state.itemDisplay.images && 'large' === ( state.appSettings || {} ).item_image_size;
            },
            get sku() {
                return false !== ( state.appSettings || {} ).item_sku;
            },
            get weight() {
                return false !== ( state.appSettings || {} ).item_weight;
            },
        },
        settingsForm: {
            get isChecked() {
                const { setting } = getContext();
                return !! state.settingsSheet.form[ setting ];
            },
            get isSelected() {
                const { setting, choice } = getContext();
                return String( state.settingsSheet.form[ setting ] ) === String( choice );
            },
            // Fields depending on a toggle (e.g. the image size) are shown while it is enabled.
            get isHidden() {
                const { depends } = getContext();
                return !! depends && ! state.settingsSheet.form[ depends ];
            },
            get canSave() {
                return state.settingsSheet.dirty && ! state.settingsSheet.saving;
            },
        },
    },
    actions: {
        settings: {
            open() {
                state.settingsSheet = { open: true, saving: false, dirty: false, error: '', form: { ...state.appSettings } };

                const body = document.querySelector( '.stc-settings-sheet .stc-sheet-body' );

                if ( body ) {
                    body.scrollTop = 0;
                }
            },
            *close() {
                if ( state.settingsSheet.dirty && ! ( yield confirm( { message: i18n().discardChanges, destructive: true } ) ) ) {
                    return;
                }

                state.settingsSheet.open = false;
                state.settingsSheet.dirty = false;
            },
            setToggle( event ) {
                const { setting } = getContext();
                actions.settings.setValue( setting, !! event.target.checked );
            },
            setChoice( event ) {
                const { setting } = getContext();

                if ( event.target.checked ) {
                    actions.settings.setValue( setting, event.target.value );
                }
            },
            setValue( setting, value ) {
                state.settingsSheet.form = { ...state.settingsSheet.form, [ setting ]: value };
                state.settingsSheet.dirty = true;
                state.settingsSheet.error = '';
            },
            *save() {
                if ( ! state.settingsForm.canSave ) {
                    return;
                }

                state.settingsSheet.saving = true;
                state.settingsSheet.error = '';

                try {
                    const response = yield api.request( 'settings', { method: 'PUT', body: { settings: state.settingsSheet.form } } );

                    state.appSettings = response.settings;
                    state.settingsSheet.dirty = false;
                    state.settingsSheet.open = false;

                    actions.notify( i18n().saved, 'info', 3000 );
                } catch ( error ) {
                    state.settingsSheet.error = error && error.message ? error.message : getConfig( NAMESPACE ).i18n.error;
                } finally {
                    state.settingsSheet.saving = false;
                }
            },
        },
    },
} );
