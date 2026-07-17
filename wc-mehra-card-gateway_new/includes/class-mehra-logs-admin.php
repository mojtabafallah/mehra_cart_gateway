<?php
defined('ABSPATH') || exit;

class Mehra_Gateway_Logs_Admin
{
    private Mehra_Gateway_Logger $logger;

    public function __construct()
    {
        $this->logger = Mehra_Gateway_Logger::instance();

        add_action('admin_menu', [$this, 'register_menu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
    }

    public function register_menu(): void
    {
        add_submenu_page(
            'woocommerce',
            'لاگ درگاه مهراکارت',
            'لاگ مهراکارت',
            'manage_woocommerce',
            'mehra-gateway-logs',
            [$this, 'render_page']
        );
    }

    public function enqueue_assets(string $hook): void
    {
        if ('woocommerce_page_mehra-gateway-logs' !== $hook) {
            return;
        }

        wp_enqueue_style(
            'mehra-gateway-logs',
            Mehra_Card_Gateway::$plugin_url . '/assets/css/logs-admin.css',
            [],
            Mehra_Card_Gateway::$plugin_version
        );
    }

    public function render_page(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die('دسترسی غیرمجاز');
        }

        if (isset($_POST['mehra_clear_logs']) && check_admin_referer('mehra_clear_logs')) {
            $this->logger->clear_logs();
            echo '<div class="notice notice-success is-dismissible"><p>تمام لاگ‌ها پاک شدند.</p></div>';
        }

        $level = sanitize_text_field(wp_unslash($_GET['level'] ?? ''));
        $event = sanitize_text_field(wp_unslash($_GET['event'] ?? ''));
        $order_id = absint($_GET['order_id'] ?? 0);
        $search = sanitize_text_field(wp_unslash($_GET['s'] ?? ''));
        $page = max(1, absint($_GET['paged'] ?? 1));
        $per_page = 20;

        $filter_args = array_filter([
            'level' => $level,
            'event' => $event,
            'order_id' => $order_id,
            'search' => $search,
        ]);

        $total = $this->logger->count_logs($filter_args);
        $logs = $this->logger->get_logs(array_merge($filter_args, [
            'per_page' => $per_page,
            'page' => $page,
        ]));

        $total_pages = max(1, (int) ceil($total / $per_page));
        $events = $this->logger->get_events();
        $levels = $this->logger->get_levels();
        ?>
        <div class="wrap mehra-logs-wrap">
            <h1>لاگ درگاه پرداخت مهراکارت</h1>
            <p class="description">تمام رویدادهای درگاه پرداخت (موفق، ناموفق، خطا و ...) در اینجا ثبت می‌شوند.</p>

            <form method="get" class="mehra-logs-filters">
                <input type="hidden" name="page" value="mehra-gateway-logs">

                <select name="level">
                    <option value="">همه سطوح</option>
                    <?php foreach ($levels as $key => $label) : ?>
                        <option value="<?php echo esc_attr($key); ?>" <?php selected($level, $key); ?>>
                            <?php echo esc_html($label); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <select name="event">
                    <option value="">همه رویدادها</option>
                    <?php foreach ($events as $key => $label) : ?>
                        <option value="<?php echo esc_attr($key); ?>" <?php selected($event, $key); ?>>
                            <?php echo esc_html($label); ?>
                        </option>
                    <?php endforeach; ?>
                </select>

                <input type="number" name="order_id" placeholder="شماره سفارش" value="<?php echo esc_attr($order_id ?: ''); ?>" min="0">

                <input type="search" name="s" placeholder="جستجو در پیام..." value="<?php echo esc_attr($search); ?>">

                <button type="submit" class="button">فیلتر</button>
                <a href="<?php echo esc_url(admin_url('admin.php?page=mehra-gateway-logs')); ?>" class="button">پاک کردن فیلتر</a>
            </form>

            <div class="mehra-logs-actions">
                <span class="mehra-logs-count"><?php echo esc_html(number_format_i18n($total)); ?> رکورد</span>
                <form method="post" onsubmit="return confirm('آیا از پاک کردن تمام لاگ‌ها مطمئن هستید؟');">
                    <?php wp_nonce_field('mehra_clear_logs'); ?>
                    <button type="submit" name="mehra_clear_logs" class="button button-secondary">پاک کردن همه لاگ‌ها</button>
                </form>
            </div>

            <table class="wp-list-table widefat fixed striped mehra-logs-table">
                <thead>
                    <tr>
                        <th style="width: 60px;">#</th>
                        <th style="width: 150px;">زمان</th>
                        <th style="width: 80px;">سطح</th>
                        <th style="width: 130px;">رویداد</th>
                        <th style="width: 80px;">سفارش</th>
                        <th>پیام</th>
                        <th style="width: 80px;">جزئیات</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($logs)) : ?>
                        <tr>
                            <td colspan="7">لاگی یافت نشد.</td>
                        </tr>
                    <?php else : ?>
                        <?php foreach ($logs as $log) : ?>
                            <tr>
                                <td><?php echo esc_html($log['id']); ?></td>
                                <td><?php echo esc_html(mysql2date('Y/m/d H:i:s', $log['created_at'])); ?></td>
                                <td>
                                    <span class="mehra-log-badge mehra-log-<?php echo esc_attr($log['level']); ?>">
                                        <?php echo esc_html($levels[$log['level']] ?? $log['level']); ?>
                                    </span>
                                </td>
                                <td><?php echo esc_html($events[$log['event']] ?? $log['event']); ?></td>
                                <td>
                                    <?php if (!empty($log['order_id'])) : ?>
                                        <a href="<?php echo esc_url(admin_url('post.php?post=' . $log['order_id'] . '&action=edit')); ?>">
                                            #<?php echo esc_html($log['order_id']); ?>
                                        </a>
                                    <?php else : ?>
                                        —
                                    <?php endif; ?>
                                </td>
                                <td><?php echo esc_html($log['message']); ?></td>
                                <td>
                                    <?php if (!empty($log['context'])) : ?>
                                        <details>
                                            <summary>نمایش</summary>
                                            <pre class="mehra-log-context"><?php echo esc_html($this->format_context($log['context'])); ?></pre>
                                        </details>
                                    <?php else : ?>
                                        —
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>

            <?php if ($total_pages > 1) : ?>
                <div class="tablenav bottom">
                    <div class="tablenav-pages">
                        <?php
                        echo wp_kses_post(paginate_links([
                            'base' => add_query_arg('paged', '%#%'),
                            'format' => '',
                            'prev_text' => '&laquo;',
                            'next_text' => '&raquo;',
                            'total' => $total_pages,
                            'current' => $page,
                        ]));
                        ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    private function format_context(string $context): string
    {
        $decoded = json_decode($context, true);
        if (JSON_ERROR_NONE === json_last_error() && is_array($decoded)) {
            return wp_json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        }

        return $context;
    }
}
