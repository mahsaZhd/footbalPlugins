<?php
if (!defined('ABSPATH')) {
    exit;
}

class SP_Shortcodes {

    public static function register() {
        add_shortcode('sp_predictions_page', [__CLASS__, 'predictions_page']);
        add_shortcode('sp_leaderboard', [__CLASS__, 'leaderboard']);
    }

    public static function predictions_page() {
        if (!is_user_logged_in()) {
            return '<div class="sp-notice">' .
                sprintf(
                    __('برای ثبت پیش‌بینی لطفاً <a href="%s">وارد شوید</a>.', 'sport-predictor'),
                    esc_url(wp_login_url(get_permalink()))
                ) .
            '</div>';
        }

        global $wpdb;
        $user_id = get_current_user_id();

        $all_predictions = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}sp_predictions WHERE user_id = %d",
            $user_id
        ));

        $predictions_map = [];
        foreach ($all_predictions as $pred) {
            $predictions_map[$pred->competition_id] = $pred;
        }

        $user_rounds_data = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}sp_user_rounds WHERE user_id = %d",
            $user_id
        ));

        $user_rounds_map = [];
        foreach ($user_rounds_data as $ur) {
            $user_rounds_map[$ur->round_id] = $ur;
        }

        // Active rounds
        $active_rounds = $wpdb->get_results(
            "SELECT * FROM {$wpdb->prefix}sp_rounds 
             WHERE status = 'active'
             ORDER BY start_date DESC"
        );

        // Previous rounds (any round that isn't active and the user has predictions/stats in)
        $previous_rounds = $wpdb->get_results(
            "SELECT * FROM {$wpdb->prefix}sp_rounds 
             WHERE status != 'active'
             ORDER BY start_date DESC"
        );

        ob_start();
        echo '<div class="sp-predictions-wrap">';
        echo '<p class="sp-user-info"> <strong>' . esc_html(wp_get_current_user()->display_name) . '</strong></p>';

        // ============== TABS NAV ==============
        echo '<div class="sp-tabs">';
        echo '<div class="sp-tabs-nav">';
        echo '<button type="button" class="sp-tab-btn sp-tab-active" data-tab="active">' .
                __('راند فعال', 'sport-predictor') . '</button>';
        echo '<button type="button" class="sp-tab-btn" data-tab="previous">' .
                __('پیش‌بینی‌های قبلی', 'sport-predictor') . '</button>';
        echo '</div>';

        // ============== ACTIVE TAB ==============
        echo '<div class="sp-tab-content sp-tab-content-active" data-tab-content="active">';

        if (empty($active_rounds)) {
            echo '<p class="sp-notice">' . __('در حال حاضر هیچ راند فعالی وجود ندارد.', 'sport-predictor') . '</p>';
        } else {
            foreach ($active_rounds as $round) {
                self::render_round($round, $predictions_map, $user_rounds_map, false);
            }
        }
        echo '</div>';

        // ============== PREVIOUS TAB ==============
        echo '<div class="sp-tab-content" data-tab-content="previous">';

        if (empty($previous_rounds)) {
            echo '<p class="sp-notice">' . __('هنوز هیچ پیش‌بینی قبلی وجود ندارد.', 'sport-predictor') . '</p>';
        } else {
            $has_any = false;
            foreach ($previous_rounds as $round) {
                // Only show rounds where user has predictions or stats
                $competitions = $wpdb->get_results($wpdb->prepare(
                    "SELECT * FROM {$wpdb->prefix}sp_competitions WHERE round_id = %d ORDER BY start_time ASC",
                    $round->id
                ));

                if (empty($competitions)) continue;

                $user_has_preds = false;
                foreach ($competitions as $comp) {
                    if (isset($predictions_map[$comp->id])) {
                        $user_has_preds = true;
                        break;
                    }
                }

                if (!$user_has_preds && !isset($user_rounds_map[$round->id])) continue;

                $has_any = true;
                self::render_round($round, $predictions_map, $user_rounds_map, true);
            }

            if (!$has_any) {
                echo '<p class="sp-notice">' . __('شما در هیچ راند گذشته‌ای پیش‌بینی ثبت نکرده‌اید.', 'sport-predictor') . '</p>';
            }
        }
        echo '</div>';

        echo '</div>'; // end tabs
        echo '</div>'; // end wrap

        // ============== TAB STYLES + SCRIPT ==============
        ?>
        <style>
            .sp-tabs-nav {
                display: flex;
                gap: 8px;
                border-bottom: 2px solid #e5e7eb;
                margin-bottom: 20px;
            }
            .sp-tab-btn {
                background: none;
                border: none;
                padding: 10px 20px;
                font-size: 16px;
                font-weight: 600;
                cursor: pointer;
                color: #6b7280;
                border-bottom: 3px solid transparent;
                margin-bottom: -2px;
                transition: all 0.2s ease;
            }
            .sp-tab-btn:hover {
                color: #2563eb;
            }
            .sp-tab-btn.sp-tab-active {
                color: #2563eb;
                border-bottom-color: #2563eb;
            }
            .sp-tab-content {
                display: none;
            }
            .sp-tab-content.sp-tab-content-active {
                display: block;
            }
        </style>
        <script>
            (function() {
                document.querySelectorAll('.sp-tabs-nav .sp-tab-btn').forEach(function(btn) {
                    btn.addEventListener('click', function() {
                        var target = this.getAttribute('data-tab');
                        var wrap = this.closest('.sp-tabs');

                        wrap.querySelectorAll('.sp-tab-btn').forEach(function(b) {
                            b.classList.remove('sp-tab-active');
                        });
                        this.classList.add('sp-tab-active');

                        wrap.querySelectorAll('.sp-tab-content').forEach(function(c) {
                            c.classList.remove('sp-tab-content-active');
                        });
                        var activeContent = wrap.querySelector('[data-tab-content="' + target + '"]');
                        if (activeContent) activeContent.classList.add('sp-tab-content-active');
                    });
                });
            })();
        </script>
        <?php
        return ob_get_clean();
    }

    /**
     * Render a single round block
     *
     * @param object $round
     * @param array  $predictions_map
     * @param array  $user_rounds_map
     * @param bool   $force_locked  When true (previous tab), display all matches as locked/finished view only
     */
    private static function render_round($round, $predictions_map, $user_rounds_map, $force_locked = false) {
        global $wpdb;

        $competitions = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}sp_competitions WHERE round_id = %d ORDER BY start_time ASC",
            $round->id
        ));

        if (empty($competitions)) return;

        $round_stats = isset($user_rounds_map[$round->id]) ? $user_rounds_map[$round->id] : null;
        $round_points = $round_stats ? intval($round_stats->total_points) : 0;

        echo '<div class="sp-round-block">';
        echo '<div class="sp-round-header">';
        echo '<h2 class="sp-round-title">' . esc_html($round->title) . '</h2>';
        echo '<div class="sp-round-points-summary">';
        echo '<span class="sp-round-total-points">' .
            sprintf(__('%d :امتیاز نهایی راند', 'sport-predictor'), $round_points) .
            '</span>';
        echo '</div></div>';

        foreach ($competitions as $comp) {
            $prediction = isset($predictions_map[$comp->id]) ? $predictions_map[$comp->id] : null;
            $status_class = 'sp-comp-' . $comp->status;

            echo '<div class="sp-competition ' . esc_attr($status_class) . '">';
            echo '<div class="sp-comp-header">';
            echo '<span class="sp-league">' . esc_html($comp->league) . '</span>';
            echo '<span class="sp-time">' . date_i18n(get_option('date_format') . ' ' . get_option('time_format'), strtotime($comp->start_time)) . '</span>';
            echo '<span class="sp-comp-status-badge sp-status-' . esc_attr($comp->status) . '">' .
                esc_html(sp_admin_translate_status($comp->status)) .
                '</span>';
            echo '</div>';

            echo '<div class="sp-comp-body">';
            echo '<span class="sp-team sp-home">' . esc_html($comp->home_team) . '</span>';

            // ================= STATUS HANDLING =================

            if ($force_locked) {
                // Always show as a read-only / finished view in the "previous" tab
                if ($comp->status === 'finished') {
                    echo '<div class="sp-score-area sp-finished">';
                    echo '<div class="sp-actual-result">' .
                        __('نتیجه:', 'sport-predictor') .
                        ' <strong>' . intval($comp->home_score) .
                        ' - ' . intval($comp->away_score) .
                        '</strong></div>';

                    if ($prediction) {
                        $points_class = 'sp-points-0';
                        if ($prediction->points == 5) $points_class = 'sp-points-5';
                        elseif ($prediction->points == 3) $points_class = 'sp-points-3';

                        echo '<div class="sp-your-prediction">' .
                            __('پیش‌بینی شما:', 'sport-predictor') . ' ' .
                            intval($prediction->predicted_home_score) . ' - ' .
                            intval($prediction->predicted_away_score) .
                            '</div>';

                        echo '<div class="sp-points-earned ' . $points_class . '">+' .
                            intval($prediction->points) . ' ' .
                            __('امتیاز', 'sport-predictor') .
                            '</div>';
                    } else {
                        echo '<div class="sp-your-prediction">' .
                            __('پیش‌بینی ثبت نشده', 'sport-predictor') .
                            '</div>';
                    }
                    echo '</div>';
                } else {
                    echo '<div class="sp-score-area sp-locked">';
                    if ($prediction) {
                        echo '<span class="sp-locked-score">' .
                            intval($prediction->predicted_home_score) . ' - ' .
                            intval($prediction->predicted_away_score) .
                            '</span>';
                        echo '<span class="sp-locked-label">' .
                            __('پیش‌بینی شما', 'sport-predictor') .
                            '</span>';
                    } else {
                        echo '<span class="sp-locked-label">' .
                            __('پیش‌بینی ثبت نشده است', 'sport-predictor') .
                            '</span>';
                    }
                    echo '</div>';
                }

            } elseif ($comp->status === 'disabled') {

                echo '<div class="sp-score-area sp-disabled-area">';
                echo '<span class="sp-coming-soon">' . __('به زودی', 'sport-predictor') . '</span>';

                if ($prediction) {
                    echo '<br><span class="sp-locked-label">' .
                        __('ثبت شده:', 'sport-predictor') . ' ' .
                        intval($prediction->predicted_home_score) . ' - ' .
                        intval($prediction->predicted_away_score) .
                        '</span>';
                }
                echo '</div>';

            } elseif ($comp->status === 'enabled') {

                $ph = $prediction ? intval($prediction->predicted_home_score) : '';
                $pa = $prediction ? intval($prediction->predicted_away_score) : '';

                echo '<div class="sp-score-area sp-prediction-form" data-comp-id="' . intval($comp->id) . '">';
                echo '<input type="number" min="0" max="99" class="sp-score-input sp-home-score" value="' . esc_attr($ph) . '" placeholder="0">';
                echo '<span class="sp-vs">-</span>';
                echo '<input type="number" min="0" max="99" class="sp-score-input sp-away-score" value="' . esc_attr($pa) . '" placeholder="0">';
                echo '<button class="sp-submit-btn" onclick="spSubmitPrediction(this)">' . __('ذخیره', 'sport-predictor') . '</button>';
                echo '<span class="sp-save-msg">';
                if ($prediction) {
                    echo __('✓ ذخیره شد', 'sport-predictor');
                }
                echo '</span>';
                echo '</div>';

            } elseif ($comp->status === 'in_progress') {

                echo '<div class="sp-score-area sp-locked">';

                if ($prediction) {
                    echo '<span class="sp-locked-score">' .
                        intval($prediction->predicted_home_score) . ' - ' .
                        intval($prediction->predicted_away_score) .
                        '</span>';
                    echo '<span class="sp-locked-label">' .
                        __('پیش‌بینی شما (قفل شده)', 'sport-predictor') .
                        '</span>';
                } else {
                    echo '<span class="sp-locked-label">' .
                        __('پیش‌بینی ثبت نشده است', 'sport-predictor') .
                        '</span>';
                }
                echo '</div>';

            } elseif ($comp->status === 'finished') {

                echo '<div class="sp-score-area sp-finished">';
                echo '<div class="sp-actual-result">' .
                    __('نتیجه:', 'sport-predictor') .
                    ' <strong>' . intval($comp->home_score) .
                    ' - ' . intval($comp->away_score) .
                    '</strong></div>';

                if ($prediction) {
                    $points_class = 'sp-points-0';
                    if ($prediction->points == 5) $points_class = 'sp-points-5';
                    elseif ($prediction->points == 3) $points_class = 'sp-points-3';

                    echo '<div class="sp-your-prediction">' .
                        __('پیش‌بینی شما:', 'sport-predictor') . ' ' .
                        intval($prediction->predicted_home_score) . ' - ' .
                        intval($prediction->predicted_away_score) .
                        '</div>';

                    echo '<div class="sp-points-earned ' . $points_class . '">+' .
                        intval($prediction->points) . ' ' .
                        __('امتیاز', 'sport-predictor') .
                        '</div>';
                } else {
                    echo '<div class="sp-your-prediction">' .
                        __('پیش‌بینی ثبت نشده', 'sport-predictor') .
                        '</div>';
                }
                echo '</div>';
            }

            echo '<span class="sp-team sp-away">' . esc_html($comp->away_team) . '</span>';
            echo '</div></div>';
        }

        echo '</div>';
    }

    // ==================== LEADERBOARD ====================

    public static function leaderboard() {

        global $wpdb;

        $players = $wpdb->get_results(
            "SELECT * FROM {$wpdb->prefix}sp_users 
             ORDER BY total_points DESC, exact_scores DESC, total_predictions DESC 
             LIMIT 100"
        );

        ob_start();

        echo '<div class="sp-leaderboard-wrap">';
        echo '<h2 class="sp-lb-title">' . __('جدول رتبه‌بندی', 'sport-predictor') . '</h2>';

        if (empty($players)) {
            echo '<p class="sp-notice">' .
                __('هنوز بازیکنی ثبت نشده است. اولین پیش‌بینی را شما انجام دهید!', 'sport-predictor') .
                '</p></div>';
            return ob_get_clean();
        }

        echo '<table class="sp-leaderboard-table">';
        echo '<thead><tr>
                <th>' . __('رتبه', 'sport-predictor') . '</th>
                <th>' . __('بازیکن', 'sport-predictor') . '</th>
                <th>' . __('امتیاز', 'sport-predictor') . '</th>
                <th>' . __('تعداد پیش‌بینی', 'sport-predictor') . '</th>
                <th>' . __('نتیجه دقیق', 'sport-predictor') . '</th>
                <th>' . __('نتیجه صحیح', 'sport-predictor') . '</th>
              </tr></thead><tbody>';

        $rank = 1;

        foreach ($players as $player) {

            $highlight = (is_user_logged_in() && $player->wp_user_id == get_current_user_id())
                ? ' class="sp-lb-current-user"'
                : '';

            echo '<tr' . $highlight . '>';
            echo '<td>' . $rank++ . '</td>';
            echo '<td>' . esc_html($player->display_name) . '</td>';
            echo '<td><strong>' . intval($player->total_points) . '</strong></td>';
            echo '<td>' . intval($player->total_predictions) . '</td>';
            echo '<td>' . intval($player->exact_scores) . '</td>';
            echo '<td>' . intval($player->correct_outcomes) . '</td>';
            echo '</tr>';
        }

        echo '</tbody></table></div>';

        return ob_get_clean();
    }
}