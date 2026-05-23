<?php
if (!defined('ABSPATH')) {
    exit;
}

class SP_Rest_API {

    public static function register_routes() {

        register_rest_route('sport-predictor/v1', '/prediction', [
            'methods' => 'POST',
            'callback' => [__CLASS__, 'submit_prediction'],
            'permission_callback' => function () {
                return is_user_logged_in();
            }
        ]);

        register_rest_route('sport-predictor/v1', '/leaderboard', [
            'methods' => 'GET',
            'callback' => [__CLASS__, 'get_leaderboard'],
            'permission_callback' => '__return_true'
        ]);

        register_rest_route('sport-predictor/v1', '/rounds', [
            'methods' => 'GET',
            'callback' => [__CLASS__, 'get_rounds'],
            'permission_callback' => '__return_true'
        ]);

        register_rest_route('sport-predictor/v1', '/competitions', [
            'methods' => 'GET',
            'callback' => [__CLASS__, 'get_competitions'],
            'permission_callback' => '__return_true'
        ]);

        register_rest_route('sport-predictor/v1', '/my-predictions', [
            'methods' => 'GET',
            'callback' => [__CLASS__, 'get_my_predictions'],
            'permission_callback' => function () {
                return is_user_logged_in();
            }
        ]);
    }

    /**
     * Submit or update a prediction
     */
    public static function submit_prediction($request) {
        global $wpdb;

        $user_id = get_current_user_id();

        if (!$user_id) {
            return new WP_Error(
                'not_authenticated',
                __('برای انجام پیش‌بینی باید وارد حساب کاربری خود شوید.', 'sport-predictor'),
                ['status' => 401]
            );
        }

        $params = $request->get_json_params();
        if (empty($params)) {
            $params = $request->get_params();
        }

        $comp_id = isset($params['competition_id']) ? intval($params['competition_id']) : 0;
        $home_score = isset($params['predicted_home_score']) ? intval($params['predicted_home_score']) : -1;
        $away_score = isset($params['predicted_away_score']) ? intval($params['predicted_away_score']) : -1;

        if (!$comp_id) {
            return new WP_Error(
                'missing_comp',
                __('شناسه مسابقه الزامی است.', 'sport-predictor'),
                ['status' => 400]
            );
        }

        if ($home_score < 0 || $away_score < 0) {
            return new WP_Error(
                'invalid_scores',
                __('امتیازها باید صفر یا بیشتر باشند.', 'sport-predictor'),
                ['status' => 400]
            );
        }

        $comp = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}sp_competitions WHERE id = %d",
            $comp_id
        ));

        if (!$comp) {
            return new WP_Error(
                'not_found',
                __('مسابقه مورد نظر یافت نشد.', 'sport-predictor'),
                ['status' => 404]
            );
        }

        if ($comp->status !== 'enabled') {
            return new WP_Error(
                'closed',
                __('این مسابقه در حال حاضر برای ثبت پیش‌بینی باز نیست.', 'sport-predictor'),
                ['status' => 403]
            );
        }
    // ============================================================
// ✅ چک زمان شروع بازی (نسخه اصلاح‌شده با DateTime)
// ============================================================
if (!empty($comp->start_time) && $comp->start_time !== '0000-00-00 00:00:00') {
    try {
        $wp_timezone = wp_timezone();

        // زمان شروع بازی را با تایم‌زون وردپرس می‌سازیم
        $start_dt = new DateTime($comp->start_time, $wp_timezone);

        // زمان فعلی هم با همان تایم‌زون وردپرس
        $now_dt = new DateTime('now', $wp_timezone);

  
        if ($start_dt->getTimestamp() <= $now_dt->getTimestamp()) {
            return new WP_Error(
                'time_expired',
                __('زمان ثبت پیش‌بینی برای این بازی به پایان رسیده است.', 'sport-predictor'),
                ['status' => 403]
            );
        }
    } catch (Exception $e) {
        error_log('[SP] Date parse error: ' . $e->getMessage());
        // اگر تاریخ نامعتبر بود، اجازه ثبت می‌دهیم تا کاربر بلاک نشود
    }
}
// ============================================================

        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}sp_predictions WHERE user_id = %d AND competition_id = %d",
            $user_id, $comp_id
        ));

        if ($existing) {

            $result = $wpdb->update(
                "{$wpdb->prefix}sp_predictions",
                [
                    'predicted_home_score' => $home_score,
                    'predicted_away_score' => $away_score
                ],
                ['id' => $existing],
                ['%d', '%d'],
                ['%d']
            );

            if ($result === false) {
                return new WP_Error(
                    'db_error',
                    __('به‌روزرسانی پیش‌بینی با خطا مواجه شد.', 'sport-predictor'),
                    ['status' => 500]
                );
            }

        } else {

            $result = $wpdb->insert(
                "{$wpdb->prefix}sp_predictions",
                [
                    'user_id' => $user_id,
                    'competition_id' => $comp_id,
                    'round_id' => $comp->round_id,
                    'predicted_home_score' => $home_score,
                    'predicted_away_score' => $away_score,
                    'points' => 0,
                    'is_exact' => 0,
                    'is_correct_outcome' => 0,
                    'is_calculated' => 0
                ],
                ['%d','%d','%d','%d','%d','%d','%d','%d','%d']
            );

            if ($result === false) {
                return new WP_Error(
                    'db_error',
                    __('ذخیره پیش‌بینی با خطا مواجه شد.', 'sport-predictor'),
                    ['status' => 500]
                );
            }
        }

        self::ensure_user_exists($user_id);
        self::sync_user_stats($user_id);

        return rest_ensure_response([
            'success' => true,
            'message' => __('پیش‌بینی با موفقیت ذخیره شد.', 'sport-predictor'),
            'data' => [
                'user_id' => $user_id,
                'competition_id' => $comp_id,
                'predicted_home_score' => $home_score,
                'predicted_away_score' => $away_score
            ]
        ]);
    }

    /**
     * Ensure user exists in sp_users table
     */
    private static function ensure_user_exists($user_id) {
        global $wpdb;

        $exists = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$wpdb->prefix}sp_users WHERE wp_user_id = %d",
            $user_id
        ));

        if (!$exists) {

            $wp_user = get_userdata($user_id);
            $display_name = $wp_user
                ? $wp_user->display_name
                : sprintf(__('کاربر #%d', 'sport-predictor'), $user_id);

            $wpdb->insert(
                "{$wpdb->prefix}sp_users",
                [
                    'wp_user_id' => $user_id,
                    'display_name' => $display_name,
                    'total_points' => 0,
                    'total_predictions' => 0,
                    'exact_scores' => 0,
                    'correct_outcomes' => 0
                ],
                ['%d','%s','%d','%d','%d','%d']
            );
        }
    }

    /**
     * Sync user stats
     */
    private static function sync_user_stats($user_id) {
        global $wpdb;

        $stats = $wpdb->get_row($wpdb->prepare(
            "SELECT 
                COUNT(*) as total_predictions,
                COALESCE(SUM(points),0) as total_points,
                COALESCE(SUM(is_exact),0) as exact_scores,
                COALESCE(SUM(is_correct_outcome),0) as correct_outcomes
             FROM {$wpdb->prefix}sp_predictions 
             WHERE user_id = %d",
            $user_id
        ));

        $wp_user = get_userdata($user_id);
        $display_name = $wp_user
            ? $wp_user->display_name
            : sprintf(__('کاربر #%d', 'sport-predictor'), $user_id);

        $wpdb->update(
            "{$wpdb->prefix}sp_users",
            [
                'display_name' => $display_name,
                'total_points' => intval($stats->total_points),
                'total_predictions' => intval($stats->total_predictions),
                'exact_scores' => intval($stats->exact_scores),
                'correct_outcomes' => intval($stats->correct_outcomes)
            ],
            ['wp_user_id' => $user_id],
            ['%s','%d','%d','%d','%d'],
            ['%d']
        );
    }

    /**
     * Get leaderboard
     */
    public static function get_leaderboard($request) {
        global $wpdb;

        $round_id = intval($request->get_param('round_id'));
        $limit = intval($request->get_param('limit')) ?: 100;

        if ($round_id) {

            $players = $wpdb->get_results($wpdb->prepare(
                "SELECT u.display_name, u.wp_user_id,
                        ur.total_points, ur.total_predictions, ur.exact_scores, ur.correct_outcomes
                 FROM {$wpdb->prefix}sp_user_rounds ur
                 INNER JOIN {$wpdb->prefix}sp_users u ON ur.user_id = u.wp_user_id
                 WHERE ur.round_id = %d
                 ORDER BY ur.total_points DESC, ur.exact_scores DESC
                 LIMIT %d",
                $round_id, $limit
            ));

        } else {

            $players = $wpdb->get_results($wpdb->prepare(
                "SELECT display_name, wp_user_id, total_points, total_predictions, exact_scores, correct_outcomes
                 FROM {$wpdb->prefix}sp_users
                 ORDER BY total_points DESC, exact_scores DESC
                 LIMIT %d",
                $limit
            ));
        }

        return rest_ensure_response($players);
    }

    /**
     * Get rounds
     */
    public static function get_rounds($request) {
        global $wpdb;

        $status = sanitize_text_field($request->get_param('status'));

        if ($status) {
            $rounds = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}sp_rounds WHERE status = %s ORDER BY start_date DESC",
                $status
            ));
        } else {
            $rounds = $wpdb->get_results(
                "SELECT * FROM {$wpdb->prefix}sp_rounds ORDER BY start_date DESC"
            );
        }

        return rest_ensure_response($rounds);
    }

    /**
     * Get competitions
     */
    public static function get_competitions($request) {
        global $wpdb;

        $round_id = intval($request->get_param('round_id'));
        $status = sanitize_text_field($request->get_param('status'));

        $where_parts = [];
        $values = [];

        if ($round_id) {
            $where_parts[] = "c.round_id = %d";
            $values[] = $round_id;
        }

        if ($status) {
            $where_parts[] = "c.status = %s";
            $values[] = $status;
        }

        $where = '';
        if (!empty($where_parts)) {
            $where = 'WHERE ' . implode(' AND ', $where_parts);
        }

        $query = "SELECT c.*, r.title as round_title, r.status as round_status
                  FROM {$wpdb->prefix}sp_competitions c
                  LEFT JOIN {$wpdb->prefix}sp_rounds r ON c.round_id = r.id
                  $where ORDER BY c.start_time ASC";

        if (!empty($values)) {
            $competitions = $wpdb->get_results($wpdb->prepare($query, ...$values));
        } else {
            $competitions = $wpdb->get_results($query);
        }

        return rest_ensure_response($competitions);
    }

    /**
     * Get current user's predictions
     */
    public static function get_my_predictions($request) {
        global $wpdb;

        $user_id = get_current_user_id();
        $round_id = intval($request->get_param('round_id'));

        $where = "WHERE p.user_id = %d";
        $values = [$user_id];

        if ($round_id) {
            $where .= " AND p.round_id = %d";
            $values[] = $round_id;
        }

        $predictions = $wpdb->get_results($wpdb->prepare(
            "SELECT p.*, c.home_team, c.away_team, c.home_score, c.away_score,
                    c.status as comp_status, c.start_time, c.league
             FROM {$wpdb->prefix}sp_predictions p
             LEFT JOIN {$wpdb->prefix}sp_competitions c ON p.competition_id = c.id
             $where
             ORDER BY c.start_time ASC",
            ...$values
        ));

        return rest_ensure_response($predictions);
    }
}
