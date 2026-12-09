<?php
/**
 * A product's options in the owner's order (Products → Attributes), not A to Z.
 *
 * WooCommerce reads a product's option values back with get_the_terms(), which sorts them by name, so
 * "1 ק"ג" came before "250 גרם" on the product page, the options popup and the Store API whatever order
 * the owner gave. Shared attributes keep the owner's order in the term meta "order" (written by the
 * dashboard's attribute save, with the attribute's order_by set to menu_order): sort by it.
 */

defined( 'ABSPATH' ) || exit;

class Qwoo_Attribute_Order {

    public static function init() {
        add_filter( 'get_the_terms', [ __CLASS__, 'sort' ], 10, 3 );
    }

    public static function sort( $terms, $post_id, $taxonomy ) {
        if ( ! is_array( $terms ) || count( $terms ) < 2 || strpos( (string) $taxonomy, 'pa_' ) !== 0 ) {
            return $terms;
        }
        if ( ! function_exists( 'wc_attribute_orderby' ) || wc_attribute_orderby( $taxonomy ) !== 'menu_order' ) {
            return $terms;
        }
        $order = static function ( $t ) {
            $o = get_term_meta( $t->term_id, 'order', true );
            return $o === '' ? PHP_INT_MAX : (int) $o;
        };
        $terms = array_values( $terms );
        usort( $terms, static fn( $a, $b ) => ( $order( $a ) <=> $order( $b ) ) ?: strcmp( $a->name, $b->name ) );
        return $terms;
    }
}
