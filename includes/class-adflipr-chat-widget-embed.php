<?php
/**
 * Storefront WhatsApp chat button — loads adflipr-chat-widget.js on connected stores.
 *
 * Independent of the popup option, so turning popups off keeps chat. The script shows nothing until the
 * merchant publishes the widget in Adflipr.
 *
 * @package AdFlipr
 */

defined('ABSPATH') || exit;

if (! class_exists('Adflipr_Chat_Widget_Embed')) {

  class Adflipr_Chat_Widget_Embed
  {
    /** @var self|null */
    public static $_instance = null;

    public static function get_instance()
    {
      if (null === self::$_instance) {
        self::$_instance = new self();
      }

      return self::$_instance;
    }

    private function __construct()
    {
      add_action('wp_enqueue_scripts', array($this, 'enqueue_storefront_embed'), 22);
    }

    private function should_load()
    {
      if (is_admin() || ! function_exists('adflipr_integration_is_active') || ! adflipr_integration_is_active()) {
        return false;
      }

      /**
       * Lets themes or cookie-consent plugins turn the chat button off.
       *
       * @param bool $load Default true when the store is connected.
       */
      return (bool) apply_filters('adflipr_chat_widget_enabled', true);
    }

    public function enqueue_storefront_embed()
    {
      if (! $this->should_load()) {
        return;
      }

      if (! function_exists('adflipr_ensure_store_uuid')) {
        require_once ADFLIPR_PLUGIN_DIR . '/includes/adflipr-install-telemetry.php';
      }

      $site_id = adflipr_ensure_store_uuid();
      if (! is_string($site_id) || $site_id === '') {
        return;
      }

      $api_base   = function_exists('adflipr_api_url') ? adflipr_api_url('api/v1') : rtrim((string) ADFLIPR_API_BASE_URL, '/') . '/api/v1';
      $app_base   = defined('ADFLIPR_APP_BASE_URL') ? (string) ADFLIPR_APP_BASE_URL : (string) ADFLIPR_API_BASE_URL;
      $script_src = rtrim($app_base, '/') . '/app/adflipr-chat-widget.js?v=' . rawurlencode(ADFLIPR_VERSION);
      // Same consent signal as popups and web push, so one cookie banner hook covers all three.
      $wait       = function_exists('adflipr_popup_embed_wait_for_consent') && adflipr_popup_embed_wait_for_consent();

      wp_register_script('adflipr-chat-widget-loader', false, array(), ADFLIPR_VERSION, true);
      wp_enqueue_script('adflipr-chat-widget-loader');
      wp_add_inline_script(
        'adflipr-chat-widget-loader',
        sprintf(
          '(function(){var api=%2$s,site=%3$s,src=%1$s,wait=%4$s;function load(){if(window.__adfliprChatWidgetLoaded){return;}window.__adfliprChatWidgetLoaded=true;var s=document.createElement("script");s.src=src;s.async=true;s.setAttribute("data-adflipr-chat-api",api);s.setAttribute("data-adflipr-chat-site",site);document.head.appendChild(s);}if(window.adfliprPopupEmbedConsent===false){return;}if(window.adfliprPopupEmbedConsent===true||!wait){load();return;}document.addEventListener("adflipr:popup-embed:allow",load,{once:true});})();',
          wp_json_encode($script_src),
          wp_json_encode($api_base),
          wp_json_encode($site_id),
          $wait ? 'true' : 'false'
        )
      );
    }
  }
}

if (class_exists('AdFlipr_Core') && class_exists('Adflipr_Chat_Widget_Embed')) {
  AdFlipr_Core::register('chat_widget_embed', 'Adflipr_Chat_Widget_Embed');
}
