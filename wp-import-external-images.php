<?php
/**
 * Plugin Name:       WP Import External Images
 * Plugin URI:        https://github.com/Azanumer/wp-import-external-images
 * Description:       Finds hotlinked (externally hosted) images in your posts, downloads them into the Media Library, and rewrites the URLs to local ones — so a dead image host can never break your content.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Azanumer
 * Author URI:        https://github.com/Azanumer
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-import-external-images
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'WIEI_VERSION', '1.0.0' );
define( 'WIEI_MAP_OPTION', 'wiei_url_map' );       // md5(source URL) => attachment ID.
define( 'WIEI_REPORT_OPTION', 'wiei_last_report' ); // Last import run summary.

/**
 * Post types to scan. Filter: wiei_post_types.
 *
 * @return string[]
 */
function wiei_post_types() {
    return apply_filters( 'wiei_post_types', array( 'post', 'page' ) );
}

/**
 * Maximum file size (bytes) accepted for a download. Filter: wiei_max_file_size.
 *
 * @return int
 */
function wiei_max_file_size() {
    return (int) apply_filters( 'wiei_max_file_size', 10 * MB_IN_BYTES );
}

/**
 * Hosts to always skip. Filter: wiei_skip_hosts.
 *
 * @return string[]
 */
function wiei_skip_hosts() {
    return apply_filters( 'wiei_skip_hosts', array() );
}

/**
 * How many posts one import request processes before redirecting to the next batch.
 * Filter: wiei_batch_size.
 *
 * @return int
 */
function wiei_batch_size() {
    return max( 1, (int) apply_filters( 'wiei_batch_size', 10 ) );
}

/**
 * Extract external image URLs from HTML content.
 *
 * An image is "external" when its src is an absolute http(s) URL whose host differs
 * from the site's own host (and isn't in the skip list). data: URLs and relative
 * paths are local by definition and ignored. Duplicates are removed, order kept.
 *
 * @param string $content Post content.
 * @return string[] External image URLs.
 */
function wiei_find_external_images( $content ) {
    $home_host = (string) parse_url( home_url(), PHP_URL_HOST );
    $skip      = array_map( 'strtolower', wiei_skip_hosts() );
    $found     = array();

    if ( ! preg_match_all( '#<img[^>]+src=["\'](https?://[^"\']+)["\']#i', $content, $matches ) ) {
        return array();
    }

    foreach ( $matches[1] as $url ) {
        $host = strtolower( (string) parse_url( $url, PHP_URL_HOST ) );
        if ( '' === $host || $host === strtolower( $home_host ) || in_array( $host, $skip, true ) ) {
            continue;
        }
        if ( ! isset( $found[ $url ] ) ) {
            $found[ $url ] = true;
        }
    }

    return array_keys( $found );
}

/**
 * Find every post (in the scanned post types) that contains at least one external image.
 *
 * @return array<int, array{title: string, images: string[]}> Post ID => title + image list.
 */
function wiei_scan_posts() {
    global $wpdb;

    $types        = wiei_post_types();
    $placeholders = implode( ',', array_fill( 0, count( $types ), '%s' ) );
    // LIKE pattern as a bound argument: a literal "%src" inside the query string
    // would be misread by $wpdb->prepare() as a %s placeholder.
    $like  = '%' . $wpdb->esc_like( '<img' ) . '%src="http%';
    $query = $wpdb->prepare(
        "SELECT ID, post_title, post_content FROM {$wpdb->posts}
         WHERE post_type IN ($placeholders)
         AND post_status IN ('publish', 'draft', 'pending', 'private')
         AND post_content LIKE %s
         ORDER BY ID ASC",
        array_merge( $types, array( $like ) )
    );
    $posts  = $wpdb->get_results( $query );
    $result = array();

    foreach ( $posts as $post ) {
        $images = wiei_find_external_images( $post->post_content );
        if ( ! empty( $images ) ) {
            $result[ (int) $post->ID ] = array(
                'title'  => $post->post_title,
                'images' => $images,
            );
        }
    }

    return $result;
}

/**
 * Download one external image into the Media Library and return its attachment ID.
 *
 * Already-imported URLs are re-used from the stored map (md5 => attachment ID), so
 * the same hotlinked image is never downloaded twice. Returns a WP_Error on failure.
 *
 * @param string $url     External image URL.
 * @param int    $post_id Post the image will be attached to.
 * @return int|WP_Error Attachment ID, or WP_Error.
 */
function wiei_import_image( $url, $post_id ) {
    $map = get_option( WIEI_MAP_OPTION, array() );
    $key = md5( $url );

    if ( isset( $map[ $key ] ) && get_post( (int) $map[ $key ] ) ) {
        return (int) $map[ $key ];
    }

    $response = wp_remote_get(
        $url,
        array(
            'timeout'     => 20,
            'redirection' => 3,
            'headers'     => array(
                'User-Agent' => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . home_url(),
            ),
        )
    );

    if ( is_wp_error( $response ) ) {
        return $response;
    }

    if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
        return new WP_Error( 'wiei_http', sprintf( __( 'HTTP %d downloading %s', 'wp-import-external-images' ), (int) wp_remote_retrieve_response_code( $response ), $url ) );
    }

    $content_type = (string) wp_remote_retrieve_header( $response, 'content-type' );
    if ( 0 !== strpos( $content_type, 'image/' ) ) {
        return new WP_Error( 'wiei_not_image', sprintf( __( '%s is not an image (Content-Type: %s)', 'wp-import-external-images' ), $url, $content_type ) );
    }

    $body = wp_remote_retrieve_body( $response );
    if ( strlen( $body ) > wiei_max_file_size() ) {
        return new WP_Error( 'wiei_too_large', sprintf( __( '%s exceeds the %d MB size limit', 'wp-import-external-images' ), $url, (int) ( wiei_max_file_size() / MB_IN_BYTES ) ) );
    }

    // Derive a safe filename from the URL path; fall back to a hash-based name.
    $path     = (string) parse_url( $url, PHP_URL_PATH );
    $basename = sanitize_file_name( basename( $path ) );
    if ( '' === $basename || false === strpos( $basename, '.' ) ) {
        $ext      = ( 'image/jpeg' === $content_type ) ? 'jpg' : substr( $content_type, 6 );
        $basename = 'external-' . substr( $key, 0, 8 ) . '.' . sanitize_key( $ext );
    }

    $tmp = wp_tempnam( $basename );
    if ( false === $tmp ) {
        return new WP_Error( 'wiei_temp', __( 'Could not create a temporary file.', 'wp-import-external-images' ) );
    }
    file_put_contents( $tmp, $body ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

    require_once ABSPATH . 'wp-admin/includes/image.php';
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/media.php';

    $attachment_id = media_handle_sideload(
        array(
            'name'     => $basename,
            'tmp_name' => $tmp,
        ),
        $post_id,
        basename( $path )
    );

    // media_handle_sideload() deletes the temp file itself on success; on failure it may not.
    if ( file_exists( $tmp ) ) {
        unlink( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
    }

    if ( is_wp_error( $attachment_id ) ) {
        return $attachment_id;
    }

    $map[ $key ] = (int) $attachment_id;
    update_option( WIEI_MAP_OPTION, $map, false );

    return (int) $attachment_id;
}

/**
 * Import every external image in one post: download, then rewrite the URLs in
 * post_content to the local attachment URLs. Replacing the raw URL string also
 * fixes the same URL inside srcset attributes.
 *
 * @param int $post_id Post ID.
 * @return array{imported: int, reused: int, failed: array<string, string>} Counts + failures (URL => message).
 */
function wiei_import_post_images( $post_id ) {
    $post = get_post( $post_id );
    if ( ! $post ) {
        return array(
            'imported' => 0,
            'reused'   => 0,
            'failed'   => array(),
        );
    }

    $images   = wiei_find_external_images( $post->post_content );
    $content  = $post->post_content;
    $imported = 0;
    $reused   = 0;
    $failed   = array();

    foreach ( $images as $url ) {
        $already_mapped = isset( get_option( WIEI_MAP_OPTION, array() )[ md5( $url ) ] );
        $result         = wiei_import_image( $url, $post_id );

        if ( is_wp_error( $result ) ) {
            $failed[ $url ] = $result->get_error_message();
            continue;
        }

        $local_url = wp_get_attachment_url( $result );
        if ( $local_url ) {
            $content = str_replace( $url, $local_url, $content );
        }

        if ( $already_mapped ) {
            $reused++;
        } else {
            $imported++;
        }
    }

    if ( $content !== $post->post_content ) {
        wp_update_post(
            array(
                'ID'           => $post_id,
                'post_content' => $content,
            )
        );
    }

    return array(
        'imported' => $imported,
        'reused'   => $reused,
        'failed'   => $failed,
    );
}

/**
 * Tools page.
 */
function wiei_tools_page() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'You do not have permission to access this page.', 'wp-import-external-images' ) );
    }

    $scan     = wiei_scan_posts();
    $total    = 0;
    foreach ( $scan as $row ) {
        $total += count( $row['images'] );
    }
    $report = get_option( WIEI_REPORT_OPTION, null );

    echo '<div class="wrap">';
    echo '<h1>' . esc_html__( 'Import External Images', 'wp-import-external-images' ) . '</h1>';
    echo '<p>' . esc_html__( 'Finds images in your posts that are hosted on other websites (hotlinked), downloads them into your Media Library, and rewrites the URLs to local ones — so your images survive even if the original host disappears.', 'wp-import-external-images' ) . '</p>';

    if ( $report ) {
        echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $report ) . '</p></div>';
    }

    if ( empty( $scan ) ) {
        echo '<p><strong>' . esc_html__( 'No external images found. Your posts are fully self-hosted.', 'wp-import-external-images' ) . '</strong></p>';
        echo '</div>';
        return;
    }

    printf(
        '<p>' . esc_html__( '%1$d post(s) contain %2$d external image(s).', 'wp-import-external-images' ) . '</p>',
        count( $scan ),
        $total
    );

    echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Post', 'wp-import-external-images' ) . '</th><th>' . esc_html__( 'External images', 'wp-import-external-images' ) . '</th></tr></thead><tbody>';
    foreach ( $scan as $post_id => $row ) {
        echo '<tr><td><a href="' . esc_url( get_edit_post_link( $post_id ) ) . '">' . esc_html( $row['title'] ) . '</a></td><td>';
        foreach ( $row['images'] as $url ) {
            echo esc_html( $url ) . '<br>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table>';

    echo '<p><a class="button button-primary" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wiei_import&offset=0' ), 'wiei_import' ) ) . '">' . esc_html__( 'Import all external images', 'wp-import-external-images' ) . '</a> ';
    echo '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=wiei_import&offset=0&dry_run=1' ), 'wiei_import' ) ) . '">' . esc_html__( 'Dry run (list only, download nothing)', 'wp-import-external-images' ) . '</a></p>';
    echo '<p class="description">' . esc_html__( 'Import runs in batches of 10 posts per request and auto-continues until finished. Already-imported images are re-used from the Media Library, never downloaded twice.', 'wp-import-external-images' ) . '</p>';
    echo '</div>';
}

/**
 * Register the Tools page.
 */
function wiei_register_menu() {
    add_management_page(
        __( 'Import External Images', 'wp-import-external-images' ),
        __( 'Import External Images', 'wp-import-external-images' ),
        'manage_options',
        'wp-import-external-images',
        'wiei_tools_page'
    );
}
add_action( 'admin_menu', 'wiei_register_menu' );

/**
 * Batch import handler (admin-post). Processes one batch, then redirects to the
 * next until the scan is empty; totals are carried in a transient.
 */
function wiei_handle_import() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( esc_html__( 'You do not have permission to access this page.', 'wp-import-external-images' ) );
    }
    check_admin_referer( 'wiei_import' );

    $offset  = max( 0, (int) ( $_GET['offset'] ?? 0 ) );
    $dry_run = ! empty( $_GET['dry_run'] );

    $totals = get_transient( 'wiei_import_totals' );
    if ( false === $totals || 0 === $offset ) {
        $totals = array(
            'posts'    => 0,
            'imported' => 0,
            'reused'   => 0,
            'failed'   => array(),
        );
    }

    $scan = wiei_scan_posts();
    $ids  = array_keys( $scan );
    $batch = array_slice( $ids, $offset, wiei_batch_size() );

    foreach ( $batch as $post_id ) {
        $totals['posts']++;
        if ( $dry_run ) {
            continue;
        }
        $result = wiei_import_post_images( $post_id );
        $totals['imported'] += $result['imported'];
        $totals['reused']   += $result['reused'];
        foreach ( $result['failed'] as $url => $message ) {
            $totals['failed'][ $url ] = $message;
        }
    }

    set_transient( 'wiei_import_totals', $totals, HOUR_IN_SECONDS );

    $next_offset = $offset + wiei_batch_size();
    if ( $next_offset < count( $ids ) ) {
        wp_safe_redirect(
            add_query_arg(
                array(
                    'action'  => 'wiei_import',
                    'offset'  => $next_offset,
                    'dry_run' => $dry_run ? 1 : 0,
                    '_wpnonce' => wp_create_nonce( 'wiei_import' ),
                ),
                admin_url( 'admin-post.php' )
            )
        );
        exit;
    }

    delete_transient( 'wiei_import_totals' );

    if ( $dry_run ) {
        $summary = sprintf(
            /* translators: %d: number of posts with external images. */
            __( 'Dry run complete: %d post(s) contain external images. Nothing was downloaded.', 'wp-import-external-images' ),
            $totals['posts']
        );
    } else {
        $summary = sprintf(
            /* translators: 1: posts processed, 2: images imported, 3: images re-used, 4: failures. */
            __( 'Import complete: %1$d post(s) processed, %2$d image(s) downloaded, %3$d re-used from the Media Library, %4$d failed.', 'wp-import-external-images' ),
            $totals['posts'],
            $totals['imported'],
            $totals['reused'],
            count( $totals['failed'] )
        );
        if ( ! empty( $totals['failed'] ) ) {
            $summary .= ' ' . __( 'Failed URLs:', 'wp-import-external-images' ) . ' ' . implode( '; ', array_keys( $totals['failed'] ) );
        }
    }
    update_option( WIEI_REPORT_OPTION, $summary, false );

    wp_safe_redirect( admin_url( 'tools.php?page=wp-import-external-images' ) );
    exit;
}
add_action( 'admin_post_wiei_import', 'wiei_handle_import' );
