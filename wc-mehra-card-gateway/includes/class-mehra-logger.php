<?php
defined('ABSPATH') || exit;

class Mehra_Gateway_Logger
{
    private static ?Mehra_Gateway_Logger $instance = null;

    private string $table_name;

    public const LEVEL_INFO = 'info';
    public const LEVEL_SUCCESS = 'success';
    public const LEVEL_WARNING = 'warning';
    public const LEVEL_ERROR = 'error';

    public static function instance(): self
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct()
    {
        global $wpdb;
        $this->table_name = $wpdb->prefix . 'mehra_gateway_logs';
    }

    public static function create_table(): void
    {
        global $wpdb;

        $table_name = $wpdb->prefix . 'mehra_gateway_logs';
        $charset_collate = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE {$table_name} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
            level varchar(20) NOT NULL DEFAULT 'info',
            event varchar(50) NOT NULL DEFAULT '',
            order_id bigint(20) unsigned DEFAULT NULL,
            message text NOT NULL,
            context longtext DEFAULT NULL,
            PRIMARY KEY (id),
            KEY level (level),
            KEY event (event),
            KEY order_id (order_id),
            KEY created_at (created_at)
        ) {$charset_collate};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    public function log(string $level, string $event, string $message, ?int $order_id = null, array $context = []): void
    {
        global $wpdb;

        $context = $this->sanitize_context($context);

        $wpdb->insert(
            $this->table_name,
            [
                'level' => $level,
                'event' => $event,
                'order_id' => $order_id ?: null,
                'message' => $message,
                'context' => !empty($context) ? wp_json_encode($context, JSON_UNESCAPED_UNICODE) : null,
            ],
            ['%s', '%s', '%d', '%s', '%s']
        );

        if (function_exists('wc_get_logger')) {
            $wc_level = in_array($level, [self::LEVEL_ERROR, self::LEVEL_WARNING], true) ? $level : 'info';
            wc_get_logger()->log(
                $wc_level,
                sprintf('[%s] %s', $event, $message),
                [
                    'source' => 'mehra-card-gateway',
                    'order_id' => $order_id,
                    'context' => $context,
                ]
            );
        }
    }

    public function info(string $event, string $message, ?int $order_id = null, array $context = []): void
    {
        $this->log(self::LEVEL_INFO, $event, $message, $order_id, $context);
    }

    public function success(string $event, string $message, ?int $order_id = null, array $context = []): void
    {
        $this->log(self::LEVEL_SUCCESS, $event, $message, $order_id, $context);
    }

    public function warning(string $event, string $message, ?int $order_id = null, array $context = []): void
    {
        $this->log(self::LEVEL_WARNING, $event, $message, $order_id, $context);
    }

    public function error(string $event, string $message, ?int $order_id = null, array $context = []): void
    {
        $this->log(self::LEVEL_ERROR, $event, $message, $order_id, $context);
    }

    public function get_logs(array $args = []): array
    {
        global $wpdb;

        $defaults = [
            'level' => '',
            'event' => '',
            'order_id' => 0,
            'search' => '',
            'per_page' => 20,
            'page' => 1,
        ];

        $args = wp_parse_args($args, $defaults);
        $where = ['1=1'];
        $values = [];

        if (!empty($args['level'])) {
            $where[] = 'level = %s';
            $values[] = $args['level'];
        }

        if (!empty($args['event'])) {
            $where[] = 'event = %s';
            $values[] = $args['event'];
        }

        if (!empty($args['order_id'])) {
            $where[] = 'order_id = %d';
            $values[] = (int) $args['order_id'];
        }

        if (!empty($args['search'])) {
            $where[] = '(message LIKE %s OR context LIKE %s)';
            $search = '%' . $wpdb->esc_like($args['search']) . '%';
            $values[] = $search;
            $values[] = $search;
        }

        $where_sql = implode(' AND ', $where);
        $offset = max(0, ((int) $args['page'] - 1) * (int) $args['per_page']);
        $per_page = (int) $args['per_page'];

        $query = "SELECT * FROM {$this->table_name} WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d";
        $values[] = $per_page;
        $values[] = $offset;

        if (!empty($values)) {
            $prepared = $wpdb->prepare($query, $values);
        } else {
            $prepared = $query;
        }

        return $wpdb->get_results($prepared, ARRAY_A) ?: [];
    }

    public function count_logs(array $args = []): int
    {
        global $wpdb;

        $where = ['1=1'];
        $values = [];

        if (!empty($args['level'])) {
            $where[] = 'level = %s';
            $values[] = $args['level'];
        }

        if (!empty($args['event'])) {
            $where[] = 'event = %s';
            $values[] = $args['event'];
        }

        if (!empty($args['order_id'])) {
            $where[] = 'order_id = %d';
            $values[] = (int) $args['order_id'];
        }

        if (!empty($args['search'])) {
            $where[] = '(message LIKE %s OR context LIKE %s)';
            $search = '%' . $wpdb->esc_like($args['search']) . '%';
            $values[] = $search;
            $values[] = $search;
        }

        $where_sql = implode(' AND ', $where);
        $query = "SELECT COUNT(*) FROM {$this->table_name} WHERE {$where_sql}";

        if (!empty($values)) {
            return (int) $wpdb->get_var($wpdb->prepare($query, $values));
        }

        return (int) $wpdb->get_var($query);
    }

    public function clear_logs(): int
    {
        global $wpdb;
        return (int) $wpdb->query("TRUNCATE TABLE {$this->table_name}");
    }

    public function get_events(): array
    {
        return [
            'payment_start' => 'شروع پرداخت',
            'payment_request' => 'درخواست به درگاه',
            'payment_redirect' => 'هدایت به درگاه',
            'callback_received' => 'بازگشت از درگاه',
            'verify_request' => 'درخواست تایید',
            'payment_success' => 'پرداخت موفق',
            'payment_failed' => 'پرداخت ناموفق',
            'api_request' => 'درخواست API',
            'api_response' => 'پاسخ API',
            'api_error' => 'خطای API',
            'order_not_found' => 'سفارش یافت نشد',
        ];
    }

    public function get_levels(): array
    {
        return [
            self::LEVEL_INFO => 'اطلاعات',
            self::LEVEL_SUCCESS => 'موفق',
            self::LEVEL_WARNING => 'هشدار',
            self::LEVEL_ERROR => 'خطا',
        ];
    }

    private function sanitize_context(array $context): array
    {
        if (isset($context['MerchantId'])) {
            $context['MerchantId'] = $this->mask_value((string) $context['MerchantId']);
        }

        if (isset($context['request']['MerchantId'])) {
            $context['request']['MerchantId'] = $this->mask_value((string) $context['request']['MerchantId']);
        }

        return $context;
    }

    private function mask_value(string $value): string
    {
        $length = strlen($value);
        if ($length <= 4) {
            return str_repeat('*', $length);
        }

        return substr($value, 0, 2) . str_repeat('*', max(0, $length - 4)) . substr($value, -2);
    }
}
