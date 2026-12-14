<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * The arithmetic of Deals (Qwoo_Deals), with no WordPress or WooCommerce in it:
 * the same lines, deals and facts always give the same answer, so it can be
 * tested on its own (qwoo-dev helpers/store-mu/qp-deals-test.php).
 *
 * Everything is whole numbers in the currency's smallest unit ("cents").
 *
 * A cart line is cut into groups of units: [ l (line), q (units), rem (what
 * these units still cost, all together), used ]. A deal picks units, takes
 * money off their rem and, unless it stacks, marks the units it counted as
 * used so no other deal counts them again. rem never goes under zero, so a
 * line can never get more discount than it costs, whatever the deals say.
 *
 * Rules that keep the owner safe:
 *   - a unit is counted by one deal only (stacking deals are the owner's choice,
 *     and they work on what the units still cost, never on the full price);
 *   - "cheapest" is the default wherever there is a choice of units;
 *   - a fixed price or a bundle price never raises a price;
 *   - lines the engine can't count safely (no price, part quantities, huge
 *     numbers) get nothing;
 *   - a last check clamps every line to its price again.
 */
final class Qwoo_Deals_Engine {

    const MAX_QTY  = 1000000;        // units on one line
    const MAX_UNIT = 100000000000;   // cents for one unit

    /* ---------------- numbers ---------------- */

    /** floor( a × b ÷ c ) without leaving whole numbers (a × b may not fit). */
    public static function muldiv( int $a, int $b, int $c ): int {
        if ( $c <= 0 || $a <= 0 || $b <= 0 ) return 0;
        $whole = intdiv( $a, $c );
        $rest  = $a % $c;
        // rest < c and b ≤ 1e6 or 1e4 here, c ≤ 1e17: rest × b can pass 2^63 only when both are huge.
        if ( $rest !== 0 && $b > intdiv( PHP_INT_MAX, $rest ) ) {
            return (int) floor( $whole * $b + ( $rest / $c ) * $b );
        }
        return $whole * $b + intdiv( $rest * $b, $c );
    }

    /** round( a × b ÷ c ), halves up. */
    public static function muldiv_round( int $a, int $b, int $c ): int {
        if ( $c <= 0 || $a <= 0 || $b <= 0 ) return 0;
        $floor = self::muldiv( $a, $b, $c );
        // The remainder of a × b ÷ c, from its parts: ( (a mod c) × b ) mod c.
        $rest = $a % $c;
        $rem  = ( $rest !== 0 && $b <= intdiv( PHP_INT_MAX, $rest ) ) ? ( $rest * $b ) % $c : 0;
        return $rem * 2 >= $c ? $floor + 1 : $floor;
    }

    public static function cents( $v, int $dp = 2 ): int {
        if ( is_string( $v ) ) $v = str_replace( ',', '.', trim( $v ) );
        if ( ! is_numeric( $v ) ) return 0;
        $f = (float) $v;
        if ( ! is_finite( $f ) || $f <= 0 ) return 0;
        $c = round( $f * ( 10 ** $dp ) );
        return $c > self::MAX_UNIT * 1000 ? 0 : (int) $c;
    }

    /** A percent as hundredths of a percent: 12.5 → 1250. Never over 100%. */
    public static function bp( $v ): int {
        if ( is_string( $v ) ) $v = str_replace( ',', '.', trim( $v ) );
        if ( ! is_numeric( $v ) ) return 0;
        $f = (float) $v;
        if ( ! is_finite( $f ) || $f <= 0 ) return 0;
        return (int) min( 10000, round( $f * 100 ) );
    }

    /* ---------------- which lines a deal is for ---------------- */

    private static function ids( $list ): array {
        return is_array( $list ) ? array_values( array_filter( array_map( 'intval', $list ), static fn( $n ) => $n > 0 ) ) : [];
    }

    public static function filter_empty( $f ): bool {
        if ( ! is_array( $f ) ) return true;
        foreach ( [ 'products', 'variations', 'categories', 'tags' ] as $k ) if ( self::ids( $f[ $k ] ?? [] ) ) return false;
        foreach ( (array) ( $f['attributes'] ?? [] ) as $a ) if ( is_array( $a ) && self::ids( $a['terms'] ?? [] ) ) return false;
        return true;
    }

    /** The line is one of the filter's products, variations, categories (the line's list holds parents too), tags or attribute values. */
    public static function matches( $f, array $line ): bool {
        if ( ! is_array( $f ) ) return false;
        if ( in_array( (int) ( $line['product'] ?? 0 ), self::ids( $f['products'] ?? [] ), true ) ) return true;
        $var = (int) ( $line['variation'] ?? 0 );
        if ( $var > 0 && in_array( $var, self::ids( $f['variations'] ?? [] ), true ) ) return true;
        if ( array_intersect( self::ids( $f['categories'] ?? [] ), self::ids( $line['cats'] ?? [] ) ) ) return true;
        if ( array_intersect( self::ids( $f['tags'] ?? [] ), self::ids( $line['tags'] ?? [] ) ) ) return true;
        foreach ( (array) ( $f['attributes'] ?? [] ) as $a ) {
            if ( ! is_array( $a ) ) continue;
            $tax = (string) ( $a['taxonomy'] ?? '' );
            if ( $tax !== '' && array_intersect( self::ids( $a['terms'] ?? [] ), self::ids( $line['attrs'][ $tax ] ?? [] ) ) ) return true;
        }
        return false;
    }

    /** Can this deal touch this line at all? $include is the deal's items, or the "get" items of buy X get Y. */
    public static function eligible( array $line, array $deal, $include ): bool {
        if ( empty( $line['ok'] ) ) return false;
        if ( ! empty( $line['gift_of'] ) || ! empty( $line['giftcard'] ) || ! empty( $line['booking'] ) ) return false;
        if ( ! empty( $line['sub'] ) && ( ! array_key_exists( 'skip_subs', $deal ) || ! empty( $deal['skip_subs'] ) ) ) return false;
        if ( ! empty( $line['course'] ) && ! empty( $deal['skip_courses'] ) ) return false;
        if ( ! empty( $line['sale'] ) && ! empty( $deal['skip_sale'] ) ) return false;
        // Left out always wins.
        if ( ! self::filter_empty( $deal['exclude'] ?? null ) && self::matches( $deal['exclude'], $line ) ) return false;
        if ( self::filter_empty( $include ) ) return true;
        return self::matches( $include, $line );
    }

    /* ---------------- when and for whom (facts come from the caller) ---------------- */

    /**
     * '' when the deal may run now for this shopper, else why not.
     * $ctx: now (timestamp), tz (DateTimeZone), user (id), email, first (bool|null: no paid order yet; null = can't know),
     *       in_audience (callable( id ): bool), used [ id => n ], mine [ id => n ], has_coupon, blocked [ id => reason ].
     */
    public static function gate( array $deal, array $ctx ): string {
        if ( empty( $deal['on'] ) ) return 'off';
        $id = (int) ( $deal['id'] ?? 0 );
        if ( ! empty( $ctx['blocked'][ $id ] ) ) return 'blocked';
        $now = (int) ( $ctx['now'] ?? time() );
        $tz  = ( $ctx['tz'] ?? null ) instanceof DateTimeZone ? $ctx['tz'] : new DateTimeZone( 'UTC' );
        foreach ( [ 'starts' => 1, 'ends' => -1 ] as $k => $sign ) {
            $v = (string) ( $deal[ $k ] ?? '' );
            if ( $v === '' ) continue;
            $d = DateTime::createFromFormat( '!Y-m-d H:i', $v, $tz );
            if ( ! $d || $d->format( 'Y-m-d H:i' ) !== $v ) return 'dates'; // a date that can't be read never opens the deal
            // Starts: from that minute. Ends: that minute is the last one.
            if ( $sign === 1 && $now < $d->getTimestamp() ) return 'early';
            if ( $sign === -1 && $now >= $d->getTimestamp() + 60 ) return 'ended';
        }
        $local = ( new DateTime( '@' . $now ) )->setTimezone( $tz );
        $days  = array_values( array_unique( array_map( 'intval', (array) ( $deal['days'] ?? [] ) ) ) );
        $from  = (string) ( $deal['hours']['from'] ?? '' );
        $to    = (string) ( $deal['hours']['to'] ?? '' );
        $day   = (int) $local->format( 'w' );
        if ( $from !== '' && $to !== '' ) {
            $m = static function ( string $t ): int { return preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $t, $x ) ? (int) $x[1] * 60 + (int) $x[2] : -1; };
            $a = $m( $from );
            $b = $m( $to );
            $n = (int) $local->format( 'G' ) * 60 + (int) $local->format( 'i' );
            if ( $a < 0 || $b < 0 || $a === $b ) return 'hours';
            if ( $a < $b ) {
                if ( $n < $a || $n >= $b ) return 'hours';
            } else {
                // Over midnight (22:00 to 02:00): the part after midnight belongs to the day it started on.
                if ( $n < $a && $n >= $b ) return 'hours';
                if ( $n < $b ) $day = ( $day + 6 ) % 7;
            }
        }
        if ( $days && ! in_array( $day, $days, true ) ) return 'day';

        $user   = (int) ( $ctx['user'] ?? 0 );
        $email  = strtolower( trim( (string) ( $ctx['email'] ?? '' ) ) );
        $emails = array_values( array_filter( array_map( static fn( $e ) => strtolower( trim( (string) $e ) ), (array) ( $deal['emails'] ?? [] ) ) ) );
        $aud    = (string) ( $deal['audience'] ?? '' );
        if ( ( ( $deal['who'] ?? 'all' ) === 'signed_in' || $emails || $aud !== '' ) && $user <= 0 ) return 'sign_in';
        if ( $emails && ( $email === '' || ! in_array( $email, $emails, true ) ) ) return 'email';
        if ( $aud !== '' ) {
            $fn = $ctx['in_audience'] ?? null;
            if ( ! is_callable( $fn ) || ! $fn( $aud ) ) return 'audience';
        }
        if ( ! empty( $deal['first_order'] ) ) {
            // Only when we know: a visitor we can't recognise doesn't get a first-order deal.
            if ( $user <= 0 || ( $ctx['first'] ?? null ) !== true ) return 'first_order';
        }
        $lt = (int) ( $deal['limit_total'] ?? 0 );
        if ( $lt > 0 && (int) ( $ctx['used'][ $id ] ?? 0 ) >= $lt ) return 'limit';
        $lc = (int) ( $deal['limit_customer'] ?? 0 );
        if ( $lc > 0 ) {
            // A limit per customer needs a customer: visitors are checked by email when they place the order.
            if ( (int) ( $ctx['mine'][ $id ] ?? 0 ) >= $lc ) return 'limit_mine';
        }
        if ( ( $deal['coupons'] ?? 'yes' ) === 'deal_off' && ! empty( $ctx['has_coupon'] ) ) return 'coupon';
        return '';
    }

    /* ---------------- groups of units ---------------- */

    private static function split( array &$G, int $id, int $a ): int {
        $g     = $G[ $id ];
        $rem_a = self::muldiv( $g['rem'], $a, $g['q'] );
        $G[]   = [ 'l' => $g['l'], 'q' => $a, 'rem' => $rem_a, 'used' => $g['used'] ];
        $G[ $id ]['q']   -= $a;
        $G[ $id ]['rem'] -= $rem_a;
        return (int) array_key_last( $G );
    }

    /** Takes exactly $k units from the front of $ids (cutting a group when needed); $ids keeps the rest. */
    private static function take( array &$G, array &$ids, int $k ): array {
        $got = [];
        while ( $k > 0 && $ids ) {
            $id = array_shift( $ids );
            $q  = $G[ $id ]['q'];
            if ( $q <= 0 ) continue;
            if ( $q <= $k ) {
                $got[] = $id;
                $k    -= $q;
                continue;
            }
            $got[] = self::split( $G, $id, $k );
            array_unshift( $ids, $id );
            $k = 0;
        }
        return $got;
    }

    private static function count( array $G, array $ids ): int {
        $n = 0;
        foreach ( $ids as $id ) $n += $G[ $id ]['q'];
        return $n;
    }

    private static function value( array $G, array $ids ): int {
        $n = 0;
        foreach ( $ids as $id ) $n += $G[ $id ]['rem'];
        return $n;
    }

    /** By the unit's own price; cheapest first unless $desc. Always the same order for the same cart. */
    private static function sorted( array $G, array $L, array $ids, bool $desc ): array {
        usort( $ids, static function ( $a, $b ) use ( $G, $L, $desc ) {
            $ua = $L[ $G[ $a ]['l'] ]['unit'];
            $ub = $L[ $G[ $b ]['l'] ]['unit'];
            if ( $ua !== $ub ) return $desc ? $ub <=> $ua : $ua <=> $ub;
            return [ $G[ $a ]['l'], $a ] <=> [ $G[ $b ]['l'], $b ];
        } );
        return $ids;
    }

    private static function give( array &$G, int $id, int $amount, array &$acc ): int {
        $amount = max( 0, min( $amount, $G[ $id ]['rem'] ) );
        if ( $amount === 0 ) return 0;
        $G[ $id ]['rem'] -= $amount;
        $l         = $G[ $id ]['l'];
        $acc[ $l ] = ( $acc[ $l ] ?? 0 ) + $amount;
        return $amount;
    }

    /** kind: free | percent (value = hundredths of a percent) | amount (off each unit) | price (each unit costs this). */
    private static function reward( array &$G, array $ids, string $kind, int $value, array &$acc ): int {
        $sum = 0;
        foreach ( $ids as $id ) {
            $g = $G[ $id ];
            switch ( $kind ) {
                case 'free':    $d = $g['rem']; break;
                case 'percent': $d = self::muldiv_round( $g['rem'], min( 10000, max( 0, $value ) ), 10000 ); break;
                case 'amount':  $d = $value > 0 ? ( $value > intdiv( PHP_INT_MAX, max( 1, $g['q'] ) ) ? $g['rem'] : $value * $g['q'] ) : 0; break;
                case 'price':   $d = $value > 0 && $value <= self::MAX_UNIT ? $g['rem'] - $value * $g['q'] : 0; break; // never raises a price
                default:        $d = 0;
            }
            $sum += self::give( $G, $id, $d, $acc );
        }
        return $sum;
    }

    /** Takes $amount off the groups together, each by its share of what they cost; never more than they cost. */
    private static function spread( array &$G, array $ids, int $amount, array &$acc ): int {
        $total = self::value( $G, $ids );
        $amount = max( 0, min( $amount, $total ) );
        if ( $amount === 0 || $total === 0 ) return 0;
        $given = 0;
        $parts = [];
        foreach ( $ids as $id ) {
            $parts[ $id ] = self::muldiv( $amount, $G[ $id ]['rem'], $total );
            $given       += $parts[ $id ];
        }
        $left = $amount - $given;
        // What rounding left over: a cent at a time to groups that still cost something.
        for ( $round = 0; $left > 0 && $round < 3; $round++ ) {
            foreach ( $ids as $id ) {
                if ( $left <= 0 ) break;
                if ( $parts[ $id ] < $G[ $id ]['rem'] ) {
                    $parts[ $id ]++;
                    $left--;
                }
            }
        }
        $sum = 0;
        foreach ( $parts as $id => $p ) $sum += self::give( $G, (int) $id, $p, $acc );
        return $sum;
    }

    private static function mark( array &$G, array $ids ): void {
        foreach ( $ids as $id ) $G[ $id ]['used'] = true;
    }

    /** The groups a deal may count: its lines, and (unless it stacks) only units no deal counted yet. */
    private static function pool( array $G, array $L, array $deal, $include, bool $stack ): array {
        $ids = [];
        foreach ( $G as $id => $g ) {
            if ( $g['q'] <= 0 ) continue;
            if ( ! $stack && $g['used'] ) continue;
            if ( self::eligible( $L[ $g['l'] ], $deal, $include ) ) $ids[] = $id;
        }
        return $ids;
    }

    private static function times( int $t, array $rule ): int {
        if ( array_key_exists( 'repeat', $rule ) && empty( $rule['repeat'] ) ) $t = min( $t, 1 );
        $max = (int) ( $rule['max_times'] ?? 0 );
        if ( $max > 0 ) $t = min( $t, $max );
        return max( 0, $t );
    }

    /** The highest step reached: steps are [ from, value ], $n in the same unit as from. */
    private static function step( array $steps, int $n, callable $from ): array {
        $best = null;
        $next = null;
        foreach ( $steps as $s ) {
            if ( ! is_array( $s ) ) continue;
            $f = $from( $s['from'] ?? 0 );
            if ( $f <= 0 ) continue;
            if ( $f <= $n ) {
                if ( $best === null || $f > $best[0] ) $best = [ $f, $s ];
            } elseif ( $next === null || $f < $next ) {
                $next = $f;
            }
        }
        return [ $best ? $best[1] : null, $next ];
    }

    /* ---------------- one deal ---------------- */

    /**
     * Runs one deal on the groups. Returns [ lines [ line index => cents ], shipping, gift, times, hint ].
     * Changes $G: money off, units marked used.
     */
    private static function apply( array $deal, array &$G, array $L, int $dp, int $cart ): array {
        $out   = [ 'lines' => [], 'shipping' => false, 'gift' => false, 'times' => 0, 'hint' => null ];
        $type  = (string) ( $deal['type'] ?? '' );
        $rule  = is_array( $deal['rule'] ?? null ) ? $deal['rule'] : [];
        $stack = ( $deal['with_deals'] ?? 'exclusive' ) === 'stack';
        $c     = static fn( $v ) => self::cents( $v, $dp );
        $acc   = [];

        // The whole cart's products, before any deal.
        $cmin = $c( $deal['cart_min'] ?? 0 );
        $cmax = $c( $deal['cart_max'] ?? 0 );
        if ( $cmin > 0 && $cart < $cmin ) {
            if ( $cart > 0 && $cart * 2 >= $cmin ) $out['hint'] = [ 'kind' => 'amount', 'need' => $cmin - $cart ];
            return $out;
        }
        if ( $cmax > 0 && $cart > $cmax ) return $out;

        $pool = self::pool( $G, $L, $deal, $deal['items'] ?? null, $stack );
        $n    = self::count( $G, $pool );
        // How many of the deal's items are in the cart (counted or not by another deal).
        $all  = self::count( $G, self::pool( $G, $L, $deal, $deal['items'] ?? null, true ) );
        $qmin = (int) ( $deal['qty_min'] ?? 0 );
        $qmax = (int) ( $deal['qty_max'] ?? 0 );
        if ( $all < 1 ) return $out;
        if ( $qmin > 0 && $all < $qmin ) {
            if ( $qmin - $all <= 2 ) $out['hint'] = [ 'kind' => 'qty', 'need' => $qmin - $all ];
            return $out;
        }
        if ( $qmax > 0 && $all > $qmax ) return $out;
        if ( $n < 1 ) return $out;

        $pick_desc = ( $rule['pick'] ?? 'cheapest' ) === 'expensive';

        switch ( $type ) {
            case 'bxgy':
                $N = (int) ( $rule['buy'] ?? 0 );
                $M = (int) ( $rule['get'] ?? 0 );
                if ( $N < 1 || $M < 1 || $N > self::MAX_QTY || $M > self::MAX_QTY ) return $out;
                $kind  = (string) ( $rule['reward'] ?? 'free' );
                $value = $kind === 'percent' ? self::bp( $rule['value'] ?? 0 ) : ( $kind === 'amount' ? $c( $rule['value'] ?? 0 ) : 0 );
                if ( ! in_array( $kind, [ 'free', 'percent', 'amount' ], true ) || ( $kind !== 'free' && $value <= 0 ) ) return $out;
                if ( ( $rule['get_from'] ?? 'same' ) !== 'other' ) {
                    $per = $N + $M;
                    $t   = self::times( intdiv( $n, $per ), $rule );
                    $cap = self::times( PHP_INT_MAX, $rule );
                    if ( $t < $cap ) {
                        $r = $n - $t * $per;
                        if ( $r >= $N || ( $r >= 1 && $per - $r === 1 ) ) $out['hint'] = [ 'kind' => 'qty', 'need' => $per - $r ];
                    }
                    if ( $t < 1 ) break;
                    $ids  = self::sorted( $G, $L, $pool, $pick_desc );
                    $get  = self::take( $G, $ids, $t * $M );
                    $ids  = self::sorted( $G, $L, $ids, true );
                    $buy  = self::take( $G, $ids, $t * $N );
                    if ( self::count( $G, $get ) !== $t * $M || self::count( $G, $buy ) !== $t * $N ) break; // can't happen; never guess
                    self::reward( $G, $get, $kind, $value, $acc );
                    if ( ! $stack ) self::mark( $G, array_merge( $get, $buy ) );
                    $out['times'] = $t;
                    break;
                }
                // Buy from one set, get from another. A unit is bought or got, never both.
                $getpool = self::pool( $G, $L, $deal, $rule['get_items'] ?? null, $stack );
                if ( self::filter_empty( $rule['get_items'] ?? null ) ) return $out; // "other" with nothing chosen: no deal
                $inA   = array_fill_keys( $pool, true );
                $inB   = array_fill_keys( $getpool, true );
                $a     = $n;
                $b     = self::count( $G, $getpool );
                $union = $a;
                foreach ( $getpool as $id ) if ( empty( $inA[ $id ] ) ) $union += $G[ $id ]['q'];
                $t   = self::times( min( intdiv( $a, $N ), intdiv( $b, $M ), intdiv( $union, $N + $M ) ), $rule );
                $cap = self::times( PHP_INT_MAX, $rule );
                if ( $t < $cap && $a >= ( $t + 1 ) * $N ) {
                    $need = max( ( $t + 1 ) * $M - $b, ( $t + 1 ) * ( $N + $M ) - $union );
                    if ( $need >= 1 && $need <= $M ) $out['hint'] = [ 'kind' => 'qty_get', 'need' => $need ];
                }
                if ( $t < 1 ) break;
                // Got units first, in the chosen order, leaving enough of the "buy" set to buy.
                $spare = $a - $t * $N;
                $need  = $t * $M;
                $get   = [];
                foreach ( self::sorted( $G, $L, $getpool, $pick_desc ) as $id ) {
                    if ( $need <= 0 ) break;
                    $can = min( $G[ $id ]['q'], $need );
                    if ( ! empty( $inA[ $id ] ) ) $can = min( $can, $spare );
                    if ( $can <= 0 ) continue;
                    $piece = $can < $G[ $id ]['q'] ? self::split( $G, $id, $can ) : $id;
                    if ( $piece !== $id && ! empty( $inA[ $id ] ) ) $inA[ $piece ] = true;
                    if ( ! empty( $inA[ $id ] ) ) $spare -= $can;
                    $get[] = $piece;
                    $need -= $can;
                }
                if ( $need !== 0 ) break;
                $taken = array_fill_keys( $get, true );
                $rest  = [];
                foreach ( array_keys( $inA ) as $id ) if ( empty( $taken[ $id ] ) && $G[ $id ]['q'] > 0 ) $rest[] = $id;
                $rest = self::sorted( $G, $L, $rest, true );
                $buy  = self::take( $G, $rest, $t * $N );
                if ( self::count( $G, $buy ) !== $t * $N ) break;
                self::reward( $G, $get, $kind, $value, $acc );
                if ( ! $stack ) self::mark( $G, array_merge( $get, $buy ) );
                $out['times'] = $t;
                break;

            case 'tiers':
                $kind = (string) ( $rule['kind'] ?? 'percent' );
                if ( ! in_array( $kind, [ 'percent', 'amount', 'price' ], true ) ) return $out;
                $sets = [];
                if ( ( $rule['count_by'] ?? 'set' ) === 'product' ) {
                    foreach ( $pool as $id ) $sets[ (int) $L[ $G[ $id ]['l'] ]['product'] ][] = $id;
                } else {
                    $sets[0] = $pool;
                }
                $max_units = (int) ( $rule['max_units'] ?? 0 );
                $hint      = null;
                foreach ( $sets as $ids ) {
                    $cnt = self::count( $G, $ids );
                    [ $s, $next ] = self::step( (array) ( $rule['steps'] ?? [] ), $cnt, static fn( $f ) => (int) $f );
                    if ( $next !== null && ( $next - $cnt <= 2 || $cnt * 2 >= $next ) && ( $hint === null || $next - $cnt < $hint ) ) $hint = $next - $cnt;
                    if ( ! $s ) continue;
                    $value = $kind === 'percent' ? self::bp( $s['value'] ?? 0 ) : $c( $s['value'] ?? 0 );
                    if ( $value <= 0 ) continue;
                    $ids = self::sorted( $G, $L, $ids, false );
                    $on  = $max_units > 0 && $max_units < $cnt ? self::take( $G, $ids, $max_units ) : $ids;
                    self::reward( $G, $on, $kind, $value, $acc );
                    // Every unit that was counted is used, discounted or not.
                    if ( ! $stack ) self::mark( $G, array_merge( $on, $on === $ids ? [] : $ids ) );
                    $out['times']++;
                }
                if ( $hint !== null ) $out['hint'] = [ 'kind' => 'qty', 'need' => $hint ];
                break;

            case 'bundle':
                $N = (int) ( $rule['qty'] ?? 0 );
                $T = $c( $rule['price'] ?? 0 );
                if ( $N < 2 || $N > self::MAX_QTY || $T <= 0 ) return $out;
                $t   = self::times( intdiv( $n, $N ), $rule );
                $cap = self::times( PHP_INT_MAX, $rule );
                if ( $t < $cap ) {
                    $r = $n - $t * $N;
                    if ( $r >= 1 && ( $N - $r <= 2 || $r * 2 >= $N ) ) $out['hint'] = [ 'kind' => 'qty', 'need' => $N - $r ];
                }
                if ( $t < 1 ) break;
                $ids  = self::sorted( $G, $L, $pool, $pick_desc );
                $need = $t;
                $done = [];
                while ( $need > 0 && $ids ) {
                    $head = $ids[0];
                    if ( $G[ $head ]['q'] >= $N ) {
                        // Bundles made of one kind of unit, all at once.
                        $k     = min( intdiv( $G[ $head ]['q'], $N ), $need );
                        $piece = self::take( $G, $ids, $k * $N );
                        if ( count( $piece ) !== 1 ) break 2;
                        self::give( $G, $piece[0], $G[ $piece[0] ]['rem'] - $k * $T, $acc ); // nothing when the units cost less than the bundle price
                        $done[] = $piece[0];
                        $need  -= $k;
                        continue;
                    }
                    $pieces = self::take( $G, $ids, $N );
                    if ( self::count( $G, $pieces ) !== $N ) break;
                    self::spread( $G, $pieces, self::value( $G, $pieces ) - $T, $acc );
                    $done = array_merge( $done, $pieces );
                    $need--;
                }
                if ( ! $stack ) self::mark( $G, $done );
                $out['times'] = $t - $need;
                break;

            case 'spend':
            case 'shipping':
                $sum = self::value( $G, $pool );
                if ( $type === 'shipping' ) {
                    $min = $c( $rule['min'] ?? 0 );
                    if ( $min > 0 && $sum < $min ) {
                        if ( $sum * 2 >= $min ) $out['hint'] = [ 'kind' => 'amount', 'need' => $min - $sum ];
                        break;
                    }
                    $out['shipping'] = true;
                    $out['times']    = 1;
                    if ( ! $stack ) self::mark( $G, $pool );
                    break;
                }
                $reward = (string) ( $rule['reward'] ?? 'percent' );
                if ( ! in_array( $reward, [ 'percent', 'amount', 'gift' ], true ) ) return $out;
                [ $s, $next ] = self::step( (array) ( $rule['steps'] ?? [] ), $sum, $c );
                if ( $next !== null && $sum * 2 >= $next ) $out['hint'] = [ 'kind' => 'amount', 'need' => $next - $sum ];
                if ( ! $s ) break;
                if ( $reward === 'gift' ) {
                    $out['gift'] = true;
                } elseif ( $reward === 'percent' ) {
                    $bp = self::bp( $s['value'] ?? 0 );
                    if ( $bp <= 0 ) break;
                    self::reward( $G, $pool, 'percent', $bp, $acc );
                } else {
                    $amount = $c( $s['value'] ?? 0 );
                    if ( $amount <= 0 ) break;
                    self::spread( $G, $pool, $amount, $acc );
                }
                $out['times'] = 1;
                if ( ! $stack ) self::mark( $G, $pool );
                break;

            default:
                return $out;
        }
        $out['lines'] = $acc;
        return $out;
    }

    /* ---------------- the cart ---------------- */

    /**
     * $deals: saved deals (Qwoo_Deals::clean shape). $lines: [ key, product, variation, qty, unit (cents),
     * cats, tags, attrs, sale, giftcard, booking, sub, course, gift_of ]. $ctx: gate()'s facts + dp (decimals).
     *
     * Returns [ deals [ id => [ amount, lines [ key => cents ], shipping, methods, gift (earned), times ] ],
     *           hints [ [ id, kind, need ] ], skipped [ id => why ] ].
     */
    public static function run( array $deals, array $lines, array $ctx = [] ): array {
        $dp = max( 0, min( 4, (int) ( $ctx['dp'] ?? 2 ) ) );
        $L  = [];
        $G  = [];
        $cart = 0;
        $gift_rem = [];
        foreach ( array_values( $lines ) as $i => $line ) {
            $qty  = $line['qty'] ?? 0;
            $unit = $line['unit'] ?? 0;
            $ok   = is_int( $qty ) && is_int( $unit ) && $qty >= 1 && $qty <= self::MAX_QTY && $unit >= 1 && $unit <= self::MAX_UNIT;
            $line['ok']   = $ok;
            $line['qty']  = $ok ? $qty : 0;
            $line['unit'] = $ok ? $unit : 0;
            $L[ $i ] = $line;
            if ( ! $ok ) continue;
            if ( ! empty( $line['gift_of'] ) ) {
                $gift_rem[ $i ] = $unit * $qty;
                continue;
            }
            if ( empty( $line['giftcard'] ) ) $cart += $unit * $qty;
            $G[] = [ 'l' => $i, 'q' => $qty, 'rem' => $unit * $qty, 'used' => false ];
        }

        $res  = [ 'deals' => [], 'hints' => [], 'skipped' => [] ];
        $todo = [];
        foreach ( $deals as $deal ) {
            if ( ! is_array( $deal ) || (int) ( $deal['id'] ?? 0 ) <= 0 ) continue;
            $why = self::gate( $deal, $ctx );
            if ( $why !== '' ) {
                $res['skipped'][ (int) $deal['id'] ] = $why;
                continue;
            }
            // What the deal is worth alone: with the same priority, the better one for the shopper goes first.
            $copy  = $G;
            $alone = self::apply( $deal, $copy, $L, $dp, $cart );
            $todo[] = [ 'deal' => $deal, 'worth' => array_sum( $alone['lines'] ) ];
        }
        usort( $todo, static function ( $a, $b ) {
            return [ (int) ( $a['deal']['priority'] ?? 10 ), -$a['worth'], (int) $a['deal']['id'] ] <=> [ (int) ( $b['deal']['priority'] ?? 10 ), -$b['worth'], (int) $b['deal']['id'] ];
        } );

        foreach ( $todo as $row ) {
            $deal = $row['deal'];
            $id   = (int) $deal['id'];
            $r    = self::apply( $deal, $G, $L, $dp, $cart );
            if ( $r['hint'] ) $res['hints'][] = [ 'id' => $id ] + $r['hint'];
            $by_key = [];
            foreach ( $r['lines'] as $l => $cents ) {
                if ( $cents > 0 ) $by_key[ (string) $L[ $l ]['key'] ] = ( $by_key[ (string) $L[ $l ]['key'] ] ?? 0 ) + (int) $cents;
            }
            // The gift's own line: its price comes off (all of it, or the deal's percent), for the gift's quantity only.
            if ( $r['gift'] ) {
                $g  = is_array( $deal['rule']['gift'] ?? null ) ? $deal['rule']['gift'] : [];
                $bp = array_key_exists( 'percent', $g ) ? self::bp( $g['percent'] ) : 10000;
                $gq = max( 1, min( 100, (int) ( $g['qty'] ?? 1 ) ) );
                foreach ( $gift_rem as $l => $rem ) {
                    if ( (int) $L[ $l ]['gift_of'] !== $id || $bp <= 0 ) continue;
                    $units = min( $gq, $L[ $l ]['qty'] );
                    $d     = min( $rem, self::muldiv_round( $L[ $l ]['unit'] * $units, $bp, 10000 ) );
                    if ( $d <= 0 ) continue;
                    $gift_rem[ $l ] -= $d;
                    $by_key[ (string) $L[ $l ]['key'] ] = ( $by_key[ (string) $L[ $l ]['key'] ] ?? 0 ) + $d;
                    $gq -= $units;
                    if ( $gq <= 0 ) break;
                }
            }
            if ( ! $by_key && ! $r['shipping'] && ! $r['gift'] ) continue;
            $res['deals'][ $id ] = [
                'amount'   => array_sum( $by_key ),
                'lines'    => $by_key,
                'shipping' => $r['shipping'],
                'methods'  => $r['shipping'] ? array_values( array_filter( array_map( 'strval', (array) ( $deal['rule']['methods'] ?? [] ) ) ) ) : [],
                'gift'     => $r['gift'],
                'times'    => $r['times'],
            ];
        }

        // The last word: no line gets more than it costs, whatever happened above.
        $price = [];
        foreach ( $L as $line ) {
            if ( $line['ok'] ) $price[ (string) $line['key'] ] = ( $price[ (string) $line['key'] ] ?? 0 ) + $line['unit'] * $line['qty'];
        }
        $taken = [];
        foreach ( $res['deals'] as $id => $d ) {
            foreach ( $d['lines'] as $key => $cents ) {
                $room  = ( $price[ $key ] ?? 0 ) - ( $taken[ $key ] ?? 0 );
                $cents = max( 0, min( (int) $cents, $room ) );
                if ( $cents === 0 ) {
                    unset( $res['deals'][ $id ]['lines'][ $key ] );
                } else {
                    $res['deals'][ $id ]['lines'][ $key ] = $cents;
                    $taken[ $key ] = ( $taken[ $key ] ?? 0 ) + $cents;
                }
            }
            $res['deals'][ $id ]['amount'] = array_sum( $res['deals'][ $id ]['lines'] );
            $d = $res['deals'][ $id ];
            if ( $d['amount'] === 0 && ! $d['shipping'] && ! $d['gift'] ) unset( $res['deals'][ $id ] );
        }
        return $res;
    }
}
