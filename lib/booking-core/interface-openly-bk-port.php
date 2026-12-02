<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * What Openly_Bk needs from where it runs: a store (Qwoo_Bk_Store_Port, one business per site)
 * or the platform (one port per bookings business). Shared file: edit it in qwoo-core-platform
 * lib/booking-core only (qwoo-dev/tools/sync-booking-core.mjs copies it to the platform).
 *
 * Tenant isolation: everything the engine reads or writes goes through table() + t() + insert();
 * a port for several businesses must make t() match only its own rows and insert() stamp them.
 */
interface Openly_Bk_Port {

    /* ---- data ---- */

    /** The full table name of 'services' | 'bookings' | 'staff' | 'slots'. */
    public function table( string $name ): string;

    /**
     * The tenant predicate put in place of {T} in every engine query, as literal SQL with no
     * placeholders and no %: "1=1" for a store, "store_id = 42" for one platform business.
     */
    public function t(): string;

    /** Adds one row (the port adds its tenant column); the new id (0 when it failed). */
    public function insert( string $name, array $row ): int;

    /**
     * Adds several rows in one statement (slots): $cols names, $formats per column (%s / %d),
     * $rows lists of values. False when it failed (a taken unit: the primary key said no).
     */
    public function insert_many( string $name, array $cols, array $formats, array $rows ): bool;

    /** Makes or updates the tables. */
    public function install(): void;

    /** Stored values: 'settings' (the raw settings array), 'calendar' ({ connected, provider, email, invite, error }), 'busy_gen' (int). Null when unset. */
    public function get( string $key );

    public function set( string $key, $value ): void;

    /** One writer at a time while units are checked and taken (waits up to ~3 s); false = busy. */
    public function lock(): bool;

    public function unlock(): void;

    /**
     * The business: 'tz' (DateTimeZone), 'tz_name', 'tz_unset' (bool), 'lang' ('he', 'en'…),
     * 'name', 'currency', 'decimals', 'country', 'address', 'contact' ([ phone, email ]),
     * 'owner_email', 'front' (the storefront address, no slash at the end), 'owner_base' (the
     * dashboard's address), 'feed_base' (the subscribe feed's address, no query).
     */
    public function profile( string $key );

    /** The plan includes appointments. */
    public function allows(): bool;

    /** How many active staff the plan allows (0 = no limit). */
    public function staff_limit(): int;

    /* ---- messages ---- */

    /** Emails can be sent here. */
    public function can_mail(): bool;

    /** The owner's own recipients for a team email (store emails → To), may be empty. */
    public function mail_to( string $id ): array;

    /** Sends one booking email ($files: [ file name => text ] attachments, the .ics). */
    public function mail( string $id, string $to, string $subject, array $args, array $files ): void;

    /** Text messages can go out (SMS / WhatsApp through the platform). */
    public function has_messages(): bool;

    /** Sends one phone message; the platform's answer ({ sent } or { error }), or anything else when it couldn't be reached. */
    public function sms( array $payload );

    /** Connected calendars can be asked. */
    public function has_calendar(): bool;

    /** A calendar call (do: busy / write / delete); the platform's answer, or anything else when unreachable. */
    public function calendar( array $payload, int $timeout );

    /** The owner's phone alert for a new booking or a request. */
    public function alert( int $booking_id, string $name, string $text ): void;

    /** A booking's status changed (automations, webhooks): requested, confirmed, declined, cancelled, done… */
    public function booking_event( array $b, string $status ): void;

    /** The settings were saved. */
    public function settings_saved(): void;

    /** A service was saved / is about to be deleted (a store keeps a product behind it). */
    public function service_saved( array $svc ): void;

    public function service_deleted( array $svc ): void;

    /* ---- payments ---- */

    /**
     * The booking's payment: 'paid' → bool (paid in full or deposit), 'refund' (args reason,
     * failed: a sprintf text noted when the refund fails), 'note' (args text: a note on the payment).
     */
    public function pay( string $op, array $b, array $args = [] );

    /** An amount as text, in the currency given. */
    public function money( float $amount, string $currency ): string;

    /* ---- the rest ---- */

    public function cache_get( string $key );

    public function cache_set( string $key, $value, int $ttl ): void;

    /** True when $action went over $max in $seconds (a rate limit). */
    public function limit( string $action, int $max, int $seconds ): bool;

    /** The key for HMACs: 'manage' (booking links), 'reply' (WhatsApp buttons), 'ip' (holds per visitor). */
    public function secret( string $purpose ): string;

    /** The visitor's IP address ('' when unknown). */
    public function client_ip(): string;

    /** The signed-in customer (0 = a guest). */
    public function customer_id(): int;

    /** The customer account with this email (0 = none). */
    public function customer_by_email( string $email ): int;

    /** A media item: its address in a size, and whether it is a picture. */
    public function image_url( int $id, string $size ): string;

    public function is_image( int $id ): bool;

    /** Product categories a service can be shown in ([ { id, name } ]; none without a shop). */
    public function categories(): array;
}
