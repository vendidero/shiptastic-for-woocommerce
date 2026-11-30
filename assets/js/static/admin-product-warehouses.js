window.shiptastic = window.shiptastic || {};
window.shiptastic.admin = window.shiptastic.admin || {};

( function( $, shipments ) {
    /**
     * Product edit screen (inventory tab): the warehouses the product lives in. Only warehouses the product lives in
     * are shown, others may be added. Rows hidden (removed) are not saved.
     */
    shipments.admin.productWarehouses = {
        init: function() {
            var self = shipments.admin.productWarehouses;

            $( document )
                .on( 'click', '.wc-stc-product-warehouse-add', self.onAdd )
                .on( 'click', '.wc-stc-product-warehouse-remove', self.onRemove );

            $( '.wc-stc-product-warehouses' ).each( function() {
                self.refresh( $( this ) );
            } );
        },

        getRows: function( $wrapper ) {
            return $wrapper.find( '.wc-stc-product-warehouse' );
        },

        /**
         * Only warehouses which are not shown yet may be added: hide the add row in case all warehouses are shown.
         * The last warehouse cannot be removed (a product lives in one warehouse at least).
         */
        refresh: function( $wrapper ) {
            var self    = shipments.admin.productWarehouses,
                $select = $wrapper.find( '.wc-stc-product-warehouse-add-select' ),
                $shown  = self.getRows( $wrapper ).filter( function() {
                    return ! $( this ).prop( 'hidden' );
                } ),
                $first  = null;

            $select.find( 'option' ).each( function() {
                var $option = $( this ),
                    shown   = $shown.filter( '[data-warehouse="' + $option.val() + '"]' ).length > 0;

                $option.prop( 'disabled', shown ).prop( 'hidden', shown );

                if ( ! shown && null === $first ) {
                    $first = $option;
                }
            } );

            if ( $first && ( ! $select.val() || $select.find( 'option:selected' ).prop( 'disabled' ) ) ) {
                $select.val( $first.val() );
            }

            $wrapper.find( '.wc-stc-product-warehouse-add-row' ).prop( 'hidden', null === $first );
            $shown.find( '.wc-stc-product-warehouse-remove' ).prop( 'disabled', $shown.length <= 1 );
        },

        onAdd: function( e ) {
            var self     = shipments.admin.productWarehouses,
                $wrapper = $( this ).closest( '.wc-stc-product-warehouses' ),
                name     = $wrapper.find( '.wc-stc-product-warehouse-add-select' ).val(),
                $row     = self.getRows( $wrapper ).filter( function() {
                    return $( this ).attr( 'data-warehouse' ) === name;
                } );

            e.preventDefault();

            if ( ! name || 0 === $row.length ) {
                return;
            }

            $row.prop( 'hidden', false );
            $row.find( '.wc-stc-product-warehouse-in' ).val( '1' );

            self.refresh( $wrapper );
            $row.find( 'input:visible' ).first().trigger( 'focus' );
            $row.find( 'input' ).first().trigger( 'change' );
        },

        onRemove: function( e ) {
            var self     = shipments.admin.productWarehouses,
                $wrapper = $( this ).closest( '.wc-stc-product-warehouses' ),
                $row     = $( this ).closest( '.wc-stc-product-warehouse' );

            e.preventDefault();

            $row.find( '.wc-stc-product-warehouse-in' ).val( '' ).trigger( 'change' );
            $row.prop( 'hidden', true );

            self.refresh( $wrapper );
        }
    };

    $( document ).ready( function() {
        shipments.admin.productWarehouses.init();
    } );

} )( jQuery, window.shiptastic );
