<?php
/**
 * The 15-minute job's sign of life (2026-12-24: the job had crashed silently for a month and no booking reminder went
 * out). The job notes that it started and that it finished; status() tells the platform (dashboard action 'job_pulse',
 * asked every hour by QP_Job_Watch) when that was, what went wrong and what should have been sent by now and wasn't.
 * Counts only: no names, addresses or message texts leave the store.
 */

defined( 'ABSPATH' ) || exit;

class Qwoo_Job_Pulse {

    const OPTION = 'qwoo_job_pulse'; // { since, start, done, ran, errors: { part: { at, text } } }
    const GRACE  = 45 * MINUTE_IN_SECONDS; // three runs late

    private static function get(): array {
        $p = get_option( self::OPTION, [] );
        return is_array( $p ) ? $p : [];
    }

    private static function set( array $change ): void {
        update_option( self::OPTION, $change + self::get(), false );
    }

    /** The hosting account's job: before and after its run (a visit's run doesn't count here). */
    public static function started(): void { self::set( [ 'start' => time() ] ); }
    public static function finished(): void { self::set( [ 'done' => time() ] ); }

    /** Any run ended: the hosting account's job, a visit's, or one the platform asked for. */
    public static function ran(): void { self::set( [ 'ran' => time() ] ); }

    /**
     * The platform's clock asks for a run when the hosting account's own job is silent (2026-12-30: on newer stores it never
     * started). Nothing happens when a run ended a moment ago.
     */
    public static function kick(): void {
        $p = self::get();
        if ( max( (int) ( $p['done'] ?? 0 ), (int) ( $p['ran'] ?? 0 ) ) < time() - 12 * MINUTE_IN_SECONDS ) Qwoo_Push_Engine::spawn_soon();
    }

    /** One part of a run failed (the others went on). */
    public static function failed( string $part, Throwable $e ): void {
        error_log( '[qwoo push] ' . $part . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() );
        $errors = (array) ( self::get()['errors'] ?? [] );
        $errors[ $part ] = [ 'at' => time(), 'text' => get_class( $e ) . ' in ' . basename( $e->getFile() ) . ':' . $e->getLine() ];
        self::set( [ 'errors' => array_slice( $errors, -10, null, true ) ] );
    }

    /** What the platform reads. */
    public static function status(): array {
        $p = self::get();
        if ( empty( $p['since'] ) ) {
            $p['since'] = time();
            self::set( [ 'since' => $p['since'] ] );
        }
        $errors = array_filter( (array) ( $p['errors'] ?? [] ), static fn( $e ) => (int) ( $e['at'] ?? 0 ) > time() - 2 * HOUR_IN_SECONDS );
        return [
            'now'    => time(),
            'since'  => (int) $p['since'],
            'start'  => (int) ( $p['start'] ?? 0 ),
            'done'   => (int) ( $p['done'] ?? 0 ),
            'ran'    => (int) ( $p['ran'] ?? 0 ),
            'errors' => array_map( static fn( $e ) => (string) ( $e['text'] ?? '' ), $errors ),
            'late'   => self::late(),
        ];
    }

    /** What should have gone out more than GRACE ago: { what: how many }. */
    public static function late(): array {
        global $wpdb;
        $by  = gmdate( 'Y-m-d H:i:s', time() - self::GRACE );
        $out = [];
        $add = static function ( string $what, callable $count ) use ( &$out ) {
            try {
                $n = (int) $count();
                if ( $n > 0 ) $out[ $what ] = $n;
            } catch ( Throwable $e ) {
                $out[ $what . '_check' ] = 1; // the check itself failed: worth a look too
                error_log( '[qwoo pulse] ' . $what . ': ' . $e->getMessage() );
            }
        };
        $count = static fn( string $table, string $where ) => $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE $where", $by ) );
        $quiet = $wpdb->suppress_errors( true ); // a table that isn't made yet has nothing late
        $add( 'push', static fn() => $count( Qwoo_Push_Engine::log_table(), "status = 'wait' AND send_at <= %s" ) );
        $add( 'push_send', static fn() => count( array_filter( Qwoo_Push::sends(), static fn( $s ) => ( $s['status'] ?? '' ) === 'scheduled' && (int) ( $s['send_at'] ?? 0 ) <= time() - self::GRACE ) ) );
        if ( Qwoo_Automations::allowed() ) $add( 'automation', static fn() => $count( Qwoo_Automations::table(), "status = 'wait' AND next_at <= %s" ) );
        if ( ! Qwoo_Platform_Dashboard::is_free_plan() ) $add( 'email', static fn() => $count( Qwoo_Email_Marketing::campaigns_table(), "kind = 'campaign' AND status = 'scheduled' AND send_at <= %s" ) );
        if ( QWOO_HAS_SHOP ) $add( 'gift_card', static fn() => $count( Qwoo_Gift_Cards::cards_table(), "status = 'scheduled' AND attempts < 5 AND send_at <= %s" ) );
        if ( Qwoo_Webhooks::allowed() ) $add( 'webhook', static fn() => $count( Qwoo_Webhooks::table(), "status = 'wait' AND next_at <= %s" ) );
        if ( QWOO_HAS_SHOP ) $add( 'back_in_stock', static fn() => $count( Qwoo_Back_In_Stock::table(), 'due_at IS NOT NULL AND due_at <= %s' ) );
        if ( QWOO_HAS_SHOP ) $add( 'subscription', static function () {
            $next = (int) Qwoo_Subscriptions::next_due();
            return $next && $next < time() - self::GRACE ? 1 : 0;
        } );
        $add( 'booking_reminder', static fn() => Qwoo_Appointments::late_reminders( self::GRACE ) );
        $wpdb->suppress_errors( $quiet );
        return $out;
    }
}
