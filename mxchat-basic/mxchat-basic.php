<?php
/**
 * Plugin Name: MxChat
 * Plugin URI: https://mxchat.ai/
 * Description: AI chatbot for WordPress with OpenAI, Claude, xAI, DeepSeek, live agent, PDF uploads, WooCommerce, and training on website data.
 * Version: 3.2.33
 * Author: MxChat
 * Author URI: https://mxchat.ai
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: mxchat
 * Domain Path: /languages
 */

if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}


if (!defined('MXCHAT_DEV_MODE')) {
    define('MXCHAT_DEV_MODE', false);
}

if (!defined('MXCHAT_VERSION')) {
    $plugin_data = get_file_data(__FILE__, array('Version' => 'Version'), 'plugin');
    $version = $plugin_data['Version'];
    // MXCHAT_BASE_VERSION: the plain header version, stable across requests even in
    // dev mode. Use it for anything PERSISTED or COMPARED (the stored
    // mxchat_plugin_version option and the migration gate in
    // mxchat_check_for_update). MXCHAT_VERSION keeps the time() suffix in dev for
    // ASSET cache-busting only — persisting the suffixed value made the version
    // comparison churn every request, re-running the full activation/migration
    // suite per page load on dev installs.
    define('MXCHAT_BASE_VERSION', $version);
    if (MXCHAT_DEV_MODE) {
        $version .= '.' . time();
    }
    define('MXCHAT_VERSION', $version);
}

/**
 * Toolbar items API level (plan-mxchat-20260916-65c9b6). Defined only by cores
 * that apply the `mxchat_chat_toolbar_items` filter while rendering the chat
 * toolbar and fire the `mxchat:toolbar-ready` / `mxchat:opened` document events.
 * Add-ons test `defined('MXCHAT_TOOLBAR_ITEMS_API')` and fall back to their
 * older DOM-injection path on cores without it, so a button is never rendered
 * twice. Bump the value only if the item shape (id / html / order) changes.
 */
if (!defined('MXCHAT_TOOLBAR_ITEMS_API')) {
    define('MXCHAT_TOOLBAR_ITEMS_API', 1);
}

/**
 * Default confidence floor for the in-chat YouTube card, as a percentage
 * (plan-mxchat-20260813-f52492). Higher than the site-wide Similarity
 * Threshold default of 35 by design — see MxChat_Utils::video_embed_threshold().
 * Declared here so the gate, the admin field and the tests all read ONE number.
 */
if (!defined('MXCHAT_VIDEO_EMBED_THRESHOLD_DEFAULT')) {
    define('MXCHAT_VIDEO_EMBED_THRESHOLD_DEFAULT', 55);
}

/**
 * One-time install stamp: records the plain version this site first ran, so
 * behavior defaults can differ between fresh installs and upgrades without
 * touching anyone's stored settings. Mirrors mxchat-mcp's 1.0.7 stamp shape
 * (plan 7b578e); first consumer is the "Strip unapproved links" default
 * (plan 58f8b4). Runs at init priority 1 — BEFORE initialize_default_options
 * (init 20) writes mxchat_options on a fresh site's first request, because
 * that option's pre-existing presence is how an upgrade is recognized.
 */
function mxchat_stamp_install_version() {
    if (get_option('mxchat_installed_at_version', '') !== '') {
        return;
    }
    $existing = get_option('mxchat_options', false) !== false;
    $version = defined('MXCHAT_BASE_VERSION') ? MXCHAT_BASE_VERSION : '0.0.0';
    update_option('mxchat_installed_at_version', $existing ? 'legacy' : $version, false);
}
add_action('init', 'mxchat_stamp_install_version', 1);

/**
 * Stamp-derived default for the "Strip unapproved links" toggle (plan 58f8b4,
 * option-c split of the old Citation Links conflation): 'on' only for installs
 * born at 3.2.20+. A missing or 'legacy' stamp means the site predates the
 * setting — keep 'off' so no existing site's links start vanishing on update.
 */
function mxchat_strip_unapproved_links_default() {
    $stamp = get_option('mxchat_installed_at_version', '');
    if ($stamp === '' || $stamp === 'legacy') {
        return 'off';
    }
    return version_compare($stamp, '3.2.20', '>=') ? 'on' : 'off';
}

/**
 * Effective state of "Strip unapproved links": an explicitly saved option
 * always wins; until one exists the install-stamp default governs. Read via
 * a fresh get_option on purpose — the response URL guard runs late in the
 * request and must see a value saved moments earlier.
 */
function mxchat_strip_unapproved_links_enabled() {
    $opts = get_option('mxchat_options', array());
    if (is_array($opts) && isset($opts['strip_unapproved_links_toggle'])) {
        return $opts['strip_unapproved_links_toggle'] === 'on';
    }
    return mxchat_strip_unapproved_links_default() === 'on';
}

/**
 * Honest, versioned User-Agent for MXChat remote-content ingestion fetches
 * (Knowledge Base PDF import, URL import, sitemap / website crawl).
 *
 * WAF rulesets (SiteGround/ModSecurity, Wordfence, Cloudflare managed rules)
 * flag stale spoofed-browser UAs as scrapers and return 403 — which silently
 * broke the single most common KB source: self-hosted media on the site's own
 * domain. A truthful crawler identifier is the industry norm for well-behaved
 * bots and lets a site owner allowlist "MXChatBot" in their WAF. Filterable so
 * a locked-down host can supply a different string without a code change.
 */
if (!function_exists('mxchat_ingest_user_agent')) {
    function mxchat_ingest_user_agent() {
        $version = defined('MXCHAT_VERSION') ? MXCHAT_VERSION : '1.0';
        $ua = 'MXChatBot/' . $version . ' (+https://mxchat.ai/bot)';
        return apply_filters('mxchat_ingest_user_agent', $ua);
    }
}

/**
 * The text a visitor sees for a chat error (plan be30c9). Every visitor-facing
 * error the chat handler sends passes through the mxchat_error_response filter
 * here, so a site can replace provider errors with its own wording. The
 * payload's error_code is never changed. Administrators keep the original
 * message, which can carry the provider's reason, so the filter is not run for
 * them.
 *
 * Error codes include missing_session, empty_message, message_too_long,
 * rate_limit_exceeded, banned_ip, banned_email, agent_send_failed, pdf_error,
 * invalid_embedding, firewall_blocked (shown by the widget when a security
 * firewall refuses the chat request), the embedding_* codes and the provider
 * codes (for example openai_rate_limit, claude_api_error, api_error).
 *
 * @param string $message The message the visitor would see.
 * @param string $code    The error code sent with it.
 * @param array  $context session_id, bot_id, streaming (bool), provider.
 * @return string
 */
if (!function_exists('mxchat_visitor_error')) {
    function mxchat_visitor_error($message, $code = 'api_error', $context = array()) {
        $message = (string) $message;
        if (function_exists('current_user_can') && current_user_can('manage_options')) {
            return $message;
        }
        $context = array_merge(array(
            'session_id' => '',
            'bot_id'     => 'default',
            'streaming'  => false,
            'provider'   => '',
        ), is_array($context) ? $context : array());
        $context['streaming'] = (bool) $context['streaming'];

        /**
         * Filter the error message a chat visitor sees.
         *
         * @param string $message The message (already escaped; may hold a link in the rate-limit text).
         * @param string $code    The error code, unchanged in the response.
         * @param array  $context session_id, bot_id, streaming (bool), provider (openai, claude,
         *                        gemini, xai, deepseek, openrouter, custom, or '').
         */
        $filtered = apply_filters('mxchat_error_response', $message, (string) $code, $context);
        if (!is_string($filtered) || trim($filtered) === '' || $filtered === $message) {
            return $message;
        }
        return wp_kses($filtered, array(
            'a'      => array('href' => true, 'target' => true, 'rel' => true),
            'strong' => array(),
            'b'      => array(),
            'em'     => array(),
            'i'      => array(),
            'br'     => array(),
        ));
    }
}

function mxchat_load_textdomain() {
    $domain = 'mxchat';
    $locale = determine_locale();

    // First, try to load from /wp-content/languages/plugins/ (preserved during updates)
    $mo_file = WP_LANG_DIR . '/plugins/' . $domain . '-' . $locale . '.mo';
    if (file_exists($mo_file)) {
        load_textdomain($domain, $mo_file);
        return;
    }

    // Fallback to plugin's /languages directory
    load_plugin_textdomain($domain, false, dirname(plugin_basename(__FILE__)) . '/languages');
}
add_action('init', 'mxchat_load_textdomain');

/*
 * The one-off admin_init remaps that lived here (gemini-3-pro-preview,
 * the Grok 2 family, the Claude 4 2025-05-14 snapshots) were removed in
 * direct task M4: those ids are rows in MxChat_Model_Catalog::retired_model_map()
 * and mxchat_migrate_deprecated_models() moves them (and now Multi-Bot bots,
 * the content image model and add-on settings too) with a notice. Two of the
 * old targets (grok-4-1-fast-non-reasoning, claude-sonnet-4-6) are legacy
 * models today; the map sends those ids to current ones instead.
 */

/**
 * Exclude MxChat assets from caching plugin optimizations
 *
 * This prevents issues with WP Rocket, LiteSpeed Cache, Autoptimize, WP Super Cache,
 * W3 Total Cache, SG Optimizer, and similar plugins that may break the chatbot by
 * removing "unused" CSS, minifying/combining JS, or deferring/delaying jQuery.
 *
 * Both chat-script.js and floating-script.js depend on jQuery, so jQuery must also
 * be excluded from any optimization that changes load order or timing.
 */

// ── WP Rocket ────────────────────────────────────────────────────────────────

// Exclude from Remove Unused CSS (RUCSS)
add_filter('rocket_rucss_inline_atts_exclusions', function($exclusions) {
    if (!is_array($exclusions)) $exclusions = array();
    $exclusions[] = 'mxchat';
    return $exclusions;
});

// Exclude CSS from minification/combination
add_filter('rocket_exclude_css', function($excluded) {
    if (!is_array($excluded)) $excluded = array();
    $excluded[] = '/plugins/mxchat-basic/css/chat-style.css';
    return $excluded;
});

// Exclude JS from minification/combination
add_filter('rocket_exclude_js', function($excluded) {
    if (!is_array($excluded)) $excluded = array();
    $excluded[] = '/plugins/mxchat-basic/js/chat-script.js';
    $excluded[] = '/plugins/mxchat-basic/js/floating-script.js';
    $excluded[] = '/jquery-core';
    $excluded[] = '/jquery.min.js';
    $excluded[] = '/jquery.js';
    $excluded[] = '/jquery-migrate';
    return $excluded;
});

// Exclude JS from defer
add_filter('rocket_exclude_defer_js', function($excluded) {
    if (!is_array($excluded)) $excluded = array();
    $excluded[] = '/plugins/mxchat-basic/js/chat-script.js';
    $excluded[] = '/plugins/mxchat-basic/js/floating-script.js';
    $excluded[] = '/jquery-core';
    $excluded[] = '/jquery.min.js';
    $excluded[] = '/jquery.js';
    $excluded[] = '/jquery-migrate';
    return $excluded;
});

// Exclude from delay JS execution
add_filter('rocket_delay_js_exclusions', function($excluded) {
    if (!is_array($excluded)) $excluded = array();
    $excluded[] = 'mxchat';
    $excluded[] = 'chat-script';
    $excluded[] = 'floating-script';
    $excluded[] = '/jquery-core';
    $excluded[] = '/jquery.min.js';
    $excluded[] = '/jquery.js';
    $excluded[] = '/jquery-migrate';
    return $excluded;
});

// ── LiteSpeed Cache ──────────────────────────────────────────────────────────

// Exclude CSS from optimization
add_filter('litespeed_optimize_css_excludes', function($excluded) {
    if (!is_array($excluded)) $excluded = array();
    $excluded[] = 'chat-style.css';
    $excluded[] = 'mxchat';
    return $excluded;
});

// Exclude from UCSS (Unique CSS) - prevents LiteSpeed from stripping "unused" MxChat CSS
add_filter('litespeed_ucss_whitelist', function($whitelist) {
    if (!is_array($whitelist)) $whitelist = array();
    $whitelist[] = '.mxchat-chatbot-wrapper';
    $whitelist[] = '.floating-chatbot';
    $whitelist[] = '.floating-chatbot-button';
    $whitelist[] = '.chatbot-top-bar';
    $whitelist[] = '.mxchat-chatbot';
    $whitelist[] = '.chat-container';
    $whitelist[] = '.chat-box';
    $whitelist[] = '.bot-message';
    $whitelist[] = '.input-container';
    $whitelist[] = '.chat-input';
    $whitelist[] = '.send-button';
    $whitelist[] = '.pre-chat-message';
    $whitelist[] = '.mxchat-popular-questions';
    $whitelist[] = '.chat-toolbar';
    $whitelist[] = '.exit-chat';
    $whitelist[] = '.email-blocker';
    return $whitelist;
});

// Exclude CSS from CCSS (Critical CSS) generation
add_filter('litespeed_optm_ccss_exc', function($excluded) {
    if (!is_array($excluded)) $excluded = array();
    $excluded[] = 'chat-style.css';
    $excluded[] = 'mxchat';
    return $excluded;
});

// Exclude JS from defer
add_filter('litespeed_optm_js_defer_exc', function($excluded) {
    if (!is_array($excluded)) $excluded = array();
    $excluded[] = 'chat-script.js';
    $excluded[] = 'floating-script.js';
    $excluded[] = 'mxchat';
    $excluded[] = 'jquery.min.js';
    $excluded[] = 'jquery.js';
    return $excluded;
});

// Exclude JS from combining
add_filter('litespeed_optm_js_exc', function($excluded) {
    if (!is_array($excluded)) $excluded = array();
    $excluded[] = 'chat-script.js';
    $excluded[] = 'floating-script.js';
    $excluded[] = 'mxchat';
    $excluded[] = 'jquery.min.js';
    $excluded[] = 'jquery.js';
    return $excluded;
});

// Exclude JS from delayed execution
add_filter('litespeed_optm_js_delay_exc', function($excluded) {
    if (!is_array($excluded)) $excluded = array();
    $excluded[] = 'chat-script.js';
    $excluded[] = 'floating-script.js';
    $excluded[] = 'mxchat';
    return $excluded;
});

// Exclude from Guest Mode optimization
add_filter('litespeed_guest_optm_exc', function($excluded) {
    if (!is_array($excluded)) $excluded = array();
    $excluded[] = 'mxchat';
    $excluded[] = 'chat-style';
    $excluded[] = 'chat-script';
    $excluded[] = 'floating-script';
    return $excluded;
});

// ── Autoptimize ──────────────────────────────────────────────────────────────

// Exclude CSS from optimization (comma-separated strings)
add_filter('autoptimize_filter_css_exclude', function($excluded) {
    if (!is_string($excluded)) $excluded = '';
    return $excluded . ', mxchat, chat-style.css';
});

// Exclude JS from optimization (comma-separated strings)
add_filter('autoptimize_filter_js_exclude', function($excluded) {
    if (!is_string($excluded)) $excluded = '';
    return $excluded . ', mxchat, chat-script.js, floating-script.js, jquery.min.js, jquery.js';
});

// ── SG Optimizer (SiteGround) ────────────────────────────────────────────────

add_filter('sgo_js_minify_exclude', function($excluded) {
    if (!is_array($excluded)) $excluded = array();
    $excluded[] = 'chat-script.js';
    $excluded[] = 'floating-script.js';
    $excluded[] = 'jquery.min.js';
    return $excluded;
});

add_filter('sgo_javascript_combine_exclude', function($excluded) {
    if (!is_array($excluded)) $excluded = array();
    $excluded[] = 'chat-script.js';
    $excluded[] = 'floating-script.js';
    $excluded[] = 'jquery.min.js';
    return $excluded;
});

add_filter('sgo_js_async_exclude', function($excluded) {
    if (!is_array($excluded)) $excluded = array();
    $excluded[] = 'chat-script.js';
    $excluded[] = 'floating-script.js';
    $excluded[] = 'jquery.min.js';
    return $excluded;
});

// ── W3 Total Cache ───────────────────────────────────────────────────────────

add_filter('w3tc_minify_js_do_tag_minification', function($do_minify, $script_tag, $file) {
    if (strpos($file, 'chat-script.js') !== false ||
        strpos($file, 'floating-script.js') !== false ||
        strpos($file, 'jquery.min.js') !== false ||
        strpos($file, 'jquery.js') !== false) {
        return false;
    }
    return $do_minify;
}, 10, 3);

// ── WP Super Cache ──────────────────────────────────────────────────────────

add_filter('wpsc_rejected_uri', function($rejected) {
    if (!is_array($rejected)) $rejected = array();
    $rejected[] = 'wp-admin/admin-ajax.php';
    return $rejected;
});

// ── Page-cache bypass for chat AJAX (companion to the 3.2.6 nonce-race hotfix)
// Each cache plugin gets its own filter export so that visitors hitting an
// edge-cached page never receive cached chat-AJAX responses. The chat send /
// stream send / file upload all POST to /wp-admin/admin-ajax.php with
// `action=mxchat_*`. Without these exports, a cache plugin can stale a response
// and break the per-session nonce flow on the first message.

// WP Rocket — `rocket_cache_reject_uri` takes a flat array of regex strings.
add_filter('rocket_cache_reject_uri', function($uris) {
    if (!is_array($uris)) $uris = array();
    $uris[] = '/wp-admin/admin-ajax\.php\?action=mxchat_.*';
    return $uris;
});

// LiteSpeed Cache — `litespeed_cache_no_cache_for_request` short-circuits
// caching when the request matches our chat-AJAX pattern.
add_filter('litespeed_cache_no_cache_for_request', function($no_cache) {
    if ($no_cache) return $no_cache;
    if (!empty($_SERVER['REQUEST_URI']) &&
        strpos($_SERVER['REQUEST_URI'], '/wp-admin/admin-ajax.php') !== false &&
        !empty($_REQUEST['action']) &&
        strpos((string) $_REQUEST['action'], 'mxchat_') === 0) {
        return true;
    }
    return $no_cache;
});

// W3 Total Cache — `w3tc_pgcache_request_skip_uri` flips page-cache off when
// the URI matches.
add_filter('w3tc_pgcache_request_skip_uri', function($skip) {
    if ($skip) return $skip;
    if (!empty($_SERVER['REQUEST_URI']) &&
        strpos($_SERVER['REQUEST_URI'], '/wp-admin/admin-ajax.php') !== false &&
        !empty($_REQUEST['action']) &&
        strpos((string) $_REQUEST['action'], 'mxchat_') === 0) {
        return true;
    }
    return $skip;
});

// FlyingPress — `flying_press_cacheable` takes a boolean and is run per
// request. Same pattern as LiteSpeed / W3TC.
add_filter('flying_press_cacheable', function($cacheable) {
    if (!$cacheable) return $cacheable;
    if (!empty($_SERVER['REQUEST_URI']) &&
        strpos($_SERVER['REQUEST_URI'], '/wp-admin/admin-ajax.php') !== false &&
        !empty($_REQUEST['action']) &&
        strpos((string) $_REQUEST['action'], 'mxchat_') === 0) {
        return false;
    }
    return $cacheable;
});

// Include classes with error handling
function mxchat_include_classes() {
    $class_files = array(
        'includes/class-mxchat-model-catalog.php',
        'includes/class-mxchat-model-liveness.php',
        'includes/class-mxchat-provider-health.php',
        'includes/class-mxchat-license-check.php',
        'includes/class-mxchat-session-store.php',
        'includes/class-mxchat-live-agent-schedule.php',
        'includes/class-mxchat-tool-registry.php',
        'includes/class-mxchat-integrator.php',
        'includes/class-mxchat-admin.php',
        'includes/class-mxchat-unanswered.php',
        'includes/class-mxchat-public.php',
        'includes/class-mxchat-block.php',
        'includes/class-mxchat-elementor.php',
        'includes/class-mxchat-utils.php',
        'includes/class-mxchat-user.php',
        'includes/class-mxchat-privacy.php',
        'includes/class-mxchat-meta-box.php',
        'includes/class-mxchat-chunker.php',
        'includes/class-mxchat-word-handler.php',
        'includes/class-mxchat-content-generator.php',
        'includes/class-mxchat-media-image.php',
        'includes/class-mxchat-cache-purge.php',
        'includes/class-mxchat-editor-assistant.php',
        'includes/class-rest-api.php',
        'includes/class-mxchat-app-auth.php',
        'includes/class-mxchat-app-push.php',
        'includes/class-mxchat-app-addons.php',
        'includes/class-mxchat-app-settings.php',
        'includes/class-mxchat-app-api.php',
        'admin/class-ajax-handler.php',
        'admin/class-pinecone-manager.php',
        'admin/class-pinecone-documents.php',
        'admin/class-knowledge-manager.php',
        'admin/class-vectorstore-manager.php'
    );

    foreach ($class_files as $file) {
        $file_path = plugin_dir_path(__FILE__) . $file;
        if (file_exists($file_path)) {
            require_once $file_path;
        } else {
            //error_log('MxChat: Missing class file - ' . $file);
        }
    }

    // Register the native function-calling admin-post save handler (a41dee).
    if (class_exists('MxChat_Tool_Registry')) {
        MxChat_Tool_Registry::init();
    }

    // GDPR: register with WP's personal-data export/erase tools (b81e42).
    if (class_exists('MxChat_Privacy')) {
        MxChat_Privacy::init();
    }

    // Per-session state store: retention cron + the cron-independent
    // migration drain off admin_init (b64b77).
    if (class_exists('MxChat_Session_Store')) {
        MxChat_Session_Store::init();
    }

    // Documents visitors upload in the chat: the daily clean-up of old files
    // (7c337b). Scheduled here as well, so a lost event comes back.
    if (class_exists('MxChat_Chat_Documents')) {
        MxChat_Chat_Documents::init();
    }

    // Daily model-liveness check + its warning notice (b65e8d). Read-only and
    // fail-open: one listing request per in-use provider per day, none at all
    // when no key is stored.
    if (class_exists('MxChat_Model_Liveness')) {
        MxChat_Model_Liveness::init();
    }

    // Rejected API keys and accounts out of credit (9fcfb4): admin notice and
    // Site Health test. Recording happens in the chat and embedding calls.
    if (class_exists('MxChat_Provider_Health')) {
        MxChat_Provider_Health::init();
    }

    // Licence domain check (c93ede): once a day asks mxchat.ai whether this
    // site's domain is still switched on for its key, honours an explicit
    // "off" after a three-day grace period, and fails open on everything else.
    if (class_exists('MxChat_License_Check')) {
        MxChat_License_Check::init();
    }

    // Gutenberg chatbot block (plan-95dd1e): a click-to-place wrapper over the
    // [mxchat_chatbot] shortcode. Registers on init; no-op below WP 5.0.
    if (class_exists('MxChat_Block')) {
        MxChat_Block::init();
    }

    // Elementor chatbot widget (plan-95dd1e part 2): registered ONLY inside
    // elementor/widgets/register (Elementor >= 3.5) — with Elementor absent or
    // older, the hook never fires and nothing further loads.
    if (class_exists('MxChat_Elementor')) {
        MxChat_Elementor::init();
    }

    // Editor Assistant — free, OFF-by-default block-editor AI actions (plan-8cb0cb).
    // init() wires REST + streaming AJAX + sidebar enqueue ONLY when the
    // mxchat_editor_assistant_enabled option is 'on'; otherwise zero footprint.
    if (class_exists('MxChat_Editor_Assistant')) {
        MxChat_Editor_Assistant::init();
    }

    // OpenAI Vector Store write path (plan-15b5c6): import/sync AJAX, the
    // import cron tick, the pending-delete sweeper, and the WP-CLI command
    // all register in the constructor. The sync itself only runs when the
    // sync toggle + store ID + OpenAI key are all present.
    if (class_exists('MxChat_Vectorstore_Manager')) {
        MxChat_Vectorstore_Manager::get_instance();
    }

    // Admin pages that aren't classes (procedural include).
    if (is_admin()) {
        $admin_api_page = plugin_dir_path(__FILE__) . 'includes/admin-api-page.php';
        if (file_exists($admin_api_page)) {
            require_once $admin_api_page;
        }
        // f7c7d4 renamed this file admin-dashboard-page.php → admin-onboarding-page.php.
        // The require MUST live here (admin bootstrap) and not just inside
        // mxchat_add_plugin_page() on the admin_menu hook — admin_menu does NOT
        // fire on admin-ajax.php requests, so the wizard's AJAX handlers
        // (plan-905439: mxchat_onboarding_kb_status / save_step / mark_step /
        // auto_graduate + the f7c7d4 dismiss handler) would never register.
        $admin_onboarding_page = plugin_dir_path(__FILE__) . 'includes/admin-onboarding-page.php';
        if (file_exists($admin_onboarding_page)) {
            require_once $admin_onboarding_page;
        }
    }
}

/**
 * Lazy-load the PDF parser library only when needed.
 * Avoids loading 44 files on every page request.
 */
function mxchat_load_pdf_parser() {
    if (class_exists('\Smalot\PdfParser\Parser')) {
        return true;
    }
    $autoload_path = plugin_dir_path(__FILE__) . 'includes/pdf-parser/alt_autoload.php';
    if (file_exists($autoload_path)) {
        require_once $autoload_path;
        return true;
    }
    return false;
}

/**
 * Create URL click tracking table
 */
function mxchat_create_url_clicks_table() {
    global $wpdb;
    
    $table_name = $wpdb->prefix . 'mxchat_url_clicks';
    
    $charset_collate = $wpdb->get_charset_collate();
    
    $sql = "CREATE TABLE $table_name (
        id mediumint(9) NOT NULL AUTO_INCREMENT,
        session_id varchar(100) NOT NULL,
        clicked_url text NOT NULL,
        message_context text,
        click_timestamp datetime DEFAULT CURRENT_TIMESTAMP,
        user_ip varchar(45),
        user_agent text,
        PRIMARY KEY (id),
        KEY session_id (session_id),
        KEY click_timestamp (click_timestamp)
    ) $charset_collate;";
    
    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta($sql);
}

/**
 * Create the per-session state table (b64b77).
 *
 * Callable from the activation hook, which can run before plugins_loaded has
 * included the class files — so it loads the class itself when needed.
 */
function mxchat_create_sessions_table() {
    if (!class_exists('MxChat_Session_Store')) {
        $path = plugin_dir_path(__FILE__) . 'includes/class-mxchat-session-store.php';
        if (!file_exists($path)) {
            return false;
        }
        require_once $path;
    }

    return MxChat_Session_Store::create_table();
}

/**
 * FIXED: Robust table creation and column management
 */
function mxchat_create_chat_transcripts_table() {
    global $wpdb;
    
    $table_name = $wpdb->prefix . 'mxchat_chat_transcripts';
    $charset_collate = $wpdb->get_charset_collate();
    
    // Prefix (191) on long varchar indexes here and in the tables below (plan fafa9e): a full-length
    // index on varchar(255) in utf8mb4 is over the 767-byte limit of the older row formats, and the
    // whole CREATE is refused. dbDelta ignores the prefix when it compares indexes, so a table made
    // with the old index is left as it is. Session ids are capped at 128 characters and vector ids
    // are hashes, so the prefix cannot merge two rows of a unique key.
    // Create table with ALL columns including user_name from the start
    $sql = "CREATE TABLE $table_name (
        id MEDIUMINT(9) NOT NULL AUTO_INCREMENT,
        user_id MEDIUMINT(9) DEFAULT 0,
        session_id VARCHAR(255) NOT NULL,
        role VARCHAR(255) NOT NULL,
        message TEXT NOT NULL,
        user_email VARCHAR(255) DEFAULT NULL,
        user_name VARCHAR(100) DEFAULT NULL,
        user_identifier VARCHAR(255) DEFAULT NULL,
        originating_page_url TEXT DEFAULT NULL,
        originating_page_title VARCHAR(500) DEFAULT NULL,
        timestamp TIMESTAMP DEFAULT CURRENT_TIMESTAMP NOT NULL,
        model VARCHAR(191) DEFAULT NULL,
        tokens_in INT(10) UNSIGNED DEFAULT NULL,
        tokens_cached INT(10) UNSIGNED DEFAULT NULL,
        tokens_out INT(10) UNSIGNED DEFAULT NULL,
        retrieval_tokens_in INT(10) UNSIGNED DEFAULT NULL,
        retrieval_tokens_out INT(10) UNSIGNED DEFAULT NULL,
        PRIMARY KEY (id),
        KEY session_id (session_id(191)),
        KEY user_email (user_email(191)),
        KEY timestamp (timestamp)
    ) $charset_collate;";
    
    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    $result = dbDelta($sql);
    
    // Log the result for debugging
    if (empty($result)) {
        //error_log("MxChat: dbDelta returned empty result for chat transcripts table");
    } else {
        //error_log("MxChat: dbDelta result: " . print_r($result, true));
    }
    
    // IMPORTANT: Ensure all columns exist for existing installations
    mxchat_ensure_all_columns($table_name);
}

/**
 * Ensure all required columns exist (for upgrades)
 */
function mxchat_ensure_all_columns($table_name) {
    global $wpdb;
    
    // First check if table exists
    $table_exists = $wpdb->get_var("SHOW TABLES LIKE '$table_name'") === $table_name;
    if (!$table_exists) {
        //error_log("MxChat: Table $table_name does not exist, cannot add columns");
        return;
    }
    
    // Define all required columns and their types
    $required_columns = [
        'user_identifier' => 'VARCHAR(255) DEFAULT NULL',
        'user_email' => 'VARCHAR(255) DEFAULT NULL',
        'user_name' => 'VARCHAR(100) DEFAULT NULL',
        'originating_page_url' => 'TEXT DEFAULT NULL',
        'originating_page_title' => 'VARCHAR(500) DEFAULT NULL',
        'rag_context' => 'LONGTEXT DEFAULT NULL',
        // 3.2.26 (plan 705b6c): model and token usage of an AI reply. NULL = not
        // recorded (rows saved before 3.2.26, replies that came from no provider).
        'model' => 'VARCHAR(191) DEFAULT NULL',
        'tokens_in' => 'INT(10) UNSIGNED DEFAULT NULL',
        'tokens_cached' => 'INT(10) UNSIGNED DEFAULT NULL',
        'tokens_out' => 'INT(10) UNSIGNED DEFAULT NULL',
        // 3.2.27 (plan 65366b): tokens of the calls made to find the answer
        // before the reply (vector store file_search, search query rewrite),
        // kept apart from the reply's own tokens. NULL = none made / not recorded.
        'retrieval_tokens_in' => 'INT(10) UNSIGNED DEFAULT NULL',
        'retrieval_tokens_out' => 'INT(10) UNSIGNED DEFAULT NULL'
    ];
    
    // Get existing columns
    $existing_columns = $wpdb->get_results("SHOW COLUMNS FROM $table_name");
    if (empty($existing_columns)) {
        //error_log("MxChat: Could not get columns for table $table_name");
        return;
    }
    
    $existing_column_names = array_column($existing_columns, 'Field');
    
    // Add missing columns
    foreach ($required_columns as $column_name => $column_definition) {
        if (!in_array($column_name, $existing_column_names)) {
            $alter_sql = "ALTER TABLE $table_name ADD COLUMN $column_name $column_definition";
            $result = $wpdb->query($alter_sql);
            
            if ($result === false) {
                //error_log("MxChat: Failed to add column $column_name to $table_name. Error: " . $wpdb->last_error);
            } else {
                //error_log("MxChat: Successfully added column $column_name to $table_name");
            }
        }
    }
}

/**
 * Add role restriction column to knowledge base table
 */
function mxchat_add_role_restriction_column() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_system_prompt_content';
    
    // Check if table exists first
    $table_exists = $wpdb->get_var("SHOW TABLES LIKE '$table_name'") === $table_name;
    if (!$table_exists) {
        //error_log("MxChat: System prompt content table does not exist, cannot add role_restriction column");
        return;
    }
    
    // Check if column already exists
    $column_exists = $wpdb->get_results(
        $wpdb->prepare(
            "SHOW COLUMNS FROM {$table_name} LIKE %s",
            'role_restriction'
        )
    );
    
    if (empty($column_exists)) {
        $alter_sql = "ALTER TABLE {$table_name} ADD COLUMN role_restriction VARCHAR(50) DEFAULT 'public' AFTER source_url";
        $result = $wpdb->query($alter_sql);
        
        if ($result === false) {
            //error_log("MxChat: Failed to add role_restriction column. Error: " . $wpdb->last_error);
        } else {
            //error_log("MxChat: Successfully added role_restriction column");
            
            // Set all existing records to 'public' (everyone can access)
            $update_result = $wpdb->query(
                "UPDATE {$table_name} 
                 SET role_restriction = 'public' 
                 WHERE role_restriction IS NULL OR role_restriction = ''"
            );
            
            if ($update_result !== false) {
                //error_log("MxChat: Updated {$update_result} existing records to public access");
            }
        }
    }
}

/**
 *   Add enabled_bots column to intents table for multi-bot action filtering
 */
function mxchat_add_enabled_bots_column() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_intents';
    
    // Check if table exists first
    $table_exists = $wpdb->get_var("SHOW TABLES LIKE '$table_name'") === $table_name;
    if (!$table_exists) {
        //error_log("MxChat: Intents table does not exist, cannot add enabled_bots column");
        return;
    }
    
    // Check if column already exists
    $column_exists = $wpdb->get_results(
        $wpdb->prepare(
            "SHOW COLUMNS FROM {$table_name} LIKE %s",
            'enabled_bots'
        )
    );
    
    if (empty($column_exists)) {
        $alter_sql = "ALTER TABLE {$table_name} ADD COLUMN enabled_bots LONGTEXT DEFAULT NULL AFTER enabled";
        $result = $wpdb->query($alter_sql);
        
        if ($result === false) {
            //error_log("MxChat: Failed to add enabled_bots column. Error: " . $wpdb->last_error);
        } else {
            //error_log("MxChat: Successfully added enabled_bots column");
            
            // Set all existing actions to work with 'default' bot for backward compatibility
            $default_bots = json_encode(['default']);
            $update_result = $wpdb->query(
                $wpdb->prepare(
                    "UPDATE {$table_name} 
                     SET enabled_bots = %s 
                     WHERE enabled_bots IS NULL OR enabled_bots = ''",
                    $default_bots
                )
            );
            
            if ($update_result !== false) {
                //error_log("MxChat: Updated {$update_result} existing actions to work with default bot");
            }
        }
    }
}

/**
 * Create Pinecone role restrictions table with multi-bot support
 */
function mxchat_create_pinecone_roles_table() {
    global $wpdb;

    $table_name = $wpdb->prefix . 'mxchat_pinecone_roles';
    $charset_collate = $wpdb->get_charset_collate();

    $sql = "CREATE TABLE $table_name (
        id mediumint(9) NOT NULL AUTO_INCREMENT,
        vector_id varchar(255) NOT NULL,
        bot_id varchar(50) NOT NULL DEFAULT 'default',
        source_url text,
        role_restriction varchar(50) DEFAULT 'public',
        updated_at timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY vector_bot (vector_id(191), bot_id),
        KEY role_restriction (role_restriction),
        KEY bot_id (bot_id)
    ) $charset_collate;";

    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta($sql);
}

/**
 * Add bot_id column to mxchat_pinecone_roles table for multi-bot support
 * This migration runs once to update existing installations
 */
function mxchat_migrate_pinecone_roles_add_bot_id() {
    global $wpdb;

    // Check if migration already ran
    $migration_version = get_option('mxchat_pinecone_roles_migration_version', '0');
    if (version_compare($migration_version, '2.5.2', '>=')) {
        return; // Already migrated
    }

    $table_name = $wpdb->prefix . 'mxchat_pinecone_roles';

    // Check if table exists
    if ($wpdb->get_var("SHOW TABLES LIKE '{$table_name}'") != $table_name) {
        return; // Table doesn't exist yet
    }

    // Check if bot_id column already exists
    $column_exists = $wpdb->get_results("SHOW COLUMNS FROM {$table_name} LIKE 'bot_id'");

    if (empty($column_exists)) {
        // Add bot_id column
        $wpdb->query("ALTER TABLE {$table_name} ADD COLUMN bot_id VARCHAR(50) NOT NULL DEFAULT 'default' AFTER vector_id");

        // Update the unique key to include bot_id
        $wpdb->query("ALTER TABLE {$table_name} DROP INDEX vector_id");
        $wpdb->query("ALTER TABLE {$table_name} ADD UNIQUE KEY vector_bot (vector_id(191), bot_id)");

        // Add index for bot_id
        $wpdb->query("ALTER TABLE {$table_name} ADD KEY bot_id (bot_id)");

        //error_log('MxChat: Successfully added bot_id column to mxchat_pinecone_roles table');
    }

    // Mark migration as complete
    update_option('mxchat_pinecone_roles_migration_version', '2.5.2');
}

/**
 * 2.5.6: Add content_type column to mxchat_system_prompt_content table
 * Enables filtering knowledge base by content type (posts, pages, PDFs, etc.)
 */
function mxchat_migrate_add_content_type_column() {
    global $wpdb;

    // Check if migration already ran
    $migration_version = get_option('mxchat_content_type_migration_version', '0');
    if (version_compare($migration_version, '2.5.6', '>=')) {
        return;
    }

    $table_name = $wpdb->prefix . 'mxchat_system_prompt_content';

    // Check if table exists
    if ($wpdb->get_var("SHOW TABLES LIKE '{$table_name}'") != $table_name) {
        return;
    }

    // Check if content_type column already exists
    $column_exists = $wpdb->get_results("SHOW COLUMNS FROM {$table_name} LIKE 'content_type'");

    if (empty($column_exists)) {
        // Add content_type column with default value 'content' for backwards compatibility
        $wpdb->query("ALTER TABLE {$table_name} ADD COLUMN content_type VARCHAR(50) DEFAULT 'content' AFTER role_restriction");

        // Add index for better query performance
        $wpdb->query("ALTER TABLE {$table_name} ADD KEY content_type (content_type)");

        //error_log('MxChat: Successfully added content_type column to mxchat_system_prompt_content table');
    }

    // Mark migration as complete
    update_option('mxchat_content_type_migration_version', '2.5.6');
}

/**
 * 3.2.4: Backfill the active embedding model option for installs that already
 * have KB content but no stamped model. The mismatch warning compares this
 * against the user's currently selected model — no per-row column needed.
 */
function mxchat_backfill_active_embedding_model() {
    global $wpdb;

    if (get_option('mxchat_active_embedding_model', '') !== '') {
        return;
    }

    $kb_table = $wpdb->prefix . 'mxchat_system_prompt_content';
    if ($wpdb->get_var("SHOW TABLES LIKE '{$kb_table}'") !== $kb_table) {
        return;
    }

    $kb_count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$kb_table}");
    if ($kb_count > 0) {
        $options = get_option('mxchat_options', array());
        $current_model = $options['embedding_model'] ?? 'text-embedding-ada-002';
        update_option('mxchat_active_embedding_model', $current_model, false);
    }
}

/**
 * 3.2.20: One-time backfill of the caee10 catalog usage-hint defaults
 * (plan 64c1ad). persist() writes usage_hint for EVERY shown tool on every
 * autosave — as '' when the box is untouched — and resolve_tool_setting()
 * seeds a catalog default_hint ONLY onto an ABSENT key. So any install that
 * saved the AI Tools screen before 3.2.20 holds '' everywhere and the shipped
 * defaults can never reach it. On an upgrade from < 3.2.20 an empty stored
 * hint cannot be a deliberate clear of a rendered default (those builds never
 * rendered one), so seeding is safe. From 3.2.20 on, empty means the owner
 * cleared a visible default and is respected — this never runs again (version
 * gate + its own marker, deliberately not caee10's flag).
 *
 * Never touched: entries with owner text, legacy bare-bool entries and
 * absent-key entries (both already resolve to the default at read time), and
 * tools whose catalog entry ships no default_hint.
 */
function mxchat_backfill_tool_hint_defaults() {
    if (get_option('mxchat_tool_hint_backfill_64c1ad') === '1') {
        return;
    }

    if (class_exists('MxChat_Tool_Registry')) {
        $map = get_option('mxchat_function_calling_tools', array());
        if (is_array($map) && !empty($map)) {
            $defaults = array();
            foreach (MxChat_Tool_Registry::core_tool_catalog() as $fn => $meta) {
                if (!empty($meta['default_hint'])) {
                    $defaults[$fn] = (string) $meta['default_hint'];
                }
            }

            $changed = false;
            foreach ($map as $fn => $entry) {
                if (!isset($defaults[$fn])) {
                    continue; // no catalog default — nothing to seed
                }
                if (!is_array($entry)) {
                    continue; // legacy bare bool: key absent, resolves to the default already
                }
                if (!array_key_exists('usage_hint', $entry)) {
                    continue; // absent key gets the default at read time — must stay absent
                }
                if (trim((string) $entry['usage_hint']) !== '') {
                    continue; // owner text — never touch
                }
                $map[$fn]['usage_hint'] = $defaults[$fn];
                $changed = true;
            }

            if ($changed) {
                update_option('mxchat_function_calling_tools', $map);
            }
        }
    }

    update_option('mxchat_tool_hint_backfill_64c1ad', '1', false);
}

/**
 * 2.5.2: Create queue processing tables for reliable background processing
 */
function mxchat_create_queue_tables() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();
    
    // Main queue table
    $queue_table = $wpdb->prefix . 'mxchat_processing_queue';
    $sql_queue = "CREATE TABLE $queue_table (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        queue_id varchar(64) NOT NULL,
        item_type varchar(20) NOT NULL,
        item_data longtext NOT NULL,
        status varchar(20) NOT NULL DEFAULT 'pending',
        bot_id varchar(50) NOT NULL DEFAULT 'default',
        priority int(11) NOT NULL DEFAULT 0,
        attempts int(11) NOT NULL DEFAULT 0,
        max_attempts int(11) NOT NULL DEFAULT 3,
        error_message text DEFAULT NULL,
        created_at datetime NOT NULL,
        started_at datetime DEFAULT NULL,
        completed_at datetime DEFAULT NULL,
        PRIMARY KEY  (id),
        KEY queue_id (queue_id),
        KEY status (status),
        KEY item_type (item_type),
        KEY priority (priority)
    ) $charset_collate;";
    
    // Queue metadata table
    $meta_table = $wpdb->prefix . 'mxchat_queue_meta';
    $sql_meta = "CREATE TABLE $meta_table (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        queue_id varchar(64) NOT NULL,
        meta_key varchar(255) NOT NULL,
        meta_value longtext,
        PRIMARY KEY  (id),
        KEY queue_id (queue_id),
        KEY meta_key (meta_key(191))
    ) $charset_collate;";
    
    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta($sql_queue);
    dbDelta($sql_meta);
    
    //error_log("MxChat: Queue tables created/updated successfully");
}

/**
 * Create transcript translations table for persisting translations
 */
function mxchat_create_translations_table() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();

    $table_name = $wpdb->prefix . 'mxchat_transcript_translations';
    $sql = "CREATE TABLE $table_name (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        session_id varchar(255) NOT NULL,
        language_code varchar(10) NOT NULL,
        translations longtext NOT NULL,
        created_at datetime NOT NULL,
        updated_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY session_lang (session_id(191), language_code),
        KEY session_id (session_id(191))
    ) $charset_collate;";

    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta($sql);
}

/**
 * Create per-session satisfaction ratings table (v3.2.6)
 * Stores one 👍/👎 rating + optional feedback per chat session.
 */
function mxchat_create_session_ratings_table() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();

    $table_name = $wpdb->prefix . 'mxchat_session_ratings';
    $sql = "CREATE TABLE $table_name (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        session_id varchar(255) NOT NULL,
        bot_id varchar(50) NOT NULL DEFAULT 'default',
        rating_value tinyint(1) NOT NULL,
        rating_feedback text DEFAULT NULL,
        created_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY session_id (session_id(191)),
        KEY bot_id (bot_id),
        KEY created_at (created_at)
    ) $charset_collate;";

    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta($sql);
}

/**
 * Delete the satisfaction ratings stored for the given sessions (plan 79c1be).
 *
 * A rating belongs to its conversation: every path that removes a session's
 * transcript rows (retention, Delete Chat, bulk delete, the Leads wipe, the
 * privacy eraser, the REST session delete) calls this so the thumbs-up/down
 * and the free-text feedback go with it. Batched in chunks of 500 ids so a
 * retention sweep of thousands of sessions stays a few short statements.
 *
 * @param string[] $session_ids
 * @return int Rating rows removed.
 */
function mxchat_delete_session_ratings(array $session_ids) {
    global $wpdb;
    static $table_exists = null;

    $session_ids = array_values(array_unique(array_filter(array_map('strval', $session_ids), 'strlen')));
    if (empty($session_ids)) {
        return 0;
    }

    $table = $wpdb->prefix . 'mxchat_session_ratings';
    if ($table_exists !== true) {
        $table_exists = ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table)) === $table);
    }
    if (!$table_exists) {
        return 0;
    }

    $removed = 0;
    foreach (array_chunk($session_ids, 500) as $chunk) {
        $placeholders = implode(',', array_fill(0, count($chunk), '%s'));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is a server-built list of literal %s tokens.
        $result = $wpdb->query($wpdb->prepare("DELETE FROM {$table} WHERE session_id IN ($placeholders)", $chunk));
        if ($result !== false) {
            $removed += (int) $result;
        }
    }

    return $removed;
}

/**
 * Create the OpenAI Vector Store file-mapping table (v3.2.20, plan 15b5c6).
 * One row per mirrored KB entry: which store, which bot, which OpenAI file id,
 * and a hash of the uploaded body for change detection. Vector store files are
 * not patchable in place — without this mapping an update cannot find its
 * predecessor, and the store silently accumulates stale duplicates.
 * status: 'live' (serving) or 'pending_delete' (condemned, swept later).
 */
function mxchat_create_vectorstore_files_table() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();

    $table_name = $wpdb->prefix . 'mxchat_vectorstore_files';
    $sql = "CREATE TABLE $table_name (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        store_id varchar(64) NOT NULL,
        bot_id varchar(64) NOT NULL DEFAULT 'default',
        entry_key char(32) NOT NULL,
        source_url text,
        file_id varchar(64) NOT NULL,
        content_hash char(32) NOT NULL DEFAULT '',
        status varchar(20) NOT NULL DEFAULT 'live',
        last_error text,
        updated_at datetime DEFAULT NULL,
        PRIMARY KEY  (id),
        KEY store_entry (store_id, bot_id, entry_key, status),
        KEY status (status)
    ) $charset_collate;";

    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta($sql);
}

/**
 * 2.5.2: Fix URL column size to support long URLs (especially with UTF-8 encoding)
 * This fixes "url, source_url. The supplied values may be too long" errors
 */
function mxchat_fix_url_column_size() {
    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_system_prompt_content';
    
    // Check if table exists
    $table_exists = $wpdb->get_var("SHOW TABLES LIKE '$table_name'") === $table_name;
    if (!$table_exists) {
        return;
    }
    
    // Change url and source_url from VARCHAR to TEXT to handle long URLs
    // This is especially important for URLs with UTF-8 encoded characters (Hebrew, Arabic, etc.)
    $wpdb->query("ALTER TABLE {$table_name} MODIFY COLUMN url TEXT");
    $wpdb->query("ALTER TABLE {$table_name} MODIFY COLUMN source_url TEXT");
    
    //error_log("MxChat: Successfully updated url and source_url columns to TEXT type for long URL support");
}

/**
 * Migrate deprecated AI models to their replacements
 * Version 2.5.1: Migrate Claude 3.5 Sonnet (deprecated) to Claude 3.7 Sonnet
 * Version 3.1.2: Convert chat transcripts table to utf8mb4 for emoji support
 * Without utf8mb4, any bot response containing emojis silently fails to insert.
 *
 * Recorded only once the message column really is utf8mb4 (plan fafa9e). An admin request only looks: the
 * conversion rebuilds the whole table (100,000 rows took 5 to 8 seconds on the test server), so it runs in a
 * background event, never inside a page. A table that needs it waits a day before it is looked at again.
 */
function mxchat_migrate_transcripts_charset() {
    global $wpdb;
    $flag = 'mxchat_transcripts_charset_checked';
    if (get_option($flag) || get_transient($flag . '_retry')) {
        return;
    }
    $table_name = $wpdb->prefix . 'mxchat_chat_transcripts';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table_name))) !== $table_name) {
        return; // Activation creates it; check again later.
    }
    if (mxchat_transcripts_message_is_utf8mb4()) {
        update_option($flag, '3.2.28');
        return;
    }
    set_transient($flag . '_retry', 1, DAY_IN_SECONDS);
    if (!wp_next_scheduled('mxchat_convert_transcripts_charset')) {
        wp_schedule_single_event(time(), 'mxchat_convert_transcripts_charset');
    }
}

/**
 * Whether the transcripts message column is really utf8mb4.
 *
 * @return bool
 */
function mxchat_transcripts_message_is_utf8mb4() {
    global $wpdb;
    $column = $wpdb->get_row("SHOW FULL COLUMNS FROM `{$wpdb->prefix}mxchat_chat_transcripts` LIKE 'message'");
    return $column && strpos((string) $column->Collation, 'utf8mb4') === 0;
}

/**
 * The background event behind mxchat_migrate_transcripts_charset(). Under the 767-byte limit the conversion is
 * refused while session_id and user_email have full-length indexes (the database leaves the table as it was),
 * so that case converts with the same 191 prefix a new table gets, in one statement. Visitors' writes wait for
 * the rebuild on databases that cannot rebuild online and are saved when it ends; the short lock wait keeps
 * their queries from queuing behind the rebuild if something else holds the table. A conversion that fails
 * waits a day, set before it starts.
 */
function mxchat_convert_transcripts_charset() {
    global $wpdb;
    $flag       = 'mxchat_transcripts_charset_checked';
    $table_name = $wpdb->prefix . 'mxchat_chat_transcripts';
    if (get_option($flag) || $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table_name))) !== $table_name) {
        return;
    }
    if (!mxchat_transcripts_message_is_utf8mb4()) {
        set_transient($flag . '_retry', 1, DAY_IN_SECONDS);
        $suppress = $wpdb->suppress_errors(true);
        $lock_wait = $wpdb->get_var('SELECT @@SESSION.lock_wait_timeout');
        $wpdb->query('SET SESSION lock_wait_timeout = 10');
        $wpdb->query("ALTER TABLE `{$table_name}` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        if (!mxchat_transcripts_message_is_utf8mb4()) {
            $wpdb->query("ALTER TABLE `{$table_name}` DROP INDEX session_id, ADD KEY session_id (session_id(191)), DROP INDEX user_email, ADD KEY user_email (user_email(191)), CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        }
        if ($lock_wait) {
            $wpdb->query($wpdb->prepare('SET SESSION lock_wait_timeout = %d', $lock_wait));
        }
        $wpdb->suppress_errors($suppress);
        if (!mxchat_transcripts_message_is_utf8mb4()) {
            return;
        }
    }
    delete_transient($flag . '_retry');
    update_option($flag, '3.2.28');
}
add_action('mxchat_convert_transcripts_charset', 'mxchat_convert_transcripts_charset');

// Auto-Delete Old Transcripts (3.2.32): WP-Cron fires the event outside wp-admin, where
// MxChat_Admin is never constructed, so the handler is hooked here for every request type.
add_action('mxchat_cleanup_old_transcripts', array('MxChat_Admin', 'cleanup_old_transcripts'));

/**
 * Move every saved model a provider has discontinued to its replacement.
 *
 * Version 3.0.55 started this for the GPT-4 series; plan 202df5 routed it
 * through the catalog's one retired map; direct task M4 (Maxwell, 2026-10-16:
 * "discontinue any model that's discontinued and migrate users to a valid
 * model") made it cover the Content screen's image model and every add-on that
 * stores a model, show ONE notice naming each old and new model, and run again
 * by itself when an announced retirement date is reached (see
 * mxchat_maybe_migrate_retired_models()). Idempotent: only ids in the retired
 * maps are touched; legacy (older but still served) models never are.
 */
function mxchat_migrate_deprecated_models() {
    // The retired-id → replacement mapping lives in ONE place:
    // MxChat_Model_Catalog::retired_model_map() (plan 202df5), and image models
    // in retired_image_model_map() (direct task M4). This function and every
    // add-on that stores model ids consume those maps — do not add a
    // deprecation list here again.
    if (!class_exists('MxChat_Model_Catalog') || !method_exists('MxChat_Model_Catalog', 'retired_model_map')) {
        return; // catalog not loaded (defensive) — the next admin load retries
    }
    $map = MxChat_Model_Catalog::retired_model_map();
    $img = method_exists('MxChat_Model_Catalog', 'retired_image_model_map') ? MxChat_Model_Catalog::retired_image_model_map() : array();

    $changes = array();
    $options = get_option('mxchat_options', array());
    if (is_array($options)) {
        // Every saved model core owns. Since 202df5 the content model is moved
        // by the same map as the chat model; since M4 the Content screen's image
        // model is moved by the image map.
        $slots = array(
            'model'               => array('chat', $map),
            'content_model'       => array('content', $map),
            'content_image_model' => array('content_image', $img),
        );
        $updated = false;
        foreach ($slots as $key => $slot) {
            list($where, $slot_map) = $slot;
            $old = isset($options[$key]) && is_string($options[$key]) ? $options[$key] : '';
            if ($old === '' || !isset($slot_map[$old]['to'])) {
                continue;
            }
            $options[$key] = $slot_map[$old]['to'];
            $updated = true;
            $changes[] = mxchat_model_migration_entry($where, $old, $slot_map[$old]);
        }
        if ($updated) {
            update_option('mxchat_options', $options);
        }
    }

    // Add-ons that store their own model ids (Admin Chat, AI Search, the AI
    // theme generator, Image Analysis editing, Perplexity) move theirs here and
    // report each move through mxchat_record_model_migrations(), so the owner
    // gets ONE notice for the whole site. Multi-Bot keeps its own digest-driven
    // pass (it also runs against an older core) and reports the same way.
    do_action('mxchat_migrate_saved_models', $map, $img);

    if (!empty($changes)) {
        mxchat_record_model_migrations($changes);
    }
    update_option('mxchat_retired_map_digest', mxchat_retired_map_digest(), false);
}

/**
 * One notice line for a moved setting. 'where' is a key the notice renders in
 * the site's language at display time (the migration usually runs before the
 * text domain loads): chat, content, content_image, bot (+ name), admin_chat,
 * admin_chat_image, search, theme, vision_editing, perplexity.
 *
 * @param string $where Setting key (see above).
 * @param string $old   The discontinued model id.
 * @param array  $row   Its retired-map row (to, label, optional from_label).
 * @param string $name  Optional name (a Multi-Bot bot's name).
 * @return array
 */
function mxchat_model_migration_entry($where, $old, $row, $name = '') {
    $old = (string) $old;
    $old_label = !empty($row['from_label']) ? $row['from_label']
        : ((class_exists('MxChat_Model_Catalog') && method_exists('MxChat_Model_Catalog', 'chat_model_label')) ? MxChat_Model_Catalog::chat_model_label($old) : $old);
    $slug = (class_exists('MxChat_Model_Catalog') && method_exists('MxChat_Model_Catalog', 'provider_slug_for_id')) ? MxChat_Model_Catalog::provider_slug_for_id($old) : '';
    return array(
        'where'     => (string) $where,
        'name'      => (string) $name,
        'old'       => $old,
        'old_label' => (string) $old_label,
        'new'       => isset($row['to']) ? (string) $row['to'] : '',
        'new_label' => isset($row['label']) ? (string) $row['label'] : (isset($row['to']) ? (string) $row['to'] : ''),
        'company'   => (class_exists('MxChat_Model_Catalog') && method_exists('MxChat_Model_Catalog', 'provider_company')) ? MxChat_Model_Catalog::provider_company($slug) : '',
    );
}

/**
 * Add lines to the "discontinued models replaced" notice. Public on purpose:
 * add-ons call it (guarded with function_exists) for the settings they own.
 * Lines accumulate until the owner dismisses the notice; a repeated line
 * (same setting, same old and new model) is stored once.
 *
 * @param array $entries Lines from mxchat_model_migration_entry().
 */
function mxchat_record_model_migrations($entries) {
    if (empty($entries) || !is_array($entries)) {
        return;
    }
    $notice = get_option('mxchat_model_migration_notice', array());
    if (!is_array($notice) || !isset($notice['entries']) || !is_array($notice['entries'])) {
        $notice = array('entries' => array());
    }
    foreach ($entries as $entry) {
        if (!is_array($entry) || empty($entry['old']) || empty($entry['new'])) {
            continue;
        }
        $key = md5(($entry['where'] ?? '') . '|' . ($entry['name'] ?? '') . '|' . $entry['old'] . '|' . $entry['new']);
        $notice['entries'][$key] = $entry;
    }
    $notice['updated_at'] = time();
    update_option('mxchat_model_migration_notice', $notice, false);
}

/**
 * Fingerprint of everything the migration would move: the retired chat ids
 * and the discontinued image ids. It changes when a release adds a row AND on
 * the day an announced retirement date is reached (the maps are date-aware),
 * which is what lets sites that never upgrade still be moved (direct task M4).
 */
function mxchat_retired_map_digest() {
    if (!class_exists('MxChat_Model_Catalog') || !method_exists('MxChat_Model_Catalog', 'retired_model_map')) {
        return '';
    }
    $ids = array_keys(MxChat_Model_Catalog::retired_model_map());
    if (method_exists('MxChat_Model_Catalog', 'retired_image_model_map')) {
        $ids = array_merge($ids, array_map(function ($id) { return 'image:' . $id; }, array_keys(MxChat_Model_Catalog::retired_image_model_map())));
    }
    sort($ids);
    return md5(wp_json_encode($ids));
}

/**
 * Re-run the migration when the retired maps changed since it last ran.
 * Hooked to admin_init and to the existing daily model-liveness cron, so a
 * site that never upgrades is still moved off a model within a day of its
 * provider's shutdown date — and request-time resolve_retired() covers the
 * chat in between. Cheap when nothing changed: one digest comparison.
 */
function mxchat_maybe_migrate_retired_models() {
    $digest = mxchat_retired_map_digest();
    if ($digest === '' || get_option('mxchat_retired_map_digest') === $digest) {
        return;
    }
    mxchat_migrate_deprecated_models();
}
add_action('admin_init', 'mxchat_maybe_migrate_retired_models', 5);
add_action('mxchat_model_liveness_check', 'mxchat_maybe_migrate_retired_models', 5);

/**
 * The notice's lines, in the site's language. Includes the single message an
 * older MxChat version may have stored and not shown yet.
 *
 * @return string[] Plain-text sentences (escape on output).
 */
function mxchat_model_migration_notice_lines() {
    $lines  = array();
    $notice = get_option('mxchat_model_migration_notice', array());
    $wheres = array(
        'chat'             => __('Your chatbot', 'mxchat'),
        'content'          => __('Your content generator', 'mxchat'),
        'content_image'    => __('Content image generation', 'mxchat'),
        'admin_chat'       => __('The Admin Assistant', 'mxchat'),
        'admin_chat_image' => __('Admin Assistant image generation', 'mxchat'),
        'search'           => __('AI Search', 'mxchat'),
        'theme'            => __('The AI theme generator', 'mxchat'),
        'vision_editing'   => __('Image editing', 'mxchat'),
        'perplexity'       => __('Web search (Perplexity)', 'mxchat'),
    );
    if (is_array($notice) && !empty($notice['entries']) && is_array($notice['entries'])) {
        // The chatbot first, then the other settings in a fixed order, so the
        // line an owner cares about most leads whatever order the moves ran in.
        $order   = array_flip(array('chat', 'bot', 'content', 'content_image', 'search', 'admin_chat', 'admin_chat_image', 'vision_editing', 'theme', 'perplexity'));
        $entries = array_values($notice['entries']);
        usort($entries, function ($a, $b) use ($order) {
            $ra = isset($a['where'], $order[$a['where']]) ? $order[$a['where']] : 99;
            $rb = isset($b['where'], $order[$b['where']]) ? $order[$b['where']] : 99;
            return $ra - $rb;
        });
        foreach ($entries as $e) {
            $e = array_merge(array('where' => '', 'name' => '', 'old' => '', 'old_label' => '', 'new_label' => '', 'company' => ''), (array) $e);
            if ($e['where'] === 'bot') {
                /* translators: %s: Multi-Bot bot name */
                $where = sprintf(__('The bot “%s”', 'mxchat'), $e['name'] !== '' ? $e['name'] : $e['old']);
            } else {
                $where = isset($wheres[$e['where']]) ? $wheres[$e['where']] : __('A saved setting', 'mxchat');
            }
            $lines[] = sprintf(
                /* translators: 1: which setting ("Your chatbot"), 2: old model name, 3: provider ("Google"), 4: new model name */
                __('%1$s was using %2$s, which %3$s has discontinued; it now uses %4$s.', 'mxchat'),
                $where,
                $e['old_label'],
                $e['company'] !== '' ? $e['company'] : __('the provider', 'mxchat'),
                $e['new_label']
            );
        }
    }
    // Pre-M4 versions stored one pre-built English message.
    if (get_option('mxchat_model_migrated_notice')) {
        $legacy = (string) get_option('mxchat_model_migration_message', '');
        if ($legacy !== '') {
            $lines[] = $legacy;
        }
    }
    return $lines;
}

/** Nonce'd dismiss URL shared by both renderings of the notice. */
function mxchat_model_migration_dismiss_url() {
    return wp_nonce_url(admin_url('admin-post.php?action=mxchat_dismiss_model_migration_notice'), 'mxchat_dismiss_model_migration_notice');
}

/**
 * "Discontinued models replaced" — standard WP notice for admin screens
 * OUTSIDE MxChat's own pages (Dashboard, Plugins, Updates). On MxChat pages
 * the branded shell paints over WP's notice region (see
 * MxChat_Model_Liveness::render_notice()), so the Settings screen renders
 * mxchat_render_model_migration_inline_notice() instead. Shown until the
 * owner dismisses it — never deleted on first render, which is how a
 * migration notice used to vanish unseen behind the shell.
 */
function mxchat_show_migration_notice() {
    if (!current_user_can('manage_options')) {
        return;
    }
    $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
    if (strpos($page, 'mxchat') === 0) {
        return; // branded shell — the Settings screen shows the in-shell version
    }
    $lines = mxchat_model_migration_notice_lines();
    if (empty($lines)) {
        return;
    }
    ?>
    <div class="notice notice-info mxchat-model-migration-notice">
        <p><strong><?php esc_html_e('MxChat replaced discontinued AI models', 'mxchat'); ?></strong></p>
        <?php foreach ($lines as $line) : ?>
            <p><?php echo esc_html($line); ?></p>
        <?php endforeach; ?>
        <p>
            <a href="<?php echo esc_url(admin_url('admin.php?page=mxchat-settings')); ?>"><?php esc_html_e('Change it in Settings', 'mxchat'); ?></a>
            &nbsp;|&nbsp;
            <a href="<?php echo esc_url(mxchat_model_migration_dismiss_url()); ?>"><?php esc_html_e('Dismiss', 'mxchat'); ?></a>
        </p>
    </div>
    <?php
}

/**
 * The same notice inside MxChat's shell, in the design system's .mxch-notice
 * component. Called from the AI Models section of admin-settings-page.php,
 * right above the Chat Model field it talks about.
 */
function mxchat_render_model_migration_inline_notice() {
    if (!current_user_can('manage_options')) {
        return;
    }
    $lines = mxchat_model_migration_notice_lines();
    if (empty($lines)) {
        return;
    }
    ?>
    <div class="mxch-notice mxch-notice-info mxch-notice-block mxchat-model-migration-notice-inline" role="status">
        <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/></svg>
        <div class="mxch-notice-body">
            <strong><?php esc_html_e('Discontinued models replaced', 'mxchat'); ?></strong>
            <?php foreach ($lines as $line) : ?>
                <p><?php echo esc_html($line); ?></p>
            <?php endforeach; ?>
            <p class="mxch-notice-actions">
                <span><?php esc_html_e('You can choose a different model below.', 'mxchat'); ?></span>
                <a class="mxch-btn mxch-btn-secondary mxch-btn-sm" href="<?php echo esc_url(mxchat_model_migration_dismiss_url()); ?>"><?php esc_html_e('Dismiss', 'mxchat'); ?></a>
            </p>
        </div>
    </div>
    <?php
}

/** Dismiss handler: the notice is gone until the next migration adds a line. */
function mxchat_dismiss_model_migration_notice() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('Insufficient permissions.', 'mxchat'), '', array('response' => 403));
    }
    check_admin_referer('mxchat_dismiss_model_migration_notice');
    delete_option('mxchat_model_migration_notice');
    delete_option('mxchat_model_migrated_notice');
    delete_option('mxchat_model_migration_message');
    $referer = wp_get_referer();
    wp_safe_redirect($referer ? $referer : admin_url('admin.php?page=mxchat-settings'));
    exit;
}
add_action('admin_post_mxchat_dismiss_model_migration_notice', 'mxchat_dismiss_model_migration_notice');

/**
 * Rule E of direct task M4: an embedding model is NEVER switched for the
 * owner — the stored vectors only match the model that made them. When the
 * saved embedding model is one its provider has shut down, explain what to do
 * instead. Not dismissible: it clears itself once the embedding model changes.
 *
 * @return array|null array('model','label','to_label','company') or null.
 */
function mxchat_retired_embedding_model() {
    if (!class_exists('MxChat_Model_Catalog') || !method_exists('MxChat_Model_Catalog', 'retired_embedding_map')) {
        return null;
    }
    $options = get_option('mxchat_options', array());
    $model   = is_array($options) && isset($options['embedding_model']) ? (string) $options['embedding_model'] : '';
    $map     = MxChat_Model_Catalog::retired_embedding_map();
    if ($model === '' || !isset($map[$model])) {
        return null;
    }
    return array(
        'model'    => $model,
        'label'    => $map[$model]['from_label'],
        'to_label' => $map[$model]['label'],
        'company'  => MxChat_Model_Catalog::provider_company(MxChat_Model_Catalog::provider_slug_for_id($model)),
    );
}

/** The embedding sentence, plain text (escape on output). */
function mxchat_retired_embedding_sentence($info) {
    return sprintf(
        /* translators: 1: embedding model name, 2: provider ("Google"), 3: current embedding model name */
        __('Your knowledge base was built with %1$s, which %2$s has discontinued, so knowledge-base answers may stop working. Re-embed it with %3$s: choose %3$s as the Embedding Model in MxChat Settings, then re-import your content. Your setting has not been changed.', 'mxchat'),
        $info['label'],
        $info['company'],
        $info['to_label']
    );
}

function mxchat_show_retired_embedding_notice() {
    if (!current_user_can('manage_options')) {
        return;
    }
    $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
    if (strpos($page, 'mxchat') === 0) {
        return; // the Settings screen shows the in-shell version
    }
    $info = mxchat_retired_embedding_model();
    if (!$info) {
        return;
    }
    ?>
    <div class="notice notice-warning mxchat-embedding-retired-notice">
        <p><strong><?php esc_html_e('MxChat: your embedding model was discontinued', 'mxchat'); ?></strong></p>
        <p><?php echo esc_html(mxchat_retired_embedding_sentence($info)); ?></p>
        <p><a href="<?php echo esc_url(admin_url('admin.php?page=mxchat-settings')); ?>"><?php esc_html_e('Open MxChat Settings', 'mxchat'); ?></a></p>
    </div>
    <?php
}

function mxchat_render_retired_embedding_inline_notice() {
    if (!current_user_can('manage_options')) {
        return;
    }
    $info = mxchat_retired_embedding_model();
    if (!$info) {
        return;
    }
    ?>
    <div class="mxch-notice mxch-notice-warning mxch-notice-block mxchat-embedding-retired-notice-inline" role="status">
        <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
        <div class="mxch-notice-body">
            <strong><?php esc_html_e('Your embedding model was discontinued', 'mxchat'); ?></strong>
            <p><?php echo esc_html(mxchat_retired_embedding_sentence($info)); ?></p>
        </div>
    </div>
    <?php
}

/**
 * One-time recommendation on EXISTING installs (stamp 'legacy') that the new
 * "Strip unapproved links" guard exists and is worth turning on (plan 58f8b4).
 * Fresh 3.2.20+ installs default it on and never see this. Shown only on
 * MxChat admin pages, gone for good once dismissed or once the site saves an
 * explicit value for the toggle either way.
 */
function mxchat_show_strip_links_notice() {
    if (!current_user_can('manage_options')) {
        return;
    }
    $page = isset($_GET['page']) ? sanitize_key($_GET['page']) : '';
    if (strpos($page, 'mxchat') !== 0) {
        return;
    }
    if (get_option('mxchat_strip_links_notice_dismissed', '') === '1') {
        return;
    }
    if (get_option('mxchat_installed_at_version', '') !== 'legacy') {
        return;
    }
    $opts = get_option('mxchat_options', array());
    if (is_array($opts) && isset($opts['strip_unapproved_links_toggle'])) {
        return; // The site already made its choice — stop recommending.
    }
    $dismiss_url = wp_nonce_url(
        admin_url('admin-post.php?action=mxchat_dismiss_strip_links_notice'),
        'mxchat_dismiss_strip_links_notice'
    );
    ?>
    <div class="notice notice-info">
        <p>
            <strong><?php esc_html_e('MxChat: new link protection available', 'mxchat'); ?></strong><br>
            <?php esc_html_e('The new "Strip Unapproved Links" setting removes links the AI invents from its answers even when Citation Links is off — links to real pages on your site and links your integrations return are always kept. It is off on existing sites so nothing changes without you; we recommend turning it on under MxChat → Settings → Chatbot Behavior.', 'mxchat'); ?>
            <a href="<?php echo esc_url($dismiss_url); ?>"><?php esc_html_e('Dismiss', 'mxchat'); ?></a>
        </p>
    </div>
    <?php
}
add_action('admin_notices', 'mxchat_show_strip_links_notice');

/** Dismiss handler for the strip-links recommendation notice (plan 58f8b4). */
function mxchat_dismiss_strip_links_notice() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('Insufficient permissions.', 'mxchat'), '', array('response' => 403));
    }
    check_admin_referer('mxchat_dismiss_strip_links_notice');
    update_option('mxchat_strip_links_notice_dismissed', '1', false);
    $referer = wp_get_referer();
    wp_safe_redirect($referer ? $referer : admin_url('admin.php?page=mxchat-max'));
    exit;
}
add_action('admin_post_mxchat_dismiss_strip_links_notice', 'mxchat_dismiss_strip_links_notice');

/**
 * Persistent admin notice when the provider rejected the configured model
 * (model_not_found / no access). Set by mxchat_friendly_chat_error() in the
 * integrator whenever a chat request fails on a model-access error — including
 * requests from anonymous visitors, which is the case that otherwise stays
 * invisible to the site owner for weeks (plan e46b8f).
 *
 * Deleted after render so it re-arms on the next failed chat: the notice keeps
 * reappearing until the model is fixed, then stops on its own.
 */
function mxchat_show_model_access_notice() {
    if (!current_user_can('manage_options')) {
        return;
    }
    $notice = get_option('mxchat_model_access_notice');
    if (!is_array($notice) || empty($notice['model'])) {
        return;
    }
    $settings_url = admin_url('admin.php?page=mxchat-max');
    ?>
    <div class="notice notice-error is-dismissible">
        <p>
            <strong><?php esc_html_e('MxChat: your AI model is being rejected by the provider', 'mxchat'); ?></strong><br>
            <?php
            printf(
                /* translators: 1: model id, 2: provider name */
                esc_html__('Chat requests using the model "%1$s" are failing because %2$s reports it as unavailable on your API key (it may have been retired). Visitors may be seeing errors instead of replies.', 'mxchat'),
                esc_html($notice['model']),
                esc_html(!empty($notice['provider']) ? $notice['provider'] : __('the AI provider', 'mxchat'))
            );
            ?>
            <a href="<?php echo esc_url($settings_url); ?>"><?php esc_html_e('Choose a different model in MxChat Settings', 'mxchat'); ?></a>
        </p>
    </div>
    <?php
    delete_option('mxchat_model_access_notice');
}

function mxchat_activate() {
    global $wpdb;
    $charset_collate = $wpdb->get_charset_collate();

    //error_log("MxChat: Running activation function");

    // Create chat transcripts table with improved function
    mxchat_create_chat_transcripts_table();

    // Per-session state table (b64b77). Activation can run before
    // plugins_loaded has included the class files, so require it directly.
    mxchat_create_sessions_table();

    // System Prompt Content Table - UPDATED: Use TEXT for url and source_url columns
    $system_prompt_table = $wpdb->prefix . 'mxchat_system_prompt_content';
    $sql_system_prompt = "CREATE TABLE $system_prompt_table (
        id MEDIUMINT(9) NOT NULL AUTO_INCREMENT,
        url TEXT NOT NULL,
        article_content LONGTEXT NOT NULL,
        embedding_vector LONGTEXT,
        source_url TEXT DEFAULT NULL,
        title VARCHAR(255) DEFAULT NULL,
        role_restriction VARCHAR(50) DEFAULT 'public',
        content_type VARCHAR(50) DEFAULT 'content',
        timestamp TIMESTAMP DEFAULT CURRENT_TIMESTAMP NOT NULL,
        PRIMARY KEY (id),
        KEY content_type (content_type)
    ) $charset_collate;";

    // Intents Table - NOW INCLUDES enabled_bots column from the start
    $intents_table = $wpdb->prefix . 'mxchat_intents';
    $sql_intents_table = "CREATE TABLE $intents_table (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        intent_label VARCHAR(255) NOT NULL,
        phrases TEXT NOT NULL,
        embedding_vector LONGTEXT NOT NULL,
        callback_function VARCHAR(255) NOT NULL,
        similarity_threshold FLOAT DEFAULT 0.85,
        enabled TINYINT(1) NOT NULL DEFAULT 1,
        enabled_bots LONGTEXT DEFAULT NULL,
        PRIMARY KEY (id)
    ) $charset_collate;";

    // Individual Intent Phrases Table - each phrase gets its own embedding vector
    $intent_phrases_table = $wpdb->prefix . 'mxchat_intent_phrases';
    $sql_intent_phrases_table = "CREATE TABLE $intent_phrases_table (
        id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
        intent_id BIGINT(20) UNSIGNED NOT NULL,
        phrase TEXT NOT NULL,
        embedding_vector LONGTEXT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP NOT NULL,
        PRIMARY KEY (id),
        KEY intent_id (intent_id)
    ) $charset_collate;";

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    // Create other tables
    dbDelta($sql_system_prompt);
    dbDelta($sql_intents_table);
    dbDelta($sql_intent_phrases_table);

    // Create URL click tracking table
    mxchat_create_url_clicks_table();
    
    // Create Pinecone roles table
    mxchat_create_pinecone_roles_table();
    
    // NEW 2.5.2: Create queue processing tables
    mxchat_create_queue_tables();

    // Create transcript translations table
    mxchat_create_translations_table();

    // Create per-session satisfaction ratings table (v3.2.6)
    mxchat_create_session_ratings_table();

    // Create Vector Store file-mapping table (v3.2.20, plan 15b5c6)
    mxchat_create_vectorstore_files_table();

    // Ensure additional columns in system prompt table
    $existing_system_columns = $wpdb->get_results("SHOW COLUMNS FROM $system_prompt_table");
    if (!empty($existing_system_columns)) {
        $existing_system_column_names = array_column($existing_system_columns, 'Field');
        
        if (!in_array('embedding_vector', $existing_system_column_names)) {
            $wpdb->query("ALTER TABLE $system_prompt_table ADD COLUMN embedding_vector LONGTEXT");
        }
        if (!in_array('source_url', $existing_system_column_names)) {
            $wpdb->query("ALTER TABLE $system_prompt_table ADD COLUMN source_url TEXT DEFAULT NULL");
        }
        if (!in_array('role_restriction', $existing_system_column_names)) {
            $wpdb->query("ALTER TABLE $system_prompt_table ADD COLUMN role_restriction VARCHAR(50) DEFAULT 'public' AFTER source_url");
        }
        // Page title captured at import time (3.2.23, plan d9ee66) - read by
        // add-ons that name a source, e.g. AI Search's source cards.
        if (!in_array('title', $existing_system_column_names)) {
            $wpdb->query("ALTER TABLE $system_prompt_table ADD COLUMN title VARCHAR(255) DEFAULT NULL AFTER source_url");
        }
    }

    // Set default thresholds for existing intents
    $wpdb->query("UPDATE {$intents_table} SET similarity_threshold = 0.85 WHERE similarity_threshold IS NULL");
    
    // Ensure enabled column exists in intents table
    $existing_intent_columns = $wpdb->get_results("SHOW COLUMNS FROM $intents_table");
    if (!empty($existing_intent_columns)) {
        $existing_intent_column_names = array_column($existing_intent_columns, 'Field');
        
        if (!in_array('enabled', $existing_intent_column_names)) {
            $wpdb->query("ALTER TABLE $intents_table ADD COLUMN enabled TINYINT(1) NOT NULL DEFAULT 1");
        }
        
        //   Ensure enabled_bots column exists for existing installations
        if (!in_array('enabled_bots', $existing_intent_column_names)) {
            $wpdb->query("ALTER TABLE $intents_table ADD COLUMN enabled_bots LONGTEXT DEFAULT NULL AFTER enabled");
            
            // Set existing actions to work with default bot
            $default_bots = json_encode(['default']);
            $wpdb->query($wpdb->prepare(
                "UPDATE {$intents_table} SET enabled_bots = %s WHERE enabled_bots IS NULL",
                $default_bots
            ));
        }
    }

    // Run migration for existing installations
    mxchat_migrate_pinecone_roles_add_bot_id();

    // 3.2.4: Backfill active embedding model option (replaces 3.2.3 column-based tracking)
    mxchat_backfill_active_embedding_model();

    // Setup cron jobs
    mxchat_setup_cron_jobs();

    // Read-only Transcripts capability for administrators (plan 93999a). Runs on
    // activation and, because the upgrade block calls this function, on every
    // update.
    mxchat_grant_transcripts_capability();

    // Update version (stable base version — never the dev time()-suffixed one,
    // or the check_for_update comparison would churn every request)
    update_option('mxchat_plugin_version', MXCHAT_BASE_VERSION);

    //error_log("MxChat: Activation function completed");
}

/**
 * Give the administrator role the mxchat_view_transcripts capability (plan
 * 93999a). Only administrator is touched: a site owner grants it to any other
 * role (for example a support role) themselves. Administrators can open
 * Transcripts through manage_options anyway; holding the capability as well
 * means a role editor shows it on the role it belongs to.
 */
function mxchat_grant_transcripts_capability() {
    $role = get_role('administrator');
    // Absent only: a capability a role editor set to "denied" stays denied.
    if ($role && !array_key_exists('mxchat_view_transcripts', (array) $role->capabilities)) {
        $role->add_cap('mxchat_view_transcripts');
    }
}

/**
 * Setup cron jobs on plugin activation
 */
function mxchat_setup_cron_jobs() {
    // Clear any existing cron jobs first
    wp_clear_scheduled_hook('mxchat_reset_rate_limits');
    
    // Check if WordPress cron is disabled
    if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) {
        // Set flag to use fallback system
        update_option('mxchat_use_fallback_rate_limits', true);
        update_option('mxchat_next_rate_limit_check', time() + 3600);
        // Deliberately NO early return (plan-bc08a6): transcript cleanup below
        // must still be scheduled. DISABLE_WP_CRON only changes HOW cron events
        // execute (a server-side runner hitting wp-cron.php instead of loopback
        // spawns) — scheduling still just writes the cron option. The old early
        // return here meant a deactivate/reactivate cycle on a DISABLE_WP_CRON
        // site permanently lost the transcript cleanup event while the retention
        // setting still claimed to be active.
    } else {
        // Schedule the rate limit reset cron job
        $result = wp_schedule_event(time() + 300, 'hourly', 'mxchat_reset_rate_limits');

        if ($result === false) {
            // Fallback if scheduling fails
            update_option('mxchat_use_fallback_rate_limits', true);
            update_option('mxchat_next_rate_limit_check', time() + 3600);
        } else {
            // Clear fallback flags if cron scheduling succeeded
            delete_option('mxchat_use_fallback_rate_limits');
        }
    }

    // Schedule transcript cleanup if configured (bucket dropdown OR custom retention-days > 0)
    $transcript_options = get_option('mxchat_transcripts_options', array());
    $cleanup_interval = isset($transcript_options['mxchat_auto_delete_transcripts']) ? $transcript_options['mxchat_auto_delete_transcripts'] : 'never';
    $custom_retention = isset($transcript_options['mxchat_retention_days']) ? (int) $transcript_options['mxchat_retention_days'] : 0;

    if ($cleanup_interval !== 'never' || $custom_retention > 0) {
        // Check if not already scheduled
        if (!wp_next_scheduled('mxchat_cleanup_old_transcripts')) {
            // Schedule to run daily at 3 AM
            $next_run = strtotime('tomorrow 3:00 AM');
            wp_schedule_event($next_run, 'daily', 'mxchat_cleanup_old_transcripts');
        }
    }

    // Documents uploaded in the chat: the daily clean-up of old files (7c337b).
    // Not at once: the first run comes an hour after the activation or update.
    if (!wp_next_scheduled('mxchat_cleanup_chat_uploads')) {
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'mxchat_cleanup_chat_uploads');
    }
}

/**
 * Clean up on plugin deactivation
 */
function mxchat_deactivate() {
    // Clear scheduled cron jobs
    wp_clear_scheduled_hook('mxchat_reset_rate_limits');
    wp_clear_scheduled_hook('mxchat_cleanup_old_transcripts');
    wp_clear_scheduled_hook('mxchat_cleanup_chat_uploads');
    wp_clear_scheduled_hook('mxchat_send_delayed_transcript');
    wp_clear_scheduled_hook('mxchat_model_liveness_check');
    wp_clear_scheduled_hook('mxchat_license_check');
    wp_clear_scheduled_hook('mxchat_convert_transcripts_charset');

    // Clear fallback options
    delete_option('mxchat_use_fallback_rate_limits');
    delete_option('mxchat_next_rate_limit_check');
    delete_option('mxchat_fallback_check_interval');
    
    // NOTE: We do NOT delete queue tables on deactivation
    // This preserves data if user accidentally deactivates the plugin
}

/**
 * Check if fallback rate limit cleanup is needed
 */
function mxchat_check_fallback_rate_limits() {
    $use_fallback = get_option('mxchat_use_fallback_rate_limits', false);
    
    if (!$use_fallback) {
        return;
    }
    
    $next_check = get_option('mxchat_next_rate_limit_check', 0);

    if (time() >= $next_check) {
        // Reuse the bootstrap's integrator — mxchat_init() creates the global on
        // plugins_loaded (before this init-priority-5 callback), so it's always set
        // here. Constructing a second MxChat_Integrator just to call one method
        // re-registers every hook the plugin has (ajax pairs, wp_footer loader,
        // rest_api_init, admin_init guard) on a duplicate instance for the rest of
        // the request. Defensive construction only if the global is somehow unset.
        // NOTE: MxChat_Integrator::check_fallback_rate_limits() is a second
        // implementation of this same check — if either changes, change both.
        global $mxchat_integrator;
        $integrator = ($mxchat_integrator instanceof MxChat_Integrator)
            ? $mxchat_integrator
            : (class_exists('MxChat_Integrator') ? new MxChat_Integrator() : null);
        if ($integrator && method_exists($integrator, 'mxchat_reset_rate_limits')) {
            $integrator->mxchat_reset_rate_limits();
            update_option('mxchat_next_rate_limit_check', time() + 3600);
        }
    }
}

/**
 * Robust update checking with role restriction migration, model deprecation, and queue tables
 * CRITICAL: This runs on EVERY page load to ensure tables exist
 */
function mxchat_check_for_update() {
    global $wpdb;
    
    try {
        $current_version = get_option('mxchat_plugin_version', '0.0.0');
        $plugin_version = MXCHAT_BASE_VERSION;

        // Always ensure critical tables exist (even if version matches)
        // This handles manual table deletion or fresh installs
        $chat_table = $wpdb->prefix . 'mxchat_chat_transcripts';
        $queue_table = $wpdb->prefix . 'mxchat_processing_queue';
        
        $sessions_table = $wpdb->prefix . 'mxchat_sessions';

        $chat_exists = $wpdb->get_var("SHOW TABLES LIKE '$chat_table'") === $chat_table;
        $queue_exists = $wpdb->get_var("SHOW TABLES LIKE '$queue_table'") === $queue_table;
        $sessions_exists = get_option('mxchat_session_store_ready') === '1'
            || $wpdb->get_var("SHOW TABLES LIKE '$sessions_table'") === $sessions_table;

        if (!$chat_exists || !$queue_exists || !$sessions_exists) {
            //error_log("MxChat: Critical tables missing, running activation");
            mxchat_activate_for_missing_tables();
        }

        // Version-specific migrations
        if ($current_version !== $plugin_version) {
            //error_log("MxChat: Version change detected: $current_version -> $plugin_version");

            // Run live agent update BEFORE updating the stored version
            mxchat_handle_live_agent_update();

            // Run theme migration notice for 3.0.1 (AI theme CSS structure changes)
            mxchat_handle_theme_migration_notice();
            
            // Run role restriction migration for 2.4.1
            if (version_compare($current_version, '2.4.1', '<')) {
                mxchat_add_role_restriction_column();
            }
            
            // Run enabled_bots column migration for 2.4.4
            if (version_compare($current_version, '2.4.4', '<')) {
                mxchat_add_enabled_bots_column();
            }
            
            // Run model migration for 2.5.1 (Claude deprecation)
            if (version_compare($current_version, '2.5.1', '<')) {
                mxchat_migrate_deprecated_models();
            }
            
            // 2.5.2: Ensure queue tables exist and fix URL column sizes for all users upgrading to 2.5.2
            if (version_compare($current_version, '2.5.2', '<')) {
                mxchat_create_queue_tables();
                mxchat_fix_url_column_size(); // NEW: Fix URL column size for long URLs
                //error_log("MxChat: Queue tables created and URL columns updated for upgrade to 2.5.2");
            }

            // 2.6.0: Ensure rag_context column exists for retrieved documents feature
            if (version_compare($current_version, '2.6.0', '<')) {
                $chat_table = $wpdb->prefix . 'mxchat_chat_transcripts';
                mxchat_ensure_all_columns($chat_table);
                //error_log("MxChat: rag_context column migration for 2.6.0");
            }

            // 3.0.5: Migrate deprecated Gemini embedding model
            if (version_compare($current_version, '3.0.5', '<')) {
                mxchat_migrate_gemini_embedding_model();
            }

            // 3.0.6: Migrate deprecated OpenAI and Claude models
            if (version_compare($current_version, '3.0.6', '<')) {
                mxchat_migrate_deprecated_models();
            }

            // 3.1.2: Convert chat transcripts table to utf8mb4 for emoji support
            if (version_compare($current_version, '3.1.2', '<')) {
                mxchat_migrate_transcripts_charset();
            }

            // 3.1.7: Clean up stale shared session email/name entries
            if (version_compare($current_version, '3.1.7', '<')) {
                delete_option('mxchat_email_null');
                delete_option('mxchat_name_null');
            }

            // 3.2.4: Backfill active embedding model option for the warning UI
            // (replaces the per-row column tracking from 3.2.3, which was reverted)
            if (version_compare($current_version, '3.2.4', '<')) {
                mxchat_backfill_active_embedding_model();
            }

            // 3.2.15: Migrate retired DeepSeek ids (deepseek-chat / deepseek-reasoner
            // were shut off at the vendor on 2026-07-24). The function is idempotent —
            // it only rewrites models on its deprecation lists.
            if (version_compare($current_version, '3.2.15', '<')) {
                mxchat_migrate_deprecated_models();
            }

            // 3.2.16: Migrate OpenAI ids retiring 2026-08-10 (gpt-5.1-chat-latest /
            // gpt-5.3-chat-latest → gpt-5.6-sol per OpenAI's deprecations page).
            // Idempotent — only rewrites models on the deprecation lists (e46b8f).
            if (version_compare($current_version, '3.2.16', '<')) {
                mxchat_migrate_deprecated_models();
            }

            // 3.2.17: Credential options must not autoload (af2400) — the two
            // Pinecone-secret-holding rows were in alloptions, i.e. read into
            // memory on every request including anonymous page views. Idempotent.
            // Also carry the import modal's remembered ACF→PDF checkbox state
            // into the new install-level option (11720c).
            if (version_compare($current_version, '3.2.17', '<')) {
                mxchat_fix_credential_option_autoload();
                mxchat_migrate_acf_pdf_extraction_option();
            }

            // 3.2.19: Claude Opus 4.1 retired Aug 5, 2026 — auto-move stranded
            // sites (and the older tiers on the migration's lists) per the
            // changelog's promise. Idempotent — only rewrites models on the
            // deprecation lists. Without a gate at this release's version,
            // nothing calls the migration for 3.2.18 upgraders (plan a5a598;
            // the gate value must equal the version this block ships in).
            if (version_compare($current_version, '3.2.19', '<')) {
                mxchat_migrate_deprecated_models();
            }

            // 3.2.20: Seed the caee10 usage-hint defaults onto tool entries a
            // pre-3.2.20 autosave stamped with '' (plan 64c1ad). The gate value
            // equals the version this block ships in (a5a598 rule); the
            // function carries its own one-time marker on top.
            // Also re-run the deprecated-models migration: 202df5 widened it to
            // rescue a content_model stranded on ANY retired id (previously
            // only the two gpt-5.x-chat-latest aliases). Idempotent — only
            // rewrites models on the catalog's retired_model_map().
            if (version_compare($current_version, '3.2.20', '<')) {
                mxchat_backfill_tool_hint_defaults();
                mxchat_migrate_deprecated_models();
            }

            // 3.2.26: direct task M4 — discontinued models move to their
            // replacements (chat, content, Content image model and every add-on
            // that stores a model, via the mxchat_migrate_saved_models action),
            // with one notice naming each old and new model. The gate equals
            // the version this block ships in (a5a598). Sites that do not
            // upgrade are covered by mxchat_maybe_migrate_retired_models().
            if (version_compare($current_version, '3.2.26', '<')) {
                mxchat_migrate_deprecated_models();
            }

            // Run full activation to ensure everything is up to date
            mxchat_activate();
            
            // Run migration functions
            mxchat_migrate_live_agent_status();

            // (The 2.1.8 orphaned-history reconciliation sweep is gone —
            // 3.2.19's mxchat_history_backlog_* drain supersedes it, and it
            // self-arms without a version gate: plan 839c4c.)

            // Update version LAST
            update_option('mxchat_plugin_version', $plugin_version);
            
            //error_log("MxChat: Updated from version $current_version to $plugin_version");
        }
        
    } catch (Exception $e) {
        //error_log('MxChat update error: ' . $e->getMessage());
        // Don't update version if there was an error
    }
}

/**
 * Credential options must never enter the autoloaded alloptions set.
 * mxchat_prompts_options and mxchat_pinecone_addon_options can hold the
 * Pinecone API secret; mxchat_options already stores its keys with autoload
 * off and these two must match it. The filter covers every future
 * add_option()/update_option() that creates the row — Settings API saves
 * through options.php and WP-CLI included — on WP 6.6+; older cores are
 * covered by the explicit autoload arguments at the plugin's own write
 * sites plus the one-time migration below.
 */
add_filter('wp_default_autoload_value', 'mxchat_credential_option_autoload_value', 10, 2);
function mxchat_credential_option_autoload_value($autoload, $option) {
    if (in_array($option, array('mxchat_prompts_options', 'mxchat_pinecone_addon_options'), true)) {
        return false;
    }
    return $autoload;
}

/**
 * One-time upgrade migration: flip the autoload flag on credential option
 * rows that existing installs are already carrying autoloaded. Includes
 * mxchat_adv_api_token (Advanced Content bearer token) — harmless no-op
 * when that add-on is not installed, since missing rows simply don't match.
 */
function mxchat_fix_credential_option_autoload() {
    $keys = array('mxchat_prompts_options', 'mxchat_pinecone_addon_options', 'mxchat_adv_api_token');
    if (function_exists('wp_set_option_autoload_values')) {
        wp_set_option_autoload_values(array_fill_keys($keys, false));
        return;
    }
    // Pre-WP-6.4 fallback: direct flip + cache invalidation.
    global $wpdb;
    $placeholders = implode(',', array_fill(0, count($keys), '%s'));
    $wpdb->query($wpdb->prepare("UPDATE {$wpdb->options} SET autoload = 'no' WHERE option_name IN ($placeholders)", $keys));
    wp_cache_delete('alloptions', 'options');
    foreach ($keys as $key) {
        wp_cache_delete($key, 'options');
    }
}

/**
 * One-time carry of the import modal's remembered ACF→PDF checkbox state
 * (mxchat_options['acf_pdf_extract_default'], written per-import until 3.2.16)
 * into the new install-level option mxchat_acf_pdf_extraction (plan 11720c).
 * Fresh installs and installs that never touched the checkbox default OFF,
 * matching the setting's own "recommended only if…" guidance.
 */
function mxchat_migrate_acf_pdf_extraction_option() {
    if (get_option('mxchat_acf_pdf_extraction', null) !== null) {
        return; // already set — never overwrite an owner's choice
    }
    $mxchat_options = get_option('mxchat_options', array());
    if (is_array($mxchat_options) && array_key_exists('acf_pdf_extract_default', $mxchat_options)) {
        update_option('mxchat_acf_pdf_extraction', !empty($mxchat_options['acf_pdf_extract_default']) ? '1' : '0', false);
        unset($mxchat_options['acf_pdf_extract_default']);
        update_option('mxchat_options', $mxchat_options);
    }
}

/**
 * One-time migration of mxchat_acf_excluded_fields from field NAMES to field
 * KEYS (plan 30e81f). Names are not unique across ACF groups, so two fields
 * named the same in different groups shared one toggle, one saved state, and
 * one exclusion — and the save-on-exit beacon could revert a save through the
 * twin. Keys are unique; everything now runs on them.
 *
 * MIGRATION DIRECTION IS DELIBERATE: one stored name can match several keys —
 * exclude EVERY one of them. The UI describes these as "sensitive or
 * irrelevant fields"; an under-migration would silently start feeding a
 * previously-excluded sensitive field into embeddings sent to a third-party
 * provider. Over-excluding is visible in the UI and costs some retrieval
 * quality; under-excluding is a silent privacy regression.
 *
 * Self-arming on acf/init (NOT the version-gated upgrade block): resolving
 * names needs ACF fully booted with local JSON/PHP groups registered, and if
 * ACF is deactivated at upgrade time the migration simply waits for the next
 * load with ACF active. Until it runs, stored names keep working — every
 * exclusion read site honors legacy name entries alongside keys. A name that
 * matches no current key is KEPT (its group may be temporarily inactive), and
 * the per-field include path lazily converts it if it ever resolves again.
 */
function mxchat_migrate_acf_exclusions_to_keys() {
    if (get_option('mxchat_acf_exclusions_migrated', '') === '1') {
        return;
    }
    $stored = get_option('mxchat_acf_excluded_fields', array());
    if (!is_array($stored) || empty($stored)) {
        update_option('mxchat_acf_exclusions_migrated', '1', false);
        return;
    }
    if (!function_exists('acf_get_field_groups') || !function_exists('acf_get_fields')) {
        return; // acf/init fired without the API? Bail; retry next load.
    }

    // Map every current top-level field: name => [keys], and the set of keys.
    $name_to_keys = array();
    $current_keys = array();
    foreach (acf_get_field_groups() as $group) {
        $group_fields = acf_get_fields($group['key']);
        if (empty($group_fields)) {
            continue;
        }
        foreach ($group_fields as $field) {
            if (empty($field['key']) || !isset($field['name'])) {
                continue;
            }
            $current_keys[$field['key']] = true;
            $name_to_keys[$field['name']][] = $field['key'];
        }
    }

    $migrated = array();
    $converted = 0;
    foreach ($stored as $entry) {
        if (!is_string($entry) || $entry === '') {
            continue;
        }
        if (isset($current_keys[$entry])) {
            $migrated[] = $entry; // already a live key
        } elseif (isset($name_to_keys[$entry])) {
            foreach ($name_to_keys[$entry] as $key) {
                $migrated[] = $key; // every key wearing this name — fail toward more exclusion
            }
            $converted++;
        } else {
            $migrated[] = $entry; // unresolved — keep; still honored by name everywhere
        }
    }
    $migrated = array_values(array_unique($migrated));

    update_option('mxchat_acf_excluded_fields', $migrated);
    update_option('mxchat_acf_exclusions_migrated', '1', false);
    if ($converted > 0) {
        update_option('mxchat_acf_exclusions_migrated_notice', '1', false);
    }
}
add_action('acf/init', 'mxchat_migrate_acf_exclusions_to_keys', 20);

/**
 * One-time notice after the ACF exclusion migration actually converted
 * name entries — the settings are worth a review, especially where one name
 * fanned out to several fields (every match is now excluded, on purpose).
 */
function mxchat_show_acf_exclusions_migrated_notice() {
    if (!current_user_can('manage_options')) {
        return;
    }
    if (get_option('mxchat_acf_exclusions_migrated_notice', '') !== '1') {
        return;
    }
    ?>
    <div class="notice notice-info is-dismissible">
        <p>
            <strong><?php esc_html_e('MxChat: ACF field exclusions updated', 'mxchat'); ?></strong><br>
            <?php esc_html_e('Your ACF field exclusion settings were migrated to identify fields precisely, so same-named fields in different groups no longer share one toggle. Where a saved exclusion matched several fields, all of them are now excluded — please review the toggles under MxChat → Knowledge → ACF Field Settings.', 'mxchat'); ?>
        </p>
    </div>
    <?php
    delete_option('mxchat_acf_exclusions_migrated_notice');
}
add_action('admin_notices', 'mxchat_show_acf_exclusions_migrated_notice');

/**
 * Ensure tables exist on every admin load for fresh installations
 * This is a safety net for cases where activation hook doesn't fire
 */
function mxchat_ensure_tables_exist() {
    global $wpdb;
    
    // Only run for admin users to avoid performance impact
    if (!current_user_can('manage_options')) {
        return;
    }
    
    // Check if we've already verified tables in this session
    static $tables_checked = false;
    if ($tables_checked) {
        return;
    }
    $tables_checked = true;
    
    $table_name = $wpdb->prefix . 'mxchat_chat_transcripts';
    $queue_table = $wpdb->prefix . 'mxchat_processing_queue';
    
    $sessions_table = $wpdb->prefix . 'mxchat_sessions';

    $chat_exists = $wpdb->get_var("SHOW TABLES LIKE '$table_name'") === $table_name;
    $queue_exists = $wpdb->get_var("SHOW TABLES LIKE '$queue_table'") === $queue_table;
    $sessions_exists = get_option('mxchat_session_store_ready') !== false
        || $wpdb->get_var("SHOW TABLES LIKE '$sessions_table'") === $sessions_table;

    if (!$chat_exists || !$queue_exists || !$sessions_exists) {
        //error_log("MxChat: Tables missing on admin load, running activation");
        mxchat_activate_for_missing_tables();
    }
}

/**
 * Run activation because a critical table is missing, at most once an hour (plan fafa9e). A table
 * the database refuses stays missing, and this check runs on every request, so an unthrottled
 * activation meant the whole of it on every page view.
 */
function mxchat_activate_for_missing_tables() {
    if (get_transient('mxchat_activate_retry')) {
        return;
    }
    set_transient('mxchat_activate_retry', 1, HOUR_IN_SECONDS);
    mxchat_activate();
}

/**
 * One-shot cleanup of legacy mxchat_history_<sid> option rows (plan 839c4c).
 *
 * 3.2.19 deduplicated per-session chat history into the transcripts table
 * (which already held a superset of every option copy measured), so nothing
 * writes these options any more — but an upgraded install still carries one
 * per session, at up to 64 KB a row (462 rows measured on one production
 * install). This drain replaces the old mxchat_cleanup_orphaned_chat_history()
 * reconciliation sweep, which existed only because there were two copies to
 * reconcile.
 *
 * b64b77 pattern throughout: an option_id bookmark that only moves forward
 * (a crash mid-batch re-processes at most one batch), delete_option() per row
 * so the object + notoptions caches stay coherent, batches drained off
 * non-AJAX admin_init plus the session-store maintenance cron. Once the
 * backlog is gone the state marks done and every later call is one cached
 * option read.
 */
function mxchat_history_backlog_state() {
    // The state option name MUST NOT start with 'mxchat_history_' — the drain
    // deletes everything matching that prefix, and a state option inside the
    // pattern gets eaten by its own drain (caught by the 839c4c rig: batches
    // ran 2,2,2,1 instead of 2,2,1 because the bookmark row was being deleted
    // and re-created every pass).
    $state = get_option('mxchat_legacy_history_cleanup', array());
    if (!is_array($state)) {
        $state = array();
    }

    return wp_parse_args($state, array(
        'done'           => false,
        'last_option_id' => 0,
        'deleted'        => 0,
    ));
}

/**
 * Delete one batch of legacy history options.
 *
 * @param int $batch Rows per pass — capped small; these can be 64 KB rows.
 * @return int Option rows deleted in this pass.
 */
function mxchat_history_backlog_batch($batch = 200) {
    global $wpdb;

    $state = mxchat_history_backlog_state();
    if (!empty($state['done'])) {
        return 0;
    }

    $batch = max(1, (int) $batch);

    $rows = $wpdb->get_results(
        $wpdb->prepare(
            "SELECT option_id, option_name FROM {$wpdb->options}
             WHERE option_id > %d AND option_name LIKE %s
             ORDER BY option_id ASC LIMIT %d",
            (int) $state['last_option_id'],
            $wpdb->esc_like('mxchat_history_') . '%',
            $batch
        ),
        ARRAY_A
    );

    if (empty($rows)) {
        $state['done'] = true;
        update_option('mxchat_legacy_history_cleanup', $state, 'no');
        return 0;
    }

    foreach ($rows as $row) {
        $state['last_option_id'] = max((int) $state['last_option_id'], (int) $row['option_id']);
        delete_option($row['option_name']);
        $state['deleted'] = (int) $state['deleted'] + 1;
    }

    if (count($rows) < $batch) {
        $state['done'] = true;
    }

    update_option('mxchat_legacy_history_cleanup', $state, 'no');

    return count($rows);
}

/** One batch per admin page load until drained. */
function mxchat_history_backlog_drain() {
    mxchat_history_backlog_batch();
}

/** Cron leg: drain faster, same cap per batch. */
function mxchat_history_backlog_drain_cron() {
    for ($i = 0; $i < 10; $i++) {
        if (mxchat_history_backlog_batch() === 0) {
            break;
        }
    }
}

// wp_doing_ajax() guard is load-bearing, not defensive (b64b77's shipped-and-
// caught defect): admin-ajax.php fires admin_init too, and the chat widget's
// message endpoint is an admin-ajax action — without the guard an anonymous
// visitor would pay for a delete batch inside their own chat request.
if (!wp_doing_ajax()) {
    add_action('admin_init', 'mxchat_history_backlog_drain', 21);
}
// Belt for installs whose admin is rarely visited: ride the session store's
// existing daily maintenance event rather than scheduling another.
add_action('mxchat_session_store_maintenance', 'mxchat_history_backlog_drain_cron');

function mxchat_migrate_live_agent_status() {
    $options = get_option('mxchat_options', []);

    // Check if live_agent_status exists
    if (isset($options['live_agent_status'])) {
        $current_status = $options['live_agent_status'];
        $needs_update = false;

        // Convert to new format if needed
        if ($current_status === 'online') {
            $options['live_agent_status'] = 'on';
            $needs_update = true;
        } else if ($current_status === 'offline') {
            $options['live_agent_status'] = 'off';
            $needs_update = true;
        } else if (!in_array($current_status, ['on', 'off'])) {
            // Default to off for any unexpected values
            $options['live_agent_status'] = 'off';
            $needs_update = true;
        }

        // Only update if needed
        if ($needs_update) {
            update_option('mxchat_options', $options);
        }
    } else {
        // If status doesn't exist, set default to off
        $options['live_agent_status'] = 'off';
        update_option('mxchat_options', $options);
    }
}

function mxchat_handle_live_agent_update() {
    // Get the CURRENT stored version (before it gets updated)
    $current_version = get_option('mxchat_plugin_version', '0.0.0');
    $new_version = '2.2.2';

    // Only run this once for the update to 2.2.2
    $update_handled = get_option('mxchat_live_agent_update_2_2_2_handled', false);

    // Check if we're upgrading TO 2.2.2 and haven't handled this yet
    if (version_compare($current_version, $new_version, '<') && !$update_handled) {
        $options = get_option('mxchat_options', array());

        // Check if live agent was previously enabled
        if (isset($options['live_agent_status']) && $options['live_agent_status'] === 'on') {
            // Disable live agent
            $options['live_agent_status'] = 'off';
            update_option('mxchat_options', $options);

            // Set flag to show the notification banner
            update_option('mxchat_show_live_agent_disabled_notice', true);
        }

        // Mark this update as handled
        update_option('mxchat_live_agent_update_2_2_2_handled', true);
    }
}

/**
 * Handle theme migration notice for version 3.0.1
 * Shows a dismissible notice to Pro users about migrating AI-generated themes
 */
function mxchat_handle_theme_migration_notice() {
    // Get the CURRENT stored version (before it gets updated)
    $current_version = get_option('mxchat_plugin_version', '0.0.0');
    $target_version = '3.0.1';

    // Only run this once for the update to 3.0.1
    $update_handled = get_option('mxchat_theme_migration_update_3_0_1_handled', false);

    // Check if we're upgrading TO 3.0.1 and haven't handled this yet
    if (version_compare($current_version, $target_version, '<') && !$update_handled) {
        // Check if Pro is activated - only show to Pro users
        $license_status = get_option('mxchat_license_status', 'inactive');
        $is_pro = ($license_status === 'active');

        if ($is_pro) {
            // Set flag to show the theme migration notification banner
            update_option('mxchat_show_theme_migration_notice', true);
        }

        // Mark this update as handled (whether Pro or not)
        update_option('mxchat_theme_migration_update_3_0_1_handled', true);
    }
}

// Initialize plugin safely
function mxchat_init() {
    // Include all class files first
    mxchat_include_classes();
    
    // Run update check (this also ensures tables exist)
    mxchat_check_for_update();
    
    // CRITICAL: Ensure tables exist on admin pages (safety net)
    add_action('admin_init', 'mxchat_ensure_tables_exist', 1);
    
    // Add fallback rate limit check
    add_action('init', 'mxchat_check_fallback_rate_limits', 5);
    
    // Add migration notice hook
    add_action('admin_notices', 'mxchat_show_migration_notice');
    add_action('admin_notices', 'mxchat_show_retired_embedding_notice');
    add_action('admin_notices', 'mxchat_show_model_access_notice');
    
    // Initialize classes with error handling
    try {
        // Initialize admin classes
        if (is_admin()) {
            if (class_exists('MxChat_Knowledge_Manager')) {
                $mxchat_knowledge_manager = MxChat_Knowledge_Manager::get_instance();
                
                if (class_exists('MxChat_Admin')) {
                    $mxchat_admin = new MxChat_Admin($mxchat_knowledge_manager);
                }
            }
            
            // Initialize meta box class
            if (class_exists('MxChat_Meta_Box')) {
                new MxChat_Meta_Box();
            }

        }

        // Initialize content generator globally — it registers wp_head hook
        // for frontend CSS injection, plus wp_ajax_ hooks for admin.
        if (class_exists('MxChat_Content_Generator')) {
            new MxChat_Content_Generator();
        }

        // Initialize cache purge globally — settings writes can happen on any
        // request type (admin screens, admin-ajax autosave, wp-cli), and the
        // deferred-purge cron event fires on front-end requests.
        if (class_exists('MxChat_Cache_Purge')) {
            MxChat_Cache_Purge::init();
        }

        // Initialize REST API globally — endpoints must be registered on
        // every request (admin and frontend) so they're reachable via /wp-json/.
        // Endpoints are auth-gated and locked until the site owner generates
        // a token in MxChat → API Access.
        if (class_exists('MxChat_Rest_Api')) {
            new MxChat_Rest_Api();
        }
        // The mobile app's routes (mxchat/v1/app/*), on the same token.
        if (class_exists('MxChat_App_Api')) {
            new MxChat_App_Api();
        }
        // API Access → Mobile app: pairing codes and the paired phones list.
        if (class_exists('MxChat_App_Auth')) {
            MxChat_App_Auth::init_admin();
        }

        // Initialize public classes
        if (class_exists('MxChat_Public')) {
            $mxchat_public = new MxChat_Public();
        }
        
        if (class_exists('MxChat_Integrator')) {
            global $mxchat_integrator;
            $mxchat_integrator = new MxChat_Integrator();
        }
        
    } catch (Exception $e) {
        //error_log('MxChat initialization error: ' . $e->getMessage());
        
        // Show admin notice if there's an error
        if (is_admin()) {
            add_action('admin_notices', function() use ($e) {
                echo '<div class="notice notice-error"><p>';
                echo '<strong>MxChat Error:</strong> Plugin initialization failed. ';
                echo 'Please check error logs or contact support. Error: ' . esc_html($e->getMessage());
                echo '</p></div>';
            });
        }
    }
}

// Run initialization on plugins_loaded
add_action('plugins_loaded', 'mxchat_init');

// Run migration check on admin init (for auto-updates without reactivation)
add_action('admin_init', 'mxchat_check_and_run_migrations');

/**
 * Check and run migrations on admin init
 * This ensures migrations run even when plugin is auto-updated
 */
function mxchat_check_and_run_migrations() {
    // Only run in admin and not on every request
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    mxchat_migrate_pinecone_roles_add_bot_id();
    mxchat_migrate_add_content_type_column();
    mxchat_migrate_add_translations_table();
    mxchat_migrate_add_session_ratings_table();
    mxchat_migrate_cleanup_orphan_ratings();
    mxchat_migrate_neutralise_rating_feedback();
    mxchat_migrate_add_transcript_usage_columns();
    mxchat_migrate_add_transcript_retrieval_usage_columns();
    mxchat_migrate_transcripts_charset();
}

/**
 * Migration: retrieval / search token columns on the transcripts table
 * (v3.2.27, plan 65366b). Same shape as the 3.2.26 usage-columns migration:
 * the chat writes these only once the flag is set, so a database user that
 * cannot ALTER keeps saving every message as before; a failed attempt waits a
 * day before trying again.
 */
function mxchat_migrate_add_transcript_retrieval_usage_columns() {
    global $wpdb;
    $migration_key = 'mxchat_transcripts_retrieval_usage_columns';
    if (get_option($migration_key) || get_transient('mxchat_transcripts_retrieval_usage_columns_retry')) {
        return;
    }

    $table = $wpdb->prefix . 'mxchat_chat_transcripts';
    if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table)) !== $table) {
        return;
    }

    mxchat_create_chat_transcripts_table();

    $columns = $wpdb->get_col("SHOW COLUMNS FROM `{$table}`", 0);
    $missing = array_diff(array('retrieval_tokens_in', 'retrieval_tokens_out'), (array) $columns);
    if (empty($missing)) {
        update_option($migration_key, '3.2.27');
        return;
    }
    set_transient('mxchat_transcripts_retrieval_usage_columns_retry', 1, DAY_IN_SECONDS);
}

/**
 * Migration: model + token usage columns on the transcripts table (v3.2.26,
 * plan 705b6c).
 *
 * Runs the table's own dbDelta statement (which now carries model, tokens_in,
 * tokens_cached and tokens_out) plus mxchat_ensure_all_columns(), then marks
 * itself done only when all four columns are really there. The chat writes
 * usage only once this flag is set, so a site whose database user cannot ALTER
 * keeps saving every message exactly as before. A failed attempt waits a day
 * before trying again instead of running on every admin request.
 */
function mxchat_migrate_add_transcript_usage_columns() {
    global $wpdb;
    $migration_key = 'mxchat_transcripts_usage_columns';
    if (get_option($migration_key) || get_transient('mxchat_transcripts_usage_columns_retry')) {
        return;
    }

    $table = $wpdb->prefix . 'mxchat_chat_transcripts';
    if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table)) !== $table) {
        // Activation creates the table, columns included; check again later.
        return;
    }

    mxchat_create_chat_transcripts_table();

    $columns = $wpdb->get_col("SHOW COLUMNS FROM `{$table}`", 0);
    $missing = array_diff(array('model', 'tokens_in', 'tokens_cached', 'tokens_out'), (array) $columns);
    if (empty($missing)) {
        update_option($migration_key, '3.2.26');
        return;
    }
    set_transient('mxchat_transcripts_usage_columns_retry', 1, DAY_IN_SECONDS);
}

/**
 * Migration: Create per-session satisfaction ratings table (v3.2.6)
 * For users upgrading from versions before 3.2.6
 */
function mxchat_migrate_add_session_ratings_table() {
    mxchat_migrate_ensure_table('mxchat_session_ratings_table_created', 'mxchat_session_ratings', 'mxchat_create_session_ratings_table');
}

/**
 * Create a table for a migration and record it only once it is really there (plan fafa9e). The flag's
 * old values (3.0.4, 3.2.6) were written whether the create worked or not, so a site carrying one gets
 * one check; the value below means checked. A create the database refuses is tried again an hour later,
 * not on every admin request.
 *
 * @param string   $migration_key Option holding the flag; the retry transient is named after it.
 * @param string   $table_suffix  Table name without the site prefix.
 * @param callable $create        Creates the table.
 */
function mxchat_migrate_ensure_table($migration_key, $table_suffix, $create) {
    global $wpdb;
    $checked = '3.2.28';
    if (get_option($migration_key) === $checked || get_transient($migration_key . '_retry')) {
        return;
    }

    $table = $wpdb->prefix . $table_suffix;
    $like  = $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table));
    if ($wpdb->get_var($like) !== $table) {
        $suppress = $wpdb->suppress_errors(true);
        call_user_func($create);
        $wpdb->suppress_errors($suppress);
    }
    if ($wpdb->get_var($like) === $table) {
        update_option($migration_key, $checked);
        return;
    }
    set_transient($migration_key . '_retry', 1, HOUR_IN_SECONDS);
}

/**
 * Migration: remove ratings whose conversation is already gone (v3.2.26, plan 79c1be).
 *
 * Before 3.2.26 nothing ever deleted from the ratings table, so retention,
 * Delete Chat and the privacy eraser left the rating and its feedback behind.
 * Runs in batches of 1,000 and marks itself done only once a batch comes back
 * short, so a large table finishes over a few admin requests rather than one
 * long one.
 */
function mxchat_migrate_cleanup_orphan_ratings() {
    global $wpdb;
    $migration_key = 'mxchat_session_ratings_orphans_cleaned';
    if (get_option($migration_key)) {
        return;
    }

    $ratings_table     = $wpdb->prefix . 'mxchat_session_ratings';
    $transcripts_table = $wpdb->prefix . 'mxchat_chat_transcripts';
    if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $ratings_table)) !== $ratings_table
        || $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $transcripts_table)) !== $transcripts_table) {
        update_option($migration_key, '3.2.26');
        return;
    }

    $batch = 1000;
    for ($i = 0; $i < 20; $i++) {
        $orphan_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT r.id FROM {$ratings_table} r
             LEFT JOIN {$transcripts_table} t ON t.session_id = r.session_id
             WHERE t.session_id IS NULL
             ORDER BY r.id ASC
             LIMIT %d",
            $batch
        ));
        if (!empty($orphan_ids)) {
            $id_list = implode(',', array_map('intval', $orphan_ids));
            $wpdb->query("DELETE FROM {$ratings_table} WHERE id IN ($id_list)");
        }
        if (count($orphan_ids) < $batch) {
            update_option($migration_key, '3.2.26');
            return;
        }
    }
    // More than 20,000 orphans in one go: the next admin request continues.
}

/**
 * Migration: neutralise stored rating feedback that tries to break out of an
 * HTML attribute (v3.2.26, CVE-2026-110662, plan 9c73ed).
 *
 * Before 3.2.26 the Transcripts list put visitor feedback into a title=""
 * attribute without escaping quotes. The new admin script is safe on its own;
 * this also cleans rows saved before the update, so nothing stored on a site
 * depends on the browser having loaded the new script. A row is changed only
 * when it holds a quote AND an event-handler or javascript: shape; its quotes
 * are removed and the rest of the text is kept. Batches of 500 from the last
 * id seen, finishing over a few admin requests on a large table.
 */
function mxchat_migrate_neutralise_rating_feedback() {
    global $wpdb;
    $migration_key = 'mxchat_rating_feedback_neutralised';
    if (get_option($migration_key)) {
        return;
    }

    $table = $wpdb->prefix . 'mxchat_session_ratings';
    if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table)) !== $table) {
        update_option($migration_key, '3.2.26');
        return;
    }

    $cursor_key = 'mxchat_rating_feedback_neutralise_cursor';
    $last_id    = (int) get_option($cursor_key, 0);
    $batch      = 500;
    for ($i = 0; $i < 20; $i++) {
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id, rating_feedback FROM {$table}
             WHERE id > %d AND (rating_feedback LIKE %s OR rating_feedback LIKE %s)
             ORDER BY id ASC
             LIMIT %d",
            $last_id,
            '%' . $wpdb->esc_like('"') . '%',
            '%' . $wpdb->esc_like("'") . '%',
            $batch
        ));
        foreach ((array) $rows as $row) {
            $last_id = (int) $row->id;
            $text    = (string) $row->rating_feedback;
            if (preg_match('/\bon[a-z]+\s*=|javascript\s*:/i', $text)) {
                $wpdb->update(
                    $table,
                    array('rating_feedback' => str_replace(array('"', "'"), '', $text)),
                    array('id' => (int) $row->id),
                    array('%s'),
                    array('%d')
                );
            }
        }
        if (count((array) $rows) < $batch) {
            delete_option($cursor_key);
            update_option($migration_key, '3.2.26');
            return;
        }
    }
    update_option($cursor_key, $last_id, false);
}

/**
 * Migration: Create transcript translations table (v3.0.4)
 * For users upgrading from versions before 3.0.4
 */
function mxchat_migrate_add_translations_table() {
    mxchat_migrate_ensure_table('mxchat_translations_table_created', 'mxchat_transcript_translations', 'mxchat_create_translations_table');
}

/**
 * Migration: Update deprecated Gemini embedding model (v3.0.5)
 * Updates gemini-embedding-exp-03-07 to gemini-embedding-001 for users who had it selected
 */
function mxchat_migrate_gemini_embedding_model() {
    $options = get_option('mxchat_options', array());

    if (isset($options['embedding_model']) && $options['embedding_model'] === 'gemini-embedding-exp-03-07') {
        $options['embedding_model'] = 'gemini-embedding-001';
        update_option('mxchat_options', $options);
    }
}

// Register activation hook
register_activation_hook(__FILE__, 'mxchat_activate');

/**
 * After MxChat is switched on from the Plugins screen, open the setup wizard
 * once. Not for network or bulk activation, WP-CLI or AJAX, and not for a
 * site that has already finished or closed setup.
 */
register_activation_hook(__FILE__, 'mxchat_flag_setup_redirect');
function mxchat_flag_setup_redirect($network_wide = false) {
    if ($network_wide || (defined('WP_CLI') && WP_CLI)) {
        return;
    }
    if (get_option('mxchat_onboarding_dismissed')) {
        return;
    }
    set_transient('mxchat_setup_redirect', 1, 60);
}

add_action('admin_init', 'mxchat_maybe_open_setup');
function mxchat_maybe_open_setup() {
    if (!get_transient('mxchat_setup_redirect')) {
        return;
    }
    // A background request must not use up the flag: it waits for the next real page.
    if (wp_doing_ajax() || wp_doing_cron()) {
        return;
    }
    delete_transient('mxchat_setup_redirect');
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check of a core query flag
    if (is_network_admin() || isset($_GET['activate-multi']) || !current_user_can('manage_options')) {
        return;
    }
    wp_safe_redirect(admin_url('admin.php?page=mxchat-max'));
    exit;
}

/**
 * Links under MxChat on the Plugins screen: setup (until it is finished),
 * settings, and MxChat Pro for sites without a licence.
 */
add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'mxchat_plugin_action_links');
function mxchat_plugin_action_links($links) {
    $own = array();
    if (!get_option('mxchat_onboarding_dismissed')) {
        $own['mxchat_setup'] = '<a href="' . esc_url(admin_url('admin.php?page=mxchat-max')) . '">' . esc_html__('Set up', 'mxchat') . '</a>';
    }
    $own['mxchat_settings'] = '<a href="' . esc_url(admin_url('admin.php?page=mxchat-settings')) . '">' . esc_html__('Settings', 'mxchat') . '</a>';
    $links = array_merge($own, (array) $links);

    $licensed = (is_multisite() && get_site_option('mxchat_license_status') === 'active') || get_option('mxchat_license_status', 'inactive') === 'active';
    if (!$licensed && class_exists('MxChat_Utils')) {
        $links['mxchat_pro'] = '<a href="' . esc_url(MxChat_Utils::pro_url('plugins-screen')) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('MxChat Pro', 'mxchat') . '</a>';
    }
    return $links;
}

// Add cron schedule
add_filter('cron_schedules', function($schedules) {
    $schedules['one_minute'] = array(
        'interval' => 60,
        'display' => 'Every Minute'
    );
    return $schedules;
});

// Register deactivation hook
register_deactivation_hook(__FILE__, 'mxchat_deactivate');

/**
 * Per-session satisfaction rating: AJAX save handler (v3.2.6).
 * Records one 👍/👎 + optional feedback per chat session. The UNIQUE KEY on
 * session_id makes this naturally idempotent — only the first rating per
 * session is stored; duplicate POSTs are silent no-ops.
 *
 * Hardened in 3.2.26 (CVE-2026-110662, plan 9c73ed): a rating is accepted only
 * for a conversation that exists and has at least one bot or agent reply,
 * feedback can be added once but never replaced, and each address gets a
 * small hourly budget of new ratings (filter `mxchat_rating_rate_limit`,
 * default 10, 0 turns the throttle off).
 *
 * Plan 13cf5d (3.2.29): the budget counts per address AND session, default 30
 * an hour, so visitors behind one proxy address no longer share it; a missing
 * ratings table is created by the core table check and the save tried again.
 */
function mxchat_save_session_rating() {
    global $wpdb;

    $session_id = isset($_POST['session_id']) ? MxChat_Utils::sanitize_session_id(wp_unslash($_POST['session_id'])) : '';
    $bot_id     = isset($_POST['bot_id']) ? sanitize_text_field(wp_unslash($_POST['bot_id'])) : 'default';
    $rating_raw = isset($_POST['rating']) ? (int) $_POST['rating'] : 0;
    $feedback   = isset($_POST['feedback']) ? sanitize_textarea_field(wp_unslash($_POST['feedback'])) : '';

    if ($session_id === '' || ($rating_raw !== 1 && $rating_raw !== -1)) {
        wp_send_json_error(array('message' => 'invalid_input'), 400);
    }

    if (strlen($feedback) > 1000) {
        $feedback = substr($feedback, 0, 1000);
    }

    // Only a conversation the bot actually answered can be rated (the widget
    // shows the prompt after the second bot reply).
    $transcripts_table = $wpdb->prefix . 'mxchat_chat_transcripts';
    // plan 7c337b: the confirmation of a document upload is not an answer.
    $not_document = (class_exists('MxChat_Chat_Documents') && get_option('mxchat_transcripts_usage_columns'))
        ? $wpdb->prepare(' AND (model IS NULL OR model NOT LIKE %s)', $wpdb->esc_like(MxChat_Chat_Documents::ROW_MODEL) . '%')
        : '';
    $reply_sql = $wpdb->prepare(
        "SELECT 1 FROM {$transcripts_table} WHERE session_id = %s AND role IN ('bot', 'agent')",
        $session_id
    );
    $has_reply   = null;
    $ask_plainly = true;
    if ($not_document !== '') {
        // A restored database can keep the option and lack the column: ask as before then.
        $suppress    = $wpdb->suppress_errors(true);
        $has_reply   = $wpdb->get_var($reply_sql . $not_document . ' LIMIT 1');
        $ask_plainly = $wpdb->last_error !== '';
        $wpdb->suppress_errors($suppress);
    }
    if ($ask_plainly) {
        $has_reply = $wpdb->get_var($reply_sql . ' LIMIT 1');
    }
    if (!$has_reply) {
        wp_send_json_error(array('message' => 'unknown_session'), 404);
    }

    $table_name = $wpdb->prefix . 'mxchat_session_ratings';
    // A missing ratings table is handled at the insert below; its database
    // error must not print into the JSON answer (plan 13cf5d).
    $suppress = $wpdb->suppress_errors(true);
    $existing = $wpdb->get_row($wpdb->prepare(
        "SELECT id, rating_feedback FROM $table_name WHERE session_id = %s LIMIT 1",
        $session_id
    ));
    $wpdb->suppress_errors($suppress);

    if ($existing) {
        // The widget saves the thumb first and the optional comment second, so
        // feedback may be added to a rating that has none. It is never replaced:
        // a comment that is not added because one exists stays a success.
        $updated = false;
        if ($feedback !== '' && ($existing->rating_feedback === null || $existing->rating_feedback === '')) {
            $suppress = $wpdb->suppress_errors(true);
            $result = $wpdb->update(
                $table_name,
                array('rating_feedback' => $feedback),
                array('id' => (int) $existing->id),
                array('%s'),
                array('%d')
            );
            $wpdb->suppress_errors($suppress);
            // A database failure is an error the widget can show (plan 13cf5d),
            // not "updated: false".
            if ($result === false) {
                wp_send_json_error(array('message' => 'feedback_save_failed'), 500);
            }
            $updated = (bool) $result;
        }
        wp_send_json_success(array('updated' => $updated));
    }

    // Light throttle on new ratings, fixed one-hour window, counted per address
    // AND session (plan 13cf5d): visitors behind one proxy address no longer
    // share a budget, and a session stores one rating at most, so its count
    // bounds retries. Feedback additions above need no budget of their own.
    $limit = (int) apply_filters('mxchat_rating_rate_limit', 30);
    if ($limit > 0) {
        $ip = class_exists('MxChat_User') ? MxChat_User::mxchat_get_client_ip() : '';
        if ($ip !== '' && $ip !== 'unknown') {
            $rl_key = 'mxchat_rating_rl_' . md5($ip . '|' . $session_id);
            $window = get_transient($rl_key);
            $now    = time();
            if (!is_array($window) || empty($window['t']) || ($now - (int) $window['t']) >= HOUR_IN_SECONDS) {
                $window = array('n' => 0, 't' => $now);
            }
            if ((int) $window['n'] >= $limit) {
                wp_send_json_error(array('message' => 'rate_limited'), 429);
            }
            $window['n'] = (int) $window['n'] + 1;
            set_transient($rl_key, $window, max(1, HOUR_IN_SECONDS - ($now - (int) $window['t'])));
        }
    }

    $row = array(
        'session_id'      => $session_id,
        'bot_id'          => $bot_id !== '' ? $bot_id : 'default',
        'rating_value'    => $rating_raw,
        'rating_feedback' => $feedback !== '' ? $feedback : null,
        'created_at'      => current_time('mysql'),
    );
    $formats = array('%s', '%s', '%d', '%s', '%s');

    $suppress = $wpdb->suppress_errors(true);
    $inserted = $wpdb->insert($table_name, $row, $formats);

    // Plan 13cf5d: the table is missing where an older CREATE failed (up to
    // 3.2.27 it indexed all 255 characters of session_id, over the 767-byte key
    // limit some databases still have). Run the core table check once, past its
    // "already checked" flag and hourly retry, then save again.
    if ($inserted === false) {
        $insert_error = $wpdb->last_error; // read before the next query resets it
        $like = $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table_name));
        if ($wpdb->get_var($like) !== $table_name) {
            $retry_error  = '';
            delete_option('mxchat_session_ratings_table_created');
            delete_transient('mxchat_session_ratings_table_created_retry');
            mxchat_migrate_add_session_ratings_table();
            $created = ($wpdb->get_var($like) === $table_name);
            if ($created) {
                $inserted = $wpdb->insert($table_name, $row, $formats);
                if ($inserted === false) {
                    $retry_error = $wpdb->last_error;
                }
            }
            if (class_exists('MxChat_Admin') && method_exists('MxChat_Admin', 'mxchat_log_debug')) {
                MxChat_Admin::mxchat_log_debug(
                    'rating_save',
                    !$created
                        ? 'Satisfaction rating not saved: the ratings table is missing and could not be created'
                        : ($inserted === false
                            ? 'Satisfaction ratings table was missing and has been created, but the rating still failed to save'
                            : 'Satisfaction ratings table was missing and has been created; the rating was saved'),
                    array('session_id' => $session_id, 'insert_error' => $insert_error, 'retry_error' => $retry_error)
                );
            }
            if (!$created) {
                $wpdb->suppress_errors($suppress);
                wp_send_json_error(array('message' => 'ratings_table_missing'), 500);
            }
        }
    }
    $wpdb->suppress_errors($suppress);

    if ($inserted === false) {
        wp_send_json_error(array('message' => 'db_insert_failed'), 500);
    }

    wp_send_json_success(array('saved' => true));
}
add_action('wp_ajax_mxchat_save_rating', 'mxchat_save_session_rating');
add_action('wp_ajax_nopriv_mxchat_save_rating', 'mxchat_save_session_rating');