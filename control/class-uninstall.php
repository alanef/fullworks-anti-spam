<?php

/**
 * @copyright (c) 2019.
 * @author            Alan Fuller (support@fullworks)
 * @licence           GPL V3 https://www.gnu.org/licenses/gpl-3.0.en.html
 * @link                  https://fullworks.net
 *
 * This file is part of Fullworks Security.
 *
 *     Fullworks Security is free software: you can redistribute it and/or modify
 *     it under the terms of the GNU General Public License as published by
 *     the Free Software Foundation, either version 3 of the License, or
 *     (at your option) any later version.
 *
 *     Fullworks Security is distributed in the hope that it will be useful,
 *     but WITHOUT ANY WARRANTY; without even the implied warranty of
 *     MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 *     GNU General Public License for more details.
 *
 *     You should have received a copy of the GNU General Public License
 *     along with   Fullworks Security.  https://www.gnu.org/licenses/gpl-3.0.en.html
 *
 *
 */
namespace Fullworks_Anti_Spam\Control;

/**
 * Class Uninstall
 * @package Fullworks_Anti_Spam\Control
 */
class Uninstall {
    /**
     * @param $network_wide
     */
    public static function uninstall( $network_wide ) {
        global $wpdb;
        if ( is_multisite() && $network_wide ) {
            // Get all blogs in the network and delete tables on each
            $blog_ids = $wpdb->get_col( "SELECT blog_id FROM {$wpdb->blogs}" );
            foreach ( $blog_ids as $blog_id ) {
                switch_to_blog( $blog_id );
                self::delete_tables();
                restore_current_blog();
            }
        } else {
            self::delete_tables();
        }
        delete_option( "fullworks_anti_spam_db_version" );
        // The tables are gone, so a reinstall must check them and import again (AS-161).
        delete_option( 'fullworks_anti_spam_schema_key' );
        delete_option( 'fullworks_anti_spam_seed_version' );
        delete_option( 'fullworks_anti_spam_full_corpus_imported' );
        // settings
        delete_option( 'fullworks-anti-spam' );
        delete_option( 'fullworks_anti_spam_force_no_transmission' );
        delete_option( 'fullworks_anti_spam_options_version' );
        delete_option( 'fullworks_anti_spam_token_since' );
        delete_option( 'single_word_spam' );
        // transients
        delete_transient( 'fullworks_anti_spam_key_name' );
        delete_transient( 'fullworks_anti_spam_key_value' );
        delete_transient( 'fwantispam_training_data_obj' );
        delete_transient( 'fwantispam_corpus_retry_after' );
    }

    /**
     *
     */
    private static function delete_tables() {
        global $wpdb;
        $table_name = $wpdb->prefix . 'fwantispam_log';
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $table_name is safe, using prefix + constant
        $wpdb->query( "DROP TABLE IF EXISTS " . $table_name );
        // Drop remaining plugin tables (IF EXISTS, so harmless when absent in free builds).
        foreach ( array(
            'fwantispam_allow_deny',
            'fwantispam_quarantine',
            'fwantispam_email_log',
            'fwas_diagnostics_log'
        ) as $extra_table ) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is safe, using prefix + constant
            $wpdb->query( "DROP TABLE IF EXISTS " . $wpdb->prefix . $extra_table );
        }
        /** @var \Freemius $fwantispam_fs Freemius global object. */
        global $fwas_fs;
    }

}
