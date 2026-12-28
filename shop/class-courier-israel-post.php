<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Israel Post (domestic), through Datalogics: the company Israel Post sends
 * stores to (doar.israelpost.co.il/content/plugins). Two documented calls
 * (israel-post.datalogics.co.il, "Rest API"): open a shipment, and list the
 * pickup points. Their docs don't say what an answer looks like beyond
 * { success, msg }, so the number, the label and the point fields are looked
 * for under their likely names, and an answer without a number is never
 * reported as "not sent". No call to cancel, follow or collect money.
 *
 * Not tried with a real account yet. When one is: the field names of the
 * answers (never their values) are in the PHP log.
 *
 * $s (from Qwoo_Couriers::settings()): { token, contract, sender }.
 */
class Qwoo_Courier_Israel_Post {

    const API      = 'https://connect.datalogics.co.il/rest/';
    const TRACKING = 'https://doar.israelpost.co.il/deliverytracking?itemcode=';
    const POINTS   = 'qwoo_post_points';

    /** Label pages open only on these hosts. */
    const LABEL_HOSTS = '/(^|\.)(datalogics|israelpost)\.co\.il$/i';

    /** One call. Returns the decoded answer or a WP_Error. The token travels in the body: nothing here is logged. */
    private static function call( $path, array $body, $timeout = 20 ) {
        $res = wp_remote_post( self::API . $path, [
            'timeout'     => $timeout,
            'redirection' => 0,
            'sslverify'   => true,
            'user-agent'  => 'Openly-Store',
            'headers'     => [ 'Content-Type' => 'application/json', 'Accept' => 'application/json' ],
            'body'        => wp_json_encode( $body ),
        ] );
        if ( is_wp_error( $res ) ) {
            return new WP_Error( 'post_unreachable', 'Israel Post didn\'t answer. Try again in a few minutes.' );
        }
        $code = (int) wp_remote_retrieve_response_code( $res );
        $d    = json_decode( (string) wp_remote_retrieve_body( $res ), true );
        if ( in_array( $code, [ 401, 403 ], true ) ) {
            return new WP_Error( 'post_auth', 'Israel Post didn\'t accept the token. Check it with Datalogics.' );
        }
        // { success: 0, msg }: refused, with their reason (it comes with HTTP 200).
        if ( is_array( $d ) && self::refused( $d ) ) {
            $why = Qwoo_Couriers::their_message( self::find( $d, [ 'msg', 'message', 'error', 'errors' ] ) );
            return new WP_Error( 'post_refused', $why !== '' ? 'Israel Post: ' . $why : 'Israel Post didn\'t accept the request. Check the details and try again.' );
        }
        if ( $code < 200 || $code >= 300 || ! is_array( $d ) ) {
            return new WP_Error( 'post_unclear', 'Israel Post didn\'t answer. Try again in a few minutes.' );
        }
        return $d;
    }

    private static function refused( array $d ) {
        foreach ( [ 'success', 'status', 'ok' ] as $k ) {
            if ( array_key_exists( $k, $d ) && in_array( is_string( $d[ $k ] ) ? strtolower( $d[ $k ] ) : $d[ $k ], [ 0, '0', false, 'false', 'error', 'fail', 'failed' ], true ) ) return true;
        }
        return ! isset( $d['success'] ) && ! empty( $d['error'] );
    }

    /** The first text under one of these names, looking a few levels in (the names' order decides). */
    private static function find( array $d, array $names, $depth = 3 ) {
        $low = array_change_key_case( $d );
        foreach ( $names as $n ) {
            if ( isset( $low[ $n ] ) && is_scalar( $low[ $n ] ) && ! is_bool( $low[ $n ] ) && trim( (string) $low[ $n ] ) !== '' ) return trim( (string) $low[ $n ] );
        }
        if ( $depth > 0 ) {
            foreach ( $d as $v ) {
                if ( is_array( $v ) && ( $hit = self::find( $v, $names, $depth - 1 ) ) !== '' ) return $hit;
            }
        }
        return '';
    }

    /** The answer's field names, for the log (never the values). */
    private static function shape( array $d, $depth = 2 ) {
        $out = [];
        foreach ( array_slice( $d, 0, 25, true ) as $k => $v ) {
            $name  = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $k );
            $out[] = is_array( $v ) && $depth > 0 ? $name . '{' . self::shape( $v, $depth - 1 ) . '}' : $name;
            if ( is_int( $k ) ) break; // a list: one row is enough
        }
        return implode( ',', $out );
    }

    /** Checks a token by asking for the pickup points (opens nothing). */
    public static function check( $token ) {
        $points = self::fetch_points( $token );
        return is_wp_error( $points ) ? $points : true;
    }

    /* ---------------- pickup points ---------------- */

    /** Every point in the country, tidied and kept for 12 hours. */
    private static function fetch_points( $token ) {
        $d = self::call( 'w_get_shipping_stores', [ 'token' => $token ], 25 );
        if ( is_wp_error( $d ) ) return $d;
        $out = [];
        foreach ( self::rows( $d ) as $p ) {
            $id = preg_replace( '/[^A-Za-z0-9_-]/', '', self::find( $p, [ 'n_code', 'ncode', 'pudo_code', 'pudo_id', 'location_id', 'store_id', 'branch_id', 'branch_code', 'branch_number', 'code', 'number', 'id' ], 0 ) );
            if ( $id === '' || strlen( $id ) > 20 ) continue;
            $city   = Qwoo_Couriers::clean( self::find( $p, [ 'city', 'city_name', 'cityname', 'town', 'locality' ], 1 ), 60 );
            $street = Qwoo_Couriers::clean( trim( self::find( $p, [ 'street', 'street_name', 'streetname' ], 1 ) . ' ' . self::find( $p, [ 'house', 'house_number', 'housenumber', 'house_num', 'street_number', 'home' ], 1 ) ), 100 );
            $full   = Qwoo_Couriers::clean( self::find( $p, [ 'full_address', 'fulladdress', 'address', 'address_1', 'addr' ], 1 ), 160 );
            if ( $full === '' ) $full = $street;
            if ( $city !== '' && mb_strpos( $full, $city ) === false ) $full = trim( $full . ', ' . $city, ', ' );
            $hours = [];
            foreach ( [ 'opening_hours', 'openinghours', 'working_hours', 'hours', 'open_hours' ] as $k ) {
                if ( empty( $p[ $k ] ) ) continue;
                foreach ( array_slice( (array) $p[ $k ], 0, 10 ) as $h ) {
                    $line = Qwoo_Couriers::clean( is_array( $h ) ? implode( ' ', array_filter( $h, 'is_scalar' ) ) : $h, 80 );
                    if ( $line !== '' ) $hours[] = $line;
                }
                break;
            }
            $lat   = self::find( $p, [ 'latitude', 'lat' ], 1 );
            $lng   = self::find( $p, [ 'longitude', 'lng', 'lon', 'long' ], 1 );
            $out[] = [
                'id'      => $id,
                'name'    => Qwoo_Couriers::clean( self::find( $p, [ 'name', 'n_name', 'store_name', 'branch_name', 'location_name', 'title' ], 1 ), 100 ) ?: ( $street ?: $full ),
                'type'    => '',
                'street'  => $street,
                'address' => $full,
                'hours'   => $hours,
                'lat'     => is_numeric( $lat ) ? (float) $lat : null,
                'lng'     => is_numeric( $lng ) ? (float) $lng : null,
                'city'    => $city,
            ];
            if ( count( $out ) >= 6000 ) break;
        }
        if ( ! $out ) error_log( 'Qwoo: Israel Post sent no pickup points we can read. Fields: ' . self::shape( $d ) );
        set_transient( self::POINTS, $out, $out ? 12 * HOUR_IN_SECONDS : 10 * MINUTE_IN_SECONDS );
        return $out;
    }

    /** The list of points inside the answer: the first list of rows, wherever it is. */
    private static function rows( array $d, $depth = 3 ) {
        $rows  = array_filter( $d, 'is_array' );
        $first = $rows ? array_change_key_case( reset( $rows ) ) : [];
        if ( array_intersect_key( $first, array_flip( [ 'n_code', 'city', 'city_name', 'street', 'address', 'name', 'n_name' ] ) ) ) {
            return array_map( static fn( $r ) => array_change_key_case( $r ), $rows );
        }
        if ( $depth > 0 ) {
            foreach ( $rows as $r ) {
                $found = self::rows( $r, $depth - 1 );
                if ( $found ) return $found;
            }
        }
        return [];
    }

    public static function forget_points() {
        delete_transient( self::POINTS );
    }

    /** "תל אביב-יפו", "תל אביב - יפו" and "תל-אביב יפו" are the same. */
    private static function city_key( $city ) {
        return trim( preg_replace( '/\s+/u', ' ', preg_replace( '/[^\p{L}\p{N} ]+/u', ' ', mb_strtolower( (string) $city ) ) ) );
    }

    /** A city's points, in Qwoo_Courier_HFD::points' shape. */
    public static function points( array $s, $city ) {
        $all = get_transient( self::POINTS );
        if ( ! is_array( $all ) ) $all = self::fetch_points( $s['token'] );
        if ( is_wp_error( $all ) ) return $all;
        $want = self::city_key( $city );
        if ( $want === '' ) return [];
        $same   = [];
        $longer = [];
        foreach ( $all as $p ) {
            $has_city = $p['city'] !== '';
            $in       = self::city_key( $has_city ? $p['city'] : $p['address'] );
            unset( $p['city'] );
            if ( $has_city ? $in === $want : strpos( ' ' . $in . ' ', ' ' . $want . ' ' ) !== false ) {
                $same[] = $p;
            } elseif ( $has_city && ( strpos( $in . ' ', $want . ' ' ) === 0 || strpos( $want . ' ', $in . ' ' ) === 0 ) ) {
                $longer[] = $p; // a longer official name: "תל אביב" / "תל אביב יפו"
            }
        }
        return array_slice( $same ?: $longer, 0, 400 );
    }

    /* ---------------- shipments ---------------- */

    /** Opens the shipment. Returns { id, number, url, label } or a WP_Error. */
    public static function create( array $s, WC_Order $o, array $a ) {
        $to    = $a['to'];
        $names = explode( ' ', $to['name'], 2 );
        $extra = [];
        if ( $to['floor'] !== '' ) $extra[] = 'קומה ' . $to['floor'];
        if ( $to['entrance'] !== '' ) $extra[] = 'כניסה ' . $to['entrance'];
        foreach ( [ $to['remarks'], $a['note'] ] as $line ) {
            if ( $line !== '' ) $extra[] = $line;
        }
        $shipping = [
            'street'     => $to['street'],
            'city'       => $to['city'],
            'first_name' => $names[0],
            'last_name'  => $names[1] ?? '',
            'postcode'   => Qwoo_Couriers::clean( $o->has_shipping_address() ? $o->get_shipping_postcode() : $o->get_billing_postcode(), 10 ),
            'house'      => $to['number'],
            'apartment'  => $to['apartment'],
            'phone'      => $to['phone'],
        ];
        if ( $a['service'] === 'pickup' ) $shipping['n_code'] = (string) $a['point']['id'];
        $d = self::call( 'w_create_shipping', [
            'token'  => $s['token'],
            'order'  => [
                'id'       => $o->get_id(),
                'number'   => (string) $o->get_order_number(),
                'shipping' => $shipping,
                'comment'  => Qwoo_Couriers::clean( implode( ', ', $extra ), 200 ),
            ],
            'origin' => [
                'contract'     => $s['contract'],
                'company_name' => $s['sender']['name'],
                'city'         => $s['sender']['city'],
                'street'       => $s['sender']['street'],
                'house'        => $s['sender']['house'],
                'phone'        => $s['sender']['phone'],
                'email'        => $s['sender']['email'],
            ],
        ], 30 );
        if ( is_wp_error( $d ) ) {
            // No clear answer: it may have been opened there, so never a plain "try again".
            if ( in_array( $d->get_error_code(), [ 'post_unreachable', 'post_unclear' ], true ) ) {
                return new WP_Error( 'post_unsure', 'Israel Post didn\'t answer clearly, so we don\'t know if the shipment was opened. Check in your Israel Post or Datalogics account before sending this order again.' );
            }
            return $d;
        }
        error_log( 'Qwoo: Israel Post opened a shipment. Fields: ' . self::shape( $d ) );
        $number = self::find( $d, [ 'tracking_number', 'trackingnumber', 'tracking', 'barcode', 'shipping_number', 'shipment_number', 'shipmentnumber', 'delivery_number', 'package_number', 'ship_number', 'shipping_id', 'shipment_id', 'ship_id', 'delivery_id', 'itemcode', 'item_code' ] );
        if ( $number === '' && isset( $d['data'] ) && ( is_string( $d['data'] ) || is_int( $d['data'] ) ) ) $number = trim( (string) $d['data'] );
        if ( ! preg_match( '/^[A-Za-z0-9-]{4,40}$/', $number ) ) {
            $o->add_order_note( Qwoo_Couriers::l( 'Israel Post accepted this order but sent no tracking number. Find it in the Israel Post or Datalogics account and type it on the order.', 'דואר ישראל קיבל את ההזמנה אבל לא שלח מספר מעקב. מצאו אותו בחשבון של דואר ישראל או Datalogics ורשמו אותו בהזמנה.' ) );
            return new WP_Error( 'post_number', 'Israel Post accepted the order but sent no tracking number. Don\'t send it again: find the number in your Israel Post or Datalogics account and type it here as a tracking number.' );
        }
        return [
            'id'     => $number,
            'number' => $number,
            'url'    => self::TRACKING . rawurlencode( $number ),
            'label'  => self::label_url( self::find( $d, [ 'label_url', 'labelurl', 'label', 'print_url', 'printurl', 'print', 'pdf_url', 'pdf', 'print_link', 'url', 'link', 'file' ] ) ),
        ];
    }

    private static function label_url( $url ) {
        $clean = esc_url_raw( (string) $url, [ 'https' ] );
        $parts = $clean ? (array) wp_parse_url( $clean ) : [];
        return ! empty( $parts['host'] ) && ! isset( $parts['user'] ) && strlen( $clean ) <= 1000 && preg_match( self::LABEL_HOSTS, $parts['host'] ) ? $clean : '';
    }

    /** The label's page, when Israel Post's answer had one. */
    public static function label( array $ship ) {
        $url = self::label_url( $ship['label'] ?? '' );
        return $url !== '' ? [ 'url' => $url ] : new WP_Error( 'post_label', 'Print this label in your Israel Post or Datalogics account.' );
    }
}
