/**
 * Swipe down to close sheets (phones, like native sheets): dragging the header (grabber) or - scrolled to the top - the
 * content of a sheet down moves it along, released far or fast enough it closes via its close button
 * (`[data-stc-sheet-close]`, the same as tapping it). Sheets with unsaved changes (`.is-dirty`) snap back and ask first.
 *
 * Touch events (not pointer events): the gesture may start within scrollable content, the browser must not scroll it.
 */
const PHONE = '(max-width: 781px)';
// Items being dragged, swiped or edited keep their own gestures.
const EXCLUDED = '[data-stc-draggable], [data-stc-swipe], [data-stc-drag-handle], input, select, textarea, [contenteditable], .stc-stepper';
const START_DISTANCE = 8;
const CLOSE_DISTANCE = 120;
const CLOSE_VELOCITY = 0.6;

let drag = null;

const reducedMotion = () => window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;

function setOffset( current, offset, animate ) {
    const { panel, backdrop } = current;
    const height = panel.offsetHeight || 1;

    panel.style.transition = animate ? 'transform .25s cubic-bezier(.2, .8, .2, 1)' : 'none';
    panel.style.transform = offset > 0 ? `translateY(${ offset }px)` : '';

    if ( backdrop ) {
        backdrop.style.transition = animate ? 'opacity .25s ease' : 'none';
        backdrop.style.opacity = offset > 0 ? String( Math.max( 0, 1 - ( offset / height ) ) ) : '';
    }
}

function reset( current ) {
    current.panel.style.transition = '';
    current.panel.style.transform = '';

    if ( current.backdrop ) {
        current.backdrop.style.transition = '';
        current.backdrop.style.opacity = '';
    }

    current.sheet.classList.remove( 'is-dragging' );
}

function close( current ) {
    const button = current.sheet.querySelector( '[data-stc-sheet-close]' );

    // Unsaved changes: the sheet stays (snaps back) while the user is asked.
    if ( ! button || current.sheet.classList.contains( 'is-dirty' ) ) {
        setOffset( current, 0, true );
        setTimeout( () => reset( current ), 260 );

        if ( button ) {
            button.click();
        }

        return;
    }

    const finish = () => {
        button.click();
        // Hidden by now (closed) - otherwise (e.g. a close prevented by an extension) it is shown again.
        requestAnimationFrame( () => reset( current ) );
    };

    if ( reducedMotion() ) {
        finish();
        return;
    }

    setOffset( current, current.panel.offsetHeight, true );
    setTimeout( finish, 230 );
}

function onTouchStart( event ) {
    if ( drag || 1 !== event.touches.length || ! window.matchMedia( PHONE ).matches ) {
        return;
    }

    const target = event.target;
    const panel = target.closest && target.closest( '.stc-sheet-panel' );

    if ( ! panel || target.closest( EXCLUDED ) ) {
        return;
    }

    const sheet = panel.closest( '.stc-sheet' );
    const inHeader = !! target.closest( '.stc-sheet-header' );
    const body = target.closest( '.stc-sheet-body' );

    // Content: only while scrolled to the top (otherwise the content scrolls up first, as in native sheets).
    if ( ! sheet || ( ! inHeader && ( ! body || body.scrollTop > 0 ) ) ) {
        return;
    }

    const touch = event.touches[ 0 ];

    drag = {
        sheet,
        panel,
        backdrop: sheet.querySelector( '.stc-sheet-backdrop' ),
        startX: touch.clientX,
        startY: touch.clientY,
        lastY: touch.clientY,
        lastTime: event.timeStamp,
        velocity: 0,
        active: false,
    };
}

function onTouchMove( event ) {
    if ( ! drag ) {
        return;
    }

    const touch = event.touches[ 0 ];
    const dx = touch.clientX - drag.startX;
    const dy = touch.clientY - drag.startY;

    if ( ! drag.active ) {
        if ( Math.abs( dx ) < START_DISTANCE && Math.abs( dy ) < START_DISTANCE ) {
            return;
        }

        // Horizontal or upwards: not a dismiss gesture (e.g. scrolling the content).
        if ( dy <= 0 || Math.abs( dx ) > dy ) {
            drag = null;
            return;
        }

        drag.active = true;
        drag.startY = touch.clientY;
        drag.sheet.classList.add( 'is-dragging' );
    }

    event.preventDefault();

    const offset = Math.max( 0, touch.clientY - drag.startY );
    const elapsed = event.timeStamp - drag.lastTime;

    if ( elapsed > 0 ) {
        drag.velocity = ( touch.clientY - drag.lastY ) / elapsed;
    }

    drag.lastY = touch.clientY;
    drag.lastTime = event.timeStamp;
    setOffset( drag, offset, false );
}

function onTouchEnd() {
    if ( ! drag ) {
        return;
    }

    const current = drag;
    drag = null;

    if ( ! current.active ) {
        return;
    }

    const offset = current.lastY - current.startY;

    if ( offset > Math.min( CLOSE_DISTANCE, current.panel.offsetHeight / 3 ) || current.velocity > CLOSE_VELOCITY ) {
        close( current );
    } else {
        setOffset( current, 0, true );
        setTimeout( () => reset( current ), 260 );
    }
}

let initialized = false;

export function init() {
    if ( initialized ) {
        return;
    }

    initialized = true;

    document.addEventListener( 'touchstart', onTouchStart, { passive: true } );
    // Not passive: dragging the sheet must not scroll its content (or the page).
    document.addEventListener( 'touchmove', onTouchMove, { passive: false } );
    document.addEventListener( 'touchend', onTouchEnd );
    document.addEventListener( 'touchcancel', onTouchEnd );
}
