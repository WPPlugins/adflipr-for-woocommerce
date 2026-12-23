<?php
defined('ABSPATH') || exit;

/**
 * Woo storefront browse → Adflipr tracking-events (SS-5).
 * Server-to-server with the WP integration token. Does not inject gtag/fbq
 * and never puts the Adflipr token in storefront JavaScript.
 */
if (! class_exists('Adflipr_Storefront_Tracking')) {

  class Adflipr_Storefront_Tracking
  {
    /**
     * @var null|self
     */
    public static $_instance = null;

    /**
     * @var array<int, array<string, mixed>>
     */
    private $pending = array();

    /**
     * @var array<int|string, bool>
     */
    private $in_flight_orders = array();

    public function __construct()
    {
      add_action('template_redirect', array($this, 'queue_page_events'), 20);
      add_action('woocommerce_add_to_cart', array($this, 'queue_add_to_cart'), 20, 6);
      add_action('woocommerce_checkout_order_processed', array($this, 'on_checkout_order_processed_classic'), 20, 3);
      add_action('woocommerce_store_api_checkout_order_processed', array($this, 'on_checkout_order_processed_blocks'), 20, 1);
      add_action('shutdown', array($this, 'flush_pending'), 20);
    }

    /**
     * @return self
     */
    public static function get_instance()
    {
      if (null === self::$_instance) {
        self::$_instance = new self();
      }
      return self::$_instance;
    }

    public function queue_page_events()
    {
      if (! $this->should_track_request()) {
        return;
      }
      $this->ensure_visitor_id();
      $this->persist_click_id_cookies();
      $this->queue_event('PAGE_VIEW', null);
      if (function_exists('is_product') && is_product()) {
        $this->queue_event('VIEW_CONTENT', $this->current_product_payload());
      }
      if (function_exists('is_checkout') && is_checkout() && (! function_exists('is_order_received_page') || ! is_order_received_page())) {
        $checkout_product = $this->checkout_product_payload();
        if ($checkout_product !== null) {
          $this->queue_event('INITIATE_CHECKOUT', $checkout_product, $this->initiate_checkout_event_id());
        }
      }
    }

    /**
     * @param string $cart_item_key
     * @param int    $product_id
     * @param int    $quantity
     * @param int    $variation_id
     * @param array  $variation
     * @param array  $cart_item_data
     */
    public function queue_add_to_cart($cart_item_key, $product_id, $quantity, $variation_id, $variation, $cart_item_data)
    {
      if (! $this->connected()) {
        return;
      }
      $this->ensure_visitor_id();
      $id = $variation_id ? (int) $variation_id : (int) $product_id;
      $this->queue_event('ADD_TO_CART', $this->product_payload_from_id($id, (int) $quantity));
    }

    /**
     * @param int|string $order_id
     * @param array $posted_data
     * @param \WC_Order|null $order
     */
    public function on_checkout_order_processed_classic($order_id, $posted_data = array(), $order = null)
    {
      if (! $this->connected()) {
        return;
      }
      if (! $order && function_exists('wc_get_order')) {
        $order = wc_get_order($order_id);
      }
      if ($order instanceof \WC_Order) {
        $this->track_add_payment_info($order);
      }
    }

    /**
     * @param \WC_Order $order
     */
    public function on_checkout_order_processed_blocks($order)
    {
      if (! $this->connected()) {
        return;
      }
      if ($order instanceof \WC_Order) {
        $this->track_add_payment_info($order);
      }
    }

    /**
     * @param \WC_Order $order
     */
    private function track_add_payment_info($order)
    {
      $sent = $order->get_meta('_adf_payment_info_sent', true);
      if ('yes' === $sent) {
        return;
      }
      $order_id = $order->get_id();
      if (isset($this->in_flight_orders[$order_id])) {
        return;
      }
      $this->in_flight_orders[$order_id] = true;

      $this->ensure_visitor_id();
      $product = $this->order_product_payload($order);
      $event_id = 'woo-payinfo-' . $order_id;

      $email = $this->logged_in_email();
      if ($email === '' && method_exists($order, 'get_billing_email')) {
        $billing_email = sanitize_email((string) $order->get_billing_email());
        if (is_email($billing_email)) {
          $email = $billing_email;
        }
      }

      $checkout_url = function_exists('wc_get_checkout_url') ? wc_get_checkout_url() : null;
      if (empty($checkout_url)) {
        $checkout_url = $this->current_page_url();
      }

      $this->queue_event('ADD_PAYMENT_INFO', $product, $event_id, $order_id, $email, $checkout_url);
    }

    public function flush_pending()
    {
      if ($this->pending === array() || ! $this->connected()) {
        return;
      }
      if (! is_object(AdFlipr_Core()->data) || ! method_exists(AdFlipr_Core()->data, 'send_storefront_tracking_event')) {
        return;
      }
      foreach ($this->pending as $item) {
        $payload = isset($item['payload']) ? $item['payload'] : $item;
        $order_id = isset($item['order_id']) ? $item['order_id'] : null;
        $mark_payment_info = ! empty($item['mark_payment_info']);

        $success = AdFlipr_Core()->data->send_storefront_tracking_event($payload);
        if ($success && $mark_payment_info && ! empty($order_id) && function_exists('wc_get_order')) {
          $order = wc_get_order($order_id);
          if ($order instanceof \WC_Order) {
            $order->update_meta_data('_adf_payment_info_sent', 'yes');
            $order->save_meta_data();
          }
        }
      }
      $this->pending = array();
      $this->in_flight_orders = array();
    }

    /**
     * @param string                    $event_name
     * @param array<string, mixed>|null $product
     * @param string|null               $custom_event_id
     * @param int|string|null           $order_id
     * @param string|null               $custom_email
     * @param string|null               $custom_page_url
     */
    private function queue_event($event_name, $product, $custom_event_id = null, $order_id = null, $custom_email = null, $custom_page_url = null)
    {
      $domain = $this->shop_domain();
      if ($domain === null) {
        return;
      }
      $page_url = ! empty($custom_page_url) ? $this->clip($custom_page_url, 2048) : $this->current_page_url();
      $payload = array(
        'eventId'    => $custom_event_id ? $custom_event_id : wp_generate_uuid4(),
        'eventName'  => $event_name,
        'occurredAt' => time(),
        'pageUrl'    => $page_url,
        'shopDomain' => $domain,
        'clientId'   => $this->visitor_id(),
        'userAgent'  => $this->request_user_agent(),
        'source'     => 'WOOCOMMERCE_STOREFRONT',
      );
      $email = ! empty($custom_email) ? $this->clip($custom_email, 320) : $this->logged_in_email();
      if ($email !== '' && $email !== null) {
        $payload['email'] = $email;
      }
      if ($product !== null) {
        $payload['product'] = $product;
      }
      $cookies = $this->pixel_cookies();
      if ($cookies !== null) {
        $payload['cookies'] = $cookies;
      }
      $click_ids = $this->click_ids();
      if ($click_ids !== null) {
        $payload['clickIds'] = $click_ids;
      }
      $this->pending[] = array(
        'payload'           => $payload,
        'order_id'          => $order_id,
        'mark_payment_info' => ('ADD_PAYMENT_INFO' === $event_name && ! empty($order_id)),
      );
    }

    private function should_track_request()
    {
      if (is_admin() || wp_doing_ajax() || wp_doing_cron() || is_preview() || is_feed()) {
        return false;
      }
      if (defined('REST_REQUEST') && REST_REQUEST) {
        return false;
      }
      if (! class_exists('WooCommerce')) {
        return false;
      }
      return $this->connected();
    }

    private function connected()
    {
      return is_object(AdFlipr_Core())
        && is_object(AdFlipr_Core()->auth)
        && AdFlipr_Core()->auth->valid_token();
    }

    private function ensure_visitor_id()
    {
      $cookie = defined('ADFLIPR_WOO_VID_COOKIE') ? ADFLIPR_WOO_VID_COOKIE : 'adf_woo_vid';
      $existing = isset($_COOKIE[ $cookie ]) ? sanitize_text_field(wp_unslash((string) $_COOKIE[ $cookie ])) : '';
      if ($existing !== '' && strlen($existing) <= 128) {
        return;
      }
      $id = wp_generate_uuid4();
      $_COOKIE[ $cookie ] = $id;
      if (! headers_sent()) {
        setcookie(
          $cookie,
          $id,
          array(
            'expires'  => time() + YEAR_IN_SECONDS,
            'path'     => '/',
            'secure'   => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
          )
        );
      }
    }

    private function visitor_id()
    {
      $cookie = defined('ADFLIPR_WOO_VID_COOKIE') ? ADFLIPR_WOO_VID_COOKIE : 'adf_woo_vid';
      $value = isset($_COOKIE[ $cookie ]) ? sanitize_text_field(wp_unslash((string) $_COOKIE[ $cookie ])) : '';
      if ($value === '') {
        return null;
      }
      return $this->clip($value, 128);
    }

    private function shop_domain()
    {
      $host = wp_parse_url(home_url('/'), PHP_URL_HOST);
      return $this->clip(is_string($host) ? $host : '', 255);
    }

    private function current_page_url()
    {
      if (! empty($_SERVER['HTTP_HOST']) && ! empty($_SERVER['REQUEST_URI'])) {
        $scheme = is_ssl() ? 'https' : 'http';
        $host   = sanitize_text_field(wp_unslash((string) $_SERVER['HTTP_HOST']));
        $uri    = esc_url_raw(wp_unslash((string) $_SERVER['REQUEST_URI']));
        return $this->clip($scheme . '://' . $host . $uri, 2048);
      }
      return $this->clip(home_url('/'), 2048);
    }

    private function request_user_agent()
    {
      if (empty($_SERVER['HTTP_USER_AGENT'])) {
        return null;
      }
      return $this->clip(sanitize_text_field(wp_unslash((string) $_SERVER['HTTP_USER_AGENT'])), 512);
    }

    private function logged_in_email()
    {
      if (! is_user_logged_in()) {
        return '';
      }
      $user = wp_get_current_user();
      $email = isset($user->user_email) ? sanitize_email((string) $user->user_email) : '';
      return is_email($email) ? $email : '';
    }

    /**
     * @return array<string, string>|null
     */
    private function pixel_cookies()
    {
      $fbp = $this->cookie_value('_fbp', 256);
      $fbc = $this->cookie_value('_fbc', 256);
      if ($fbp === null && $fbc === null) {
        return null;
      }
      $out = array();
      if ($fbp !== null) {
        $out['fbp'] = $fbp;
      }
      if ($fbc !== null) {
        $out['fbc'] = $fbc;
      }
      return $out;
    }

    /**
     * Persist Google Ads click ids from this request onto first-party cookies
     * so later browse/checkout events still have them after the query is dropped.
     */
    private function persist_click_id_cookies()
    {
      foreach (array('gclid', 'gbraid', 'wbraid') as $key) {
        $value = $this->sanitize_click_id($this->request_query_value($key));
        if ($value === null) {
          continue;
        }
        $_COOKIE[ $key ] = $value;
        if (headers_sent()) {
          continue;
        }
        setcookie(
          $key,
          $value,
          array(
            'expires'  => time() + (30 * DAY_IN_SECONDS),
            'path'     => '/',
            'secure'   => is_ssl(),
            'httponly' => false,
            'samesite' => 'Lax',
          )
        );
      }
    }

    /**
     * @return array<string, string>|null
     */
    private function click_ids()
    {
      $out = array();
      foreach (array('gclid', 'gbraid', 'wbraid') as $key) {
        $value = $this->sanitize_click_id($this->request_query_value($key));
        if ($value === null) {
          $value = $this->sanitize_click_id($this->cookie_value($key, 256));
        }
        if ($value !== null) {
          $out[ $key ] = $value;
        }
      }
      return $out === array() ? null : $out;
    }

    /**
     * @param string $key
     * @return string|null
     */
    private function request_query_value($key)
    {
      if (! isset($_GET[ $key ]) || ! is_scalar($_GET[ $key ])) {
        return null;
      }
      return sanitize_text_field(wp_unslash((string) $_GET[ $key ]));
    }

    /**
     * Match Java AttributionSanitizer.sanitizeClickId: [A-Za-z0-9._-] max 256.
     *
     * @param string|null $raw
     * @return string|null
     */
    private function sanitize_click_id($raw)
    {
      if ($raw === null) {
        return null;
      }
      $value = trim((string) $raw);
      if ($value === '' || strlen($value) > 256) {
        return null;
      }
      if (! preg_match('/^[A-Za-z0-9._-]+$/', $value)) {
        return null;
      }
      return $value;
    }

    /**
     * Stable for one visitor and cart contents, so a checkout refresh is one conversion.
     *
     * @return string|null
     */
    private function initiate_checkout_event_id()
    {
      $visitor = (string) $this->visitor_id();
      $cart_hash = $this->cart_fingerprint();
      if ($visitor === '' || $cart_hash === '') {
        return null;
      }
      return 'woo-ic-' . md5($visitor . '|' . $cart_hash);
    }

    /**
     * @return string
     */
    private function cart_fingerprint()
    {
      if (! function_exists('WC') || ! WC()->cart || WC()->cart->is_empty()) {
        return '';
      }
      $cart = WC()->cart;
      if (method_exists($cart, 'get_cart_hash')) {
        $hash = (string) $cart->get_cart_hash();
        if ($hash !== '') {
          return $hash;
        }
      }
      $parts = array();
      foreach ($cart->get_cart() as $item) {
        $product_id = ! empty($item['variation_id']) ? (int) $item['variation_id'] : (int) (isset($item['product_id']) ? $item['product_id'] : 0);
        $qty = isset($item['quantity']) ? (int) $item['quantity'] : 0;
        $parts[] = $product_id . ':' . $qty;
      }
      sort($parts, SORT_STRING);
      return md5(implode('|', $parts));
    }

    /**
     * Cart total as one value. Quantity is 1 so item revenue is not total × item count.
     *
     * @return array<string, mixed>|null
     */
    private function checkout_product_payload()
    {
      if (! function_exists('WC') || ! WC()->cart || WC()->cart->is_empty()) {
        return null;
      }
      $cart = WC()->cart;
      $items = $cart->get_cart();
      $first = reset($items);
      $product_id = '';
      $product_name = 'Checkout';
      if ($first && isset($first['data']) && is_object($first['data'])) {
        $product_id = (string) $first['data']->get_id();
        $product_name = (string) $first['data']->get_name();
      }
      $total = (float) $cart->get_total('edit');
      $currency = function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'USD';
      return array(
        'id'       => $this->clip($product_id, 128),
        'name'     => $this->clip($product_name, 256),
        'price'    => $total,
        'currency' => $this->clip($currency, 8),
        'quantity' => 1,
      );
    }

    /**
     * Order total as one value. Quantity is 1 so item revenue is not total × item count.
     * This is checkout submission, not captured purchase revenue.
     *
     * @param \WC_Order $order
     * @return array<string, mixed>|null
     */
    private function order_product_payload($order)
    {
      $items = $order->get_items();
      $first = reset($items);
      $product_id = '';
      $product_name = 'Order';
      if ($first instanceof \WC_Order_Item_Product) {
        $product_id = (string) ($first->get_variation_id() ? $first->get_variation_id() : $first->get_product_id());
        $product_name = (string) $first->get_name();
      }
      $total = (float) $order->get_total();
      $currency = $order->get_currency();
      return array(
        'id'       => $this->clip($product_id, 128),
        'name'     => $this->clip($product_name, 256),
        'price'    => $total,
        'currency' => $this->clip($currency, 8),
        'quantity' => 1,
      );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function current_product_payload()
    {
      $product = function_exists('wc_get_product') ? wc_get_product(get_queried_object_id()) : null;
      if (! $product) {
        return null;
      }
      return $this->product_payload($product, 1);
    }

    /**
     * @param int $product_id
     * @param int $quantity
     * @return array<string, mixed>|null
     */
    private function product_payload_from_id($product_id, $quantity)
    {
      if ($product_id < 1 || ! function_exists('wc_get_product')) {
        return null;
      }
      $product = wc_get_product($product_id);
      if (! $product) {
        return null;
      }
      return $this->product_payload($product, max(1, $quantity));
    }

    /**
     * @param WC_Product $product
     * @param int        $quantity
     * @return array<string, mixed>
     */
    private function product_payload($product, $quantity)
    {
      $price = $product->get_price();
      $payload = array(
        'id'       => $this->clip((string) $product->get_id(), 128),
        'name'     => $this->clip(wp_strip_all_tags((string) $product->get_name()), 256),
        'quantity' => $quantity,
      );
      if (is_numeric($price)) {
        $payload['price'] = (float) $price;
      }
      if (function_exists('get_woocommerce_currency')) {
        $payload['currency'] = $this->clip((string) get_woocommerce_currency(), 8);
      }
      return $payload;
    }

    private function cookie_value($name, $max)
    {
      if (! isset($_COOKIE[ $name ])) {
        return null;
      }
      $value = sanitize_text_field(wp_unslash((string) $_COOKIE[ $name ]));
      return $this->clip($value, $max);
    }

    private function clip($value, $max)
    {
      $value = trim((string) $value);
      if ($value === '') {
        return null;
      }
      if (function_exists('mb_substr')) {
        return mb_substr($value, 0, $max);
      }
      return substr($value, 0, $max);
    }
  }

  if (class_exists('AdFlipr_Core')) {
    AdFlipr_Core::register('storefront_tracking', 'Adflipr_Storefront_Tracking');
  }
}
