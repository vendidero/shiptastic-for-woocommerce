/**
 * Step settings of the workflow editor (no dependencies, unit tested in tests/js/step-settings.test.mjs).
 */

/**
 * Whether a setting is shown for a step: all settings it depends on (show_if: setting key => value or list of values)
 * have one of the values. Checkboxes compare as booleans.
 *
 * @param {Object} step
 * @param {Object} setting
 * @param {Array}  settings Settings of the step's action.
 * @return {boolean} Whether the setting is shown.
 */
export function isSettingShown( step, setting, settings ) {
    const conditions = setting.show_if || {};

    return Object.keys( conditions ).every( ( key ) => {
        const dependency = ( settings || [] ).find( ( item ) => item.key === key );
        const current = step.settings && undefined !== step.settings[ key ] ? step.settings[ key ] : ( dependency ? dependency.default : undefined );
        const expected = Array.isArray( conditions[ key ] ) ? conditions[ key ] : [ conditions[ key ] ];

        if ( dependency && 'checkbox' === dependency.type ) {
            const checked = true === current || 'yes' === current || '1' === current || 1 === current;

            return expected.some( ( value ) => checked === ( true === value || 'yes' === value || '1' === value || 1 === value ) );
        }

        return expected.some( ( value ) => String( value ) === String( current ) );
    } );
}
