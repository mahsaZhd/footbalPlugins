<?php
if (!defined('ABSPATH')) {
    exit;
}

class SP_Admin {

    public static function register_menu() {
        add_menu_page('پیش‌بینی ورزشی', 'پیش‌بینی ورزشی', 'manage_options', 'sp-dashboard', [__CLASS__, 'page_dashboard'], 'dashicons-awards', 30);
        add_submenu_page('sp-dashboard', 'داشبورد', 'داشبورد', 'manage_options', 'sp-dashboard', [__CLASS__, 'page_dashboard']);
        add_submenu_page('sp-dashboard', 'راندها', 'راندها', 'manage_options', 'sp-rounds', [__CLASS__, 'page_rounds']);
        add_submenu_page('sp-dashboard', 'بازی ها', 'بازی ها', 'manage_options', 'sp-competitions', [__CLASS__, 'page_competitions']);
        add_submenu_page('sp-dashboard', 'نتایج و امتیازها', 'نتایج و امتیازها', 'manage_options', 'sp-results', [__CLASS__, 'page_results']);
        add_submenu_page('sp-dashboard', 'شرکت کننده گان', 'شرکت کننده گان', 'manage_options', 'sp-players', [__CLASS__, 'page_players']);
        add_submenu_page(
    'sp-dashboard',
    'تنظیمات',
    'تنظیمات',
    'manage_options',
    'sp-settings',
    [__CLASS__, 'page_settings']
);
    }

    // ==================== EARLY HANDLERS (BEFORE OUTPUT) ====================
  public static function handle_early_actions() {
    global $wpdb;

    if (!is_admin() || !current_user_can('manage_options')) {
        return;
    }

    if (!isset($_GET['page'])) {
        return;
    }

    // =========================
    // TOGGLE ROUND (activate / deactivate) - با Nonce
    // =========================
    if ($_GET['page'] === 'sp-rounds' 
        && isset($_GET['toggle_round']) 
        && isset($_GET['round_id'])
        && isset($_GET['_wpnonce'])
    ) {
        $round_id = intval($_GET['round_id']);

       
        if (!wp_verify_nonce($_GET['_wpnonce'], 'sp_toggle_round_' . $round_id)) {
            wp_die('درخواست نامعتبر است.');
        }

        $round = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}sp_rounds WHERE id = %d",
                $round_id
            )
        );

        if ($round) {
            // ACTIVATE
            if ($round->status === 'disabled') {
                if ($round->end_date >= current_time('mysql')) {
                    $wpdb->update(
                        "{$wpdb->prefix}sp_rounds",
                        ['status' => 'active'],
                        ['id' => $round_id]
                    );
                    $wpdb->update(
                        "{$wpdb->prefix}sp_competitions",
                        ['status' => 'enabled'],
                        ['round_id' => $round_id]
                    );
                    $redirect_msg = 'activated';
                } else {
                    $redirect_msg = 'ended';
                }
            // DEACTIVATE
            } else {
                $wpdb->update(
                    "{$wpdb->prefix}sp_rounds",
                    ['status' => 'disabled'],
                    ['id' => $round_id]
                );
                $wpdb->update(
                    "{$wpdb->prefix}sp_competitions",
                    ['status' => 'disabled'],
                    ['round_id' => $round_id]
                );
                $redirect_msg = 'deactivated';
            }

            wp_safe_redirect(admin_url('admin.php?page=sp-rounds&sp_msg=' . $redirect_msg));
            exit;
        }
    }
}

    // ==================== DASHBOARD ====================

    public static function page_dashboard() {
        global $wpdb;
        $total_rounds = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}sp_rounds");
        $active_rounds = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}sp_rounds WHERE status = 'active'");
        $total_competitions = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}sp_competitions");
        $open_predictions = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}sp_competitions WHERE status = 'enabled'");
        $total_predictions = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}sp_predictions");
        $total_players = $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}sp_users");
        ?>
        <div class="wrap">
            <h1>پیش‌بینی ورزشی — داشبورد</h1>
            <div class="sp-dashboard-cards">
                <div class="sp-card"><h3><?php echo $total_rounds; ?></h3><p>کل راندها</p></div>
                <div class="sp-card"><h3><?php echo $active_rounds; ?></h3><p>راندهای فعال</p></div>
                <div class="sp-card"><h3><?php echo $total_competitions; ?></h3><p>کل بازی ها</p></div>
                <div class="sp-card"><h3><?php echo $open_predictions; ?></h3><p>باز برای پیش‌بینی</p></div>
                <div class="sp-card"><h3><?php echo $total_predictions; ?></h3><p>کل پیش‌بینی‌ها</p></div>
                <div class="sp-card"><h3><?php echo $total_players; ?></h3><p>کل شرکت کننده گان</p></div>
            </div>
        </div>
        <?php
    }
    // ==================== ROUNDS ====================
public static function page_rounds() {
    global $wpdb;

    // نمایش پیام بعد از redirect
    if (isset($_GET['sp_msg'])) {
        if ($_GET['sp_msg'] === 'activated') {
            echo '<div class="notice notice-success"><p>راند و تمام بازی ها آن فعال شدند.</p></div>';
        } elseif ($_GET['sp_msg'] === 'deactivated') {
            echo '<div class="notice notice-success"><p>راند و تمام بازی ها آن غیرفعال شدند.</p></div>';
        } elseif ($_GET['sp_msg'] === 'ended') {
            echo '<div class="notice notice-error"><p>این راند به پایان رسیده است و قابل فعال‌سازی نیست.</p></div>';
        }
    }

    /* =========================
        راندهای دارای همپوشانی
    ========================== */
    $check_overlap = function($start_date, $end_date, $exclude_id = 0) use ($wpdb) {
        $sql = "SELECT id, title, start_date, end_date 
                FROM {$wpdb->prefix}sp_rounds 
                WHERE start_date < %s 
                  AND end_date   > %s";

        $params = [$end_date, $start_date];

        if ($exclude_id > 0) {
            $sql .= " AND id != %d";
            $params[] = $exclude_id;
        }

        return $wpdb->get_results($wpdb->prepare($sql, $params));
    };

    /* =========================
        نمایش هشدار همپوشانی
    ========================== */
    $render_overlap_warning = function($overlaps) {
        if (empty($overlaps)) return;

        echo '<div class="notice notice-warning"><p>';
        echo '<strong>⚠ هشدار همپوشانی تاریخ:</strong> ';
        echo 'بازه‌ی تاریخ این راند با راندهای زیر همپوشانی دارد (راند ذخیره شد اما بهتر است بازنگری کنید):';
        echo '</p><ul style="list-style:disc; margin-right:25px;">';
        foreach ($overlaps as $o) {
            echo '<li>'
                . '<strong>' . esc_html($o->title) . '</strong> '
                . '(از ' . esc_html($o->start_date) . ' تا ' . esc_html($o->end_date) . ')'
                . ' — <a href="' . admin_url('admin.php?page=sp-rounds&edit_round=' . $o->id) . '">ویرایش</a>'
                . '</li>';
        }
        echo '</ul></div>';
    };


    /* =========================
       افزودن راند جدید
    ========================== */
    if (isset($_POST['sp_add_round']) && check_admin_referer('sp_round_action')) {

        $title       = sanitize_text_field($_POST['round_title']);
        $start_date  = sanitize_text_field($_POST['start_date']);
        $end_date    = sanitize_text_field($_POST['end_date']);
        $description = isset($_POST['round_description']) 
                        ? wp_kses_post($_POST['round_description']) 
                        : '';

        $wpdb->insert("{$wpdb->prefix}sp_rounds", [
            'title'       => $title,
            'start_date'  => $start_date,
            'end_date'    => $end_date,
            'description' => $description,
            'status'      => 'disabled'
        ]);

        $new_id = $wpdb->insert_id;

        echo '<div class="notice notice-success"><p>راند با موفقیت اضافه شد.</p></div>';

        $overlaps = $check_overlap($start_date, $end_date, $new_id);
        $render_overlap_warning($overlaps);
    }


    /* =========================
       ویرایش راند
    ========================== */
    if (isset($_POST['sp_edit_round']) && check_admin_referer('sp_edit_round_action')) {

        $round_id    = intval($_POST['round_id']);
        $title       = sanitize_text_field($_POST['round_title']);
        $start_date  = sanitize_text_field($_POST['start_date']);
        $end_date    = sanitize_text_field($_POST['end_date']);
        $description = isset($_POST['round_description']) 
                        ? wp_kses_post($_POST['round_description']) 
                        : '';

        $current_status = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT status FROM {$wpdb->prefix}sp_rounds WHERE id = %d",
                $round_id
            )
        );

        $wpdb->update(
            "{$wpdb->prefix}sp_rounds",
            [
                'title'       => $title,
                'start_date'  => $start_date,
                'end_date'    => $end_date,
                'description' => $description,
                'status'      => $current_status
            ],
            ['id' => $round_id]
        );

        echo '<div class="notice notice-success"><p>راند با موفقیت ویرایش شد.</p></div>';

        $overlaps = $check_overlap($start_date, $end_date, $round_id);
        $render_overlap_warning($overlaps);
    }


    /* =========================
       حذف راند
    ========================== */
    if (isset($_GET['delete_round']) && check_admin_referer('sp_delete_round_' . $_GET['delete_round'])) {

        $round_id = intval($_GET['delete_round']);

        $wpdb->delete("{$wpdb->prefix}sp_predictions",  ['round_id' => $round_id]);
        $wpdb->delete("{$wpdb->prefix}sp_competitions", ['round_id' => $round_id]);
        $wpdb->delete("{$wpdb->prefix}sp_user_rounds",  ['round_id' => $round_id]);
        $wpdb->delete("{$wpdb->prefix}sp_rounds",       ['id' => $round_id]);

        echo '<div class="notice notice-success"><p>راند حذف شد.</p></div>';
    }


    /* =========================
       تشخیص حالت ویرایش
    ========================== */
    $edit_round = null;

    if (isset($_GET['edit_round'])) {
        $edit_id = intval($_GET['edit_round']);

        $edit_round = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}sp_rounds WHERE id = %d",
                $edit_id
            )
        );
    }


    /* =========================
       دریافت لیست راندها
    ========================== */
    $rounds = $wpdb->get_results("
        SELECT r.*,
        COUNT(c.id) as comp_count,
        GROUP_CONCAT(CONCAT(c.home_team, ' - ', c.away_team) SEPARATOR '||') as competitions_list
        FROM {$wpdb->prefix}sp_rounds r
        LEFT JOIN {$wpdb->prefix}sp_competitions c 
            ON c.round_id = r.id
        GROUP BY r.id
        ORDER BY r.start_date DESC
    ");


/* =========================
       تشخیص راندهای دارای همپوشانی
    ========================== */
    $overlap_map = [];
    foreach ($rounds as $r1) {
        foreach ($rounds as $r2) {
            if ($r1->id === $r2->id) continue;
            if ($r1->start_date < $r2->end_date && $r1->end_date > $r2->start_date) {
                $overlap_map[$r1->id][] = $r2;
            }
        }
    }

    /* =========================
        تشخیص وضعیت واقعی راند با در نظر گرفتن زمان پایان
    ========================== */
    $get_effective_status = function($round) {
        if (strtotime($round->end_date) < current_time('timestamp')) {
            return 'ended';
        }
        return $round->status;
    };

    $get_status_label = function($status) {
        switch ($status) {
            case 'active':   return 'فعال';
            case 'disabled': return 'غیرفعال';
            case 'ended':    return 'پایان راند';
            default:         return ucfirst($status);
        }
    };
?>

<div class="wrap">
    <h1>مدیریت راندها</h1>

    <!-- فرم افزودن / ویرایش -->
    <div class="sp-form-box">
        <h2><?php echo $edit_round ? 'ویرایش راند' : 'افزودن راند جدید'; ?></h2>

        <form method="post">

            <?php
            if ($edit_round) {
                wp_nonce_field('sp_edit_round_action');
                echo '<input type="hidden" name="round_id" value="'.esc_attr($edit_round->id).'">';
            } else {
                wp_nonce_field('sp_round_action');
            }
            ?>

            <table class="form-table">
                <tr>
                    <th>عنوان</th>
                    <td>
                        <input type="text"
                               name="round_title"
                               required
                               class="regular-text"
                               value="<?php echo $edit_round ? esc_attr($edit_round->title) : ''; ?>">
                    </td>
                </tr>

                <tr>
                    <th>تاریخ شروع</th>
                    <td>
                        <input type="datetime-local"
                               name="start_date"
                               required
                               value="<?php echo $edit_round ? date('Y-m-d\TH:i', strtotime($edit_round->start_date)) : ''; ?>">
                    </td>
                </tr>

                <tr>
                    <th>تاریخ پایان</th>
                    <td>
                        <input type="datetime-local"
                               name="end_date"
                               required
                               value="<?php echo $edit_round ? date('Y-m-d\TH:i', strtotime($edit_round->end_date)) : ''; ?>">
                    </td>
                </tr>

                <tr>
                    <th>
                        <label for="round_description">توضیحات</label>
                    </th>
                    <td>
                        <textarea name="round_description"
                                  id="round_description"
                                  rows="5"
                                  class="large-text"
                                  placeholder="توضیحات مربوط به این راند را وارد کنید..."
                        ><?php echo $edit_round ? esc_textarea($edit_round->description) : ''; ?></textarea>
                        <p class="description">می‌توانید توضیحاتی درباره‌ی این راندبنویسید.</p>
                    </td>
                </tr>
            </table>

            <p>
                <?php if ($edit_round): ?>
                    <input type="submit" name="sp_edit_round" value="ذخیره تغییرات" class="button button-primary">
                    <a href="<?php echo admin_url('admin.php?page=sp-rounds'); ?>" class="button">انصراف</a>
                <?php else: ?>
                    <input type="submit" name="sp_add_round" value="افزودن راند" class="button button-primary">
                <?php endif; ?>
            </p>
        </form>
    </div>


    <!-- جدول همه راندها -->
    <h2>همه راندها</h2>

    <table class="widefat striped">
        <thead>
            <tr>
                <th>شناسه</th>
                <th>عنوان</th>
                <th>شروع</th>
                <th>پایان</th>
                <th>وضعیت</th>
                <th>بازی ها</th>
                <th>لیست بازی ها</th>
                <th>عملیات</th>
            </tr>
        </thead>
        <tbody>

 <?php foreach ($rounds as $round): ?>
    <tr>
        <td><?php echo $round->id; ?></td>
        <td>
            <?php echo esc_html($round->title); ?>
            <?php if (!empty($overlap_map[$round->id])): ?>
                <?php
                    $titles = array_map(function($o){ return $o->title; }, $overlap_map[$round->id]);
                    $tooltip = 'همپوشانی با: ' . implode('، ', $titles);
                ?>
                <span title="<?php echo esc_attr($tooltip); ?>"
                      style="color:#b26a00; background:#fff4d6; border:1px solid #ffb900; padding:1px 6px; border-radius:3px; font-size:11px; margin-right:5px;">
                    ⚠ همپوشانی
                </span>
            <?php endif; ?>

            <?php if (!empty($round->description)): ?>
                <div style="color:#666; font-size:12px; margin-top:4px;">
                    <?php echo esc_html(wp_trim_words($round->description, 15, '...')); ?>
                </div>
            <?php endif; ?>
        </td>
        <td><?php echo esc_html($round->start_date); ?></td>
        <td><?php echo esc_html($round->end_date); ?></td>
      <td>
    <?php 
        $effective_status = $get_effective_status($round);
        $label = $get_status_label($effective_status);
    ?>
    <span class="sp-status sp-status-<?php echo esc_attr($effective_status); ?>">
        <?php echo esc_html($label); ?>
    </span>
</td>

        <td><?php echo $round->comp_count; ?></td>

        <td>
            <?php 
            $competitions = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT id, home_team, away_team 
                     FROM {$wpdb->prefix}sp_competitions 
                     WHERE round_id = %d",
                    $round->id
                )
            );

            if ($competitions) {
                foreach ($competitions as $comp) {
                    $edit_link = admin_url('admin.php?page=sp-competitions&edit_comp=' . $comp->id);
                    echo '<div style="margin-bottom:4px;">
                            <a href="' . esc_url($edit_link) . '">
                                ' . esc_html($comp->home_team . ' - ' . $comp->away_team) . '
                            </a>
                          </div>';
                }
            } else {
                echo '<span style="color:#999;">بدون بازی </span>';
            }
            ?>
        </td>

     <td>
    <a href="<?php echo admin_url('admin.php?page=sp-rounds&edit_round=' . $round->id); ?>"
       class="button button-small">ویرایش</a>

    <?php 
    // وضعیت واقعی راند را بگیر (با در نظر گرفتن تاریخ پایان)
    $effective_status = $get_effective_status($round);
    ?>

    <?php if ($effective_status !== 'ended'): ?>
     <?php 
$toggle_url = wp_nonce_url(
    admin_url('admin.php?page=sp-rounds&toggle_round=1&round_id=' . $round->id),
    'sp_toggle_round_' . $round->id
);
?>

<?php if ($round->status === 'disabled'): ?>
    <a href="<?php echo esc_url($toggle_url); ?>"
       class="button button-small button-primary">
       فعال‌سازی
    </a>
<?php else: ?>
    <a href="<?php echo esc_url($toggle_url); ?>"
       class="button button-small">
       غیرفعال‌سازی
    </a>
<?php endif; ?>
    <?php endif; ?>

    <a href="<?php echo wp_nonce_url(
        admin_url('admin.php?page=sp-rounds&delete_round=' . $round->id),
        'sp_delete_round_' . $round->id
    ); ?>"
       class="button button-small"
       onclick="return confirm('این راند و تمام بازی ها آن حذف شود؟');">
       حذف
    </a>
</td>
    </tr>
        <?php endforeach; ?>

        </tbody>
    </table>
</div>

<?php
}

    // ==================== COMPETITIONS ====================
    public static function page_competitions() {
        global $wpdb;

     if (isset($_POST['sp_add_competition']) && check_admin_referer('sp_competition_action')) {
    $round_id = intval($_POST['round_id']);

    
    $round_check = $wpdb->get_row($wpdb->prepare(
        "SELECT end_date FROM {$wpdb->prefix}sp_rounds WHERE id = %d",
        $round_id
    ));

    if (!$round_check || $round_check->end_date < current_time('mysql')) {
        echo '<div class="notice notice-error"><p>این راند به پایان رسیده است و نمی‌توانید بازی جدیدی به آن اضافه کنید.</p></div>';
    } else {
        $home_team = sanitize_text_field($_POST['home_team']);
        $away_team = sanitize_text_field($_POST['away_team']);
        $league = sanitize_text_field($_POST['league']);
        $start_time = sanitize_text_field($_POST['start_time']);

        $now = current_time('mysql');
        $ten_days = date('Y-m-d H:i:s', strtotime($now . ' +10 days'));

        $status = 'disabled';
        if ($start_time <= $ten_days && $start_time > $now) $status = 'enabled';
        if ($start_time <= $now) $status = 'in_progress';

        $wpdb->insert("{$wpdb->prefix}sp_competitions", [
            'round_id'   => $round_id,
            'home_team'  => $home_team,
            'away_team'  => $away_team,
            'league'     => $league,
            'start_time' => $start_time,
            'status'     => $status
        ]);

        echo '<div class="notice notice-success"><p>بازی اضافه شد.</p></div>';
    }
}


        if (isset($_POST['sp_edit_competition']) && check_admin_referer('sp_edit_competition_action')) {

            $comp_id    = intval($_POST['competition_id']);
            $round_id   = intval($_POST['round_id']);
            $home_team  = sanitize_text_field($_POST['home_team']);
            $away_team  = sanitize_text_field($_POST['away_team']);
            $league     = sanitize_text_field($_POST['league']);
            $start_time = sanitize_text_field($_POST['start_time']);

            $now = current_time('mysql');
            $ten_days = date('Y-m-d H:i:s', strtotime($now . ' +10 days'));

            $current_status = $wpdb->get_var($wpdb->prepare(
                "SELECT status FROM {$wpdb->prefix}sp_competitions WHERE id = %d", $comp_id
            ));

            if ($current_status === 'finished') {
                $status = 'finished';
            } else {
                $status = 'disabled';
                if ($start_time <= $ten_days && $start_time > $now) $status = 'enabled';
                if ($start_time <= $now) $status = 'in_progress';
            }

            $wpdb->update(
                "{$wpdb->prefix}sp_competitions",
                [
                    'round_id'   => $round_id,
                    'home_team'  => $home_team,
                    'away_team'  => $away_team,
                    'league'     => $league,
                    'start_time' => $start_time,
                    'status'     => $status
                ],
                ['id' => $comp_id]
            );

            echo '<div class="notice notice-success"><p>بازی  ویرایش شد.</p></div>';
        }


        if (isset($_POST['sp_set_final_score']) && check_admin_referer('sp_set_score_action')) {

            $comp_id    = intval($_POST['competition_id']);
            $home_score = intval($_POST['final_home_score']);
            $away_score = intval($_POST['final_away_score']);

            $wpdb->update("{$wpdb->prefix}sp_competitions", [
                'home_score' => $home_score,
                'away_score' => $away_score,
                'status'     => 'finished'
            ], ['id' => $comp_id]);

            if (class_exists('SP_Scoring')) {
                SP_Scoring::calculate_points_for_competition($comp_id, $home_score, $away_score);
            }

            echo '<div class="notice notice-success"><p>نتیجه نهایی ذخیره و امتیازها محاسبه شد.</p></div>';
        }


        if (isset($_GET['clear_result']) && check_admin_referer('sp_clear_result_' . $_GET['clear_result'])) {

            $comp_id = intval($_GET['clear_result']);

            $comp = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}sp_competitions WHERE id = %d", $comp_id
            ));

            if ($comp) {
                $now = current_time('mysql');
                $ten_days = date('Y-m-d H:i:s', strtotime($now . ' +10 days'));

                $status = 'disabled';
                if ($comp->start_time <= $ten_days && $comp->start_time > $now) $status = 'enabled';
                if ($comp->start_time <= $now) $status = 'in_progress';

                $wpdb->update("{$wpdb->prefix}sp_competitions", [
                    'home_score' => null,
                    'away_score' => null,
                    'status'     => $status
                ], ['id' => $comp_id]);

                $wpdb->query($wpdb->prepare(
                    "UPDATE {$wpdb->prefix}sp_predictions 
                     SET points = 0, is_exact = 0, is_correct = 0 
                     WHERE competition_id = %d", $comp_id
                ));

                if (class_exists('SP_Scoring')) {
                    SP_Scoring::recalculate_round($comp->round_id);
                }
            }

            echo '<div class="notice notice-success"><p>نتیجه پاک شد و امتیازات مجدداً محاسبه شدند.</p></div>';
        }


        if (isset($_GET['delete_comp']) && check_admin_referer('sp_delete_comp_' . $_GET['delete_comp'])) {

            $comp_id = intval($_GET['delete_comp']);

            $wpdb->delete("{$wpdb->prefix}sp_predictions", ['competition_id' => $comp_id]);
            $wpdb->delete("{$wpdb->prefix}sp_competitions", ['id' => $comp_id]);

            echo '<div class="notice notice-success"><p>بازی  حذف شد.</p></div>';
        }


        $edit_comp = null;

        if (isset($_GET['edit_comp'])) {
            $edit_id = intval($_GET['edit_comp']);
            $edit_comp = $wpdb->get_row(
                $wpdb->prepare(
                    "SELECT * FROM {$wpdb->prefix}sp_competitions WHERE id = %d",
                    $edit_id
                )
            );
        }


        $rounds = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}sp_rounds ORDER BY start_date DESC");

        $filter_round = isset($_GET['filter_round']) ? intval($_GET['filter_round']) : 0;
        $where = $filter_round ? $wpdb->prepare("WHERE c.round_id = %d", $filter_round) : "";

        $competitions = $wpdb->get_results("
            SELECT c.*, r.title as round_title,
            (SELECT COUNT(*) FROM {$wpdb->prefix}sp_predictions WHERE competition_id = c.id) as prediction_count
            FROM {$wpdb->prefix}sp_competitions c
            LEFT JOIN {$wpdb->prefix}sp_rounds r ON c.round_id = r.id
            $where
            ORDER BY c.start_time DESC
        ");

        $now_ts = current_time('timestamp');
    ?>

    <div class="wrap">
        <h1>مدیریت بازی ها</h1>

        <div class="sp-form-box">
            <h2><?php echo $edit_comp ? 'ویرایش بازی ' : 'افزودن بازی  جدید'; ?></h2>

            <form method="post">

                <?php
                if ($edit_comp) {
                    wp_nonce_field('sp_edit_competition_action');
                    echo '<input type="hidden" name="competition_id" value="'.esc_attr($edit_comp->id).'">';
                } else {
                    wp_nonce_field('sp_competition_action');
                }
                ?>

                <table class="form-table">
                    <tr>
                        <th>راند</th>
                        <td>
                        <select name="round_id" required>
    <option value="">انتخاب راند</option>
    <?php 
    $now_mysql = current_time('mysql');
    foreach ($rounds as $r): 
        $is_ended = ($r->end_date < $now_mysql);

      
        if ($is_ended && (!$edit_comp || $edit_comp->round_id != $r->id)) {
            continue;
        }
    ?>
        <option value="<?php echo $r->id; ?>"
            <?php selected($edit_comp ? $edit_comp->round_id : '', $r->id); ?>
            <?php echo $is_ended ? 'disabled' : ''; ?>>
            <?php echo esc_html($r->title); ?>
            <?php echo $is_ended ? ' (پایان یافته)' : ''; ?>
        </option>
    <?php endforeach; ?>
</select>
                        </td>
                    </tr>

                    <tr>
                        <th>تیم میزبان</th>
                        <td>
                            <input type="text" name="home_team" required class="regular-text"
                                   value="<?php echo $edit_comp ? esc_attr($edit_comp->home_team) : ''; ?>">
                        </td>
                    </tr>

                    <tr>
                        <th>تیم مهمان</th>
                        <td>
                            <input type="text" name="away_team" required class="regular-text"
                                   value="<?php echo $edit_comp ? esc_attr($edit_comp->away_team) : ''; ?>">
                        </td>
                    </tr>

                    <tr>
                        <th>لیگ</th>
                        <td>
                            <input type="text" name="league" class="regular-text"
                                   value="<?php echo $edit_comp ? esc_attr($edit_comp->league) : ''; ?>">
                        </td>
                    </tr>

                    <tr>
                        <th>زمان آغاز</th>
                        <td>
                            <input type="datetime-local" name="start_time" required
                                   value="<?php echo $edit_comp ? date('Y-m-d\TH:i', strtotime($edit_comp->start_time)) : ''; ?>">
                        </td>
                    </tr>
                </table>

                <p>
                    <?php if ($edit_comp): ?>
                        <input type="submit" name="sp_edit_competition" value="ذخیره تغییرات" class="button button-primary">
                        <a href="<?php echo admin_url('admin.php?page=sp-competitions'); ?>" class="button">انصراف</a>
                    <?php else: ?>
                        <input type="submit" name="sp_add_competition" value="افزودن بازی " class="button button-primary">
                    <?php endif; ?>
                </p>
            </form>
        </div>

        <h2>همه بازی ها</h2>

        <form method="get" style="margin-bottom:15px;">
            <input type="hidden" name="page" value="sp-competitions">
            <select name="filter_round">
                <option value="0">همه راندها</option>
                <?php foreach ($rounds as $r): ?>
                    <option value="<?php echo $r->id; ?>" <?php selected($filter_round, $r->id); ?>>
                        <?php echo esc_html($r->title); ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <input type="submit" value="فیلتر" class="button">
        </form>

        <table class="widefat striped">
            <thead>
            <tr>
                <th>شناسه</th>
                <th>راند</th>
                <th>میزبان</th>
                <th>مهمان</th>
                <th>لیگ</th>
                <th>زمان شروع</th>
                <th>وضعیت</th>
                <th>پیش‌بینی‌ها</th>
                <th>نتیجه نهایی</th>
                <th>ثبت نتیجه</th>
                <th>عملیات</th>
            </tr>
            </thead>
            <tbody>

            <?php foreach ($competitions as $comp):
                $start_ts = strtotime($comp->start_time);
                $is_started = $start_ts <= $now_ts;
                $has_result = ($comp->home_score !== null && $comp->away_score !== null);
            ?>
                <tr>
                    <td><?php echo $comp->id; ?></td>
                    <td><?php echo esc_html($comp->round_title); ?></td>
                    <td><strong><?php echo esc_html($comp->home_team); ?></strong></td>
                    <td><strong><?php echo esc_html($comp->away_team); ?></strong></td>
                    <td><?php echo esc_html($comp->league); ?></td>
                    <td><?php echo esc_html($comp->start_time); ?></td>
                    <td>
                        <span class="sp-status sp-status-<?php echo esc_attr($comp->status); ?>">
                            <?php echo ucfirst(str_replace('_',' ',$comp->status)); ?>
                        </span>
                    </td>
                    <td><?php echo $comp->prediction_count; ?></td>

                    <td style="text-align:center;font-size:14px;">
                        <?php if ($has_result): ?>
                            <strong style="color:#1d7d3a;">
                                <?php echo esc_html($comp->home_score); ?> - <?php echo esc_html($comp->away_score); ?>
                            </strong>
                        <?php else: ?>
                            <span style="color:#999;">—</span>
                        <?php endif; ?>
                    </td>

                    <td>
                        <?php if (!$is_started): ?>
                            <em style="color:#999;font-size:12px;">هنوز شروع نشده</em>
                        <?php else: ?>
                            <form method="post" style="display:inline-flex;gap:4px;align-items:center;">
                                <?php wp_nonce_field('sp_set_score_action'); ?>
                                <input type="hidden" name="competition_id" value="<?php echo $comp->id; ?>">
                                <input type="number" name="final_home_score" min="0"
                                       value="<?php echo $has_result ? esc_attr($comp->home_score) : ''; ?>"
                                       style="width:50px;" placeholder="میزبان" required>
                                <span>-</span>
                                <input type="number" name="final_away_score" min="0"
                                       value="<?php echo $has_result ? esc_attr($comp->away_score) : ''; ?>"
                                       style="width:50px;" placeholder="مهمان" required>
                                <input type="submit" name="sp_set_final_score"
                                       value="<?php echo $has_result ? 'به‌روزرسانی' : 'ثبت'; ?>"
                                       class="button button-primary button-small">
                            </form>
                            <?php if ($has_result): ?>
                                <a href="<?php echo wp_nonce_url(
                                    admin_url('admin.php?page=sp-competitions&clear_result=' . $comp->id . ($filter_round ? '&filter_round=' . $filter_round : '')),
                                    'sp_clear_result_' . $comp->id
                                ); ?>"
                                   style="color:#b32d2e;font-size:12px;margin-right:5px;"
                                   onclick="return confirm('آیا از پاک‌کردن نتیجه و صفر کردن امتیازات این بازی  مطمئن هستید؟');">
                                   پاک کردن
                                </a>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>

                    <td>
                        <a href="<?php echo admin_url('admin.php?page=sp-competitions&edit_comp=' . $comp->id); ?>"
                           class="button button-small">ویرایش</a>

                        <a href="<?php echo wp_nonce_url(
                            admin_url('admin.php?page=sp-competitions&delete_comp=' . $comp->id),
                            'sp_delete_comp_' . $comp->id
                        ); ?>"
                           class="button button-small"
                           style="color:#b32d2e;"
                           onclick="return confirm('این بازی  و تمام پیش‌بینی‌های آن حذف شود؟');">
                           حذف
                        </a>
                    </td>
                </tr>
            <?php endforeach; ?>

            </tbody>
        </table>
    </div>

    <?php
    }


    // ==================== RESULTS & POINTS ====================

    public static function page_results() {
        global $wpdb;

        if (isset($_POST['sp_save_result']) && check_admin_referer('sp_result_action')) {
            $comp_id = intval($_POST['competition_id']);
            $home_score = intval($_POST['home_score']);
            $away_score = intval($_POST['away_score']);

            $wpdb->update("{$wpdb->prefix}sp_competitions", [
                'home_score' => $home_score,
                'away_score' => $away_score,
                'status' => 'finished'
            ], ['id' => $comp_id]);

            SP_Scoring::calculate_points_for_competition($comp_id, $home_score, $away_score);
            echo '<div class="notice notice-success"><p>نتیجه ذخیره و امتیازها محاسبه شد.</p></div>';
        }

        if (isset($_POST['sp_recalculate_round']) && check_admin_referer('sp_recalculate_action')) {
            $round_id = intval($_POST['round_id']);
            SP_Scoring::recalculate_round($round_id);
            echo '<div class="notice notice-success"><p>راند مجدداً محاسبه شد.</p></div>';
        }

        if (isset($_POST['sp_recalculate_all']) && check_admin_referer('sp_recalculate_all_action')) {
            $all_rounds = $wpdb->get_col("SELECT id FROM {$wpdb->prefix}sp_rounds");
            foreach ($all_rounds as $rid) {
                SP_Scoring::recalculate_round($rid);
            }
            SP_Scoring::sync_all_round_totals();
            SP_Scoring::sync_all_user_totals();
            echo '<div class="notice notice-success"><p>تمام راندها مجدداً محاسبه و همگام‌سازی شدند.</p></div>';
        }

        $rounds = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}sp_rounds ORDER BY start_date DESC");
        $filter_round = isset($_GET['filter_round']) ? intval($_GET['filter_round']) : 0;
        $where = $filter_round ? $wpdb->prepare("AND c.round_id = %d", $filter_round) : "";
        $competitions = $wpdb->get_results("SELECT c.*, r.title as round_title, (SELECT COUNT(*) FROM {$wpdb->prefix}sp_predictions WHERE competition_id = c.id) as prediction_count FROM {$wpdb->prefix}sp_competitions c LEFT JOIN {$wpdb->prefix}sp_rounds r ON c.round_id = r.id WHERE c.status IN ('in_progress','finished') $where ORDER BY c.start_time DESC");
        ?>
        <div class="wrap">
            <h1>نتایج و امتیازها</h1>

            <div style="margin-bottom:15px;display:flex;gap:10px;align-items:center;">
                <?php if ($filter_round): ?>
                <form method="post" style="display:inline;">
                    <?php wp_nonce_field('sp_recalculate_action'); ?>
                    <input type="hidden" name="round_id" value="<?php echo $filter_round; ?>">
                    <input type="submit" name="sp_recalculate_round" value="محاسبه مجدد این راند" class="button">
                </form>
                <?php endif; ?>
                <form method="post" style="display:inline;">
                    <?php wp_nonce_field('sp_recalculate_all_action'); ?>
                    <input type="submit" name="sp_recalculate_all" value="محاسبه مجدد همه راندها" class="button" onclick="return confirm('همه راندها مجدداً محاسبه شوند؟ ممکن است کمی زمان ببرد.');">
                </form>
            </div>

            <form method="get" style="margin-bottom:15px;">
                <input type="hidden" name="page" value="sp-results">
                <select name="filter_round">
                    <option value="0">همه راندها</option>
                    <?php foreach ($rounds as $r): ?>
                        <option value="<?php echo $r->id; ?>" <?php selected($filter_round, $r->id); ?>><?php echo esc_html($r->title); ?></option>
                    <?php endforeach; ?>
                </select>
                <input type="submit" value="فیلتر" class="button">
            </form>

            <table class="widefat striped">
                <thead><tr><th>راند</th><th>بازی </th><th>زمان شروع</th><th>وضعیت</th><th>پیش‌بینی‌ها</th><th>نتیجه</th><th>ثبت / به‌روزرسانی نتیجه</th></tr></thead>
                <tbody>
                <?php foreach ($competitions as $comp): ?>
                    <tr>
                        <td><?php echo esc_html($comp->round_title); ?></td>
                        <td><strong><?php echo esc_html($comp->home_team); ?></strong> در مقابل <strong><?php echo esc_html($comp->away_team); ?></strong></td>
                        <td><?php echo esc_html($comp->start_time); ?></td>
                        <td><span class="sp-status sp-status-<?php echo $comp->status; ?>"><?php echo ucfirst(str_replace('_', ' ', $comp->status)); ?></span></td>
                        <td><?php echo esc_html($comp->prediction_count); ?></td>
                        <td><?php echo ($comp->home_score !== null) ? '<strong>' . esc_html($comp->home_score) . ' - ' . esc_html($comp->away_score) . '</strong>' : '—'; ?></td>
                        <td>
                            <form method="post" style="display:inline-flex;gap:5px;align-items:center;">
                                <?php wp_nonce_field('sp_result_action'); ?>
                                <input type="hidden" name="competition_id" value="<?php echo $comp->id; ?>">
                                <input type="number" name="home_score" min="0" value="<?php echo ($comp->home_score !== null) ? esc_attr($comp->home_score) : ''; ?>" style="width:50px;" placeholder="میزبان" required>
                                <span>-</span>
                                <input type="number" name="away_score" min="0" value="<?php echo ($comp->away_score !== null) ? esc_attr($comp->away_score) : ''; ?>" style="width:50px;" placeholder="مهمان" required>
                                <input type="submit" name="sp_save_result" value="ذخیره و محاسبه" class="button button-primary button-small">
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }


    // ==================== PLAYERS ====================
  public static function page_players() {
    global $wpdb;

    if (isset($_POST['sp_sync_players']) && check_admin_referer('sp_sync_action')) {
        SP_Scoring::sync_all_round_totals();
        SP_Scoring::sync_all_user_totals();
        echo '<div class="notice notice-success"><p>مجموع امتیازات همه شرکت کنندگان همگام‌سازی شد.</p></div>';
    }

    $rounds = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}sp_rounds ORDER BY start_date DESC");
    $filter_round = isset($_GET['filter_round']) ? intval($_GET['filter_round']) : 0;

    $players = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}sp_users ORDER BY total_points DESC, exact_scores DESC");

    $round_players = [];
    if ($filter_round) {
        $round_players = $wpdb->get_results($wpdb->prepare(
            "SELECT ur.*, su.display_name 
             FROM {$wpdb->prefix}sp_user_rounds ur
             LEFT JOIN {$wpdb->prefix}sp_users su ON ur.user_id = su.wp_user_id
             WHERE ur.round_id = %d
             ORDER BY ur.total_points DESC, ur.exact_scores DESC",
            $filter_round
        ));
    }

    ?>
    <div class="wrap">
        <h1>جدول امتیازات بازیکنان</h1>

        <form method="post" style="margin-bottom:15px;">
            <?php wp_nonce_field('sp_sync_action'); ?>
            <input type="submit" name="sp_sync_players" value="همگام‌سازی مجموع امتیازات همه شرکت کننده گان" class="button">
        </form>

        <!-- 🔍 فیلد جستجوی نام شرکت کننده -->
        <div style="margin: 15px 0; padding: 12px; background: #fff; border: 1px solid #ccd0d4; border-radius: 4px;">
            <label for="sp-player-search" style="font-weight: bold; margin-left: 10px;">
                🔍 جستجوی نام شرکت کننده:
            </label>
            <input
                type="text"
                id="sp-player-search"
                placeholder="نام شرکت کننده را وارد کنید..."
                style="width: 300px; padding: 6px 10px; font-size: 14px;"
                autocomplete="off"
            >
            <button type="button" id="sp-player-search-clear" class="button" style="margin-right: 5px;">پاک کردن</button>
            <span id="sp-search-result-count" style="margin-right: 15px; color: #666;"></span>
        </div>

        <h2>جدول امتیازات راند</h2>
        <form method="get" style="margin-bottom:15px;">
            <input type="hidden" name="page" value="sp-players">
            <select name="filter_round">
                <option value="0">— انتخاب راند —</option>
                <?php foreach ($rounds as $r): ?>
                    <option value="<?php echo $r->id; ?>" <?php selected($filter_round, $r->id); ?>><?php echo esc_html($r->title); ?></option>
                <?php endforeach; ?>
            </select>
            <input type="submit" value="مشاهده راند" class="button button-primary">
        </form>

        <?php if ($filter_round && !empty($round_players)): ?>
            <?php
                $round_title = $wpdb->get_var($wpdb->prepare("SELECT title FROM {$wpdb->prefix}sp_rounds WHERE id = %d", $filter_round));
            ?>
            <h3>جدول امتیازات برای: <?php echo esc_html($round_title); ?></h3>
            <table class="widefat striped sp-searchable-table" data-table-name="round">
                <thead>
                    <tr>
                        <th>رتبه</th>
                        <th>شرکت کننده </th>
                        <th>امتیاز راند</th>
                        <th>پیش‌بینی‌ها</th>
                        <th>نتایج دقیق</th>
                        <th>نتایج صحیح</th>
                    </tr>
                </thead>
                <tbody>
                <?php $rank = 1; foreach ($round_players as $rp): ?>
                    <tr data-player-name="<?php echo esc_attr(mb_strtolower($rp->display_name)); ?>">
                        <td class="sp-rank-cell"><?php echo $rank++; ?></td>
                        <td><?php echo esc_html($rp->display_name); ?></td>
                        <td><strong><?php echo $rp->total_points; ?></strong></td>
                        <td><?php echo $rp->total_predictions; ?></td>
                        <td><?php echo $rp->exact_scores; ?></td>
                        <td><?php echo $rp->correct_outcomes; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php elseif ($filter_round): ?>
            <p><em>هنوز داده‌ای برای این راند وجود ندارد.</em></p>
        <?php endif; ?>

        <h2 style="margin-top:30px;">جدول امتیازات کلی</h2>
        <table class="widefat striped sp-searchable-table" data-table-name="overall">
            <thead>
                <tr>
                    <th>رتبه</th>
                    <th>شرکت کننده</th>
                    <th>کل امتیازات</th>
                    <th>پیش‌بینی‌ها</th>
                    <th>نتایج دقیق</th>
                    <th>نتایج صحیح</th>
                </tr>
            </thead>
            <tbody>
            <?php $rank = 1; foreach ($players as $player): ?>
                <tr data-player-name="<?php echo esc_attr(mb_strtolower($player->display_name)); ?>">
                    <td class="sp-rank-cell"><?php echo $rank++; ?></td>
                    <td><?php echo esc_html($player->display_name); ?></td>
                    <td><strong><?php echo $player->total_points; ?></strong></td>
                    <td><?php echo $player->total_predictions; ?></td>
                    <td><?php echo $player->exact_scores; ?></td>
                    <td><?php echo $player->correct_outcomes; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <h2 style="margin-top:30px;">خلاصه همه راندها</h2>
        <table class="widefat striped sp-searchable-table" data-table-name="summary">
            <thead>
                <tr>
                    <th>شرکت کننده</th>
                    <?php foreach ($rounds as $r): ?>
                        <th style="text-align:center;"><?php echo esc_html($r->title); ?></th>
                    <?php endforeach; ?>
                    <th style="text-align:center;"><strong>جمع کل</strong></th>
                </tr>
            </thead>
            <tbody>
            <?php
            $all_user_rounds = $wpdb->get_results(
                "SELECT ur.*, su.display_name 
                 FROM {$wpdb->prefix}sp_user_rounds ur 
                 LEFT JOIN {$wpdb->prefix}sp_users su ON ur.user_id = su.wp_user_id"
            );

            $user_round_map = [];
            foreach ($all_user_rounds as $ur) {
                $user_round_map[$ur->user_id][$ur->round_id] = $ur->total_points;
            }

            $sorted_users = [];
            foreach ($players as $p) {
                $sorted_users[$p->wp_user_id] = $p;
            }

            foreach ($sorted_users as $uid => $p):
                $grand_total = 0;
            ?>
                <tr data-player-name="<?php echo esc_attr(mb_strtolower($p->display_name)); ?>">
                    <td><?php echo esc_html($p->display_name); ?></td>
                    <?php foreach ($rounds as $r):
                        $pts = isset($user_round_map[$uid][$r->id]) ? intval($user_round_map[$uid][$r->id]) : 0;
                        $grand_total += $pts;
                    ?>
                        <td style="text-align:center;"><?php echo $pts; ?></td>
                    <?php endforeach; ?>
                    <td style="text-align:center;"><strong><?php echo $grand_total; ?></strong></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <!-- 🔍 اسکریپت جستجوی زنده -->
    <script>
    (function() {
        const searchInput = document.getElementById('sp-player-search');
        const clearBtn    = document.getElementById('sp-player-search-clear');
        const counter     = document.getElementById('sp-search-result-count');
        const tables      = document.querySelectorAll('.sp-searchable-table');

        if (!searchInput || tables.length === 0) return;

        function filterTables() {
            const query = searchInput.value.trim().toLowerCase();
            let totalVisible = 0;
            let totalRows = 0;

            tables.forEach(function(table) {
                const rows = table.querySelectorAll('tbody tr');
                let visibleRank = 1;

                rows.forEach(function(row) {
                    totalRows++;
                    const name = row.getAttribute('data-player-name') || '';
                    const match = query === '' || name.indexOf(query) !== -1;

                    row.style.display = match ? '' : 'none';

                    if (match) {
                        totalVisible++;
                       
                        const rankCell = row.querySelector('.sp-rank-cell');
                        if (rankCell) {
                            rankCell.textContent = visibleRank++;
                        }
                    }
                });
            });

            if (query === '') {
                counter.textContent = '';
            } else {
                counter.textContent = totalVisible + ' نتیجه یافت شد';
                counter.style.color = totalVisible > 0 ? '#46b450' : '#dc3232';
            }
        }

        searchInput.addEventListener('input', filterTables);
        searchInput.addEventListener('keyup', filterTables);

        clearBtn.addEventListener('click', function() {
            searchInput.value = '';
            filterTables();
            searchInput.focus();
        });
    })();
    </script>
    <?php
}
// ==================== SETTINGS ====================
public static function page_settings() {
    ?>
    <div class="wrap">
        <h1>تنظیمات افزونه پیش‌بینی ورزشی</h1>

        <div class="card" style="max-width:900px; padding:20px;">

            <h2> شورتکدها</h2>
            <p>برای نمایش صفحات مختلف افزونه از شورتکدهای زیر استفاده کنید:</p>

            <ul style="list-style:disc; padding-right:20px;">
                <li>
                    <strong>صفحه پیش‌بینی‌ها:</strong><br>
                    <code>[sp_predictions_page]</code>
                </li>
                <li style="margin-top:10px;">
                    <strong>جدول رتبه‌بندی:</strong><br>
                    <code>[sp_leaderboard]</code>
                </li>
            </ul>

            <hr style="margin:30px 0;">

            <h2> سیستم امتیازدهی</h2>

            <table class="widefat striped" style="max-width:600px;">
                <thead>
                    <tr>
                        <th>نوع امتیاز</th>
                        <th>مقدار</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td>شرکت در پیش‌بینی</td>
                        <td><strong><?php echo defined('PARTICIPATION_POINTS') ? PARTICIPATION_POINTS : 1; ?></strong></td>
                    </tr>
                    <tr>
                        <td>پیش‌بینی درست نتیجه (برد/مساوی/باخت)</td>
                        <td><strong><?php echo defined('OUTCOME_POINTS') ? OUTCOME_POINTS : 3; ?></strong></td>
                    </tr>
                    <tr>
                        <td>گل درست تیم میزبان</td>
                        <td><strong><?php echo defined('HOME_GOAL_POINTS') ? HOME_GOAL_POINTS : 1; ?></strong></td>
                    </tr>
                    <tr>
                        <td>گل درست تیم میهمان</td>
                        <td><strong><?php echo defined('AWAY_GOAL_POINTS') ? AWAY_GOAL_POINTS : 1; ?></strong></td>
                    </tr>
                    <tr>
                        <td>تفاضل گل درست</td>
                        <td><strong><?php echo defined('GOAL_DIFF_POINTS') ? GOAL_DIFF_POINTS : 1; ?></strong></td>
                    </tr>
                    <tr>
                        <td>پاداش نتیجه کاملاً دقیق (اگر کمتر از ۱۰٪ کاربران درست گفته باشند)</td>
                        <td><strong><?php echo defined('RARE_EXACT_BONUS') ? RARE_EXACT_BONUS : 2; ?></strong></td>
                    </tr>
                </tbody>
            </table>

            <p style="margin-top:15px; color:#666;">
                ⚠ در صورتی که کمتر از ۱۰٪ شرکت‌کنندگان نتیجه را کاملاً دقیق پیش‌بینی کنند،
                امتیاز پاداش به آن‌ها تعلق می‌گیرد.
            </p>

        </div>
    </div>
    <?php
}
}

// ==================== STATUS TRANSLATOR ====================

if (!function_exists('sp_admin_translate_status')) {
    function sp_admin_translate_status($status) {

        switch ($status) {
            case 'enabled':
                return __('پیش بینی فعال', 'sport-predictor');

            case 'disabled':
                return __('پیش بینی غیرفعال', 'sport-predictor');

            case 'in_progress':
                return __('در حال برگزاری', 'sport-predictor');

            case 'finished':
                return __('پیش بینی غیرفعال', 'sport-predictor');

            case 'active':
                return __('فعال', 'sport-predictor');

            case 'inactive':
                return __('غیرفعال', 'sport-predictor');

            default:
                return esc_html($status);
        }
    }

    
}