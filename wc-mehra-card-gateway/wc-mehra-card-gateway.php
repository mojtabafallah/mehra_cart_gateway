<?php
defined('ABSPATH') || exit('No direct script access allowed');

/**
 * Plugin Name: درگاه پرداخت مهرا کارت ووکامرس
 * Version: 1.0.3
 * Plugin URI: https://mehracard.ir/
 * Description: امکان پرداخت با کارت های مهرا کارت در سیستم فروشگاه ساز ووکامرس
 * Author: Mojtaba Fallah
 * Author URI: https://mehracard.ir/
 * Text Domain: wc-mehra-card-gateway
 * Domain Path: /languages
 * Requires at least: 5.3
 * Requires PHP: 7.4
 * License: GPLv3
 */

require_once __DIR__ . '/includes/class-mehra-logger.php';
require_once __DIR__ . '/includes/class-mehra-logs-admin.php';

register_activation_hook(__FILE__, ['Mehra_Gateway_Logger', 'create_table']);

class Mehra_Card_Gateway
{

    public static string $plugin_url;
    public static string $plugin_path;
    public static string $plugin_version;

    public function __construct()
    {
        // Define Plugin Data
        $this->get_plugin_data();

        add_filter('woocommerce_payment_gateways', array($this, 'register_selected_gateways'));
        add_action('admin_init', array($this, 'maybe_create_logs_table'));
        add_action('admin_init', array($this, 'init_logs_admin'));
        // add_action('woocommerce_blocks_loaded', array($this, 'register_order_approval_payment_method_type'));
    }

    public function maybe_create_logs_table(): void
    {
        global $wpdb;

        $table_name = $wpdb->prefix . 'mehra_gateway_logs';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table_name)) !== $table_name) {
            Mehra_Gateway_Logger::create_table();
        }
    }

    public function init_logs_admin(): void
    {
        if (is_admin()) {
            new Mehra_Gateway_Logs_Admin();
        }
    }

    public function get_plugin_data()
    {

        if (!function_exists('get_plugin_data')) {
            require_once(ABSPATH . 'wp-admin/includes/plugin.php');
        }
        $plugin_data = get_plugin_data(__FILE__, true, false);
        self::$plugin_version = $plugin_data['Version'];
        self::$plugin_url = plugins_url('', __FILE__);
        self::$plugin_path = plugin_dir_path(__FILE__);
    }

    public function get_selected_gateways()
    {
        return [
            'mehra' => 'مهراکارت',
        ];
    }

    public function register_selected_gateways($methods)
    {
        $selected_pgs = array_keys($this->get_selected_gateways());

        if (empty($selected_pgs)) {
            return $methods;
        }

        foreach ($selected_pgs as $method) {
            $methods[] = 'WC_' . ucfirst($method) . '_Gateway';
        }

        return $methods;
    }

    public function register_order_approval_payment_method_type()
    {
        if (!class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) {
            return;
        }

        add_action('woocommerce_blocks_payment_method_type_registration',
            function (Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $payment_method_registry) {
                $maybe_include = array_keys($this->get_selected_gateways());
                foreach ($maybe_include as $gateway) {
                    $class_name = 'WC_' . ucfirst($gateway) . '_Gateway_Blocks';
                    if (class_exists($class_name)) {
                        $payment_method_registry->register(new $class_name);
                    }
                }
            }
        );
    }
}

new Mehra_Card_Gateway();


if (!function_exists('wpp_mehra_payment_gateway_init')) {

    function wpp_mehra_payment_gateway_init()
    {
        if (!class_exists('WC_Mehra_Gateway') && !class_exists('WC_Mehra_Gateway')) {

            class WC_Mehra_Gateway extends WC_Payment_Gateway
            {

                private $gateway_name;
                public $method_title;
                public $merchant_id;
                public $title;
                public $description;
                public $failed_massage;

                public function __construct()
                {
                    $this->id = 'mehra';
                    $this->gateway_name = 'مهراکارت';
                    $this->method_title = $this->gateway_name;
                    $this->method_description = 'پرداخت آسان با مهراکارت';
                    $this->has_fields = true;
                    $this->icon = apply_filters($this->id . '_logo', Mehra_Card_Gateway::$plugin_url . "/assets/images/$this->id-logo.png");

                    $this->init_form_fields();
                    $this->init_settings();

                    $this->merchant_id = $this->get_option('merchant_id');
                    $this->title = $this->get_option('title');
                    $this->description = $this->get_option('description');
                    $this->failed_massage = $this->get_option('failed_massage');

                    // Save Admin Option
                    add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));

                    // Handle Request
                    add_action('woocommerce_api_' . $this->get_class(), array($this, 'handle_gateway_response'));
                }

                public function get_class()
                {
                    return strtolower(get_class($this));
                }

                public function init_form_fields()
                {
                    $this->form_fields = apply_filters('wpp_wc_' . $this->id . '_gateway_config', array(
                            'enabled' => array(
                                'title' => 'فعال / غیر فعال',
                                'type' => 'checkbox',
                                /* translators: %s: Bank name */
                                'label' => 'آیا می خواهید این درگاه در ووکامرس فعال باشد؟',
                                'default' => 'no'
                            ),
                            'send_basket' => array(
                                'title' => 'ارسال اطلاعات سبد خرید',
                                'type' => 'checkbox',
                                'label' => 'اطلاعات اقلام سفارش همراه درخواست پرداخت به مهرا ارسال شود',
                                'default' => 'no'
                            ),
                            'merchant_id' => array(
                                'title' => 'کد مرچنت درگاه',
                                'type' => 'text',
                                'default' => '',
                                'desc_tip' => false
                            ),
                            'title' => array(
                                'title' => 'عنوان درگاه',
                                'type' => 'text',
                                'description' => 'عنوان درگاه قابل نمایش در صفحه پرداخت را وارد کنید',
                                'default' => $this->gateway_name
                            ),
                            'description' => array(
                                'title' => 'توضیحات درگاه',
                                'type' => 'textarea',
                                'description' => '',
                                /* translators: %s: Bank name */
                                'default' => 'پرداخت آسان با مهراکارت'
                            ),
                            'failed_massage' => array(
                                'title' => 'خطای پرداخت ناموفق',
                                'type' => 'textarea',
                                'description' => 'مشخص کنید در زمان خطای پرداخت چه پیغامی به کاربر نمایش داده شود؟',
                                'default' => 'پرداخت شما ناموفق بوده است ، لطفا مجدد تلاش کنید'
                            )
                        )
                    );
                }

                public function get_icon()
                {
                    $icon = $this->icon ? '<img src="' . esc_url(WC_HTTPS::force_https_url($this->icon)) . '" alt="' . esc_attr($this->get_title()) . '" style="width:60px; height: 60px;" />' : '';
                    return apply_filters('woocommerce_gateway_icon', $icon, $this->id);
                }

                private function logger(): Mehra_Gateway_Logger
                {
                    return Mehra_Gateway_Logger::instance();
                }

                public function api($url, $data = false, ?int $order_id = null)
                {
                    $args = array(
                        'headers' => array(
                            'Content-Type' => 'application/json; charset=utf-8',
                        ),
                        'timeout' => 20,
                        'sslverify' => false
                    );

                    if ($data) {
                        $args['body'] = json_encode($data);
                    }

                    $this->logger()->info('api_request', 'ارسال درخواست به API درگاه', $order_id, [
                        'url' => $url,
                        'request' => $data ?: null,
                    ]);

                    $response = wp_remote_post($url, $args);

                    if (is_wp_error($response)) {
                        $this->logger()->error('api_error', 'خطا در ارتباط با API: ' . $response->get_error_message(), $order_id, [
                            'url' => $url,
                            'error_code' => $response->get_error_code(),
                        ]);
                        return false;
                    }

                    $status_code = wp_remote_retrieve_response_code($response);
                    $body = wp_remote_retrieve_body($response);
                    $decoded = !empty($body) ? json_decode($body) : false;

                    $this->logger()->info('api_response', 'پاسخ API دریافت شد', $order_id, [
                        'url' => $url,
                        'status_code' => $status_code,
                        'response' => $decoded ?: $body,
                    ]);

                    return $decoded;
                }

                public function process_payment($order_id)
                {
                    // Get Order
                    $order = wc_get_order($order_id);

                    $this->logger()->info('payment_start', 'شروع فرآیند پرداخت', $order_id, [
                        'amount' => $this->get_amount($order),
                        'currency' => $order->get_currency(),
                    ]);

                    // Get Gateway RefId
                    $refId = $this->get_ref_id_from_mehra($order);

                    // Action
                    do_action('wpp_wc_' . $this->id . '_gateway_process_payment', $order, $refId);

                    // Check refId
                    if ($refId['status'] === false) {

                        // Setup Error Text
                        $errorText = (!empty($refId['message']) ? $refId['message'] : 'خطا در اتصال به درگاه پرداخت رخ داده است');

                        $this->logger()->error('payment_failed', 'خطا در دریافت authority از درگاه: ' . $errorText, $order_id, [
                            'response' => $refId,
                        ]);

                        // Add Notice
                        wc_add_notice($errorText, 'error');

                        // Return for Block Support
                        return [
                            'result' => 'failure',
                            'messages' => $refId['message'],
                            'reload' => false
                        ];
                    }

                    $this->logger()->success('payment_redirect', 'authority دریافت شد، هدایت به درگاه', $order_id, [
                        'authority' => $refId['authority'],
                        'redirect' => $refId['redirect'],
                    ]);

                    // Save Session
                    WC()->session->set('mehra_ref_id', $refId['authority']);
                    WC()->session->set('mehra_order_id', $order_id);

                    // Return
                    return [
                        'result' => 'success',
                        'redirect' => $refId['redirect']
                    ];
                }

                private function build_basket($order): array
                {
                    $items = [];
                    foreach ($order->get_items('line_item') as $item) {
                        $items[] = [
                            'ProductId' => $item->get_product_id(),
                            'VariationId' => $item->get_variation_id(),
                            'Name' => $item->get_name(),
                            'Quantity' => $item->get_quantity(),
                            'LineTotal' => $item->get_total(),
                            'LineTax' => $item->get_total_tax(),
                        ];
                    }

                    return [
                        'Currency' => $order->get_currency(),
                        'Items' => $items,
                    ];
                }

                public function get_ref_id_from_mehra($order)
                {
                    $data = array(
                        'MerchantId' => $this->merchant_id,
                        'Amount' => $this->get_amount($order),
                        'Description' => 'خرید شماره سفارش ' . $order->get_id(),
                        'CallbackUrl' => add_query_arg(
                            array(
                                'wc-api' => $this->get_class(),
                                'order_id' => $order->get_id()
                            ),
                            get_site_url(null, '/')
                        ),
                        'Metadata' => [
                            'order_id' => (string)$order->get_id(),
                            'mobile' => $order->get_billing_phone(),
                            'email' => ''
                        ],
                        'OrderId' => (string)$order->get_id()
                    );

                    if ($this->get_option('send_basket', 'no') === 'yes') {
                        $data['Basket'] = $this->build_basket($order);
                    }

                    $data = apply_filters('wpp_wc_' . $this->id . '_gateway_request_payment', $data);

                    $order_id = $order->get_id();
                    $result = $this->api('https://ipg.mehracard.ir/api/payment/request', $data, $order_id);

                    if (isset($result->data->code) and $result->data->code == "100" and isset($result->data->authority)) {

                        $this->logger()->success('payment_request', 'درخواست پرداخت با موفقیت ثبت شد', $order_id, [
                            'authority' => $result->data->authority,
                        ]);

                        return [
                            'status' => true,
                            'authority' => $result->data->authority,
                            'redirect' => "https://ipg.mehracard.ir/Pay/StartPayment?authority=" . $result->data->authority
                        ];
                    }

                    $finalErrorMessage = '';
                    if (false === $result) {
                        $finalErrorMessage = 'پاسخی از درگاه دریافت نشد';
                    } elseif (isset($result->status) && $result->status === 400) {
                        if (isset($result->errors) && is_object($result->errors)) {
                            $errorMessages = [];
                            foreach ($result->errors as $errors) {
                                $errorMessages = array_merge($errorMessages, $errors);
                            }
                            $finalErrorMessage = implode(', ', $errorMessages);
                        }
                    } elseif (isset($result->data->message)) {
                        $finalErrorMessage = $result->data->message;
                    }

                    $this->logger()->error('payment_request', 'درخواست پرداخت ناموفق: ' . ($finalErrorMessage ?: 'خطای نامشخص'), $order_id, [
                        'response' => $result,
                    ]);

                    return [
                        'status' => false,
                        'message' => $finalErrorMessage
                    ];
                }

                public function handle_gateway_response()
                {
                    $action = $_GET['action'] ?? '';
                    $order_id = isset($_GET['order_id']) ? intval($_GET['order_id']) : 0;

                    $this->logger()->info('callback_received', 'بازگشت کاربر از درگاه پرداخت', $order_id ?: null, [
                        'action' => $action,
                        'get_params' => $this->sanitize_get_params($_GET),
                    ]);

                    $order = wc_get_order($order_id);

                    if (!$order) {
                        $this->logger()->error('order_not_found', 'سفارش یافت نشد', $order_id ?: null, [
                            'get_params' => $this->sanitize_get_params($_GET),
                        ]);
                        wp_die('سفارش یافت نشد');
                    }

                    switch ($action) {
                        case 'redirect':
                            $this->redirect_to_gateway($order);
                            break;

                        default:
                            $this->verify_payment($order);
                            break;
                    }
                }

                private function sanitize_get_params(array $params): array
                {
                    $safe = [];
                    foreach ($params as $key => $value) {
                        $safe[sanitize_key($key)] = is_array($value)
                            ? array_map('sanitize_text_field', wp_unslash($value))
                            : sanitize_text_field(wp_unslash($value));
                    }
                    return $safe;
                }

                public function redirect_to_gateway($order)
                {
                    // Don't Need
                }

                private function get_callback_data(): array
                {
                    if (!array_key_exists('payload', $_POST)) {
                        return wp_unslash($_GET);
                    }

                    $payload = $_POST['payload'];
                    if (is_string($payload)) {
                        $payload = json_decode(wp_unslash($payload), true, 512, JSON_BIGINT_AS_STRING);
                    } elseif (is_array($payload)) {
                        $payload = wp_unslash($payload);
                    }

                    return is_array($payload) && is_array($payload['Data'] ?? null)
                        ? $payload['Data']
                        : [];
                }

                public function verify_payment($order)
                {
                    $order_id = $order->get_id();
                    $callback = $this->get_callback_data();
                    $merchant = $callback['MerchantId'] ?? null;
                    $authority = $callback['Authority'] ?? null;
                    $authority = is_string($authority) ? trim(sanitize_text_field($authority)) : '';
                    $ref_id = $callback['RefId'] ?? null;
                    $ref_id = is_string($ref_id) || is_int($ref_id) ? trim((string) $ref_id) : '';
                    $callback_order_id = $callback['OrderId'] ?? $order_id;

                    // Check Completed
                    if ((is_string($merchant) || is_int($merchant)) && trim((string) $merchant) !== ''
                        && $authority !== ''
                        && ctype_digit($ref_id)
                        && filter_var(ltrim($ref_id, '0'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false
                        && (is_string($callback_order_id) || is_int($callback_order_id))
                        && (string) $callback_order_id === (string) $order_id
                    ) {

                        $ref_id = (int) $ref_id;

                        $data = apply_filters('wpp_wc_' . $this->id . '_gateway_verify_payment', array(
                            'MerchantId' => $this->merchant_id,
                            'Authority' => $authority,
                            'RefId' => $ref_id
                        ));

                        $this->logger()->info('verify_request', 'ارسال درخواست تایید پرداخت', $order_id, [
                            'Authority' => $authority,
                            'RefId' => $ref_id,
                        ]);

                        $result = $this->api('https://ipg.mehracard.ir/api/Verify/request', $data, $order_id);

                        if (isset($result->code) and $result->code == "200") {

                            $this->logger()->success('payment_success', 'پرداخت با موفقیت تایید شد. کد پیگیری: ' . $ref_id, $order_id, [
                                'RefId' => $ref_id,
                                'Authority' => $authority,
                                'response' => $result,
                            ]);

                            // Set Payment Completed
                            $order->payment_complete($ref_id);

                            // Add Order Note
                            $order->add_order_note(sprintf('پرداخت با موفقیت انجام شد. کد پیگیری: %s', $ref_id));

                            // Remove cart.
                            WC()->cart->empty_cart();

                            // Action
                            do_action('wpp_wc_' . $this->id . '_gateway_completed_payment', $order, $data);

                            // Redirect
                            wp_redirect($this->get_return_url($order));
                            exit;
                        }

                        $verify_error = '';
                        if (isset($result->errors) && is_array($result->errors)) {
                            $verify_error = implode(', ', $result->errors);
                        } elseif (isset($result->message) && !empty($result->message)) {
                            $verify_error = $result->message;
                        }

                        $this->logger()->error('payment_failed', 'تایید پرداخت ناموفق: ' . ($verify_error ?: 'کد پاسخ ' . ($result->code ?? 'نامشخص')), $order_id, [
                            'RefId' => $ref_id,
                            'Authority' => $authority,
                            'response' => $result,
                        ]);
                    } else {
                        $this->logger()->warning('payment_failed', 'پارامترهای بازگشت از درگاه ناقص است', $order_id, [
                            'get_params' => $this->sanitize_get_params($_GET),
                        ]);
                    }

                    $this->set_failed_payment($order);
                }

                public function get_amount($order)
                {
                    $currency = $order->get_currency();
                    $order_total = $order->get_total();
                    $amount = intval($order_total);
                    $currency = strtolower($currency);

                    if (in_array($currency, array(
                        'irt',
                        'toman',
                        'iran toman',
                        'iranian toman',
                        'iran-toman',
                        'iran_toman',
                        'تومان',
                        'تومان ایران'
                    ))) {
                        $amount = $amount * 10;
                    } else if ('irht' === $currency) {
                        $amount = $amount * 1000 * 10;
                    } else if ('irhr' === $currency) {
                        $amount = $amount * 1000;
                    }

                    return $amount;
                }

                public function set_failed_payment($order)
                {
                    $this->logger()->error('payment_failed', 'هدایت کاربر به صفحه پرداخت به دلیل ناموفق بودن تراکنش', $order->get_id(), [
                        'message_shown' => $this->failed_massage,
                    ]);

                    wc_add_notice($this->failed_massage, 'error');
                    do_action('wpp_wc_' . $this->id . '_gateway_failed_payment', $order);
                    wp_redirect(wc_get_checkout_url());
                    exit;
                }

            }
        }
    }

    add_action('before_woocommerce_init', 'wpp_mehra_payment_gateway_init', 15);
}
