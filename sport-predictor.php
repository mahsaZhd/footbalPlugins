<?php
/**
 * Plugin Name: Sport Predictor
 * Description: A sports prediction system with rounds, competitions, and leaderboards.
 * Version: 1.1.1
 * Author: M.Zhd
 * Text Domain: sport-predictor
 */

if (!defined('ABSPATH')) {
    exit;
}

define('SP_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('SP_PLUGIN_URL', plugin_dir_url(__FILE__));
define('SP_VERSION', '1.1.1');

// Include required files
require_once SP_PLUGIN_DIR . 'includes/class-installer.php';
require_once SP_PLUGIN_DIR . 'includes/class-scoring.php';
require_once SP_PLUGIN_DIR . 'includes/class-rest-api.php';
require_once SP_PLUGIN_DIR . 'includes/class-shortcodes.php';
require_once SP_PLUGIN_DIR . 'includes/class-admin.php';


// Database migration on version change
add_action('admin_init', function () {
    $installed_version = get_option('sp_db_version', '0');
    if (version_compare($installed_version, SP_VERSION, '<')) {
        SP_Installer::create_tables();
        update_option('sp_db_version', SP_VERSION);
    }
});

class SportPredictor {

    private static $instance = null;

    public static function get_instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function __construct() {

        // Activation / Deactivation hooks
        register_activation_hook(__FILE__, ['SP_Installer', 'activate']);
        register_deactivation_hook(__FILE__, ['SP_Installer', 'deactivate']);

        // Installer handles cron + status updates
        SP_Installer::init();

        // REST API
        add_action('rest_api_init', ['SP_Rest_API', 'register_routes']);

        // Admin
        add_action('admin_menu', ['SP_Admin', 'register_menu']);
        add_action('admin_init', ['SP_Admin', 'handle_early_actions']);
        add_action('admin_enqueue_scripts', [$this, 'admin_enqueue_scripts']);

        // Frontend
        add_action('wp_enqueue_scripts', [$this, 'frontend_enqueue_scripts']);

        // Shortcodes
        SP_Shortcodes::register();
    }

    public function admin_enqueue_scripts($hook) {
        if (strpos($hook, 'sp-') === false && strpos($hook, 'sport-predictor') === false) {
            return;
        }

        wp_enqueue_style(
            'sp-admin-style',
            SP_PLUGIN_URL . 'assets/admin-style.css',
            [],
            SP_VERSION
        );
    }

    public function frontend_enqueue_scripts() {

        wp_enqueue_style(
            'sp-frontend-style',
            SP_PLUGIN_URL . 'assets/style.css',
            [],
            SP_VERSION
        );

        wp_enqueue_script(
            'sp-frontend-script',
            SP_PLUGIN_URL . 'assets/script.js',
            [],
            SP_VERSION,
            true
        );

        wp_localize_script('sp-frontend-script', 'sp_data', [
            'rest_url' => esc_url_raw(rest_url('sport-predictor/v1/')),
            'nonce' => wp_create_nonce('wp_rest'),
            'user_id' => get_current_user_id(),
            'is_logged_in' => is_user_logged_in() ? 1 : 0
        ]);
    }
}

SportPredictor::get_instance();