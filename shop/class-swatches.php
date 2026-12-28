<?php
/**
 * Colour swatches (2026-12-12, plans/swatches-cashback.md): an attribute value (a product option's term) may have a
 * colour, a second colour (a split circle, "green with a walnut handle") or a small picture. There is no "attribute
 * type" to set: a value with a colour shows as a swatch on the storefront, a value without stays a button.
 *
 *   term meta qwoo_swatch = { c: '#rrggbb', c2?: '#rrggbb', img?: attachment id }
 *
 * The Store API answers carry it as `swatch: { color, color2, image }` on every attribute term (products, one product,
 * the attribute's terms list used by Filters). Saved through the dashboard's attribute save (trait-platform-attributes),
 * the AI's save_attribute, and the store copy file (attributes part).
 */
defined( 'ABSPATH' ) || exit;

class Qwoo_Swatches {

    const META = 'qwoo_swatch';

    public static function init() {
        add_filter( 'rest_request_after_callbacks', [ __CLASS__, 'rest' ], 25, 3 );
    }

    private static function hex( $v ) {
        $v = strtolower( trim( (string) $v ) );
        if ( preg_match( '/^#?([0-9a-f]{3})$/', $v, $m ) ) {
            $v = '#' . $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2];
        }
        return preg_match( '/^#?[0-9a-f]{6}$/', $v ) ? '#' . ltrim( $v, '#' ) : '';
    }

    /** { c, c2, img } cleaned; [] = no swatch. Accepts the dashboard / AI names too (color, color2, image). */
    public static function clean( $in ): array {
        if ( ! is_array( $in ) ) return [];
        $c   = self::hex( $in['c'] ?? $in['color'] ?? '' );
        $c2  = self::hex( $in['c2'] ?? $in['color2'] ?? '' );
        $img = absint( $in['img'] ?? $in['image'] ?? 0 );
        if ( $img && ! wp_attachment_is_image( $img ) ) $img = 0;
        $out = [];
        if ( $c !== '' ) $out['c'] = $c;
        if ( $c !== '' && $c2 !== '' && $c2 !== $c ) $out['c2'] = $c2;
        if ( $img ) $out['img'] = $img;
        return $out;
    }

    public static function get( int $term_id ): array {
        $v = get_term_meta( $term_id, self::META, true );
        return is_array( $v ) ? self::clean( $v ) : [];
    }

    /** Saves a value's swatch; null = leave it, [] or an empty colour = remove it. */
    public static function save( int $term_id, $in ) {
        if ( $in === null ) return;
        $v = self::clean( $in );
        if ( $v ) update_term_meta( $term_id, self::META, $v );
        else delete_term_meta( $term_id, self::META );
    }

    /** The dashboard's / AI's shape: { color, color2, image, image_url } or null. */
    public static function for_dashboard( int $term_id ) {
        $v = self::get( $term_id );
        if ( ! $v ) return null;
        return [
            'color'     => $v['c'] ?? '',
            'color2'    => $v['c2'] ?? '',
            'image'     => (int) ( $v['img'] ?? 0 ),
            'image_url' => ! empty( $v['img'] ) ? (string) wp_get_attachment_image_url( $v['img'], 'thumbnail' ) : '',
        ];
    }

    /** The storefront's shape: { color, color2, image } (image = a small picture address) or null. */
    private static function for_shop( int $term_id ) {
        $v = self::get( $term_id );
        if ( ! $v ) return null;
        $out = [ 'color' => $v['c'] ?? '' ];
        if ( ! empty( $v['c2'] ) ) $out['color2'] = $v['c2'];
        if ( ! empty( $v['img'] ) ) $out['image'] = (string) wp_get_attachment_image_url( $v['img'], 'thumbnail' );
        return $out;
    }

    /* ---------------- Store API ---------------- */

    public static function rest( $response, $handler, $request ) {
        if ( ! ( $response instanceof WP_REST_Response ) || ! ( $request instanceof WP_REST_Request ) ) return $response;
        $route = (string) $request->get_route();
        if ( preg_match( '#^/wc/store(/v\d+)?/products/attributes/\d+/terms$#', $route ) ) {
            $data = $response->get_data();
            if ( ! is_array( $data ) ) return $response;
            self::prime( array_map( static fn( $t ) => is_array( $t ) ? ( $t['id'] ?? 0 ) : ( $t->id ?? 0 ), $data ) );
            foreach ( $data as $i => $t ) {
                if ( is_array( $t ) && isset( $t['id'] ) ) $data[ $i ]['swatch'] = self::for_shop( (int) $t['id'] );
                elseif ( is_object( $t ) && isset( $t->id ) ) $t->swatch = self::for_shop( (int) $t->id );
            }
            $response->set_data( $data );
            return $response;
        }
        if ( ! preg_match( '#^/wc/store(/v\d+)?/products(/\d+|/[^/]+)?$#', $route ) || str_contains( $route, '/attributes' ) || str_contains( $route, '/categories' ) || str_contains( $route, '/tags' ) || str_contains( $route, '/reviews' ) || str_contains( $route, '/collection-data' ) ) {
            return $response;
        }
        $data = $response->get_data();
        if ( ! is_array( $data ) ) return $response;
        // The Store API's nested items may be arrays or objects (stdClass): read and write both.
        $get  = static fn( $x, $k ) => is_array( $x ) ? ( $x[ $k ] ?? null ) : ( is_object( $x ) ? ( $x->$k ?? null ) : null );
        $one  = $get( $data, 'id' ) !== null;
        $list = $one ? [ $data ] : $data;
        $ids  = [];
        foreach ( $list as $p ) {
            foreach ( (array) ( $get( $p, 'attributes' ) ?? [] ) as $a ) {
                foreach ( (array) ( $get( $a, 'terms' ) ?? [] ) as $t ) if ( $get( $t, 'id' ) !== null ) $ids[] = (int) $get( $t, 'id' );
            }
        }
        if ( ! $ids ) return $response;
        self::prime( $ids );
        foreach ( $list as $pi => $p ) {
            $attrs = $get( $p, 'attributes' );
            if ( ! is_array( $attrs ) ) continue;
            foreach ( $attrs as $ai => $a ) {
                $terms = $get( $a, 'terms' );
                if ( ! is_array( $terms ) ) continue;
                foreach ( $terms as $ti => $t ) {
                    $s = $get( $t, 'id' ) !== null ? self::for_shop( (int) $get( $t, 'id' ) ) : null;
                    if ( ! $s ) continue;
                    if ( is_object( $t ) ) $t->swatch = $s; else $terms[ $ti ]['swatch'] = $s;
                }
                if ( is_object( $a ) ) $a->terms = $terms; else $attrs[ $ai ]['terms'] = $terms;
            }
            if ( is_object( $p ) ) $p->attributes = $attrs; else $list[ $pi ]['attributes'] = $attrs;
        }
        $response->set_data( $one ? $list[0] : $list );
        return $response;
    }

    /** One query for all the terms' meta. */
    private static function prime( array $ids ) {
        $ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
        if ( $ids ) update_termmeta_cache( $ids );
    }
}

Qwoo_Swatches::init();
