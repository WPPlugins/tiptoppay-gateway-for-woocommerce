<?php
  
  if (!defined('ABSPATH')) exit; // Exit if accessed directly
  
  class TipTopPay_Init
  {
    
    public static function init()
    {
      add_filter('init', [__CLASS__, 'register_post_statuses']);
      add_action('wp_enqueue_scripts', [__CLASS__, 'tiptoppay_scripts']);
      add_action('admin_enqueue_scripts', [__CLASS__, 'tiptoppay_admin_scripts']);
      add_action('plugins_loaded', [__CLASS__, 'TipTopPay']);
      add_filter('wc_order_statuses', [__CLASS__, 'add_order_statuses']);
      add_action('woocommerce_api_tiptoppay_widget', [__CLASS__, 'api_remove_enqueues'], 1);
      // Registers WooCommerce Blocks integration.
      add_action('woocommerce_blocks_loaded', array(__CLASS__, 'woocommerce_gateway_tiptoppay_woocommerce_block_support'));
    }
    
    public static function api_remove_enqueues()
    {
      add_action('wp_print_scripts',
        function () {
          global $wp_scripts;
          $wp_scripts->queue = array();
          
          wp_enqueue_script('TipTopPay_Widget', 'https://widget.tiptoppay.kz/bundles/widget.js', array(), time(), false);
          wp_enqueue_script('TipTopPay_Widget_Init', plugins_url('/assets/widget-init.js', TTPGWWC_PLUGIN_FILENAME), array(), time(), false);
          
          wp_localize_script('TipTopPay_Widget_Init', 'widget_data', TipTopPay_Init::widget_data());
          
        }, 200);
      
      add_action('wp_print_styles',
        function () {
          global $wp_styles;
          $wp_styles->queue = array();
        }, 200);
    }
    
    public static function tiptoppay_scripts()
    {
      if (is_checkout()) {
        wp_enqueue_script('TipTopPay_script', plugins_url('/assets/scripts.js', TTPGWWC_PLUGIN_FILENAME), ['jquery'], time(), true);
        wp_enqueue_style('TipTopPay_style', plugins_url('/assets/style.css', TTPGWWC_PLUGIN_FILENAME));
      }
      
    }
    
    public static function tiptoppay_admin_scripts()
    {
      wp_enqueue_script('TipTopPay_admin', plugins_url('/assets/admin-scripts.js', TTPGWWC_PLUGIN_FILENAME), ['jquery', 'clipboard', 'wp-i18n'], time(), true);
      wp_enqueue_style('TipTopPay_admin', plugins_url('/assets/admin-styles.css', TTPGWWC_PLUGIN_FILENAME));
    }
    
    public static function widget_data()
    {
      global $woocommerce;
      
      $options = (object)get_option('woocommerce_wc_tiptoppay_gateway_settings');
      $current_user = wp_get_current_user();
      if (isset($_GET['action']) && $_GET['action'] == 'add_payment_method') {
        $data['paymentSchema'] = 'Dual';
        $data['emailBehavior'] = $options->emailBehavior ?? 'Optional';
        $data['paymentMethodsNotfoldedCount'] = (int)$options->paymentMethods > 3 ? $options->paymentMethods : 3;
        $data['publicTerminalId'] = $options->public_id;
        $data['description'] = 'Добавление карты';
        $data['culture'] = $options->language;
        $data['amount'] = ($options->currency !== 'siteCurrency') ? 11 : 1;
        $data['currency'] = ($options->currency !== 'siteCurrency') ? $options->currency : get_woocommerce_currency();
        $data['skin'] = $options->skin;
        $data['userInfo']['accountId'] = $current_user->ID;
        $data['userInfo']['email'] = $current_user->user_email;
        $data['metadata'] = array('add_payment_method' => 1);


        if ($options->paymentMethodSequence) {
          $data['paymentMethodSequence'] = explode(',', $options->paymentMethodSequence);
        }
        if ($options->restrictedPaymentMethods) {
          $data['restrictedPaymentMethods'] = $options->restrictedPaymentMethods;
        }
        
        return array(
          'data' => $data,
          'return_url' => esc_url(sanitize_text_field($_GET['return_ok'])),
          'cancel_return_url' => esc_url(sanitize_text_field($_GET['return_ok'])),
        );
      }
      
      $order_id = sanitize_text_field($_GET['order_id']);
      $order = new WC_Order($order_id);
      $title = array();
      $items_array = array();
      $items = $order->get_items();
      $shipping_data = array(
        "label" => "Доставка",
        "price" => number_format((float)$order->get_total_shipping() + abs((float)$order->get_shipping_tax()), 2, '.', ''),
        "quantity" => "1.00",
        "amount" => number_format((float)$order->get_total_shipping() + abs((float)$order->get_shipping_tax()), 2, '.', ''),
        "vat" => ($options->delivery_taxtype == "null") ? null : $options->delivery_taxtype,
        'method' => (int)$options->kassa_method,
        'object' => 4,
        "ean" => null
      );
      
      if (isset($options->shipping_spic) && isset($options->shipping_package_code)) {
        $shipping_data['spic'] = $options->shipping_spic;
        $shipping_data['packageCode'] = $options->shipping_package_code;
      }
      
      $AdditionalReceiptInfos = false;
      
      foreach ($items as $item) {
        if ($options->kassa_enabled == 'yes') {
          $product = $item->get_product();
          $attributes = $product->get_attributes();
          
          $ttp_item = array(
            "label" => $item['name'],
            "price" => number_format((float)$product->get_price(), 2, '.', ''),
            "quantity" => number_format((float)$item['quantity'], 2, '.', ''),
            "amount" => number_format((float)$item['total'] + abs((float)$item['total_tax']), 2, '.', ''),
            "vat" => ($options->kassa_taxtype == "null") ? null : $options->kassa_taxtype,
            'method' => (int)$options->kassa_method,
            'object' => (int)$options->kassa_object,
            "ean" => ($options->kassa_skubarcode == 'yes') ? ((strlen($product->get_sku()) < 1) ? null : $product->get_sku()) : null
          );
          
          if (key_exists('pa_packagecode', $attributes) && key_exists('pa_spic', $attributes)) {
            $ttp_item['packageCode'] = $attributes['pa_packagecode']->get_slugs()[0];
            $ttp_item['spic'] = $attributes['pa_spic']->get_slugs()[0];
            if (!$AdditionalReceiptInfos) {
              $AdditionalReceiptInfos = ["Вы стали обладателем права на 1% cashback"]; // Это статичное значение
            }
          }
          
          $items_array[] = $ttp_item;
        }
        $title[] = $item['name'] . (isset($item['pa_ver']) ? ' ' . $item['pa_ver'] : '');
      }
      
      if ($options->kassa_enabled == 'yes' && $order->get_total_shipping() > 0) {
        $items_array[] = $shipping_data;
      }
      
      $kassa_array = array(
        "Items" => $items_array,
        "taxationSystem" => $options->kassa_taxsystem,
        'calculationPlace' => sanitize_text_field($_SERVER['SERVER_NAME']),
        "email" => $order->get_billing_email(),
        "phone" => $order->get_billing_phone(),
      );
      
      if ($AdditionalReceiptInfos) {
        $kassa_array['AdditionalReceiptInfos'] = $AdditionalReceiptInfos;
      }
      
      $data['paymentSchema'] = 'Single';
      
      if ($options->enabledDMS != 'no') {
        $data['paymentSchema'] = 'Dual';
        $data['enabledDMS'] = true;
      }
      
      if (is_user_logged_in() && isset($_GET['ttp_save_card']) && !empty($_GET['ttp_save_card'])) {
        $data['userInfo']['accountId'] = $order->get_user_id();
      }
      
      $data['publicTerminalId'] = $options->public_id;
      $data['description'] = $options->order_text . ' ' . $order_id;
      $data['amount'] = (float)$order->get_total();
      $data['currency'] = ($options->currency !== 'siteCurrency') ? $options->currency : get_woocommerce_currency();
      $data['skin'] = $options->skin;
      $data['culture'] = $options->language;
      $data['externalId'] = $order_id;
      $data['emailBehavior'] = $options->emailBehavior ?? 'Optional';
      $data['paymentMethodsNotfoldedCount'] = (int)$options->paymentMethods > 3 ? $options->paymentMethods : 3;
      $data['userInfo'] = [
        "email" => $order->get_billing_email(),
        "phone" => $order->get_billing_phone(),
      ];
      if ($options->kassa_enabled == 'yes') {
        $data['receipt'] = $kassa_array;
      }
      if ($options->paymentMethodSequence) {
        $data['paymentMethodSequence'] = explode(',', $options->paymentMethodSequence);
      }
      if ($options->restrictedPaymentMethods) {
        $data['restrictedPaymentMethods'] = $options->restrictedPaymentMethods;
      }
      
      return array(
        'data' => $data,
        'return_url' => esc_url(sanitize_text_field($_GET['return_ok'])),
        'cancel_return_url' => $order->get_cancel_order_url(),
      );
    }
    
    public static function register_post_statuses()
    {
      register_post_status('wc-pay_au', array(
        'label' => _x('Платеж авторизован', 'WooCommerce Order status', 'text_domain'),
        'public' => true,
        'exclude_from_search' => false,
        'show_in_admin_all_list' => true,
        'show_in_admin_status_list' => true,
        'label_count' => _n_noop('Approved (%s)', 'Approved (%s)', 'text_domain')
      ));
      register_post_status('wc-pay_delivered', array(
        'label' => _x('Доставлен', 'WooCommerce Order status', 'text_domain'),
        'public' => true,
        'exclude_from_search' => false,
        'show_in_admin_all_list' => true,
        'show_in_admin_status_list' => true,
        'label_count' => _n_noop('Approved (%s)', 'Approved (%s)', 'text_domain')
      ));
    }
    
    public static function add_order_statuses($order_statuses)
    {
      $order_statuses['wc-pay_au'] = _x('Платеж авторизован', 'WooCommerce Order status', 'text_domain');
      $order_statuses['wc-pay_delivered'] = _x('Доставлен', 'WooCommerce Order status', 'text_domain');
      
      return $order_statuses;
    }
    
    public static function TipTopPay()
    {
      if (!class_exists('WooCommerce')) {
        return;
      }
      add_filter('woocommerce_payment_gateways', [__CLASS__, 'add_gateway_class']);
      
      require(TTPGWWC_PLUGIN_DIR . 'inc/class-tiptoppay-api.php');
      require(TTPGWWC_PLUGIN_DIR . 'inc/wc-tiptoppay-gateway.php');
    }
    
    public static function add_gateway_class($methods)
    {
      $methods[] = 'WC_TipTopPay_Gateway';
      return $methods;
    }
    
    
    /**
     * Plugin url.
     *
     * @return string
     */
    public static function plugin_url()
    {
      return untrailingslashit(plugins_url('/', __FILE__));
    }
    
    /**
     * Plugin url.
     *
     * @return string
     */
    public static function plugin_abspath()
    {
      return trailingslashit(plugin_dir_path(__FILE__));
    }
    
    /**
     * Registers WooCommerce Blocks integration.
     *
     */
    public static function woocommerce_gateway_tiptoppay_woocommerce_block_support()
    {
      if (class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) {
        require_once 'blocks/wc-tiptoppay-blocks.php';
        add_action(
          'woocommerce_blocks_payment_method_type_registration',
          function (Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $payment_method_registry) {
            $payment_method_registry->register(new WC_Gateway_TipTopPay_Blocks_Support());
          }
        );
      }
    }
  }
