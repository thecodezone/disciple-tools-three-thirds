<?php
if ( !defined( 'ABSPATH' ) ) { exit; } // Exit if accessed directly.

class DT_33_Login_Controller
{
    // Failed sign-ins allowed per caller.
    const LOGIN_MAX_ATTEMPTS = 10;
    // Failed sign-ins allowed per address.
    const LOGIN_MAX_ATTEMPTS_PER_ADDRESS = 50;
    const LOGIN_LOCK_SECONDS = 600;

    private $transformers;
    private static $_instance = null;
    public $meta = []; // Allows for instance specific data.

    public $auth = null;

    public static function instance() {
        if ( is_null( self::$_instance ) ) {
            self::$_instance = new self();
        }
        return self::$_instance;
    } // End instance()

    public function __construct() {
        $this->auth = DT_33_Auth::instance();
        $this->transformers = DT_33_Transformers::instance();
    }

    /**
     * Login a user
     * @param WP_REST_Request $request
     * @return array|WP_Error
     */
    public function post_login( WP_REST_Request $request ) {
        $throttle_key = $this->login_throttle_key( $request );
        $attempts = (int) get_transient( $throttle_key );
        $ip_key = $this->login_ip_throttle_key();
        $ip_attempts = (int) get_transient( $ip_key );

        if ( $ip_attempts >= $this->login_limit( 'dt33_login_max_attempts_per_address', self::LOGIN_MAX_ATTEMPTS_PER_ADDRESS ) || $attempts >= $this->login_limit( 'dt33_login_max_attempts', self::LOGIN_MAX_ATTEMPTS ) ) {
            return [
                'error' => __( 'Too many attempts. Please wait a few minutes and try again.', 'dt33' )
            ];
        }

        set_transient( $throttle_key, $attempts + 1, self::LOGIN_LOCK_SECONDS );
        set_transient( $ip_key, $ip_attempts + 1, self::LOGIN_LOCK_SECONDS );

        $user = wp_authenticate( $request->get_param( 'username' ), $request->get_param( 'password' ) );

        if ( is_wp_error( $user ) ) {
            $error = $user->get_error_message();

            //If the error links to lost password, inject the 3/3rds redirect
            $error = str_replace( '?action=lostpassword', '?action=lostpassword?&redirect_to=/3/3', $error );
            return [
                'error' => $error
            ];
        }

        delete_transient( $throttle_key );
        if ( $ip_attempts > 0 ) {
            set_transient( $ip_key, $ip_attempts, self::LOGIN_LOCK_SECONDS );
        } else {
            delete_transient( $ip_key );
        }

        wp_set_auth_cookie( $user->ID );

        $this->auth->activate();

        return [
            'success' => true
        ];
    }

    /** Attempt counter key for an account and client IP. */
    private function login_throttle_key( WP_REST_Request $request ) {
        $ip = $this->login_client_address();
        $name = strtolower( trim( sanitize_user( (string) $request->get_param( 'username' ) ) ) );
        $account = get_user_by( 'login', $name );
        if ( ! $account && is_email( $name ) ) {
            $account = get_user_by( 'email', $name );
        }
        $who = $account ? 'user-' . (int) $account->ID : 'name-' . $name;
        return 'dt33_login_attempts_' . md5( $ip . '|' . $who );
    }

    /** Sign-in limit, adjustable with a filter. */
    private function login_limit( $filter, $default ) {
        $limit = apply_filters( $filter, $default );
        return ( is_numeric( $limit ) && (int) $limit >= 1 ) ? (int) $limit : $default;
    }

    /** Address that sign-in attempts are counted against. */
    private function login_client_address() {
        $ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
        return (string) apply_filters( 'dt33_login_client_address', $ip );
    }

    /** Attempt counter key for an address. */
    private function login_ip_throttle_key() {
        $ip = $this->login_client_address();
        return 'dt33_login_ip_attempts_' . md5( $ip );
    }

    /**
     * Create a user
     * @param WP_REST_Request $request
     * @return array|WP_Error
     */
    public function post_register( WP_REST_Request $request ) {
        // Create accounts only when registration is allowed.
        if ( ! get_option( 'users_can_register' ) ) {
            return [
                'error' => __( 'Registration is not open on this site.', 'dt33' )
            ];
        }

        $user = wp_create_user( $request->get_param( 'username' ), $request->get_param( 'password' ), $request->get_param( 'email' ) );

        if ( is_wp_error( $user ) ) {
            return [
                'error' => $user->get_error_message()
            ];
        }

        wp_set_current_user( $user );

        if ( $request->has_param( 'groups' ) ) {
            foreach ( $request->get_param( 'groups' ) as $group_title ) {
                if ( $group_title ) {
                    $group = DT_33_Groups_Repository::instance()->create( [
                        'title' => $group_title,
                    ] );
                }
            }
        }

        return [
            'success' => ! !$user
        ];
    }
}

DT_33_Login_Controller::instance();
