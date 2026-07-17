<?php
defined('ABSPATH') || exit('No direct script access allowed');

/**
 * Plugin Name: درگاه پرداخت مهرا کارت ووکامرس
 * Version: 1.0.0
 * Plugin URI: https://mehracard.ir/
 * Description: امکان پرداخت با کارت های مهرا کارت در سیستم فروشگاه ساز ووکامرس
 * Author: گروه فناری مهرا کارت
 * Author URI: https://mehracard.ir/
 * Text Domain: wc-mehra-card-gateway
 * Domain Path: /languages
 * Requires at least: 5.3
 * Requires PHP: 7.4
 * License: GPLv3
 */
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
        // add_action('woocommerce_blocks_loaded', array($this, 'register_order_approval_payment_method_type'));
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

                public function api($url, $data = false)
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

                    $response = wp_remote_post($url, $args);

                    if (is_wp_error($response)) {
                        return false;
                    }

                    $body = wp_remote_retrieve_body($response);
                    return !empty($body) ? json_decode($body) : false;
                }

                public function process_payment($order_id)
                {
                    // Get Order
                    $order = wc_get_order($order_id);

                    // Get Gateway RefId
                    $refId = $this->get_ref_id_from_mehra($order);

                    // Action
                    do_action('wpp_wc_' . $this->id . '_gateway_process_payment', $order, $refId);

                    // Check refId
                    if ($refId['status'] === false) {

                        // Setup Error Text
                        $errorText = (!empty($refId['message']) ? $refId['message'] : 'خطا در اتصال به درگاه پرداخت رخ داده است');

                        // Add Notice
                        wc_add_notice($errorText, 'error');

                        // Return for Block Support
                        return [
                            'result' => 'failure',
                            'messages' => $refId['message'],
                            'reload' => false
                        ];
                    }

                    // Save Session
                    WC()->session->set('mehra_ref_id', $refId['authority']);
                    WC()->session->set('mehra_order_id', $order_id);

                    // Return
                    return [
                        'result' => 'success',
                        'redirect' => $refId['redirect']
                    ];
                }

                public function get_ref_id_from_mehra($order)
                {
                    $data = apply_filters('wpp_wc_' . $this->id . '_gateway_request_payment', array(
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
                    ));

                    $result = $this->api('https://ipg.mehracard.ir/api/payment/request', $data);
                    // {"data":{"code":100,"message":"Success","authority":"Aeacf1b1063134a34a25802cba8fMzIzMQ","feeType":"Merchant","fee":20000},"errors":null}
                    // {"type":"https://tools.ietf.org/html/rfc9110#section-15.5.1","title":"One or more validation errors occurred.","status":400,"errors":{"MerchantId":["کد مرچنت نامعتبر است."]},"traceId":"00-f16e25faf6e9c0515112c7daefbdfad5-f0f2261c8c8f3c7a-00"}

                    if (isset($result->data->code) and $result->data->code == "100" and isset($result->data->authority)) {

                        return [
                            'status' => true,
                            'authority' => $result->data->authority,
                            'redirect' => "https://ipg.mehracard.ir/Pay/StartPayment?authority=" . $result->data->authority
                        ];
                    }

                    $finalErrorMessage = '';
                    if (isset($result->status) && $result->status === 400) {
                        if (isset($result->errors) && is_object($result->errors)) {
                            $errorMessages = [];
                            foreach ($result->errors as $errors) {
                                $errorMessages = array_merge($errorMessages, $errors);
                            }
                            $finalErrorMessage = implode(', ', $errorMessages);
                        }
                    }

                    return [
                        'status' => false,
                        'message' => $finalErrorMessage
                    ];
                }

                public function handle_gateway_response()
                {
                    $action = $_GET['action'] ?? '';
                    $order_id = isset($_GET['order_id']) ? intval($_GET['order_id']) : 0;
                    $order = wc_get_order($order_id);

                    if (!$order) {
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

                public function redirect_to_gateway($order)
                {
                    // Don't Need
                }

                public function verify_payment($order)
                {
                    // Check Completed
                    if (isset($_GET['MerchantId']) and !empty($_GET['MerchantId'])
                        and isset($_GET['Authority']) and !empty($_GET['Authority'])
                        and isset($_GET['RefId']) and !empty($_GET['RefId'])
                    ) {

                        $data = apply_filters('wpp_wc_' . $this->id . '_gateway_verify_payment', array(
                            'MerchantId' => $this->merchant_id,
                            'Authority' => trim($_GET['Authority']),
                            'RefId' => (int)trim($_GET['RefId'])
                        ));

                        $result = $this->api('https://ipg.mehracard.ir/api/Verify/request', $data);
                        # {"code":-2,"message":"","errors":["کد پرداخت (authority) وارد شده معتبر نیست."]}
                        # {"code":200,"message":"موفق","errors":[]}

                        if (isset($result->code) and $result->code == "200") {

                            // Set Payment Completed
                            $order->payment_complete((int)trim($_GET['RefId']));

                            // Add Order Note
                            $order->add_order_note(sprintf('پرداخت با موفقیت انجام شد. کد پیگیری: %s', (int)trim($_GET['RefId'])));

                            // Remove cart.
                            WC()->cart->empty_cart();

                            // Action
                            do_action('wpp_wc_' . $this->id . '_gateway_completed_payment', $order, $data);

                            // Redirect
                            wp_redirect($this->get_return_url($order));
                            exit;
                        }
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
