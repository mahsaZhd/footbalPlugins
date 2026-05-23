<?php
if (!defined('ABSPATH')) {
    exit;
}

class SP_Installer {

    /**
     * نسخه ساختار دیتابیس — هر بار که schema تغییر کرد، این را افزایش دهید
     */
    const DB_VERSION = '1.1.0';

    /**
     * نام option برای ذخیره نسخه دیتابیس
     */
    const DB_VERSION_OPTION = 'sp_db_version';

    /**
     * نام transient برای throttle کردن آپدیت on-demand
     */
    const THROTTLE_TRANSIENT = 'sp_status_update_lock';

    /**
     * بازه throttle برای آپدیت‌های on-demand (admin_init / rest_api_init)
     * یعنی: حداکثر یک بار در هر این مدت اجرا می‌شود
     */
    const THROTTLE_SECONDS = 300; // ۵ دقیقه

    /**
     * بازه کرون اصلی (ثانیه)
     */
    const CRON_INTERVAL_SECONDS = 300; // هر ۵ دقیقه

    /**
     * نام hook کرون
     */
    const CRON_HOOK = 'sp_update_statuses_cron';

    // ============================================================
    // فعال‌سازی افزونه
    // ============================================================
    public static function activate() {
        self::create_tables();
        self::maybe_upgrade_db();

        // زمان‌بندی کرون
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 60, 'sp_five_minutes', self::CRON_HOOK);
        }

        flush_rewrite_rules();
    }

    // ============================================================
    // غیرفعال‌سازی افزونه
    // ============================================================
    public static function deactivate() {
        // پاک کردن تمام رویدادهای زمان‌بندی شده با این hook
        $timestamp = wp_next_scheduled(self::CRON_HOOK);
        while ($timestamp) {
            wp_unschedule_event($timestamp, self::CRON_HOOK);
            $timestamp = wp_next_scheduled(self::CRON_HOOK);
        }
        wp_clear_scheduled_hook(self::CRON_HOOK);

        flush_rewrite_rules();
    }

    // ============================================================
    // راه‌اندازی hookها (در plugin load اجرا می‌شود)
    // ============================================================
    public static function init() {
        // ثبت بازه سفارشی کرون
        add_filter('cron_schedules', [__CLASS__, 'add_cron_schedules']);

        // تضمین زمان‌بندی کرون (در صورتی که در activate ثبت نشده بود)
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 60, 'sp_five_minutes', self::CRON_HOOK);
        }

        // اتصال به hook کرون
        add_action(self::CRON_HOOK, [__CLASS__, 'run_cron_update']);

        // آپدیت on-demand با throttle (حداکثر یک بار در هر ۵ دقیقه)
        add_action('admin_init',    [__CLASS__, 'maybe_update_statuses']);
        add_action('rest_api_init', [__CLASS__, 'maybe_update_statuses']);

        // بررسی نیاز به ارتقاء دیتابیس
        add_action('plugins_loaded', [__CLASS__, 'maybe_upgrade_db']);
    }

    // ============================================================
    // ثبت بازه سفارشی ۵ دقیقه‌ای برای کرون
    // ============================================================
    public static function add_cron_schedules($schedules) {
        if (!isset($schedules['sp_five_minutes'])) {
            $schedules['sp_five_minutes'] = [
                'interval' => self::CRON_INTERVAL_SECONDS,
                'display'  => __('هر ۵ دقیقه (Sport Predictor)', 'sport-predictor'),
            ];
        }
        return $schedules;
    }

    // ============================================================
    // ساخت جدول‌ها
    // ============================================================
    public static function create_tables() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();

        $sql_users = "CREATE TABLE {$wpdb->prefix}sp_users (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            wp_user_id BIGINT(20) UNSIGNED NOT NULL,
            display_name VARCHAR(255) NOT NULL,
            total_points INT(11) NOT NULL DEFAULT 0,
            total_predictions INT(11) NOT NULL DEFAULT 0,
            exact_scores INT(11) NOT NULL DEFAULT 0,
            correct_outcomes INT(11) NOT NULL DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY wp_user_id (wp_user_id),
            KEY total_points (total_points)
        ) $charset_collate;";

        $sql_rounds = "CREATE TABLE {$wpdb->prefix}sp_rounds (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            title VARCHAR(255) NOT NULL,
            start_date DATETIME NOT NULL,
            end_date DATETIME NOT NULL,
            description TEXT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'disabled',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY status (status),
            KEY end_date (end_date)
        ) $charset_collate;";

        $sql_competitions = "CREATE TABLE {$wpdb->prefix}sp_competitions (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            round_id BIGINT(20) UNSIGNED NOT NULL,
            home_team VARCHAR(255) NOT NULL,
            away_team VARCHAR(255) NOT NULL,
            league VARCHAR(255) DEFAULT '',
            start_time DATETIME NOT NULL,
            home_score INT(11) DEFAULT NULL,
            away_score INT(11) DEFAULT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'disabled',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY round_id (round_id),
            KEY status (status),
            KEY start_time (start_time),
            KEY status_start (status, start_time)
        ) $charset_collate;";

        $sql_predictions = "CREATE TABLE {$wpdb->prefix}sp_predictions (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT(20) UNSIGNED NOT NULL,
            competition_id BIGINT(20) UNSIGNED NOT NULL,
            round_id BIGINT(20) UNSIGNED NOT NULL,
            predicted_home_score INT(11) NOT NULL DEFAULT 0,
            predicted_away_score INT(11) NOT NULL DEFAULT 0,
            points INT(11) NOT NULL DEFAULT 0,
            is_exact TINYINT(1) NOT NULL DEFAULT 0,
            is_correct_outcome TINYINT(1) NOT NULL DEFAULT 0,
            is_calculated TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY user_competition (user_id, competition_id),
            KEY competition_id (competition_id),
            KEY round_id (round_id),
            KEY user_id (user_id),
            KEY is_calculated (is_calculated)
        ) $charset_collate;";

        $sql_user_rounds = "CREATE TABLE {$wpdb->prefix}sp_user_rounds (
            id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT(20) UNSIGNED NOT NULL,
            round_id BIGINT(20) UNSIGNED NOT NULL,
            total_points INT(11) NOT NULL DEFAULT 0,
            total_predictions INT(11) NOT NULL DEFAULT 0,
            exact_scores INT(11) NOT NULL DEFAULT 0,
            correct_outcomes INT(11) NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY user_round (user_id, round_id),
            KEY round_id (round_id),
            KEY total_points (total_points)
        ) $charset_collate;";

        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql_users);
        dbDelta($sql_rounds);
        dbDelta($sql_competitions);
        dbDelta($sql_predictions);
        dbDelta($sql_user_rounds);
    }

    // ============================================================
    // بررسی و ارتقاء دیتابیس
    // ============================================================
    public static function maybe_upgrade_db() {
        $current = get_option(self::DB_VERSION_OPTION, '0.0.0');
        if (version_compare($current, self::DB_VERSION, '<')) {
            self::create_tables(); // dbDelta به‌صورت idempotent جدول‌ها را آپدیت می‌کند
            update_option(self::DB_VERSION_OPTION, self::DB_VERSION);
            self::log('دیتابیس از نسخه ' . $current . ' به ' . self::DB_VERSION . ' ارتقاء یافت');
        }
    }

    // ============================================================
    // اجرای کرون اصلی (تابعی که WP-Cron صدا می‌زند)
    // ============================================================
    public static function run_cron_update() {
        self::log('کرون شروع شد');
        self::update_statuses(true); // force = true
    }

    // ============================================================
    // آپدیت on-demand با throttle
    // فقط در صورتی اجرا می‌شود که از آخرین اجرا حداقل THROTTLE_SECONDS گذشته باشد
    // ============================================================
    public static function maybe_update_statuses() {
        // اگر قفل وجود دارد، یعنی به‌تازگی اجرا شده — رد شو
        if (get_transient(self::THROTTLE_TRANSIENT)) {
            return;
        }
        // قفل را تنظیم کن
        set_transient(self::THROTTLE_TRANSIENT, 1, self::THROTTLE_SECONDS);
        self::update_statuses(false);
    }

    // ============================================================
    // منطق اصلی آپدیت وضعیت‌ها
    // ============================================================
    public static function update_statuses($from_cron = false) {
        global $wpdb;
        $now = current_time('mysql');

        try {
            $stats = [
                'rounds_finished'         => 0,
                'competitions_finished'   => 0,
                'competitions_started'    => 0,
                'rounds_activated'        => 0,
                'scoring_processed'       => 0,
            ];

            // ============================================================
            // ۱) راندهایی که زمانشان تمام شده → finished
            // ============================================================
            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->prefix}sp_rounds
                 SET status = 'finished'
                 WHERE status = 'active'
                 AND end_date < %s",
                $now
            ));
            $stats['rounds_finished'] = (int) $wpdb->rows_affected;

     // ============================================================
// ۲) مسابقات راندهای تمام‌شده → finished
//    ⚠ فقط آنهایی که نتیجه ثبت شده دارند
// ============================================================
$wpdb->query(
    "UPDATE {$wpdb->prefix}sp_competitions c
     INNER JOIN {$wpdb->prefix}sp_rounds r ON c.round_id = r.id
     SET c.status = 'finished'
     WHERE r.status = 'finished'
       AND c.status != 'finished'
       AND c.home_score IS NOT NULL
       AND c.away_score IS NOT NULL"
);
$stats['competitions_finished'] = (int) $wpdb->rows_affected;

            // ============================================================
            // ۳) مسابقات enabled که زمانشان رسیده → in_progress
            // ============================================================
            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->prefix}sp_competitions
                 SET status = 'in_progress'
                 WHERE status = 'enabled'
                 AND start_time <= %s",
                $now
            ));
            $stats['competitions_started'] = (int) $wpdb->rows_affected;

            // ============================================================
            // ۴) (اختیاری) راندهای disabled که زمان شروعشان رسیده → active
            // اگر می‌خواهید راندها فقط دستی فعال شوند، این بلوک را کامنت کنید
            // ============================================================
            /*
            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->prefix}sp_rounds
                 SET status = 'active'
                 WHERE status = 'disabled'
                 AND start_date <= %s
                 AND end_date > %s",
                $now, $now
            ));
            $stats['rounds_activated'] = (int) $wpdb->rows_affected;
            */

            // ============================================================
// ۵) محاسبه‌ی امتیازات برای مسابقات تمام‌شده‌ی هنوز محاسبه‌نشده
//    این یک شبکه‌ی ایمنی است: اگر به هر دلیلی scoring در زمان
//    ثبت نتیجه اجرا نشده باشد، اینجا انجام می‌شود.
// ============================================================
$stats['scoring_processed'] = 0;

if (class_exists('SP_Scoring')) {
    $pending = $wpdb->get_results(
        "SELECT DISTINCT c.id, c.home_score, c.away_score
         FROM {$wpdb->prefix}sp_competitions c
         INNER JOIN {$wpdb->prefix}sp_predictions p ON p.competition_id = c.id
         WHERE c.status = 'finished'
           AND c.home_score IS NOT NULL
           AND c.away_score IS NOT NULL
           AND p.is_calculated = 0
         LIMIT 20"
    );

    foreach ($pending as $comp) {
        SP_Scoring::calculate_points_for_competition(
            $comp->id,
            $comp->home_score,
            $comp->away_score
        );
        $stats['scoring_processed']++;
    }

    if ($stats['scoring_processed'] > 0) {
        self::log(sprintf(
            'محاسبه‌ی امتیازات: %d مسابقه پردازش شد',
            $stats['scoring_processed']
        ));
    }
}
            // ذخیره زمان آخرین اجرا برای دیباگ از پنل ادمین
            update_option('sp_last_status_update', [
                'time'      => $now,
                'from_cron' => (bool) $from_cron,
                'stats'     => $stats,
            ], false);

            // اگر تغییری اتفاق افتاد، لاگ کن
            $total_changes = array_sum($stats);
            if ($total_changes > 0) {
                self::log(sprintf(
                    'آپدیت وضعیت — راند تمام: %d | مسابقه تمام: %d | مسابقه شروع: %d | راند فعال: %d',
                    $stats['rounds_finished'],
                    $stats['competitions_finished'],
                    $stats['competitions_started'],
                    $stats['rounds_activated']
                ));
            }

            // hook برای توسعه‌دهندگان
            do_action('sp_after_status_update', $stats, $from_cron);

            return $stats;

        } catch (Exception $e) {
            self::log('خطا در update_statuses: ' . $e->getMessage(), 'error');
            return false;
        }
    }

    // ============================================================
    // متد قدیمی — برای سازگاری عقب‌رو
    // ============================================================
    public static function update_competition_statuses() {
        return self::update_statuses();
    }

    // ============================================================
    // اجرای دستی از پنل ادمین (بدون throttle)
    // ============================================================
    public static function force_update() {
        delete_transient(self::THROTTLE_TRANSIENT);
        return self::update_statuses(false);
    }

    // ============================================================
    // اطلاعات وضعیت کرون (برای صفحه دیباگ ادمین)
    // ============================================================
    public static function get_cron_info() {
        $next = wp_next_scheduled(self::CRON_HOOK);
        $last = get_option('sp_last_status_update', null);

        return [
            'cron_hook'       => self::CRON_HOOK,
            'next_run'        => $next ? date_i18n('Y-m-d H:i:s', $next) : 'برنامه‌ریزی نشده',
            'next_run_in'     => $next ? human_time_diff(time(), $next) : null,
            'last_run'        => $last ? $last['time'] : 'تاکنون اجرا نشده',
            'last_run_source' => $last ? ($last['from_cron'] ? 'کرون' : 'on-demand') : null,
            'last_stats'      => $last ? $last['stats'] : null,
            'wp_cron_enabled' => !(defined('DISABLE_WP_CRON') && DISABLE_WP_CRON),
        ];
    }

    // ============================================================
    // لاگ کردن (با WP_DEBUG_LOG)
    // ============================================================
    private static function log($message, $level = 'info') {
        if (defined('WP_DEBUG') && WP_DEBUG && defined('WP_DEBUG_LOG') && WP_DEBUG_LOG) {
            error_log(sprintf('[Sport Predictor][%s] %s', strtoupper($level), $message));
        }
    }
}