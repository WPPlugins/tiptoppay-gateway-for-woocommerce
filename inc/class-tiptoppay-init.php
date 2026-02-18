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

          $options = (object) get_option('woocommerce_wc_tiptoppay_gateway_settings');

          $data = [
              'publicTerminalId' => $options->public_id,
              'skin' => $options->skin,
              'culture' => $options->language,
              'emailBehavior' => $options->emailBehavior ?? 'Optional',
              'paymentMethodsNotfoldedCount' => max((int) $options->paymentMethods, 3),
          ];

          if (isset($_GET['action']) && $_GET['action'] === 'add_payment_method') {
              $data['paymentSchema'] = 'Dual';
              $data['description'] = 'Добавление карты';
              $data['amount'] = ($options->currency !== 'siteCurrency') ? 11 : 1;
              $data['currency'] = ($options->currency !== 'siteCurrency') ? $options->currency : get_woocommerce_currency();
              $data['userInfo'] = [
                  'accountId' => wp_get_current_user()->ID,
                  'email' => wp_get_current_user()->user_email,
              ];
              $data['metadata'] = ['add_payment_method' => 1];

          } else {
              $order_id = sanitize_text_field($_GET['order_id']);
              $order = new WC_Order($order_id);

              $data['paymentSchema'] = ($options->enabledDMS != 'no') ? 'Dual' : 'Single';
              $data['description'] = $options->order_text . ' ' . $order_id;
              $data['amount'] = (float) $order->get_total();
              $data['currency'] = ($options->currency !== 'siteCurrency') ? $options->currency : get_woocommerce_currency();
              $data['externalId'] = $order_id;

              $data['userInfo'] = [
                  'accountId' => $order->get_billing_email(),
                  'email' => $order->get_billing_email(),
                  'phone' => $order->get_billing_phone(),
              ];

              if (is_user_logged_in() && !empty($_GET['ttp_save_card'])) {
                  $data['userInfo']['accountId'] = $order->get_user_id();
              }

              $cancel_url = $order->get_cancel_order_url();

              if ($options->kassa_enabled === 'yes') {
                  $items = $order->get_items();
                  $items_array = [];

                  foreach ($items as $item) {
                      $product = $item->get_product();

                      $price = (float) $product->get_price();
                      $total = (float) $item['total'] + abs((float) $item['total_tax']);
                      $quantity = (float) $item['quantity'];

                      $items_array[] = [
                          'label' => $item['name'],
                          'price' => number_format($price, 2, '.', ''),
                          'quantity' => number_format($quantity, 2, '.', ''),
                          'amount' => number_format($total, 2, '.', ''),
                          'vat' => ($options->kassa_taxtype === 'null') ? null : $options->kassa_taxtype,
                          'method' => (int) $options->kassa_method,
                          'object' => (int) $options->kassa_object,
                          'ean' => ($options->kassa_skubarcode === 'yes' && $product->get_sku()) ? $product->get_sku() : null,
                      ];
                  }

                  if ($order->get_total_shipping() > 0) {
                      $shipping_amount = (float) $order->get_total_shipping() + abs((float) $order->get_shipping_tax());

                      $items_array[] = [
                          'label' => 'Доставка',
                          'price' => number_format($shipping_amount, 2, '.', ''),
                          'quantity' => '1.00',
                          'amount' => number_format($shipping_amount, 2, '.', ''),
                          'vat' => ($options->delivery_taxtype === 'null') ? null : $options->delivery_taxtype,
                          'method' => (int) $options->kassa_method,
                          'object' => 4,
                          'ean' => null,
                      ];
                  }

                  $fees = $order->get_fees();
                  if (count($fees) > 0) {
                      foreach ($fees as $fee) {
                          $items_array[] = array(
                              "label" => $fee->get_name(),
                              "price" => number_format((float)$fee->get_total(), 2, '.', ''),
                              "quantity" => "1.00",
                              "amount" => number_format((float)$fee->get_total(), 2, '.', ''),
                          );
                      }
                  }

                  $data['receipt'] = [
                      'Items' => $items_array,
                      'taxationSystem' => $options->kassa_taxsystem,
                      'calculationPlace' => sanitize_text_field($_SERVER['SERVER_NAME']),
                      'email' => $order->get_billing_email(),
                      'phone' => $order->get_billing_phone(),
                  ];
              }
          }

          if (!empty($options->paymentMethodSequence)) {
              $data['paymentMethodSequence'] = explode(',', $options->paymentMethodSequence);
          }
          if (!empty($options->restrictedPaymentMethods)) {
              $data['restrictedPaymentMethods'] = $options->restrictedPaymentMethods;
          }

          return [
              'data' => $data,
              'return_url' => esc_url(sanitize_text_field($_GET['return_ok'])),
              'cancel_return_url' => $cancel_url ?? esc_url(sanitize_text_field($_GET['return_ok'])),
          ];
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
