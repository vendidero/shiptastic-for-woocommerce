/**
 * Plural forms of the app's texts: texts depending on a number are passed as [ singular, plural ] (translated for 1
 * and for several items, see App::get_config()), other texts as strings.
 */

/**
 * @param {string|string[]} text   A text or its plural forms.
 * @param {Array}           values The values of the text: the first number decides the form.
 * @return {string} The text in the form fitting the number.
 */
export function plural( text, values = [] ) {
    if ( ! Array.isArray( text ) ) {
        return text;
    }

    const count = values.find( ( value ) => 'number' === typeof value || ( 'string' === typeof value && '' !== value && ! isNaN( value ) ) );

    return ( 1 === Number( count ) ? text[ 0 ] : text[ 1 ] ) || text[ 0 ] || '';
}
