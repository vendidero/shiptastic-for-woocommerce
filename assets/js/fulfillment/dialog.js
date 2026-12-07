/**
 * In-app confirmation dialogs (instead of window.confirm()): an action sheet on phones, a centered dialog on larger
 * screens. Styled by the app (incl. dark mode), focus stays within the dialog, Escape and the backdrop cancel.
 *
 *     if ( yield confirm( { message, confirmLabel, destructive: true } ) ) { ... }
 */
import { getConfig } from '@wordpress/interactivity';

const NAMESPACE = 'shiptastic/fulfillment';

const i18n = () => ( getConfig( NAMESPACE ).i18n || {} ).dialog || {};

let open = null;

/**
 * @param {Object}  args
 * @param {string}  args.message
 * @param {string}  [args.confirmLabel]
 * @param {string}  [args.cancelLabel]
 * @param {boolean} [args.destructive] Whether confirming discards or deletes something (shown in red).
 *
 * @return {Promise<boolean>} Whether the user confirmed.
 */
export function confirm( { message, confirmLabel, cancelLabel, destructive = false } ) {
    return openDialog( {
        message,
        buttons: [ { value: true, label: confirmLabel || i18n().discard || 'OK', destructive, className: 'stc-dialog-confirm' } ],
        cancelLabel: cancelLabel || i18n().keepEditing || i18n().cancel || 'Cancel',
        cancelValue: false,
    } );
}

/**
 * A menu of actions (e.g. the more actions of the current order): an action sheet on phones, a list of buttons within
 * a dialog on larger screens.
 *
 *     const choice = yield actionSheet( { title, actions: [ { key: 'release', label } ] } );
 *
 * @param {Object}   args
 * @param {string}   [args.title]
 * @param {Object[]} args.actions     key, label, destructive (optional)
 * @param {string}   [args.cancelLabel]
 *
 * @return {Promise<string|null>} The key of the chosen action, null if cancelled.
 */
export function actionSheet( { title = '', actions, cancelLabel } ) {
    return openDialog( {
        message: title,
        buttons: actions.map( ( action ) => ( { value: action.key, label: action.label, destructive: !! action.destructive, className: 'stc-dialog-action' } ) ),
        cancelLabel: cancelLabel || i18n().cancel || 'Cancel',
        cancelValue: null,
        menu: true,
    } );
}

/**
 * @param {Object}   args
 * @param {string}   args.message     Shown above the buttons (optional for menus).
 * @param {Object[]} args.buttons     value, label, destructive, className
 * @param {string}   args.cancelLabel
 * @param {*}        args.cancelValue Resolved on cancel (cancel button, backdrop, Escape).
 * @param {boolean}  [args.menu]
 *
 * @return {Promise<*>} The value of the chosen button.
 */
function openDialog( { message, buttons, cancelLabel, cancelValue, menu = false } ) {
    // One dialog at a time (e.g. Escape pressed twice): the open one answers.
    if ( open ) {
        return open.promise;
    }

    const root = document.querySelector( '.stc-app' ) || document.body;
    const previousFocus = document.activeElement;
    const dialog = document.createElement( 'div' );
    const id = `stc-dialog-${ Date.now() }`;

    dialog.className = 'stc-dialog' + ( menu ? ' is-menu' : '' );
    dialog.innerHTML = `
        <div class="stc-dialog-backdrop"></div>
        <div class="stc-dialog-panel" role="${ menu ? 'dialog' : 'alertdialog' }" aria-modal="true">
            <div class="stc-dialog-group"></div>
            <button type="button" class="stc-dialog-button stc-dialog-cancel"></button>
        </div>`;

    const panel = dialog.querySelector( '.stc-dialog-panel' );
    const group = dialog.querySelector( '.stc-dialog-group' );
    const cancelButton = dialog.querySelector( '.stc-dialog-cancel' );

    if ( message ) {
        const text = document.createElement( 'p' );

        text.className = 'stc-dialog-message';
        text.id = id;
        text.textContent = message;
        group.appendChild( text );
        panel.setAttribute( menu ? 'aria-labelledby' : 'aria-describedby', id );
    }

    let resolve;
    const promise = new Promise( ( done ) => {
        resolve = done;
    } );

    const close = ( result ) => {
        if ( ! open ) {
            return;
        }

        open = null;
        dialog.classList.add( 'is-closing' );

        const remove = () => dialog.remove();

        // Exit animation (if any), removed in any case.
        dialog.addEventListener( 'animationend', remove, { once: true } );
        setTimeout( remove, 250 );

        if ( previousFocus && previousFocus.focus && document.contains( previousFocus ) ) {
            previousFocus.focus( { preventScroll: true } );
        }

        resolve( result );
    };

    const focusable = buttons.map( ( config ) => {
        const button = document.createElement( 'button' );

        button.type = 'button';
        button.className = `stc-dialog-button ${ config.className || '' }`;
        button.textContent = config.label;
        button.classList.toggle( 'is-destructive', !! config.destructive );
        button.addEventListener( 'click', () => close( config.value ) );
        group.appendChild( button );

        return button;
    } );

    focusable.push( cancelButton );
    cancelButton.textContent = cancelLabel;
    cancelButton.addEventListener( 'click', () => close( cancelValue ) );
    dialog.querySelector( '.stc-dialog-backdrop' ).addEventListener( 'click', () => close( cancelValue ) );

    dialog.addEventListener( 'keydown', ( event ) => {
        if ( 'Escape' === event.key ) {
            // The app closes its sheets on Escape (document listener): not while the dialog asks.
            event.preventDefault();
            event.stopPropagation();
            close( cancelValue );
        } else if ( 'Tab' === event.key ) {
            // Focus stays within the dialog.
            const index = focusable.indexOf( document.activeElement );
            const next = focusable[ ( index + ( event.shiftKey ? -1 : 1 ) + focusable.length ) % focusable.length ];

            event.preventDefault();
            next.focus();
        }
    } );

    root.appendChild( dialog );
    open = { promise, close };

    // The safe choice is focused (e.g. Enter keeps the changes).
    cancelButton.focus( { preventScroll: true } );

    return promise;
}

/**
 * @return {boolean} Whether a dialog is open.
 */
export function isOpen() {
    return !! open;
}
