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
namespace Fullworks_Anti_Spam\Core;

if ( !defined( 'ABSPATH' ) ) {
    exit;
}
use Error;
use Fullworks_Anti_Spam\Data\Log;
use GFAPI;
/**
 * Class Process_Spam_Checks
 * @package Fullworks_Anti_Spam\Control
 */
class Spam_Checks {
    /** @var Log $log */
    protected $log;

    /** @var Utilities $utilities */
    protected $utilities;

    /**
     * @var $options array
     */
    protected $options;

    /** @var \Freemius $freemius Object for freemius. */
    protected $freemius;

    /**
     * @var Spam_Analysis
     */
    private $spam_analysis;

    /** @var array $forms_registrations */
    private $forms_registrations;

    public static $spam_level;

    /** @var string $current_submitter_email Submitter address for this request (AS-105). */
    private static $current_submitter_email = '';

    /**
     * The submitter address for the submission being processed this request.
     *
     * Email_Log uses this to avoid redirecting an autoresponse to the spam
     * quarantine address. It must not key off X-Spam-Flag, which is a header
     * this class injects itself.
     *
     * @return string
     */
    public static function get_current_submitter_email() {
        return self::$current_submitter_email;
    }

    /** @var string $submission_id Unique ID for this spam check */
    private $submission_id;

    /**
     * Process_Spam_Checks constructor.
     *
     * Every dependency is optional and defaults to how it has always been
     * wired, so existing `new Spam_Checks()` calls behave identically. The
     * arguments exist so tests can construct the class without WordPress,
     * Freemius or a database.
     *
     * @param array|null     $options   Plugin settings. Default: the stored option.
     * @param Utilities|null $utilities Utilities instance.
     * @param Log|null       $log       Log instance.
     * @param \Freemius|null $freemius  Freemius instance. Default: the $fwas_fs global.
     */
    public function __construct(
        $options = null,
        $utilities = null,
        $log = null,
        $freemius = null
    ) {
        global $fwas_fs;
        $this->options = ( null !== $options ? $options : get_option( 'fullworks-anti-spam' ) );
        $this->utilities = ( null !== $utilities ? $utilities : new Utilities() );
        $this->log = ( null !== $log ? $log : new Log($this->utilities) );
        $this->freemius = ( null !== $freemius ? $freemius : $fwas_fs );
        // Don't load forms here - they'll be loaded lazily when needed
    }

    /**
     * Get registered forms (lazy loading)
     *
     * @return array
     */
    private function get_forms_registrations() {
        if ( null === $this->forms_registrations ) {
            $this->forms_registrations = Forms_Registrations::get_registered_forms();
        }
        return $this->forms_registrations;
    }

    public function get_spam_level() {
        return self::$spam_level;
    }

    private function set_spam_level( $spam_level ) {
        self::$spam_level = $spam_level;
    }

    /**
     * Logs a spam event.
     *
     * @param string $form_system The form system.
     * @param string $type The type of spam event.
     */
    public function spam_log( $form_system, $type ) {
        $forms = $this->get_forms_registrations();
        $this->log->run( sprintf( 
            // translators: %s: Form plugin name e.g. Gravity Forms
            esc_html__( '%1$s (%2$s)', 'fullworks-anti-spam' ),
            $forms[$form_system]['name'],
            $type
         ), $form_system . ',' . $type );
    }

    /**
     * Check if an email is spam.
     *
     * @param boolean|string $spam The initial spam status (if already determined. False if not currently spam).
     * @param string $form_system The form system.
     * @param string $email The email address.
     * @param string $message The email message content.
     *
     * @return boolean|string       False if not spam, or the spam status ('DENY', 'BOT', 'IP_BLK_LST', 'SNGL_WRD', 'HUMAN').
     */
    public function is_spam(
        $spam,
        $form_system,
        $email,
        $message,
        $offline = false,
        $options = array()
    ) {
        // Generate unique submission ID for tracking logs
        $this->submission_id = uniqid( 'sub_', true );
        $this->options = array_merge( $this->options, $options );
        self::$current_submitter_email = (string) $email;
        $this->utilities->debug_log( array(
            'submission_id'  => $this->submission_id,
            'step:'          => 'is_spam: About to check',
            'content_length' => strlen( (string) $message ),
            'is_spam:'       => $spam,
            'form_system'    => $form_system,
            'email_present'  => '' !== (string) $email,
        ) );
        $this->set_spam_level( 0 );
        if ( false !== $spam ) {
            $this->set_spam_level( 0 );
            return $spam;
        }
        $forms = $this->get_forms_registrations();
        $headers = '';
        $message = trim( $message );
        $deny_result = $this->is_denied( $email, $message );
        if ( $deny_result['matched'] ) {
            $this->utilities->debug_log( array(
                'submission_id'  => $this->submission_id,
                'step:'          => 'is_spam: DENY rule matched',
                'rule_type:'     => $deny_result['type'],
                'rule:'          => $deny_result['rule'],
                'checked_length' => strlen( (string) $deny_result['checked_value'] ),
            ) );
            $this->set_spam_level( 100 );
            $spam = 'DENY';
        }
        $allow_result = $this->is_allowed( $email, $message );
        if ( $allow_result['matched'] ) {
            $this->utilities->debug_log( array(
                'submission_id'  => $this->submission_id,
                'step:'          => 'is_spam: ALLOW rule matched',
                'rule_type:'     => $allow_result['type'],
                'rule:'          => $allow_result['rule'],
                'checked_length' => strlen( (string) $allow_result['checked_value'] ),
            ) );
            $this->set_spam_level( 0 );
            return false;
            // on allow list so no other checks
        }
        $ml_score = null;
        // ML spam probability, set only if content checking runs.
        $random_note = '';
        // AS-115 reason for the audit log, set only if the random check runs.
        $option = ( 'comments' == $form_system ? 'comments' : 'forms' );
        if ( !$spam && isset( $this->options[$option] ) && $this->options[$option] && $forms[$form_system]['protection_level'] > 0 ) {
            if ( !$offline ) {
                if ( !$this->is_valid() ) {
                    $this->set_spam_level( 100 );
                    $spam = 'BOT';
                }
            }
        }
        $this->utilities->debug_log( array(
            'submission_id' => $this->submission_id,
            'step:'         => 'is_spam: Checks complete',
            'is_spam:'      => $spam,
        ) );
        if ( false !== $spam ) {
            $this->spam_log( $form_system, $spam );
        }
        return $spam;
    }

    /**
     * @return bool
     */
    private function is_valid() {
        // Generate uniq keys by help of get_uid function
        $key = $this->utilities->get_uid( 'fullworks_anti_spam_key_name', 12 );
        $value = $this->utilities->get_uid( 'fullworks_anti_spam_key_value', 64 );
        // First condition: Check if the POST variable exists and its value matches
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- No action as fullworks_anti_spam_key_name is a custom style of nonce dynamically generated
        $is_valid_type_1 = !empty( $_POST[$key] ) && $_POST[$key] === $value;
        // Second condition: Check if 'data' key in POST variable contains the key-value pair
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- No action as fullworks_anti_spam_key_name is a custom style of nonce dynamically generated plus not stored
        $is_valid_type_2 = !empty( $_POST['data'] ) && false !== strpos( $_POST['data'], $key . '=' . $value );
        $static_valid = $is_valid_type_1 || $is_valid_type_2;
        /*
         * AS-114: the per-request token. Log-only unless enforced: the static
         * key above still decides, and token failures are only recorded, until
         * the token has been proven on live sites (AS-129).
         */
        $enforce = (bool) apply_filters( 'fwas_bot_token_enforce', false );
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the token is the check
        $token_result = Bot_Token::for_site()->check( Bot_Token::from_post( wp_unslash( $_POST ), $key . '_t' ), $enforce );
        if ( 'ok' !== $token_result ) {
            $this->utilities->debug_log( array(
                'submission_id' => $this->submission_id,
                'step:'         => 'is_valid: bot token not valid',
                'token_result'  => $token_result,
                'enforced'      => $enforce,
                'static_key_ok' => $static_valid,
            ) );
        }
        if ( $enforce ) {
            $in_transition = $this->in_token_transition();
            // starts the clock the first time enforce runs
            return 'ok' === $token_result || $static_valid && $in_transition;
        }
        // Return true if any of the conditions is true
        $this->utilities->debug_log( array(
            'submission_id' => $this->submission_id,
            'step:'         => 'is_valid: Checking keys',
            'static_key_ok' => $static_valid,
            'fields'        => $this->posted_field_names(),
        ) );
        return $static_valid;
    }

    /**
     * Names of the posted fields, including those inside Fluent's serialised
     * $_POST['data'], for the debug log. Never the values.
     *
     * @return string[]
     */
    private function posted_field_names() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- names only, for the debug log
        $names = array_keys( $_POST );
        // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- names only, for the debug log
        if ( isset( $_POST['data'] ) && is_string( $_POST['data'] ) ) {
            parse_str( wp_unslash( $_POST['data'] ), $data );
            // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            $names = array_merge( $names, array_map( fn( $name ) => 'data-' . $name, array_keys( $data ) ) );
        }
        return array_map( 'sanitize_key', $names );
    }

    /**
     * For a while after the token is first enforced the static key is still
     * accepted, so visitors on pages, or behind page and script caches, from
     * before then are not blocked. Default 3 days, the static key's own life.
     *
     * @return bool
     */
    private function in_token_transition() {
        $since = (int) get_option( 'fullworks_anti_spam_token_since' );
        if ( !$since ) {
            $since = time();
            update_option( 'fullworks_anti_spam_token_since', $since );
        }
        return time() - $since < (int) apply_filters( 'fwas_bot_token_transition', 3 * DAY_IN_SECONDS );
    }

    public function ip_in_subnet( $ip, $subnet ) {
        if ( strpos( $subnet, '/' ) === false ) {
            $subnet .= '/32';
        }
        list( $subnet, $mask ) = explode( '/', $subnet );
        // convert IPs from human readable format to binary
        $ip_dec = ip2long( $ip );
        $subnet_dec = ip2long( $subnet );
        // apply the subnet mask to the IP and the subnet
        $ip_masked = $ip_dec & -1 << 32 - $mask;
        $subnet_masked = $subnet_dec & -1 << 32 - $mask;
        // if the resulting masked IPs are identical, the original IP is part of this subnet
        return $ip_masked == $subnet_masked;
    }

    public function check_allow_deny(
        $email,
        $content,
        $target_type,
        $type,
        $pattern
    ) {
        $ip = $this->utilities->get_ip();
        global $wpdb;
        $table_name = $wpdb->prefix . 'fwantispam_allow_deny';
        $allow_deny = $wpdb->get_results( $wpdb->prepare( "SELECT value FROM {$table_name} WHERE allow_deny = %s AND type = %s", $type, $target_type ) );
        if ( !is_wp_error( $allow_deny ) ) {
            foreach ( $allow_deny as $entry ) {
                if ( 'IP' === $target_type ) {
                    if ( $this->ip_in_subnet( $ip, $entry->value ) ) {
                        return array(
                            'matched'       => true,
                            'type'          => $target_type,
                            'rule'          => $entry->value,
                            'checked_value' => $ip,
                        );
                    }
                } else {
                    if ( @preg_match_all( $entry->value, '' ) !== false ) {
                        // regex is valid
                        if ( preg_match_all( $entry->value, $pattern ) >= 1 ) {
                            return array(
                                'matched'       => true,
                                'type'          => $target_type,
                                'rule'          => $entry->value,
                                'checked_value' => $pattern,
                            );
                        }
                    } else {
                        if ( $entry->value === $pattern ) {
                            return array(
                                'matched'       => true,
                                'type'          => $target_type,
                                'rule'          => $entry->value,
                                'checked_value' => $pattern,
                            );
                        }
                    }
                }
            }
        }
        return array(
            'matched' => false,
        );
    }

    public function is_allowed( $email, $content ) {
        $result = $this->check_allow_deny(
            $email,
            $content,
            'IP',
            'allow',
            $this->utilities->get_ip()
        );
        if ( $result['matched'] ) {
            return $result;
        }
        $result = $this->check_allow_deny(
            $email,
            $content,
            'email',
            'allow',
            $email
        );
        if ( $result['matched'] ) {
            return $result;
        }
        $result = $this->check_allow_deny(
            $email,
            $content,
            'string',
            'allow',
            $content
        );
        if ( $result['matched'] ) {
            return $result;
        }
        return array(
            'matched' => false,
        );
    }

    public function is_denied( $email, $content ) {
        $result = $this->check_allow_deny(
            $email,
            $content,
            'IP',
            'deny',
            $this->utilities->get_ip()
        );
        if ( $result['matched'] ) {
            return $result;
        }
        $result = $this->check_allow_deny(
            $email,
            $content,
            'email',
            'deny',
            $email
        );
        if ( $result['matched'] ) {
            return $result;
        }
        $result = $this->check_allow_deny(
            $email,
            $content,
            'string',
            'deny',
            $content
        );
        if ( $result['matched'] ) {
            return $result;
        }
        return array(
            'matched' => false,
        );
    }

    /**
     * wp_mail filter: remove the checked-content key the Email Log did not take.
     *
     * @param array $args wp_mail arguments.
     *
     * @return array
     */
    public static function drop_checked_content( $args ) {
        if ( is_array( $args ) ) {
            unset($args[Email_Log::CHECKED_CONTENT_KEY]);
        }
        return $args;
    }

}
