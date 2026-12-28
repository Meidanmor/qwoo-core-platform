<?php
if ( ! defined( 'ABSPATH' ) ) exit;

use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Customers for the platform dashboard (used by Qwoo_Platform_Dashboard).
 *
 * A customer is a storefront account (role customer or subscriber), or a
 * guest: everyone who ordered without an account, grouped by billing
 * email. A guest who later makes an account with the same email is shown
 * as that account. Keys: "u<user id>" for accounts, "g<order id>" for
 * guests (any of their orders: the email comes from it).
 *
 * Orders that never went through (pending payment, failed, drafts) don't
 * make anyone a customer and aren't counted. "Spent" is paid orders
 * (processing, completed) minus refunds.
 *
 * People who only booked an appointment (no order, no account) are
 * customers too when asked for (the list's "Show people who only booked",
 * on by default): key "b<booking id>" (their latest booking), grouped by
 * email. Bookings with no email (a walk-in the owner added) don't count.
 */
trait Qwoo_Platform_Customers {

    protected static $customer_roles     = [ 'customer', 'subscriber' ];
    protected static $customer_skip      = [ 'wc-pending', 'wc-failed', 'wc-checkout-draft', 'trash', 'auto-draft', 'draft' ];
    protected static $customer_open      = [ 'processing', 'on-hold' ];
    protected static $customer_notes_key = 'qwoo_customer_notes'; // guests' private notes: md5(email) => text
    protected static $customer_note_meta = '_qwoo_customer_note';  // accounts' private note
    protected static $customer_sorts     = [ 'recent', 'spent', 'orders', 'name' ];
    protected static $customer_filters   = [ 'accounts', 'guests', 'repeat' ];
    protected static $customer_booked    = [ 'requested', 'confirmed', 'done', 'noshow', 'cancelled' ]; // booking statuses that make someone a customer

    /* ---------------- dashboard actions ---------------- */

    /**
     * { page, search (name, email or phone), filter: '' | accounts | guests
     * | repeat, sort: recent | spent | orders | name, per_page (20; up to
     * 500 for the export), bookers: 0 leaves out people who only booked }.
     */
    protected static function action_customers_list( array $params ) {
        $page     = max( 1, min( 10000, (int) ( $params['page'] ?? 1 ) ) );
        $per_page = max( 1, min( 500, (int) ( $params['per_page'] ?? 20 ) ) );
        $search   = mb_strtolower( trim( sanitize_text_field( (string) ( $params['search'] ?? '' ) ) ) );
        $search   = mb_substr( $search, 0, 100 );
        $filter   = in_array( $params['filter'] ?? '', self::$customer_filters, true ) ? $params['filter'] : '';
        $sort     = in_array( $params['sort'] ?? '', self::$customer_sorts, true ) ? $params['sort'] : 'recent';

        $all     = self::customer_groups( true );
        $bookers = count( array_filter( $all, static fn( $c ) => ! empty( $c['booker'] ) ) );
        if ( ! self::customer_with_bookers( $params ) ) {
            $all = array_filter( $all, static fn( $c ) => empty( $c['booker'] ) );
        }
        $rows = array_values( array_filter( $all, static function ( $c ) use ( $search, $filter ) {
            if ( $filter === 'accounts' && ! $c['account'] ) return false;
            if ( $filter === 'guests' && ( $c['account'] || ! empty( $c['moved'] ) ) ) return false;
            if ( $filter === 'repeat' && $c['orders'] < 2 ) return false;
            if ( $search === '' ) return true;
            $digits = preg_replace( '/\D/', '', $search );
            return mb_strpos( mb_strtolower( $c['name'] ), $search ) !== false
                || mb_strpos( $c['email'], $search ) !== false
                || ( strlen( $digits ) >= 3 && strpos( preg_replace( '/\D/', '', $c['phone'] ), $digits ) !== false );
        } ) );
        usort( $rows, static function ( $a, $b ) use ( $sort ) {
            switch ( $sort ) {
                case 'spent':
                    return $b['spent'] <=> $a['spent'] ?: $b['last'] <=> $a['last'];
                case 'orders':
                    return $b['orders'] <=> $a['orders'] ?: $b['last'] <=> $a['last'];
                case 'name':
                    return strcasecmp( $a['name'] ?: $a['email'], $b['name'] ?: $b['email'] );
            }
            return $b['last'] <=> $a['last'];
        } );

        $total = count( $rows );
        return [
            'items'    => array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ),
            'total'    => $total,
            'pages'    => (int) ceil( $total / $per_page ),
            'page'     => $page,
            'counts'   => [
                'all'      => count( $all ),
                'accounts' => count( array_filter( $all, static fn( $c ) => $c['account'] ) ),
                'bookers'  => $bookers, // people who only booked, shown or not
            ],
            'currency' => qwoo_currency(),
        ];
    }

    /**
     * People from the owner's own list (added by hand, a file, Claude): { rows: [ { name, email, phone, note } ] (500),
     * dry: 1 = only check }. Someone already here by email or phone is left as they are. Nobody is put on the mailing
     * list. Returns { total, added, exists, bad, ids, rows: [ { status: new | exists | double | bad, problem, name, phone } ] }.
     */
    protected static function action_customers_add( array $params ) {
        $rows = is_array( $params['rows'] ?? null ) ? array_slice( array_values( $params['rows'] ), 0, 500 ) : [];
        if ( ! $rows ) {
            return self::bad( 'The list is empty.' );
        }
        $country = (string) qwoo_base_country();
        $emails  = [];
        $phones  = [];
        foreach ( self::customer_groups( true ) as $c ) {
            $emails[ mb_strtolower( (string) $c['email'] ) ]                      = 'exists';
            $phones[ Qwoo_Moved_Customers::digits( (string) $c['phone'] ) ] = 'exists';
        }
        unset( $emails[''], $phones[''] );
        $out = [];
        $new = [];
        foreach ( $rows as $r ) {
            $c      = Qwoo_Moved_Customers::clean( $r, $country );
            $digits = Qwoo_Moved_Customers::digits( $c['phone'] );
            $status = $c['problem'] !== '' ? 'bad' : ( $emails[ $c['email'] ] ?? ( $phones[ $digits ] ?? 'new' ) );
            if ( $status === 'new' ) {
                $new[] = $c;
                if ( $c['email'] !== '' ) {
                    $emails[ $c['email'] ] = 'double';
                }
                if ( $digits !== '' ) {
                    $phones[ $digits ] = 'double';
                }
            }
            $out[] = [ 'status' => $status, 'problem' => $c['problem'], 'name' => $c['name'], 'phone' => $c['phone'] ];
        }
        $count = static fn( ...$s ) => count( array_filter( $out, static fn( $o ) => in_array( $o['status'], $s, true ) ) );
        $ids   = [];
        if ( empty( $params['dry'] ) && $new ) {
            $ids = Qwoo_Moved_Customers::add( $new );
            self::keep_moved_notes( $new );
            if ( ! $ids ) {
                return self::bad( 'The customers couldn\'t be saved. Please try again.' );
            }
        }
        return [ 'total' => count( $out ), 'added' => empty( $params['dry'] ) ? count( $ids ) : $count( 'new' ), 'exists' => $count( 'exists', 'double' ), 'bad' => $count( 'bad' ), 'ids' => $ids, 'rows' => $out ];
    }

    /**
     * Service notices (the platform's QP_Service_Notice, 2026-12-12): everyone on the Customers list with a phone or an
     * email, newest first like the list, agreement or not: { country, people: [ { key, name, phone, email } ] }.
     * Read only; the platform sends.
     */
    protected static function action_customers_contacts( array $params ) {
        $all = array_values( self::customer_groups( true ) );
        usort( $all, static fn( $a, $b ) => ( (int) ( $b['last'] ?? 0 ) <=> (int) ( $a['last'] ?? 0 ) ) ?: strcmp( (string) $a['key'], (string) $b['key'] ) );
        $out = [];
        foreach ( $all as $c ) {
            $email = is_email( (string) $c['email'] ) && (string) $c['email'] !== 'deleted@site.invalid' ? (string) $c['email'] : '';
            $phone = trim( (string) $c['phone'] );
            if ( $email === '' && $phone === '' ) {
                continue;
            }
            $out[] = [ 'key' => (string) $c['key'], 'name' => (string) $c['name'], 'phone' => $phone, 'email' => $email ];
            if ( count( $out ) >= 20000 ) {
                break;
            }
        }
        return [ 'country' => (string) qwoo_base_country(), 'people' => $out ];
    }

    /** { ids }: takes back an import (only people the owner added). Their orders or bookings, if any came since, stay. */
    protected static function action_customers_add_undo( array $params ) {
        $gone = Qwoo_Moved_Customers::remove( is_array( $params['ids'] ?? null ) ? array_slice( $params['ids'], 0, 1000 ) : [] );
        // The note that came with them, unless the owner changed it since.
        foreach ( $gone as $row ) {
            if ( $row['email'] !== '' && (string) $row['note'] !== '' && self::guest_note( $row['email'] ) === $row['note'] ) {
                self::set_guest_note( $row['email'], '' );
            }
        }
        return [ 'removed' => count( $gone ) ];
    }

    /** { key }: profile, addresses, private note, totals and orders. */
    protected static function action_customer_get( array $params ) {
        $customer = self::find_customer( $params['key'] ?? '' );
        return is_wp_error( $customer ) ? $customer : self::customer_full( $customer );
    }

    /**
     * { key, fields: { note, and for accounts first_name, last_name, phone,
     * billing { first_name, last_name, company, address_1, address_2, city,
     * state, postcode, country, phone }, shipping { the same, no phone } } }.
     * The note and the details are each saved only when sent. A guest's
     * details come from their orders, so only the note changes. The email
     * address isn't changed here (it's how they sign in).
     */
    protected static function action_customer_save( array $params ) {
        $customer = self::find_customer( $params['key'] ?? '' );
        if ( is_wp_error( $customer ) ) {
            return $customer;
        }
        $f    = is_array( $params['fields'] ?? null ) ? $params['fields'] : [];
        $note = array_key_exists( 'note', $f ) ? trim( sanitize_textarea_field( (string) $f['note'] ) ) : null;
        if ( $note !== null && mb_strlen( $note ) > 2000 ) {
            return self::bad( 'The note can be up to 2,000 characters.' );
        }
        if ( $note !== null ) {
            if ( $customer['account'] ) {
                $note === '' ? delete_user_meta( $customer['user'], self::$customer_note_meta ) : update_user_meta( $customer['user'], self::$customer_note_meta, $note );
            } else {
                $customer['email'] === '' ? Qwoo_Moved_Customers::set_note( (int) $customer['moved'], $note ) : self::set_guest_note( $customer['email'], $note );
            }
            if ( $customer['email'] !== '' ) {
                // A note that came with their phone number (customer_full shows it) is this one from now on.
                Qwoo_Moved_Customers::phone_note( (string) ( self::customer_groups( true )[ $customer['key'] ]['phone'] ?? '' ), true );
            }
        }

        // Someone on the owner's own list with no order or booking yet: their name, phone and email can be fixed.
        if ( ! empty( $customer['moved'] ) && is_array( $f['person'] ?? null ) && isset( self::customer_groups( true )[ $customer['key'] ] ) ) {
            $c = Qwoo_Moved_Customers::clean( $f['person'], (string) qwoo_base_country() );
            if ( trim( (string) ( $f['person']['email'] ?? '' ) ) !== '' && $c['email'] === '' ) {
                return self::bad( 'Check the email address.' );
            }
            if ( trim( (string) ( $f['person']['phone'] ?? '' ) ) !== '' && $c['phone'] === '' ) {
                return self::bad( 'Check the phone number.' );
            }
            if ( $c['problem'] !== '' ) {
                return self::bad( 'Enter a phone number or an email.' );
            }
            foreach ( self::customer_groups( true ) as $key => $g ) {
                if ( $c['email'] !== '' && $key !== $customer['key'] && mb_strtolower( (string) $g['email'] ) === $c['email'] ) {
                    return self::bad( 'Another customer already has this email.' );
                }
            }
            if ( $c['email'] !== $customer['email'] ) {
                // Notes are kept by email: this one follows.
                $text = $customer['email'] !== '' ? self::guest_note( $customer['email'] ) : (string) ( Qwoo_Moved_Customers::get( (int) $customer['moved'] )['note'] ?? '' );
                if ( $customer['email'] !== '' ) {
                    self::set_guest_note( $customer['email'], '' );
                }
                Qwoo_Moved_Customers::set_note( (int) $customer['moved'], $text );
                if ( $c['email'] !== '' && $text !== '' ) {
                    self::set_guest_note( $c['email'], $text );
                }
            }
            Qwoo_Moved_Customers::set_details( (int) $customer['moved'], $c );
        }

        // Details (accounts only): saved when sent.
        if ( $customer['account'] && is_array( $f['billing'] ?? null ) ) {
            $countries = qwoo_countries();
            $text      = static fn( $value, $max = 200 ) => mb_substr( trim( sanitize_text_field( is_scalar( $value ) ? (string) $value : '' ) ), 0, $max );
            $address   = [];
            foreach ( [ 'billing', 'shipping' ] as $type ) {
                $in = is_array( $f[ $type ] ?? null ) ? $f[ $type ] : [];
                foreach ( [ 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ] as $key ) {
                    $address[ $type ][ $key ] = $text( $in[ $key ] ?? '' );
                }
                $country = strtoupper( $address[ $type ]['country'] );
                if ( $country !== '' && ! isset( $countries[ $country ] ) ) {
                    return self::bad( 'Choose the country from the list.' );
                }
                $address[ $type ]['country'] = $country;
                $states                      = $country !== '' ? qwoo_states( $country ) : [];
                if ( $address[ $type ]['state'] !== '' && $states && ! isset( $states[ $address[ $type ]['state'] ] ) ) {
                    return self::bad( 'Choose the state or region from the list.' );
                }
            }
            $phone = self::clean_phone( $f['phone'] ?? '' );
            if ( $phone === false ) {
                return self::bad( 'The phone number can have digits, spaces, + ( ) and - only.' );
            }
            if ( ! class_exists( 'WC_Customer' ) ) { // a website: the same user fields
                $meta = [ 'first_name' => $text( $f['first_name'] ?? '', 100 ), 'last_name' => $text( $f['last_name'] ?? '', 100 ) ];
                foreach ( $address as $type => $values ) {
                    foreach ( $values as $key => $value ) $meta[ $type . '_' . $key ] = $value;
                }
                $meta['billing_phone'] = $phone;
                foreach ( $meta as $key => $value ) update_user_meta( $customer['user'], $key, wp_slash( $value ) );
                return self::customer_full( self::find_customer( $customer['key'] ) );
            }
            try {
                $wc = new WC_Customer( $customer['user'] );
                $wc->set_first_name( $text( $f['first_name'] ?? '', 100 ) );
                $wc->set_last_name( $text( $f['last_name'] ?? '', 100 ) );
                $wc->set_billing_phone( $phone );
                foreach ( $address as $type => $values ) {
                    foreach ( $values as $key => $value ) {
                        $wc->{"set_{$type}_{$key}"}( $value );
                    }
                }
                $wc->save();
            } catch ( Exception $e ) {
                return self::bad( $e->getMessage() );
            }
        }
        return self::customer_full( self::find_customer( $customer['key'] ) );
    }

    /**
     * { key }: removes a customer's personal data (privacy requests): their
     * orders keep the amounts but lose names, addresses, emails and phone
     * numbers, and an account is deleted with its saved cards. Refused
     * while an order still needs shipping (processing or on hold). The
     * platform asks for the owner's password first.
     */
    protected static function action_customer_delete( array $params ) {
        $customer = self::find_customer( $params['key'] ?? '' );
        if ( is_wp_error( $customer ) ) {
            return $customer;
        }
        if ( self::customer_upcoming_bookings( $customer['email'], (string) ( $customer['phone'] ?? '' ) ) ) {
            return self::bad( 'This customer has upcoming bookings. Cancel them in Appointments first.' );
        }
        $result = self::erase_customer( $customer );
        if ( $result === 'open_orders' ) {
            return self::bad( 'This customer has orders that aren\'t finished (processing or on hold). Complete or cancel them first.' );
        }
        return [ 'deleted' => true, 'orders' => $result ];
    }

    /** The customer behind a storefront account (customer or subscriber), or null. */
    public static function customer_for_user( $user_id ) {
        $customer = self::find_customer( 'u' . absint( $user_id ) );
        return is_wp_error( $customer ) ? null : $customer;
    }

    /**
     * Removes a customer's personal data (dashboard "Delete customer data",
     * and a customer deleting their own account on the storefront). Returns
     * how many orders were anonymised, or 'open_orders' (nothing changed)
     * while an order is processing or on hold.
     */
    public static function erase_customer( array $customer ) {
        if ( $customer['email'] === '' ) {
            // Only a phone number (brought over from Openly Bookings): no orders to clean; every lookup below is by email.
            self::erase_moved_phone( $customer );
            return 0;
        }
        $phone  = Qwoo_Moved_Customers::digits( (string) ( self::customer_groups( true )[ $customer['key'] ?? '' ]['phone'] ?? '' ) );
        $orders = self::customer_orders( $customer, -1 );
        foreach ( $orders as $order ) {
            if ( in_array( $order->get_status(), self::$customer_open, true ) ) {
                return 'open_orders';
            }
        }
        // Off the mailing list and out of the automations too: the addresses come from before the orders are cleaned.
        $addresses = array_filter( array_merge( [ (string) ( $customer['email'] ?? '' ) ], array_map( static fn( $o ) => (string) $o->get_billing_email(), $orders ) ) );
        foreach ( array_unique( array_map( 'strtolower', $addresses ) ) as $address ) {
            Qwoo_Email_Marketing::erase_email( $address );
            Qwoo_Automations::erase_email( $address );
            if ( class_exists( 'Qwoo_Appointments' ) && self::customer_bookings_table() ) {
                Qwoo_Appointments::erase_email( $address );
            }
        }
        if ( QWOO_HAS_SHOP && ! class_exists( 'WC_Privacy_Erasers', false ) ) {
            include_once WC_ABSPATH . 'includes/class-wc-privacy-erasers.php';
        }
        foreach ( $orders as $order ) {
            WC_Privacy_Erasers::remove_order_personal_data( $order );
            if ( $order->get_customer_id() ) {
                $order->set_customer_id( 0 );
                $order->save();
            }
        }
        // Their reviews stay, as "Anonymous" (WordPress's own comment eraser).
        wp_comments_personal_data_eraser( $customer['email'], 1 );
        if ( $customer['account'] ) {
            if ( QWOO_HAS_SHOP ) {
                WC_Privacy_Erasers::customer_data_eraser( $customer['email'], 1 );
                foreach ( WC_Payment_Tokens::get_customer_tokens( $customer['user'] ) as $token ) {
                    WC_Payment_Tokens::delete( $token->get_id() );
                }
            }
            require_once ABSPATH . 'wp-admin/includes/user.php';
            wp_delete_user( $customer['user'] );
            // A multisite network (the shared demos backend): accounts are network-wide and wp_delete_user() only takes
            // them off this sub-site. Gone for good when no other sub-site has them (never a network admin).
            if ( is_multisite() && ! is_super_admin( $customer['user'] ) && ! get_blogs_of_user( $customer['user'] ) ) {
                require_once ABSPATH . 'wp-admin/includes/ms.php';
                wpmu_delete_user( $customer['user'] );
            }
        }
        self::set_guest_note( $customer['email'], '' );
        Qwoo_Moved_Customers::forget( $customer['email'] );
        // The same person on the owner's own list by phone only: hidden while they had orders, they'd show up again.
        foreach ( $phone === '' ? [] : Qwoo_Moved_Customers::all() as $m ) {
            if ( $m['email'] === '' && Qwoo_Moved_Customers::digits( $m['phone'] ) === $phone ) {
                Qwoo_Moved_Customers::forget( '', (int) $m['id'] );
            }
        }
        return count( $orders );
    }

    /** Someone known only by a phone number: their row, what Appointments keeps about them, and their name on past bookings. */
    protected static function erase_moved_phone( array $customer ) {
        global $wpdb;
        Qwoo_Moved_Customers::forget( '', (int) $customer['moved'] );
        $where = self::customer_phone_where( (string) $customer['phone'] );
        if ( $where === '' || self::customer_bookings_table() === '' ) {
            return;
        }
        $port = Qwoo_Appointments::port();
        $wpdb->query( 'UPDATE ' . self::customer_bookings_table() . " SET name = '', phone = '', answers = '', note = '' WHERE $where" ); // phpcs:ignore
        $wpdb->query( 'UPDATE ' . $port->table( 'signed' ) . " SET name = '', phone = '', answers = '', signature = '', status = 'erased' WHERE $where" ); // phpcs:ignore
        $wpdb->query( 'DELETE FROM ' . $port->table( 'people' ) . " WHERE $where" ); // phpcs:ignore
    }

    /** SQL for Appointments rows with this phone number and no email ('' when the number is too short to tell by). */
    protected static function customer_phone_where( $phone ) {
        global $wpdb;
        $digits = Qwoo_Moved_Customers::digits( $phone );
        $plain  = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone,'-',''),' ',''),'+',''),'(',''),')',''),'.','')";
        return $digits === '' ? '' : $wpdb->prepare( "email = '' AND $plain LIKE %s", '%' . $wpdb->esc_like( $digits ) ); // phpcs:ignore
    }

    /** Notes that came with people from Openly Bookings: kept where this store keeps notes by email, never over one that's there. */
    public static function keep_moved_notes( array $rows ) {
        $notes = get_option( self::$customer_notes_key, [] );
        $notes = is_array( $notes ) ? $notes : [];
        $was   = count( $notes );
        foreach ( $rows as $r ) {
            if ( $r['email'] === '' || $r['note'] === '' ) {
                continue;
            }
            $user = get_user_by( 'email', $r['email'] );
            if ( $user && array_intersect( self::$customer_roles, (array) $user->roles ) ) {
                if ( (string) get_user_meta( $user->ID, self::$customer_note_meta, true ) === '' ) {
                    update_user_meta( $user->ID, self::$customer_note_meta, $r['note'] );
                }
            } elseif ( empty( $notes[ md5( $r['email'] ) ] ) ) {
                $notes[ md5( $r['email'] ) ] = $r['note'];
            }
        }
        if ( count( $notes ) !== $was ) {
            update_option( self::$customer_notes_key, array_slice( $notes, -5000, null, true ), false );
        }
    }

    /* ---------------- helpers ---------------- */

    /** The list's "bookers" switch: on unless the app sends 0. */
    protected static function customer_with_bookers( array $params ) {
        $value = $params['bookers'] ?? '1';
        return ! in_array( strtolower( (string) $value ), [ '0', 'false', 'off' ], true ) && $value !== false;
    }

    /** The bookings table, or '' while Appointments has never been set up. */
    protected static function customer_bookings_table() {
        static $table = null;
        if ( $table === null ) {
            $table = class_exists( 'Qwoo_Appointments' ) && self::export_table_exists( Qwoo_Appointments::bookings_table() ) ? Qwoo_Appointments::bookings_table() : '';
        }
        return $table;
    }

    /**
     * Everyone who booked, by email: [ email => { id (latest booking), name,
     * phone, bookings, first, last (when booked, timestamps) } ].
     */
    protected static function booking_people() {
        static $people = null;
        if ( $people !== null ) {
            return $people;
        }
        $people = [];
        $table  = self::customer_bookings_table();
        if ( $table === '' ) {
            return $people;
        }
        global $wpdb;
        $in   = "'" . implode( "','", self::$customer_booked ) . "'";
        $rows = (array) $wpdb->get_results( "SELECT id, name, email, phone, created FROM $table WHERE email <> '' AND status IN ($in) ORDER BY id LIMIT 50000", ARRAY_A ); // phpcs:ignore
        foreach ( $rows as $r ) {
            $email = mb_strtolower( trim( (string) $r['email'] ) );
            if ( $email === '' ) {
                continue;
            }
            $ts = $r['created'] ? (int) strtotime( $r['created'] . ' UTC' ) : 0;
            $p  = $people[ $email ] ?? [ 'bookings' => 0, 'first' => $ts, 'name' => '', 'phone' => '' ];
            $people[ $email ] = [
                'id'       => (int) $r['id'],
                'name'     => trim( (string) $r['name'] ) ?: $p['name'],
                'phone'    => trim( (string) $r['phone'] ) ?: $p['phone'],
                'bookings' => $p['bookings'] + 1,
                'first'    => $p['first'] ?: $ts,
                'last'     => $ts,
            ];
        }
        return $people;
    }

    /** Whether someone has a booking still to come (waiting for the owner or confirmed). */
    protected static function customer_upcoming_bookings( $email, $phone = '' ) {
        global $wpdb;
        $table = self::customer_bookings_table();
        $where = $email !== '' ? $wpdb->prepare( 'LOWER(email) = %s', mb_strtolower( $email ) ) : self::customer_phone_where( $phone );
        if ( $table === '' || $where === '' ) {
            return false;
        }
        return (bool) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE $where AND status IN ('requested','confirmed') AND start_utc > '" . gmdate( 'Y-m-d H:i:s' ) . "'" ); // phpcs:ignore
    }

    /** A customer's latest bookings (by email, and an account's own), newest first, for the customer page. */
    protected static function customer_bookings( array $customer, $limit = 20 ) {
        $table = self::customer_bookings_table();
        if ( $table === '' ) {
            return [];
        }
        global $wpdb;
        $where = $customer['account']
            ? $wpdb->prepare( 'LOWER(email) = %s OR customer_id = %d', $customer['email'], (int) $customer['user'] )
            : ( $customer['email'] !== '' ? $wpdb->prepare( 'LOWER(email) = %s', $customer['email'] ) : self::customer_phone_where( (string) ( $customer['phone'] ?? '' ) ) );
        if ( $where === '' ) {
            return [];
        }
        $in   = "'" . implode( "','", self::$customer_booked ) . "'";
        $rows = (array) $wpdb->get_results( "SELECT id, service_id, start_utc, status, price, currency FROM $table WHERE ($where) AND status IN ($in) ORDER BY start_utc DESC LIMIT " . (int) $limit, ARRAY_A ); // phpcs:ignore
        $names = [];
        $out   = [];
        foreach ( $rows as $r ) {
            $sid = (int) $r['service_id'];
            if ( ! array_key_exists( $sid, $names ) ) {
                $svc            = Qwoo_Appointments::service( $sid );
                $names[ $sid ] = $svc ? (string) $svc['name'] : '';
            }
            $out[] = [
                'id'      => (int) $r['id'],
                'service' => $names[ $sid ],
                'start'   => $r['start_utc'] ? (int) strtotime( $r['start_utc'] . ' UTC' ) : 0,
                'status'  => (string) $r['status'],
                'price'   => (float) $r['price'],
            ];
        }
        return $out;
    }

    /**
     * Every customer: [ key => { key, account, user, name, email, phone,
     * orders, spent, first, last, registered } ] (dates as timestamps).
     * With $bookers, people who only booked too ({ booker: true, bookings }).
     * Last, people brought over from Openly Bookings who aren't any of these
     * ({ moved: true }, key c<id>).
     */
    protected static function customer_groups( $bookers = false ) {
        $groups = [];
        $add    = static function ( $key, array $row ) use ( &$groups ) {
            if ( ! isset( $groups[ $key ] ) ) {
                $groups[ $key ] = $row;
                return;
            }
            $g               = &$groups[ $key ];
            $g['orders']    += $row['orders'];
            $g['paid']      += $row['paid'];
            $g['spent']     += $row['spent'];
            $g['first']      = $g['first'] && $row['first'] ? min( $g['first'], $row['first'] ) : ( $g['first'] ?: $row['first'] );
            $g['last']       = max( $g['last'], $row['last'] );
            $g['last_order'] = max( $g['last_order'], $row['last_order'] );
        };

        // Accounts by email, to fold their guest orders in.
        $accounts = [];
        $users    = get_users( [ 'role__in' => self::$customer_roles, 'fields' => [ 'ID', 'user_email', 'user_registered' ], 'number' => 50000 ] );
        foreach ( $users as $u ) {
            $accounts[ mb_strtolower( $u->user_email ) ] = (int) $u->ID;
        }
        $is_customer = array_flip( array_values( $accounts ) );

        foreach ( self::customer_order_totals() as $row ) {
            $user  = (int) $row['user_id'];
            $email = mb_strtolower( trim( (string) $row['email'] ) );
            if ( $email === 'deleted@site.invalid' ) {
                continue; // personal data removed
            }
            if ( ! isset( $is_customer[ $user ] ) ) {
                $user = $accounts[ $email ] ?? 0; // staff, a deleted account, or a guest
            }
            if ( ! $user && $email === '' ) {
                continue;
            }
            $add( $user ? 'u' . $user : 'e' . $email, [
                'user'       => $user,
                'email'      => $email,
                'orders'     => (int) $row['orders'],
                'paid'       => (int) $row['paid'],
                'spent'      => (float) $row['spent'],
                'first'      => $row['first'] ? (int) strtotime( $row['first'] . ' UTC' ) : 0,
                'last'       => $row['last'] ? (int) strtotime( $row['last'] . ' UTC' ) : 0,
                'last_order' => (int) $row['last_order'],
            ] );
        }
        // Accounts that haven't ordered yet.
        foreach ( $users as $u ) {
            if ( ! isset( $groups[ 'u' . $u->ID ] ) ) {
                $groups[ 'u' . $u->ID ] = [ 'user' => (int) $u->ID, 'email' => '', 'orders' => 0, 'paid' => 0, 'spent' => 0.0, 'first' => 0, 'last' => 0, 'last_order' => 0 ];
            }
        }

        // Names and phones: accounts from their profile, guests from their latest order.
        $registered = [];
        foreach ( $users as $u ) {
            $registered[ (int) $u->ID ] = [ mb_strtolower( $u->user_email ), (int) strtotime( $u->user_registered . ' UTC' ) ];
        }
        update_meta_cache( 'user', array_keys( $registered ) );
        $guests = self::order_contacts( array_column( array_filter( $groups, static fn( $g ) => ! $g['user'] ), 'last_order' ) );

        $out = [];
        foreach ( $groups as $g ) {
            if ( $g['user'] ) {
                $id    = $g['user'];
                $first = (string) ( get_user_meta( $id, 'first_name', true ) ?: get_user_meta( $id, 'billing_first_name', true ) );
                $last  = (string) ( get_user_meta( $id, 'last_name', true ) ?: get_user_meta( $id, 'billing_last_name', true ) );
                $key   = 'u' . $id;
                $row   = [
                    'key'        => $key,
                    'account'    => true,
                    'name'       => trim( $first . ' ' . $last ),
                    'email'      => $registered[ $id ][0] ?? $g['email'],
                    'phone'      => (string) get_user_meta( $id, 'billing_phone', true ),
                    'registered' => $registered[ $id ][1] ?? 0,
                ];
            } else {
                $contact = $guests[ $g['last_order'] ] ?? [ 'name' => '', 'phone' => '' ];
                $key     = 'g' . $g['last_order'];
                $row     = [ 'key' => $key, 'account' => false, 'name' => $contact['name'], 'email' => $g['email'], 'phone' => $contact['phone'], 'registered' => 0 ];
            }
            $out[ $key ] = $row + [
                'orders' => $g['orders'],
                'paid'   => $g['paid'],
                'spent'  => round( $g['spent'], qwoo_decimals() ),
                'first'  => $g['first'],
                // Accounts without orders sort by when they joined.
                'last'   => $g['last'] ?: ( $row['registered'] ?? 0 ),
            ];
        }

        if ( $bookers ) {
            $known = array_fill_keys( array_column( $out, 'email' ), true );
            foreach ( array_keys( $accounts ) as $email ) {
                $known[ $email ] = true;
            }
            foreach ( self::booking_people() as $email => $p ) {
                if ( isset( $known[ $email ] ) ) {
                    continue;
                }
                $key         = 'b' . $p['id'];
                $out[ $key ] = [
                    'key'        => $key,
                    'account'    => false,
                    'booker'     => true,
                    'name'       => $p['name'],
                    'email'      => $email,
                    'phone'      => $p['phone'],
                    'registered' => 0,
                    'orders'     => 0,
                    'paid'       => 0,
                    'spent'      => 0,
                    'first'      => 0,
                    'last'       => $p['last'],
                    'bookings'   => $p['bookings'],
                ];
            }
        }

        $moved = Qwoo_Moved_Customers::all();
        if ( $moved ) {
            $booked = self::booking_people(); // left out of $out without $bookers, still not "moved" rows
            $emails = array_fill_keys( array_merge( array_column( $out, 'email' ), array_keys( $accounts ), array_keys( $booked ) ), true );
            $phones = [];
            unset( $emails[''] );
            foreach ( array_merge( array_column( $out, 'phone' ), array_column( $booked, 'phone' ) ) as $phone ) {
                $phones[ Qwoo_Moved_Customers::digits( (string) $phone ) ] = true;
            }
            unset( $phones[''] );
            foreach ( $moved as $m ) {
                // The same person is here already. By phone only when there's no email to tell them by (customer_full shows their note).
                if ( $m['email'] !== '' ? isset( $emails[ $m['email'] ] ) : isset( $phones[ Qwoo_Moved_Customers::digits( $m['phone'] ) ] ) ) {
                    continue;
                }
                $key         = 'c' . (int) $m['id'];
                $out[ $key ] = [
                    'key'        => $key,
                    'account'    => false,
                    'moved'      => true,
                    'own'        => (int) $m['id'] > Qwoo_Moved_Customers::OWN, // added in this store, not brought over
                    'name'       => $m['name'],
                    'email'      => $m['email'],
                    'phone'      => $m['phone'],
                    'registered' => 0,
                    'orders'     => 0,
                    'paid'       => 0,
                    'spent'      => 0,
                    'first'      => 0,
                    'last'       => (int) strtotime( $m['created'] . ' UTC' ),
                ];
            }
        }
        return $out;
    }

    /**
     * Order totals by customer id and email, in one query, for either
     * order storage (custom order tables or posts): user_id, email, orders,
     * spent (paid orders minus refunds), first, last (GMT), last_order.
     */
    protected static function customer_order_totals() {
        if ( ! QWOO_HAS_SHOP ) return [];
        global $wpdb;
        $paid = "'" . implode( "','", array_map( static fn( $s ) => esc_sql( 'wc-' . $s ), qwoo_paid_statuses() ) ) . "'";
        $skip = "'" . implode( "','", array_map( 'esc_sql', self::$customer_skip ) ) . "'";
        if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
            $t = OrderUtil::get_table_for_orders();
            return (array) $wpdb->get_results(
                "SELECT o.customer_id AS user_id, LOWER(o.billing_email) AS email, COUNT(*) AS orders, SUM(CASE WHEN o.status IN ($paid) THEN 1 ELSE 0 END) AS paid,
                    SUM(CASE WHEN o.status IN ($paid) THEN o.total_amount + COALESCE(r.refunded, 0) ELSE 0 END) AS spent,
                    MIN(o.date_created_gmt) AS first, MAX(o.date_created_gmt) AS last, MAX(o.id) AS last_order
                FROM $t o
                LEFT JOIN (SELECT parent_order_id, SUM(total_amount) AS refunded FROM $t WHERE type = 'shop_order_refund' GROUP BY parent_order_id) r ON r.parent_order_id = o.id
                WHERE o.type = 'shop_order' AND o.status NOT IN ($skip)
                GROUP BY o.customer_id, LOWER(o.billing_email)",
                ARRAY_A
            );
        }
        return (array) $wpdb->get_results(
            "SELECT CAST(COALESCE(cu.meta_value, 0) AS UNSIGNED) AS user_id, LOWER(COALESCE(em.meta_value, '')) AS email, COUNT(*) AS orders, SUM(CASE WHEN p.post_status IN ($paid) THEN 1 ELSE 0 END) AS paid,
                SUM(CASE WHEN p.post_status IN ($paid) THEN CAST(COALESCE(tot.meta_value, 0) AS DECIMAL(19,4)) + COALESCE(r.refunded, 0) ELSE 0 END) AS spent,
                MIN(p.post_date_gmt) AS first, MAX(p.post_date_gmt) AS last, MAX(p.ID) AS last_order
            FROM {$wpdb->posts} p
            LEFT JOIN {$wpdb->postmeta} cu ON cu.post_id = p.ID AND cu.meta_key = '_customer_user'
            LEFT JOIN {$wpdb->postmeta} em ON em.post_id = p.ID AND em.meta_key = '_billing_email'
            LEFT JOIN {$wpdb->postmeta} tot ON tot.post_id = p.ID AND tot.meta_key = '_order_total'
            LEFT JOIN (
                SELECT rp.post_parent, SUM(CAST(rm.meta_value AS DECIMAL(19,4))) AS refunded
                FROM {$wpdb->posts} rp JOIN {$wpdb->postmeta} rm ON rm.post_id = rp.ID AND rm.meta_key = '_order_total'
                WHERE rp.post_type = 'shop_order_refund' GROUP BY rp.post_parent
            ) r ON r.post_parent = p.ID
            WHERE p.post_type = 'shop_order' AND p.post_status NOT IN ($skip)
            GROUP BY user_id, email",
            ARRAY_A
        );
    }

    /** [ order id => { name, phone } ] from the billing details of these orders. */
    protected static function order_contacts( array $ids ) {
        global $wpdb;
        $ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
        if ( ! $ids ) {
            return [];
        }
        $in  = implode( ',', $ids );
        $out = [];
        if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
            $t = $wpdb->prefix . 'wc_order_addresses';
            foreach ( (array) $wpdb->get_results( "SELECT order_id, first_name, last_name, phone FROM $t WHERE address_type = 'billing' AND order_id IN ($in)", ARRAY_A ) as $r ) {
                $out[ (int) $r['order_id'] ] = [ 'name' => trim( $r['first_name'] . ' ' . $r['last_name'] ), 'phone' => (string) $r['phone'] ];
            }
            return $out;
        }
        $meta = [];
        foreach ( (array) $wpdb->get_results( "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ($in) AND meta_key IN ('_billing_first_name', '_billing_last_name', '_billing_phone')", ARRAY_A ) as $r ) {
            $meta[ (int) $r['post_id'] ][ $r['meta_key'] ] = (string) $r['meta_value'];
        }
        foreach ( $meta as $id => $m ) {
            $out[ $id ] = [ 'name' => trim( ( $m['_billing_first_name'] ?? '' ) . ' ' . ( $m['_billing_last_name'] ?? '' ) ), 'phone' => $m['_billing_phone'] ?? '' ];
        }
        return $out;
    }

    /**
     * A customer from a key: { key, account, user, email }. A guest key whose
     * email now belongs to an account gives that account.
     */
    protected static function find_customer( $key ) {
        $key  = (string) $key;
        $gone = self::error( 'qwoo_dashboard_not_found', 'This customer doesn\'t exist any more.', 404 );
        if ( preg_match( '/^u(\d{1,10})$/', $key, $m ) ) {
            $user = get_userdata( (int) $m[1] );
            if ( ! $user || ! array_intersect( self::$customer_roles, (array) $user->roles ) ) {
                return $gone;
            }
            return [ 'key' => 'u' . $user->ID, 'account' => true, 'user' => (int) $user->ID, 'email' => mb_strtolower( $user->user_email ) ];
        }
        if ( preg_match( '/^g(\d{1,10})$/', $key, $m ) ) {
            $order = qwoo_order( (int) $m[1] );
            $email = $order && $order->get_type() === 'shop_order' ? mb_strtolower( trim( $order->get_billing_email() ) ) : '';
            if ( $email === '' || $email === 'deleted@site.invalid' ) {
                return $gone;
            }
            $user = get_user_by( 'email', $email );
            if ( $user && array_intersect( self::$customer_roles, (array) $user->roles ) ) {
                return [ 'key' => 'u' . $user->ID, 'account' => true, 'user' => (int) $user->ID, 'email' => $email ];
            }
            return [ 'key' => $key, 'account' => false, 'user' => 0, 'email' => $email ];
        }
        if ( preg_match( '/^b(\d{1,10})$/', $key, $m ) && self::customer_bookings_table() !== '' ) {
            global $wpdb;
            $in    = "'" . implode( "','", self::$customer_booked ) . "'";
            $table = self::customer_bookings_table();
            $email = mb_strtolower( trim( (string) $wpdb->get_var( $wpdb->prepare( "SELECT email FROM $table WHERE id = %d AND status IN ($in)", (int) $m[1] ) ) ) ); // phpcs:ignore
            if ( $email === '' ) {
                return $gone;
            }
            $user = get_user_by( 'email', $email );
            if ( $user && array_intersect( self::$customer_roles, (array) $user->roles ) ) {
                return [ 'key' => 'u' . $user->ID, 'account' => true, 'user' => (int) $user->ID, 'email' => $email ];
            }
            return [ 'key' => $key, 'account' => false, 'user' => 0, 'email' => $email ];
        }
        if ( preg_match( '/^c(\d{1,10})$/', $key, $m ) ) {
            $row = Qwoo_Moved_Customers::get( (int) $m[1] );
            if ( ! $row ) {
                return $gone;
            }
            $user = $row['email'] !== '' ? get_user_by( 'email', $row['email'] ) : null;
            if ( $user && array_intersect( self::$customer_roles, (array) $user->roles ) ) {
                return [ 'key' => 'u' . $user->ID, 'account' => true, 'user' => (int) $user->ID, 'email' => $row['email'] ];
            }
            return [ 'key' => $key, 'account' => false, 'user' => 0, 'email' => $row['email'], 'moved' => (int) $row['id'], 'phone' => $row['phone'], 'name' => $row['name'], 'note' => (string) $row['note'] ];
        }
        return $gone;
    }

    /** A customer's orders, newest first: an account's own, plus any placed as a guest with its email. */
    protected static function customer_orders( array $customer, $limit = 100 ) {
        if ( $customer['email'] === '' && ! $customer['account'] ) {
            return []; // only a phone number: an empty email would match every order without one
        }
        $args   = [ 'type' => 'shop_order', 'limit' => $limit, 'orderby' => 'date', 'order' => 'DESC', 'status' => array_keys( qwoo_order_statuses() ) ];
        $orders = [];
        if ( $customer['account'] ) {
            foreach ( qwoo_orders( $args + [ 'customer_id' => $customer['user'] ] ) as $o ) {
                $orders[ $o->get_id() ] = $o;
            }
        }
        foreach ( qwoo_orders( $args + [ 'billing_email' => $customer['email'], 'customer_id' => 0 ] ) as $o ) {
            $orders[ $o->get_id() ] = $o;
        }
        uasort( $orders, static fn( $a, $b ) => $b->get_id() <=> $a->get_id() );
        return array_values( $limit > 0 ? array_slice( $orders, 0, $limit, true ) : $orders );
    }

    protected static function customer_full( array $customer ) {
        $orders = self::customer_orders( $customer );
        $groups = self::customer_groups( true );
        $stats  = $groups[ $customer['key'] ] ?? null;
        if ( ! $stats && ! $customer['account'] ) {
            // Any guest key gives the same customer: find the row by email.
            foreach ( $groups as $g ) {
                if ( ! $g['account'] && $customer['email'] !== '' && $g['email'] === $customer['email'] ) {
                    $stats = $g;
                    break;
                }
            }
        }
        $address = static function ( array $fields ) {
            $text = qwoo_formatted_address( $fields, "\n" );
            return trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES ) );
        };
        $fields = [ 'first_name', 'last_name', 'company', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ];

        if ( $customer['account'] && ! class_exists( 'WC_Customer' ) ) { // a website: the same user fields
            $meta     = static fn( $key ) => (string) get_user_meta( $customer['user'], $key, true );
            $billing  = [];
            $shipping = [];
            foreach ( $fields as $f ) {
                $billing[ $f ]  = $meta( 'billing_' . $f );
                $shipping[ $f ] = $meta( 'shipping_' . $f );
            }
            $user = get_userdata( $customer['user'] );
            $data = [
                'first_name' => $meta( 'first_name' ),
                'last_name'  => $meta( 'last_name' ),
                'name'       => trim( ( $meta( 'first_name' ) ?: $billing['first_name'] ) . ' ' . ( $meta( 'last_name' ) ?: $billing['last_name'] ) ),
                'phone'      => $meta( 'billing_phone' ),
                'registered' => $user ? (int) strtotime( $user->user_registered . ' UTC' ) : 0,
                'note'       => $meta( self::$customer_note_meta ),
                'countries'  => qwoo_countries(),
            ];
        } elseif ( $customer['account'] ) {
            $wc       = new WC_Customer( $customer['user'] );
            $billing  = [];
            $shipping = [];
            foreach ( $fields as $f ) {
                $billing[ $f ]  = (string) $wc->{"get_billing_$f"}();
                $shipping[ $f ] = (string) $wc->{"get_shipping_$f"}();
            }
            $first = $wc->get_first_name() ?: $wc->get_billing_first_name();
            $last  = $wc->get_last_name() ?: $wc->get_billing_last_name();
            $data  = [
                'first_name' => $wc->get_first_name(),
                'last_name'  => $wc->get_last_name(),
                'name'       => trim( $first . ' ' . $last ),
                'phone'      => $wc->get_billing_phone(),
                'registered' => $wc->get_date_created() ? $wc->get_date_created()->getTimestamp() : 0,
                'note'       => (string) get_user_meta( $customer['user'], self::$customer_note_meta, true ),
                'countries'  => qwoo_countries(),
            ];
        } else {
            // A guest: the latest order's details.
            $latest   = $orders[0] ?? null;
            $billing  = $latest ? $latest->get_address( 'billing' ) : [];
            $shipping = $latest && $latest->has_shipping_address() ? $latest->get_address( 'shipping' ) : [];
            $data     = [
                'name'       => $latest ? trim( $latest->get_billing_first_name() . ' ' . $latest->get_billing_last_name() ) : '',
                'phone'      => $latest ? $latest->get_billing_phone() : '',
                'registered' => 0,
                'note'       => self::guest_note( $customer['email'] ),
            ];
            // Someone who only booked: the details they gave with their latest booking.
            $booked = self::booking_people()[ $customer['email'] ] ?? null;
            if ( ! $latest && $booked ) {
                $data['name']   = $booked['name'];
                $data['phone']  = $booked['phone'];
                $data['booker'] = true;
            } elseif ( ! $latest && ! empty( $customer['moved'] ) ) {
                $data['name']  = $customer['name'];
                $data['phone'] = $customer['phone'];
                $data['moved'] = true;
                $data['own']   = (int) $customer['moved'] > Qwoo_Moved_Customers::OWN;
                if ( $customer['email'] === '' ) {
                    $data['note'] = $customer['note'];
                }
            }
        }
        if ( $data['note'] === '' && empty( $data['moved'] ) ) {
            $data['note'] = Qwoo_Moved_Customers::phone_note( (string) $data['phone'] ); // came with their number, before they ordered or booked
        }
        $open = count( array_filter( $orders, static fn( $o ) => in_array( $o->get_status(), self::$customer_open, true ) ) );
        return $data + [
            'key'           => $customer['key'],
            'account'       => $customer['account'],
            'email'         => $customer['email'],
            'billing'       => array_intersect_key( $billing, array_flip( $fields ) ) + array_fill_keys( $fields, '' ),
            'shipping'      => array_intersect_key( $shipping, array_flip( $fields ) ) + array_fill_keys( $fields, '' ),
            'billing_text'  => $billing ? $address( $billing ) : '',
            'shipping_text' => $shipping && array_filter( $shipping ) ? $address( $shipping ) : '',
            'stats'         => [
                'orders' => $stats['orders'] ?? 0,
                'paid'   => $stats['paid'] ?? 0, // paid orders, for the average
                'spent'  => $stats['spent'] ?? 0,
                'first'  => $stats['first'] ?? 0,
                'last'   => $stats['last'] ?? 0,
            ],
            'orders'        => array_map( [ static::class, 'order_summary' ], $orders ), // the shop's own method; no orders without it
            'bookings'      => self::customer_bookings( $customer ),
            'open_orders'   => $open,
            'currency'      => qwoo_currency(),
        ];
    }

    /** Digits, spaces, + ( ) - and . only; false otherwise. */
    protected static function clean_phone( $phone ) {
        $phone = trim( is_scalar( $phone ) ? (string) $phone : '' );
        if ( $phone === '' ) {
            return '';
        }
        return preg_match( '/^[\d\s+().\-]{3,30}$/', $phone ) ? $phone : false;
    }

    protected static function guest_note( $email ) {
        $notes = get_option( self::$customer_notes_key, [] );
        return is_array( $notes ) ? (string) ( $notes[ md5( $email ) ] ?? '' ) : '';
    }

    protected static function set_guest_note( $email, $note ) {
        $notes = get_option( self::$customer_notes_key, [] );
        $notes = is_array( $notes ) ? $notes : [];
        if ( $note === '' ) {
            unset( $notes[ md5( $email ) ] );
        } else {
            $notes[ md5( $email ) ] = $note;
            $notes                  = array_slice( $notes, -5000, null, true );
        }
        update_option( self::$customer_notes_key, $notes, false );
    }
}
