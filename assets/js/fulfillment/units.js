/**
 * Unit formatting without dependencies (testable within node).
 */
let ozFormatter = null;

export const createFormatter = ( digits ) => {
    try {
        return new Intl.NumberFormat( document.documentElement.lang || undefined, { maximumFractionDigits: digits } );
    } catch ( error ) {
        return new Intl.NumberFormat( undefined, { maximumFractionDigits: digits } );
    }
};

/**
 * Pounds as pounds and ounces (as used e.g. by USPS): "2 lb 3.5 oz", "12 oz" below one pound.
 *
 * @param {number} pounds
 * @return {string}
 */
export function formatPounds( pounds ) {
    if ( ! ozFormatter ) {
        ozFormatter = createFormatter( 1 );
    }

    let lb = Math.floor( pounds );
    let oz = Math.round( ( pounds - lb ) * 16 * 10 ) / 10;

    if ( oz >= 16 ) {
        lb += 1;
        oz = 0;
    }

    if ( lb < 1 ) {
        return ozFormatter.format( oz ) + ' oz';
    }

    return oz > 0 ? lb + ' lb ' + ozFormatter.format( oz ) + ' oz' : lb + ' lb';
}

