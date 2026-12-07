/**
 * "More actions" menu of table row actions (see Admin\TableActions::render()): rarely used actions within a menu,
 * keyboard accessible (arrow keys, Escape, Tab). The menu is positioned fixed to stay visible within tables hiding
 * their overflow. Clicking an item runs the action's own handlers (e.g. modals) before closing the menu.
 */
( function() {
    const MENU = '.wc-stc-action-menu';
    const ITEMS = '.wc-stc-action-menu-items';

    const getItems = ( menu ) => Array.from( menu.querySelectorAll( `${ ITEMS } [role="menuitem"]` ) ).filter( ( item ) => item.offsetParent );

    const close = ( focusToggle = false ) => {
        document.querySelectorAll( `${ MENU }.is-open` ).forEach( ( menu ) => {
            const toggle = menu.querySelector( '.wc-stc-action-menu-toggle' );
            const items = menu.querySelector( ITEMS );

            menu.classList.remove( 'is-open' );
            items.style.top = '';
            items.style.left = '';
            toggle.setAttribute( 'aria-expanded', 'false' );

            if ( focusToggle ) {
                toggle.focus();
            }
        } );

        window.removeEventListener( 'resize', onViewportChange );
        window.removeEventListener( 'scroll', onViewportChange, true );
    };

    // Fixed menus do not move with the page: closed instead.
    const onViewportChange = () => close();

    const position = ( toggle, items ) => {
        const rect = toggle.getBoundingClientRect();
        const width = items.offsetWidth;
        const height = items.offsetHeight;
        let top = rect.bottom + 4;

        // Opens upwards in case there is not enough space below the toggle.
        if ( top + height > window.innerHeight - 8 && rect.top - height - 4 > 8 ) {
            top = rect.top - height - 4;
        }

        items.style.top = `${ top }px`;
        items.style.left = `${ Math.max( 8, Math.min( rect.right - width, window.innerWidth - width - 8 ) ) }px`;
    };

    const open = ( menu ) => {
        const toggle = menu.querySelector( '.wc-stc-action-menu-toggle' );

        menu.classList.add( 'is-open' );
        toggle.setAttribute( 'aria-expanded', 'true' );
        position( toggle, menu.querySelector( ITEMS ) );

        const first = getItems( menu )[ 0 ];

        if ( first ) {
            first.focus();
        }

        window.addEventListener( 'resize', onViewportChange );
        window.addEventListener( 'scroll', onViewportChange, true );
    };

    document.addEventListener( 'click', ( event ) => {
        const toggle = event.target.closest( '.wc-stc-action-menu-toggle' );

        if ( toggle ) {
            const menu = toggle.closest( MENU );
            const isOpen = menu.classList.contains( 'is-open' );

            event.preventDefault();
            close();

            if ( ! isOpen ) {
                open( menu );
            }

            return;
        }

        if ( event.target.closest( `${ ITEMS } [role="menuitem"]` ) ) {
            // The action's own handlers (bound to the item or delegated) run first.
            window.setTimeout( () => close(), 0 );
        } else if ( ! event.target.closest( `${ MENU }.is-open` ) ) {
            close();
        }
    } );

    document.addEventListener( 'keydown', ( event ) => {
        const menu = event.target.closest && event.target.closest( `${ MENU }.is-open` );

        if ( ! menu ) {
            return;
        }

        const items = getItems( menu );
        let index = items.indexOf( document.activeElement );

        if ( 'Escape' === event.key ) {
            event.preventDefault();
            close( true );
        } else if ( 'ArrowDown' === event.key || 'ArrowUp' === event.key ) {
            event.preventDefault();
            index = 'ArrowDown' === event.key ? index + 1 : index - 1;

            if ( index >= items.length ) {
                index = 0;
            } else if ( index < 0 ) {
                index = items.length - 1;
            }

            if ( items[ index ] ) {
                items[ index ].focus();
            }
        } else if ( 'Tab' === event.key ) {
            close();
        }
    } );
}() );
