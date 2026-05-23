<?php
if (!defined('ABSPATH')) {
    exit;
}

class SP_Scoring {

    // امتیازات پایه
    const PARTICIPATION_POINTS  = 1; // شرکت
    const OUTCOME_POINTS        = 3; // پیش‌بینی درست نتیجه
    const HOME_GOAL_POINTS      = 1; // گل تیم میزبان
    const AWAY_GOAL_POINTS      = 1; // گل تیم میهمان
    const GOAL_DIFF_POINTS      = 1; // تفاضل درست
    const RARE_EXACT_BONUS      = 2; // پاداش اگر کمتر از ۱۰٪ کاملاً درست بگویند
    const RARE_THRESHOLD        = 0.10; // ۱۰ درصد

    /**
     * محاسبه امتیازات همه پیش‌بینی‌های یک مسابقه
     */
    public static function calculate_points_for_competition($competition_id, $actual_home, $actual_away) {
        global $wpdb;

        // ✅ بررسی وضعیت مسابقه
        $status = $wpdb->get_var($wpdb->prepare(
            "SELECT status FROM {$wpdb->prefix}sp_competitions WHERE id = %d",
            $competition_id
        ));

        // ✅ اگر تمام نشده → ریست و خروج
        if ($status !== 'finished') {
            $wpdb->update(
                "{$wpdb->prefix}sp_predictions",
                [
                    'points' => 0,
                    'is_exact' => 0,
                    'is_correct_outcome' => 0,
                    'is_calculated' => 0
                ],
                ['competition_id' => $competition_id],
                ['%d', '%d', '%d', '%d'],
                ['%d']
            );
            return;
        }

        $actual_home = intval($actual_home);
        $actual_away = intval($actual_away);
        $actual_diff = $actual_home - $actual_away;
        $actual_outcome = self::get_outcome($actual_home, $actual_away);

        $predictions = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}sp_predictions WHERE competition_id = %d",
            $competition_id
        ));

        if (empty($predictions)) {
            return;
        }

        // ───────────────────────────────────────────────
        // مرحله ۱: محاسبه اولیه و شمارش پیش‌بینی‌های کاملاً درست
        // ───────────────────────────────────────────────
        $calculated = [];
        $exact_count = 0;
        $total_count = count($predictions);

        foreach ($predictions as $pred) {
            $pred_home = intval($pred->predicted_home_score);
            $pred_away = intval($pred->predicted_away_score);
            $pred_diff = $pred_home - $pred_away;
            $predicted_outcome = self::get_outcome($pred_home, $pred_away);

            // ۱. امتیاز شرکت
            $points = self::PARTICIPATION_POINTS;

            // ۲. پیش‌بینی درست نتیجه
            $is_correct_outcome = 0;
            if ($predicted_outcome === $actual_outcome) {
                $points += self::OUTCOME_POINTS;
                $is_correct_outcome = 1;
            }

            // ۳. گل تیم میزبان
            if ($pred_home === $actual_home) {
                $points += self::HOME_GOAL_POINTS;
            }

            // ۴. گل تیم میهمان
            if ($pred_away === $actual_away) {
                $points += self::AWAY_GOAL_POINTS;
            }

            // ۵. تفاضل درست
            if ($pred_diff === $actual_diff) {
                $points += self::GOAL_DIFF_POINTS;
            }

            // پیش‌بینی کاملاً دقیق (همه موارد درست)
            $is_exact = ($pred_home === $actual_home && $pred_away === $actual_away) ? 1 : 0;
            if ($is_exact) {
                $exact_count++;
            }

            $calculated[] = [
                'id'                 => $pred->id,
                'points'             => $points,
                'is_exact'           => $is_exact,
                'is_correct_outcome' => $is_correct_outcome,
            ];
        }

        // ───────────────────────────────────────────────
        // مرحله ۲: بررسی شرط پاداش (کمتر از ۱۰٪ کاملاً درست)
        // ───────────────────────────────────────────────
        $exact_ratio = $total_count > 0 ? ($exact_count / $total_count) : 0;
        $apply_bonus = ($exact_count > 0 && $exact_ratio < self::RARE_THRESHOLD);

        // ───────────────────────────────────────────────
        // مرحله ۳: ذخیره نتایج با اعمال پاداش در صورت لزوم
        // ───────────────────────────────────────────────
        foreach ($calculated as $row) {
            $final_points = $row['points'];

            if ($apply_bonus && $row['is_exact'] === 1) {
                $final_points += self::RARE_EXACT_BONUS;
            }

            $wpdb->update(
                "{$wpdb->prefix}sp_predictions",
                [
                    'points'             => $final_points,
                    'is_exact'           => $row['is_exact'],
                    'is_correct_outcome' => $row['is_correct_outcome'],
                    'is_calculated'      => 1
                ],
                ['id' => $row['id']],
                ['%d', '%d', '%d', '%d'],
                ['%d']
            );
        }

        // همگام‌سازی مجموع‌ها
        $round_id = $wpdb->get_var($wpdb->prepare(
            "SELECT round_id FROM {$wpdb->prefix}sp_competitions WHERE id = %d",
            $competition_id
        ));

        if ($round_id) {
            self::sync_round_totals($round_id);
        }

        self::sync_all_user_totals();
    }

    /**
     * محاسبه مجدد همه مسابقات یک هفته
     */
    public static function recalculate_round($round_id) {
        global $wpdb;

        // ابتدا ریست
        $wpdb->update(
            "{$wpdb->prefix}sp_predictions",
            [
                'points' => 0,
                'is_exact' => 0,
                'is_correct_outcome' => 0,
                'is_calculated' => 0
            ],
            ['round_id' => $round_id],
            ['%d', '%d', '%d', '%d'],
            ['%d']
        );

        // ✅ فقط مسابقات تمام شده
        $competitions = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}sp_competitions 
             WHERE round_id = %d 
             AND status = 'finished'
             AND home_score IS NOT NULL 
             AND away_score IS NOT NULL",
            $round_id
        ));

        foreach ($competitions as $comp) {
            self::calculate_points_for_competition(
                $comp->id,
                $comp->home_score,
                $comp->away_score
            );
        }
    }

    private static function get_outcome($home, $away) {
        if ($home > $away) return 'home_win';
        if ($away > $home) return 'away_win';
        return 'draw';
    }

    public static function sync_round_totals($round_id) {
        global $wpdb;

        $user_stats = $wpdb->get_results($wpdb->prepare(
            "SELECT 
                user_id,
                COALESCE(SUM(points), 0) as total_points,
                COUNT(id) as total_predictions,
                COALESCE(SUM(is_exact), 0) as exact_scores,
                COALESCE(SUM(is_correct_outcome), 0) as correct_outcomes
            FROM {$wpdb->prefix}sp_predictions
            WHERE round_id = %d
            AND is_calculated = 1
            GROUP BY user_id",
            $round_id
        ));

        foreach ($user_stats as $stat) {

            $existing = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}sp_user_rounds 
                 WHERE user_id = %d AND round_id = %d",
                $stat->user_id, $round_id
            ));

            $data = [
                'total_points'      => intval($stat->total_points),
                'total_predictions' => intval($stat->total_predictions),
                'exact_scores'      => intval($stat->exact_scores),
                'correct_outcomes'  => intval($stat->correct_outcomes)
            ];

            if ($existing) {
                $wpdb->update("{$wpdb->prefix}sp_user_rounds", $data, ['id' => $existing]);
            } else {
                $data['user_id'] = $stat->user_id;
                $data['round_id'] = $round_id;
                $wpdb->insert("{$wpdb->prefix}sp_user_rounds", $data);
            }
        }
    }

    public static function sync_all_user_totals() {
        global $wpdb;

        $users = $wpdb->get_results(
            "SELECT 
                user_id,
                COALESCE(SUM(points), 0) as total_points,
                COUNT(id) as total_predictions,
                COALESCE(SUM(is_exact), 0) as exact_scores,
                COALESCE(SUM(is_correct_outcome), 0) as correct_outcomes
            FROM {$wpdb->prefix}sp_predictions
            WHERE is_calculated = 1
            GROUP BY user_id"
        );

        foreach ($users as $u) {

            $wp_user = get_userdata($u->user_id);
            $display_name = $wp_user ? $wp_user->display_name : 'User #' . $u->user_id;

            $exists = $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$wpdb->prefix}sp_users WHERE wp_user_id = %d",
                $u->user_id
            ));

            $data = [
                'display_name'      => $display_name,
                'total_points'      => intval($u->total_points),
                'total_predictions' => intval($u->total_predictions),
                'exact_scores'      => intval($u->exact_scores),
                'correct_outcomes'  => intval($u->correct_outcomes)
            ];

            if ($exists) {
                $wpdb->update("{$wpdb->prefix}sp_users", $data, ['id' => $exists]);
            } else {
                $data['wp_user_id'] = $u->user_id;
                $wpdb->insert("{$wpdb->prefix}sp_users", $data);
            }
        }
    }

    public static function sync_all_round_totals() {
        global $wpdb;
        $round_ids = $wpdb->get_col("SELECT id FROM {$wpdb->prefix}sp_rounds");
        foreach ($round_ids as $round_id) {
            self::sync_round_totals($round_id);
        }
    }
}