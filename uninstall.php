<?php
/**
 * Fired when the plugin is uninstalled.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

delete_option( 'wiei_url_map' );       // Source URL hash => attachment ID map.
delete_option( 'wiei_last_report' );   // Last import run summary.
delete_transient( 'wiei_import_totals' );

// Imported attachments themselves are kept — they are normal Media Library items now.
