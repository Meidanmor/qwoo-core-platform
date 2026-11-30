<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Connection to the store platform (stores created by the qwoo-platform
 * plugin). The platform's setup script saves `qwoo_platform_connection`:
 *
 *   platform_url  https://platform.example
 *   store_id      this store's id on the platform
 *   publish_key   'gcm:...' (AES-256-GCM with sha256(AUTH_KEY), the same
 *                 format as the keys in qwoo_api_keys)
 *   repo          "Org/store-acme", this store's content repo
 *
 * When it's present:
 *   - publishing gets a short-lived GitHub token from the platform that
 *     only works on this store's content repo (github_settings()), instead
 *     of a token saved in Technical Settings;
 *   - pushes to the content repo redeploy the storefront through a
 *     webhook the platform added to that repo (nothing to do here);
 *   - the platform can run the starter-template import and apply the
 *     owner's branding (REST routes below);
 *   - emails are sent by the platform (relay_mail): this site's own mail
 *     often can't reach inboxes (free hosting subdomains, an owner's Gmail
 *     address as sender). If the platform can't be reached, WordPress
 *     sends the email itself as before.
 *
 * Stores without it (like the original Aura site) keep using the GitHub
 * settings from Technical Settings, unchanged.
 *
 * Requests between the platform and the store use the X-Qwoo-Platform-Key
 * header rather than Authorization, which some shared hosts strip before
 * it reaches PHP.
 */
class Qwoo_Platform_Connection {

    const OPTION          = 'qwoo_platform_connection';
    const TOKEN_TRANSIENT = 'qwoo_platform_gh_token';
    const KEY_HEADER      = 'X-Qwoo-Platform-Key';

    /** @var array|null Token for this request. */
    private static $token = null;

    public static function init() {
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
        add_filter( 'pre_wp_mail', [ __CLASS__, 'relay_mail' ], 10, 2 );
    }

    /**
     * Hands an email to the platform (POST /stores/{id}/mail). Returns true
     * when the platform sent it, or null to let WordPress send it itself
     * (not connected, attachments the platform doesn't take, the platform
     * unreachable or refusing). Small calendar, PDF and picture files go along.
     */
    public static function relay_mail( $result, $atts ) {
        if ( $result !== null || get_option( 'qwoo_platform_mail', 'yes' ) !== 'yes' ) {
            return $result;
        }
        $files = self::attachments( $atts['attachments'] ?? [] );
        if ( $files === null ) {
            return null;
        }
        $c = self::get();
        if ( ! $c ) {
            return null;
        }

        $mail = [ 'to' => self::addresses( $atts['to'] ?? [] ), 'cc' => [], 'bcc' => [], 'reply_to' => '' ];
        $type = '';
        $headers = $atts['headers'] ?? [];
        foreach ( is_array( $headers ) ? $headers : explode( "\n", str_replace( "\r\n", "\n", (string) $headers ) ) as $line ) {
            if ( strpos( (string) $line, ':' ) === false ) {
                continue;
            }
            [ $name, $value ] = array_map( 'trim', explode( ':', (string) $line, 2 ) );
            switch ( strtolower( $name ) ) {
                case 'content-type':
                    $type = strtolower( trim( explode( ';', $value )[0] ) );
                    break;
                case 'cc':
                case 'bcc':
                    $mail[ strtolower( $name ) ] = array_merge( $mail[ strtolower( $name ) ], self::addresses( $value ) );
                    break;
                case 'reply-to':
                    $mail['reply_to'] = self::addresses( $value )[0] ?? '';
                    break;
                // What the email is (gc-<id>: a gift card): Resend tells the platform when it's delivered or bounces.
                case 'x-qwoo-tag':
                    if ( preg_match( '/^[a-z0-9_-]{1,40}$/', $value ) ) $mail['tag'] = $value;
                    break;
            }
        }
        if ( ! $mail['to'] ) {
            return null;
        }
        // WooCommerce sets the sender and the format with filters while it sends.
        $type             = $type ?: (string) apply_filters( 'wp_mail_content_type', 'text/plain' );
        $mail['html']     = $type === 'text/html';
        $mail['from_name'] = (string) apply_filters( 'wp_mail_from_name', get_bloginfo( 'name' ) );
        if ( $mail['reply_to'] === '' ) {
            $from             = (string) apply_filters( 'wp_mail_from', (string) get_option( 'woocommerce_email_from_address', '' ) );
            $mail['reply_to'] = is_email( $from ) ? $from : '';
        }
        $mail['subject'] = (string) ( $atts['subject'] ?? '' );
        $mail['body']    = (string) ( $atts['message'] ?? '' );
        if ( $files ) {
            $mail['attachments'] = $files;
        }

        $sent = self::call( $c, 'mail', $mail, 15 );
        // One more try when the platform couldn't be reached or its server was busy (502 / 503 / 504), before WordPress
        // sends by itself (that mail has no DKIM and is mostly lost: the owner's first test email of 2026-11-29 never
        // came, the resend did). A timeout is tried again only for a test email (a second copy of an order email is worse).
        if ( $sent === null && ( self::$last_fail === 'connect' || self::$last_fail === 'busy' || ( self::$last_fail === 'timeout' && strpos( $mail['subject'], '[Test]' ) === 0 ) ) ) {
            sleep( 1 );
            $sent = self::call( $c, 'mail', $mail, 20 );
        }
        if ( $sent === null ) {
            return null; // logged by call(); WordPress tries itself
        }
        do_action( 'wp_mail_succeeded', $atts );
        return true;
    }

    /**
     * The email's files for the platform: [ { filename, content (base64) } ],
     * or null when one can't go (too many, too big, a type it doesn't take).
     */
    private static function attachments( $paths ) {
        $paths = is_array( $paths ) ? array_filter( $paths ) : array_filter( explode( "
", str_replace( ',', "
", (string) $paths ) ) );
        if ( ! $paths ) {
            return [];
        }
        if ( count( $paths ) > 3 ) {
            return null;
        }
        $out = [];
        foreach ( $paths as $name => $path ) {
            $path = (string) $path;
            $file = is_string( $name ) && $name !== '' ? $name : basename( $path );
            if ( ! preg_match( '/\.(ics|pdf|png|jpe?g)$/i', $file ) || ! is_readable( $path ) || filesize( $path ) > 524288 ) {
                return null;
            }
            $out[] = [ 'filename' => sanitize_file_name( $file ), 'content' => base64_encode( (string) file_get_contents( $path ) ) ];
        }
        return $out;
    }

    /** Email addresses from "a@b.c, Name <d@e.f>" or a list of them. */
    private static function addresses( $value ) {
        $out = [];
        foreach ( is_array( $value ) ? $value : explode( ',', (string) $value ) as $part ) {
            $part = trim( (string) $part );
            if ( preg_match( '/<([^>]+)>/', $part, $m ) ) {
                $part = $m[1];
            }
            $part = sanitize_email( $part );
            if ( is_email( $part ) ) {
                $out[] = $part;
            }
        }
        return $out;
    }

    /** The connection with the publish key decrypted, or null when not connected. */
    public static function get() {
        $c = get_option( self::OPTION );
        if ( ! is_array( $c ) || empty( $c['platform_url'] ) || empty( $c['store_id'] ) ) {
            return null;
        }
        $key = self::decrypt( (string) ( $c['publish_key'] ?? '' ) );
        if ( $key === '' ) {
            return null;
        }
        $c['publish_key'] = $key;
        return $c;
    }

    public static function is_connected() {
        return self::get() !== null;
    }

    /**
     * Where and how to push published files:
     * [ 'owner' => ..., 'repo' => ..., 'token' => ..., 'branch' => ... ], or null.
     */
    public static function github_settings() {
        $c = self::get();

        if ( ! $c ) {
            $owner = Qwoo_Technical_Settings::get_key( 'GITHUB_REPO_OWNER' );
            $repo  = Qwoo_Technical_Settings::get_key( 'GITHUB_REPO_NAME' );
            $token = Qwoo_Technical_Settings::get_key( 'GITHUB_TOKEN' );
            if ( empty( $owner ) || empty( $repo ) || empty( $token ) ) {
                return null;
            }
            return [
                'owner'  => $owner,
                'repo'   => $repo,
                'token'  => $token,
                'branch' => Qwoo_Technical_Settings::get_key( 'GITHUB_BRANCH' ) ?: 'main',
            ];
        }

        $t = self::token( $c );
        if ( ! $t ) {
            return null;
        }
        return [ 'owner' => $t['owner'], 'repo' => $t['repo'], 'token' => $t['token'], 'branch' => $t['branch'] ];
    }

    /** A GitHub token from the platform, cached until shortly before it expires. */
    private static function token( array $c ) {
        if ( self::$token && self::$token['expires'] > time() + 120 ) {
            return self::$token;
        }

        $cached = get_transient( self::TOKEN_TRANSIENT );
        if ( is_array( $cached ) && ( $cached['expires'] ?? 0 ) > time() + 120 ) {
            $plain = self::decrypt( (string) ( $cached['token'] ?? '' ) );
            if ( $plain !== '' ) {
                $cached['token'] = $plain;
                return self::$token = $cached;
            }
        }

        $res = self::call( $c, 'github-token' );
        if ( ! $res || empty( $res['token'] ) || empty( $res['owner'] ) || empty( $res['repo'] ) ) {
            return null;
        }

        $expires = strtotime( (string) ( $res['expires_at'] ?? '' ) ) ?: time() + 1800;
        $token   = [
            'token'   => (string) $res['token'],
            'owner'   => (string) $res['owner'],
            'repo'    => (string) $res['repo'],
            'branch'  => (string) ( $res['branch'] ?? 'main' ),
            'expires' => $expires,
        ];
        set_transient( self::TOKEN_TRANSIENT, [ 'token' => self::encrypt( $token['token'] ) ] + $token, max( 60, $expires - time() - 120 ) );
        return self::$token = $token;
    }

    /** POSTs to this store's platform API when connected (e.g. owner-alert); the answer, or null. */
    public static function post( $action, array $body = [], $timeout = 20 ) {
        $c = self::get();
        return $c ? self::call( $c, $action, $body, $timeout ) : null;
    }

    /** POSTs to this store's platform API; the decoded JSON answer, or null. */
    /**
     * A batch of marketing emails, through the platform (QP_Marketing_Mail). Returns its
     * answer: { sent } or { limit: true } or { error }; null when it can't be reached.
     */
    public static function marketing_send( array $body ) {
        $c = self::get();
        return $c ? self::call( $c, 'marketing-mail', $body, 40 ) : null;
    }

    /** Why the last call failed: connect | timeout | busy (502-504) | other. */
    private static $last_fail = '';

    private static function call( array $c, $action, array $body = [], $timeout = 20 ) {
        self::$last_fail = '';
        $url = rtrim( $c['platform_url'], '/' ) . '/wp-json/qwoo-platform/v1/stores/' . (int) $c['store_id'] . '/' . $action;

        $response = wp_remote_post( $url, [
            'timeout' => $timeout,
            'headers' => [
                self::KEY_HEADER => $c['publish_key'],
                'Content-Type'   => 'application/json',
            ],
            'body'    => wp_json_encode( $body ),
        ] );

        if ( is_wp_error( $response ) ) {
            $msg             = $response->get_error_message();
            self::$last_fail = stripos( $msg, 'timed out' ) !== false || stripos( $msg, 'cURL error 28' ) !== false ? 'timeout' : 'connect';
            error_log( "Qwoo platform {$action} failed: " . $msg );
            return null;
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        if ( $code < 200 || $code >= 300 ) {
            self::$last_fail = in_array( $code, [ 502, 503, 504 ], true ) ? 'busy' : 'other';
            error_log( "Qwoo platform {$action} returned {$code}." );
            return null;
        }
        $data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        return is_array( $data ) ? $data : [];
    }

    /* ---------------- REST: called by the platform ---------------- */

    public static function register_routes() {
        // The 'qwoo' namespace also requires the proxy secret (see
        // Qwoo_Technical_Settings::enforce_proxy_secret), which the platform has.
        register_rest_route( 'qwoo/v1', '/platform/import-template', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'rest_import_template' ],
            'permission_callback' => [ __CLASS__, 'rest_authorized' ],
        ] );
        register_rest_route( 'qwoo/v1', '/platform/apply-branding', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'rest_apply_branding' ],
            'permission_callback' => [ __CLASS__, 'rest_authorized' ],
        ] );
    }

    public static function rest_authorized( WP_REST_Request $request ) {
        $c     = self::get();
        $given = (string) $request->get_header( 'x_qwoo_platform_key' );
        return $c && $given !== '' && hash_equals( $c['publish_key'], $given );
    }

    public static function rest_import_template() {
        $result = Shop_Settings_Builder::import_template_step();
        if ( ! empty( $result['error'] ) ) {
            return new WP_REST_Response( $result, 500 );
        }
        return rest_ensure_response( $result );
    }

    /** The owner's colors, logo and icon from the platform's signup (JSON body). */
    public static function rest_apply_branding( WP_REST_Request $request ) {
        $result = Shop_Settings_Builder::apply_platform_branding( (array) $request->get_json_params() );
        if ( ! empty( $result['error'] ) ) {
            return new WP_REST_Response( $result, 500 );
        }
        return rest_ensure_response( $result );
    }

    /* ---------------- encryption (same format as qwoo_api_keys) ---------------- */

    private static function aes_key() {
        if ( ! defined( 'AUTH_KEY' ) || AUTH_KEY === '' || strpos( AUTH_KEY, 'put your unique phrase here' ) !== false ) {
            return false;
        }
        return hash( 'sha256', AUTH_KEY, true );
    }

    private static function encrypt( $value ) {
        $key = self::aes_key();
        if ( $value === '' || $key === false ) return '';
        $iv     = random_bytes( 12 );
        $tag    = '';
        $cipher = openssl_encrypt( $value, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16 );
        return $cipher === false ? '' : 'gcm:' . base64_encode( $iv . $tag . $cipher );
    }

    private static function decrypt( $value ) {
        $key = self::aes_key();
        if ( $key === false || strpos( $value, 'gcm:' ) !== 0 ) return '';
        $raw = base64_decode( substr( $value, 4 ), true );
        if ( $raw === false || strlen( $raw ) < 29 ) return '';
        $plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
        return $plain === false ? '' : $plain;
    }
}

Qwoo_Platform_Connection::init();
