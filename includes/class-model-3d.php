<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * A product's 3D model (2026-12-07, plans/3d-sections.md, the shared contract).
 *
 * Product meta _qwoo_model_3d = { id: media id of the .glb, poster_id: media id of the still picture (or 0),
 * size, made_by (hunyuan | tripo | trellis | upload), made_at }. Addresses are never stored: they're read from the
 * media items each time, so a moved store or a deleted file never leaves a broken link (a deleted .glb = no model).
 *
 * The dashboard makes the model (yallaflow-ai, fal.ai), shrinks it in the owner's browser and uploads the .glb
 * (Qwoo_Media_Support::FILE_TYPES, model/gltf-binary) and the poster to Media, then saves the pair here
 * (action product_model_3d, or product_save with model_3d). The storefront reads extensions.qwoo.model_3d =
 * { url, poster } (null when none).
 */
class Qwoo_Model_3d {

    const META = '_qwoo_model_3d';
    const MIME = 'model/gltf-binary';
    const MAKERS = [ 'hunyuan', 'tripo', 'trellis', 'upload' ];

    /** The saved model with fresh addresses, or null. */
    public static function get( int $product_id ): ?array {
        $m = get_post_meta( $product_id, self::META, true );
        if ( ! is_array( $m ) || empty( $m['id'] ) ) return null;
        $id = (int) $m['id'];
        if ( get_post_type( $id ) !== 'attachment' || get_post_mime_type( $id ) !== self::MIME ) return null;
        $url = (string) wp_get_attachment_url( $id );
        if ( $url === '' ) return null;
        $poster_id  = (int) ( $m['poster_id'] ?? 0 );
        $poster_url = $poster_id && wp_attachment_is_image( $poster_id ) ? (string) wp_get_attachment_image_url( $poster_id, 'large' ) : '';
        $path = (string) get_attached_file( $id );
        return [
            'id'         => $id,
            'url'        => $url,
            'poster_id'  => $poster_url !== '' ? $poster_id : 0,
            'poster_url' => $poster_url,
            'size'       => $path !== '' && is_file( $path ) ? (int) filesize( $path ) : (int) ( $m['size'] ?? 0 ),
            'made_by'    => (string) ( $m['made_by'] ?? '' ),
            'made_at'    => (int) ( $m['made_at'] ?? 0 ),
        ];
    }

    public static function for_editor( WC_Product $p ): array {
        return [ 'model_3d' => self::get( $p->get_id() ) ];
    }

    /** What the storefront reads: { url, poster } or null. */
    public static function for_storefront( WC_Product $p ): ?array {
        $m = self::get( $p->get_id() );
        return $m ? [ 'url' => $m['url'], 'poster' => $m['poster_url'] ] : null;
    }

    /** A save from the dashboard: only when model_3d was sent (null / empty = remove). True or an error message. */
    public static function save( WC_Product $p, array $f ) {
        if ( ! array_key_exists( 'model_3d', $f ) ) return true;
        return self::set( $p->get_id(), $f['model_3d'] );
    }

    /** Sets (or with an empty value removes) a product's model. True or an owner-facing error message. */
    public static function set( int $product_id, $value ) {
        if ( ! is_array( $value ) || empty( $value['id'] ) ) {
            delete_post_meta( $product_id, self::META );
            return true;
        }
        $id = absint( $value['id'] );
        if ( get_post_type( $id ) !== 'attachment' || get_post_mime_type( $id ) !== self::MIME ) {
            return 'This 3D model isn\'t in your Media. Upload it again.';
        }
        $poster = absint( $value['poster_id'] ?? 0 );
        if ( $poster && ! wp_attachment_is_image( $poster ) ) $poster = 0;
        $by   = sanitize_key( (string) ( $value['made_by'] ?? '' ) );
        $path = (string) get_attached_file( $id );
        update_post_meta( $product_id, self::META, [
            'id'        => $id,
            'poster_id' => $poster,
            'size'      => $path !== '' && is_file( $path ) ? (int) filesize( $path ) : 0,
            'made_by'   => in_array( $by, self::MAKERS, true ) ? $by : 'upload',
            'made_at'   => time(),
        ] );
        return true;
    }

    /** For the store copy file: the media ids as package media (Qwoo_Store_Package::image), or null. */
    public static function export_product( int $product_id, callable $image ): ?array {
        $m = self::get( $product_id );
        if ( ! $m ) return null;
        $model = $image( $m['id'] );
        if ( ! $model ) return null;
        return [ 'model' => $model, 'poster' => $m['poster_id'] ? $image( $m['poster_id'] ) : null, 'made_by' => $m['made_by'] ];
    }
}
