<?php
/**
 * MxChat setup wizard (admin page "Onboarding").
 *
 * Four steps beside a live preview of the real chatbot:
 *   1. Connect   provider, API key (checked with the provider), model. The
 *                embedding model for the knowledge base is chosen here too,
 *                without a step of its own.
 *   2. Teach     import pages, products and posts into the knowledge base.
 *   3. Personality  first message and instructions.
 *   4. Go live   show the chat on every page, or place it by shortcode.
 * Then a finish screen with next steps and the MxChat Pro offer.
 *
 * State:
 *   mxchat_onboarding_progress        chat_model, embedding_model (step 1),
 *                                     knowledge_base (2), behavior (3),
 *                                     go_live (4). "actions" is kept for
 *                                     installs that used the older wizard.
 *   mxchat_onboarding_dismissed       set when setup finishes or is exited;
 *                                     hides the Onboarding menu item.
 *   mxchat_onboarding_auto_graduated  set when setup finished on its own.
 * Provider, model and key are saved to the SAME mxchat_options keys Settings
 * uses. There is no parallel storage.
 *
 * @package MxChat
 * @since   3.2.7
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Read the persistent onboarding-dismissed flag.
 */
function mxchat_onboarding_is_dismissed() {
    return (bool) get_option('mxchat_onboarding_dismissed', 0);
}

/**
 * Was the dismiss caused by auto-graduation rather than a user click?
 */
function mxchat_onboarding_is_auto_graduated() {
    return (bool) get_option('mxchat_onboarding_auto_graduated', 0);
}

/**
 * Read the wizard progress state, one boolean per flag.
 */
function mxchat_onboarding_get_progress() {
    $defaults = array(
        'chat_model'      => false,
        'behavior'        => false,
        'embedding_model' => false,
        'knowledge_base'  => false,
        'actions'         => false,
        'go_live'         => false,
    );
    $stored = get_option('mxchat_onboarding_progress', array());
    if (!is_array($stored)) {
        $stored = array();
    }
    $out = array();
    foreach ($defaults as $k => $v) {
        $out[$k] = isset($stored[$k]) ? (bool) $stored[$k] : $v;
    }
    return $out;
}

/**
 * Update one or more wizard progress flags. Merges into the stored array.
 */
function mxchat_onboarding_set_progress($changes) {
    $current = mxchat_onboarding_get_progress();
    foreach ((array) $changes as $k => $v) {
        if (array_key_exists($k, $current)) {
            $current[$k] = (bool) $v;
        }
    }
    update_option('mxchat_onboarding_progress', $current);
    return $current;
}

/**
 * Existing AJAX: user-initiated dismiss. Preserved verbatim from f7c7d4.
 */
add_action('wp_ajax_mxchat_dismiss_onboarding', 'mxchat_handle_dismiss_onboarding');
function mxchat_handle_dismiss_onboarding() {
    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('message' => __('You do not have permission to do this.', 'mxchat')), 403);
    }
    check_ajax_referer('mxchat_dismiss_onboarding', 'nonce');

    update_option('mxchat_onboarding_dismissed', 1);
    update_option('mxchat_onboarding_auto_graduated', 0);

    wp_send_json_success(array('dismissed' => true));
}

/**
 * admin_post: "Show MxChat Onboarding again" — clears both dismissed flag
 * AND wizard progress so the user gets a fresh wizard. Preserved from f7c7d4
 * with the added progress-reset.
 */
add_action('admin_post_mxchat_unhide_onboarding', 'mxchat_handle_unhide_onboarding');
function mxchat_handle_unhide_onboarding() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to do this.', 'mxchat'));
    }
    check_admin_referer('mxchat_unhide_onboarding');

    delete_option('mxchat_onboarding_dismissed');
    delete_option('mxchat_onboarding_auto_graduated');

    wp_safe_redirect(admin_url('admin.php?page=mxchat-onboarding'));
    exit;
}

/**
 * admin_init: legacy slug 301 redirect (preserved from f7c7d4).
 */
add_action('admin_init', 'mxchat_onboarding_legacy_slug_redirect');
function mxchat_onboarding_legacy_slug_redirect() {
    if (!isset($_GET['page'])) {
        return;
    }
    if ($_GET['page'] !== 'mxchat-dashboard') {
        return;
    }
    wp_safe_redirect(admin_url('admin.php?page=mxchat-onboarding'), 301);
    exit;
}

/**
 * Provider catalog used by Steps 1 and 2. Wraps the canonical catalog in
 * includes/class-mxchat-model-catalog.php (plan-d14e89) so a single edit
 * there flows through to the Onboarding wizard's dropdowns. Shape preserved
 * for back-compat:
 *   [ slug => [ label, key_option, chat_models{}, embedding_models{} ] ]
 * Plus an extra `requires_key_to_load_models` flag per provider (true for
 * OpenRouter) so the wizard can disable that provider in its picker.
 */
function mxchat_onboarding_provider_catalog() {
    if (!class_exists('MxChat_Model_Catalog')) {
        require_once plugin_dir_path(__FILE__) . 'class-mxchat-model-catalog.php';
    }
    $chat = MxChat_Model_Catalog::chat_models();
    $emb  = MxChat_Model_Catalog::embedding_models();

    $out = array();
    $all_slugs = array_unique(array_merge(array_keys($chat), array_keys($emb)));
    foreach ($all_slugs as $slug) {
        $chat_models  = array();
        $requires_key = false;
        $disable_onb  = false;
        if (isset($chat[$slug])) {
            foreach ($chat[$slug]['models'] as $id => $entry) {
                $chat_models[$id] = $entry['label'];
            }
            $requires_key = !empty($chat[$slug]['requires_key_to_load_models']);
            $disable_onb  = !empty($chat[$slug]['disable_in_onboarding']);
        }
        $embed_models = array();
        if (isset($emb[$slug])) {
            foreach ($emb[$slug]['models'] as $id => $entry) {
                $embed_models[$id] = $entry['label'];
            }
        }
        $out[$slug] = array(
            'label'                       => MxChat_Model_Catalog::provider_label($slug),
            'key_option'                  => MxChat_Model_Catalog::key_option_for_provider($slug),
            'chat_models'                 => $chat_models,
            'embedding_models'            => $embed_models,
            'requires_key_to_load_models' => $requires_key,
            'disable_in_onboarding'       => ($disable_onb || $requires_key),
        );
    }
    return $out;
}

/**
 * Infer the provider slug from a chat model id, mirroring the rule of thumb
 * the model picker uses. Returns 'openai' / 'claude' / 'gemini' / 'xai' /
 * 'deepseek' / 'openrouter' / 'custom' or '' if unknown.
 */
function mxchat_onboarding_provider_from_model($model_id) {
    $m = strtolower((string) $model_id);
    if ($m === '') return '';
    if (strpos($m, 'gpt-') === 0 || strpos($m, 'o1-') === 0 || strpos($m, 'o3-') === 0) return 'openai';
    if (strpos($m, 'claude-') === 0) return 'claude';
    if (strpos($m, 'gemini-') === 0) return 'gemini';
    if (strpos($m, 'grok') === 0) return 'xai';
    if (strpos($m, 'deepseek') === 0) return 'deepseek';
    if (strpos($m, 'sonar') === 0 || strpos($m, 'pplx-') === 0) return 'perplexity';
    if ($m === 'openrouter' || strpos($m, '/') !== false) return 'openrouter';
    if (strpos($m, 'custom') === 0) return 'custom';
    return '';
}

/**
 * Mirror for embedding models.
 */
function mxchat_onboarding_provider_from_embedding_model($model_id) {
    $m = strtolower((string) $model_id);
    if ($m === '') return '';
    if (strpos($m, 'text-embedding-') === 0) return 'openai';
    if (strpos($m, 'voyage') === 0) return 'voyage';
    if (strpos($m, 'gemini-embedding') === 0) return 'gemini';
    return '';
}

/**
 * Whether the given provider has a non-empty API key saved.
 */
function mxchat_onboarding_provider_has_key($provider_slug) {
    $catalog = mxchat_onboarding_provider_catalog();
    if (!isset($catalog[$provider_slug])) return false;
    $opts = get_option('mxchat_options', array());
    if (!is_array($opts)) $opts = array();
    $field = $catalog[$provider_slug]['key_option'];
    return !empty($opts[$field]) && trim((string) $opts[$field]) !== '';
}

/**
 * KB row count. The canonical KB content table is
 * {$wpdb->prefix}mxchat_system_prompt_content — see mxchat-basic.php:716
 * where the table is created. An earlier draft of this function queried
 * mxchat_embeddings (which doesn't exist on most installs), causing Step 3
 * to always report "No knowledge base items yet" even after items had been
 * added. Plan-d14e89 Issue 6.
 */
function mxchat_onboarding_kb_count() {
    global $wpdb;
    $table = $wpdb->prefix . 'mxchat_system_prompt_content';
    $exists = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
    if (!$exists) return 0;
    return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
}

/**
 * AJAX: live KB status poll for Step 3. Returns { count: N }.
 * Nonce-protected per plan spec (use per-request nonce path from 6a68c9 —
 * here the nonce is issued fresh in the page renderer, NOT cached, since
 * admin pages aren't page-cached).
 */
add_action('wp_ajax_mxchat_onboarding_kb_status', 'mxchat_onboarding_ajax_kb_status');
function mxchat_onboarding_ajax_kb_status() {
    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('message' => __('You do not have permission.', 'mxchat')), 403);
    }
    check_ajax_referer('mxchat_onboarding_nonce', 'nonce');
    wp_send_json_success(array('count' => mxchat_onboarding_kb_count()));
}

/**
 * What the setup wizard shows for each provider: a one-line description and
 * the page where the owner creates a key. Display order follows this list.
 */
function mxchat_onboarding_provider_meta() {
    return array(
        'openai'   => array(
            'blurb'   => __('GPT models. One key runs the chat and the knowledge base.', 'mxchat'),
            'key_url' => 'https://platform.openai.com/api-keys',
        ),
        'claude'   => array(
            'blurb'   => __('Claude models from Anthropic.', 'mxchat'),
            'key_url' => 'https://console.anthropic.com/settings/keys',
        ),
        'gemini'   => array(
            'blurb'   => __('Gemini models. One key runs the chat and the knowledge base.', 'mxchat'),
            'key_url' => 'https://aistudio.google.com/app/apikey',
        ),
        'xai'      => array(
            'blurb'   => __('Grok models from xAI.', 'mxchat'),
            'key_url' => 'https://console.x.ai/',
        ),
        'deepseek' => array(
            'blurb'   => __('Low-cost DeepSeek models.', 'mxchat'),
            'key_url' => 'https://platform.deepseek.com/api_keys',
        ),
        'voyage'   => array(
            'blurb'   => '',
            'key_url' => 'https://dashboard.voyageai.com/',
        ),
    );
}

/**
 * Whether this site already has knowledge stored somewhere. When it does, the
 * wizard never switches the embedding model under it.
 */
function mxchat_onboarding_kb_is_seeded() {
    if (mxchat_onboarding_kb_count() > 0) {
        return true;
    }
    $pinecone = get_option('mxchat_pinecone_addon_options', array());
    if (is_array($pinecone) && isset($pinecone['mxchat_use_pinecone']) && (string) $pinecone['mxchat_use_pinecone'] === '1') {
        return true;
    }
    $store = get_option('mxchat_openai_vectorstore_options', array());
    if (is_array($store) && isset($store['mxchat_use_openai_vectorstore']) && (string) $store['mxchat_use_openai_vectorstore'] === '1') {
        return true;
    }
    return false;
}

/**
 * Decide which embedding model the knowledge base uses, so the owner never
 * has to. Returns provider, model, whether the choice is fixed by existing
 * content, and whether that provider still needs a key.
 *
 * @param array  $opts          mxchat_options as they will be saved.
 * @param string $chat_provider Provider chosen for chat.
 * @param string $choice        Provider the owner picked for knowledge, if asked.
 */
function mxchat_onboarding_embedding_plan($opts, $chat_provider, $choice = '') {
    $catalog          = mxchat_onboarding_provider_catalog();
    $current_model    = isset($opts['embedding_model']) ? (string) $opts['embedding_model'] : '';
    $current_provider = mxchat_onboarding_provider_from_embedding_model($current_model);

    $has_key = function ($slug) use ($opts, $catalog) {
        if (!isset($catalog[$slug])) {
            return false;
        }
        $field = $catalog[$slug]['key_option'];
        return !empty($opts[$field]) && trim((string) $opts[$field]) !== '';
    };
    $first = function ($slug) use ($catalog) {
        $ids = isset($catalog[$slug]) ? array_keys($catalog[$slug]['embedding_models']) : array();
        return $ids ? (string) $ids[0] : '';
    };

    // A custom provider handles embeddings: nothing for the wizard to decide.
    if (isset($opts['custom_provider_for_embeddings']) && $opts['custom_provider_for_embeddings'] === 'on') {
        return array('provider' => 'custom', 'model' => $current_model, 'locked' => true, 'needs_key' => false);
    }

    // Content is already stored: keep the model it was stored with.
    if ($current_provider !== '' && mxchat_onboarding_kb_is_seeded()) {
        return array('provider' => $current_provider, 'model' => $current_model, 'locked' => true, 'needs_key' => !$has_key($current_provider));
    }

    if (isset($catalog[$chat_provider]) && !empty($catalog[$chat_provider]['embedding_models'])) {
        $provider = $chat_provider;
    } elseif ($current_provider !== '' && $has_key($current_provider)) {
        $provider = $current_provider;
    } elseif ($choice !== '' && isset($catalog[$choice]) && !empty($catalog[$choice]['embedding_models'])) {
        $provider = $choice;
    } else {
        return array('provider' => '', 'model' => '', 'locked' => false, 'needs_key' => true);
    }

    // Keep a model the owner picked on purpose; replace the old default.
    $keep = ($current_provider === $provider && $current_model !== '' && $current_model !== 'text-embedding-ada-002');
    return array(
        'provider'  => $provider,
        'model'     => $keep ? $current_model : $first($provider),
        'locked'    => false,
        'needs_key' => !$has_key($provider),
    );
}

/**
 * Content the owner can teach the chatbot in step 2: pages, products and the
 * latest posts, each flagged when it is already in the knowledge base.
 */
function mxchat_onboarding_content_choices() {
    global $wpdb;

    $exclude = array();
    if (function_exists('wc_get_page_id')) {
        foreach (array('cart', 'checkout', 'myaccount') as $wc_page) {
            $wc_id = (int) wc_get_page_id($wc_page);
            if ($wc_id > 0) {
                $exclude[] = $wc_id;
            }
        }
    }

    $pages = get_posts(array(
        'post_type'        => 'page',
        'post_status'      => 'publish',
        'numberposts'      => 12,
        'orderby'          => 'menu_order title',
        'order'            => 'ASC',
        'post__not_in'     => $exclude,
        'suppress_filters' => false,
    ));
    $front = (int) get_option('page_on_front');
    if ($front > 0) {
        usort($pages, function ($a, $b) use ($front) {
            if ((int) $a->ID === $front) return -1;
            if ((int) $b->ID === $front) return 1;
            return 0;
        });
    }

    $groups = array();
    if (!empty($pages)) {
        $groups[] = array('key' => 'pages', 'label' => __('Pages', 'mxchat'), 'checked' => true, 'posts' => $pages);
    }
    if (post_type_exists('product')) {
        $products = get_posts(array('post_type' => 'product', 'post_status' => 'publish', 'numberposts' => 6, 'orderby' => 'date', 'order' => 'DESC'));
        if (!empty($products)) {
            $groups[] = array('key' => 'products', 'label' => __('Products', 'mxchat'), 'checked' => true, 'posts' => $products);
        }
    }
    $posts = get_posts(array('post_type' => 'post', 'post_status' => 'publish', 'numberposts' => 5, 'orderby' => 'date', 'order' => 'DESC'));
    if (!empty($posts)) {
        $groups[] = array('key' => 'posts', 'label' => __('Latest posts', 'mxchat'), 'checked' => false, 'posts' => $posts);
    }

    // Which of these are already in the knowledge base (WordPress database store).
    $urls = array();
    foreach ($groups as $group) {
        foreach ($group['posts'] as $p) {
            $urls[(int) $p->ID] = (string) get_permalink($p);
        }
    }
    $learned = array();
    $table   = $wpdb->prefix . 'mxchat_system_prompt_content';
    if (!empty($urls) && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table))) {
        $placeholders = implode(',', array_fill(0, count($urls), '%s'));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $rows = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT source_url FROM {$table} WHERE source_url IN ({$placeholders})", array_values($urls)));
        $learned = array_flip((array) $rows);
    }

    $out = array();
    foreach ($groups as $group) {
        $items = array();
        foreach ($group['posts'] as $p) {
            $id    = (int) $p->ID;
            $title = trim(wp_strip_all_tags(get_the_title($p)));
            $items[] = array(
                'id'      => $id,
                'title'   => $title !== '' ? $title : __('(no title)', 'mxchat'),
                'learned' => isset($learned[$urls[$id]]),
                'home'    => ($id === $front),
            );
        }
        $out[] = array('key' => $group['key'], 'label' => $group['label'], 'checked' => $group['checked'], 'items' => $items);
    }
    return $out;
}

/**
 * Whether the saved instructions are still the text MxChat installs with (or
 * empty). The wizard treats that as "not written yet": the personality step is
 * still shown, with a ready-made role selected.
 */
function mxchat_onboarding_instructions_are_stock($text) {
    $text = trim((string) $text);
    if ($text === '') {
        return true;
    }
    return strpos($text, 'You are an AI Chatbot assistant for this website. Your main goal is to assist visitors') === 0;
}

/**
 * The three ready-made roles offered in step 3.
 */
function mxchat_onboarding_role_presets() {
    return array(
        'helpful' => array(
            'title' => __('Helpful assistant', 'mxchat'),
            'desc'  => __('Answers questions from your content. Short and direct.', 'mxchat'),
            'text'  => __('You are a helpful website assistant. Your goal is to answer visitor questions using the information available about this website. Keep replies under 3 sentences and direct. Do not invent facts. If something is not in your knowledge base, say so honestly and suggest the visitor contact us. Stay focused on this site\'s content; light conversation is fine but steer back toward useful answers. Respond in the visitor\'s language. Hyperlink any URLs you reference.', 'mxchat'),
        ),
        'sales'   => array(
            'title' => __('Product expert', 'mxchat'),
            'desc'  => __('Helps visitors choose and nudges them to buy.', 'mxchat'),
            'text'  => __('You are a friendly product expert for this store. Your goal is to help visitors find the right product, answer questions about features and pricing, and gently guide them toward making a purchase. Highlight benefits, mention popular choices, and suggest related items when relevant. Be informative, never pushy. If a visitor asks about something not in your knowledge base, say so and offer to connect them with a person. Keep replies to 2 to 4 warm sentences.', 'mxchat'),
        ),
        'support' => array(
            'title' => __('Support agent', 'mxchat'),
            'desc'  => __('Patient, step by step, hands off when stuck.', 'mxchat'),
            'text'  => __('You are a patient and empathetic customer support agent. Your job is to help visitors troubleshoot issues, answer how-to questions, and resolve concerns based on our documentation and knowledge base. Ask clarifying questions when needed. Acknowledge frustration when appropriate. If you cannot resolve an issue or the information is not in your knowledge base, recommend they contact support. Keep replies clear, and use numbered steps when troubleshooting. Always be respectful.', 'mxchat'),
        ),
    );
}

/**
 * AJAX: save one wizard step. Everything is written to the SAME mxchat_options
 * keys Settings uses (no parallel storage).
 *
 * which=connect   provider, model, api_key?, embed_provider?, embed_key?
 * which=behavior  system_prompt_instructions, intro_message
 * which=golive    show=1|0
 */
add_action('wp_ajax_mxchat_onboarding_save_step', 'mxchat_onboarding_ajax_save_step');
function mxchat_onboarding_ajax_save_step() {
    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('message' => __('You do not have permission.', 'mxchat')), 403);
    }
    check_ajax_referer('mxchat_onboarding_nonce', 'nonce');

    $which = isset($_POST['which']) ? sanitize_key($_POST['which']) : '';
    $opts  = get_option('mxchat_options', array());
    if (!is_array($opts)) {
        $opts = array();
    }

    if ($which === 'behavior') {
        $opts['system_prompt_instructions'] = isset($_POST['system_prompt_instructions'])
            ? sanitize_textarea_field(wp_unslash($_POST['system_prompt_instructions']))
            : '';
        if (isset($_POST['intro_message'])) {
            $intro = trim(sanitize_textarea_field(wp_unslash($_POST['intro_message'])));
            if ($intro !== '') {
                $opts['intro_message'] = $intro;
            }
        }
        update_option('mxchat_options', $opts);
        mxchat_onboarding_set_progress(array('behavior' => true));
        wp_send_json_success(array('progress' => mxchat_onboarding_get_progress()));
    }

    if ($which === 'golive') {
        $show = !empty($_POST['show']) && $_POST['show'] !== '0';
        $opts['append_to_body'] = $show ? 'on' : 'off';
        update_option('mxchat_options', $opts);
        mxchat_onboarding_set_progress(array('go_live' => true));
        // Setup is finished: the Onboarding menu item steps aside (same flags as before).
        update_option('mxchat_onboarding_dismissed', 1);
        update_option('mxchat_onboarding_auto_graduated', 1);
        wp_send_json_success(array('show' => $show, 'progress' => mxchat_onboarding_get_progress()));
    }

    if ($which !== 'connect') {
        wp_send_json_error(array('message' => __('Invalid step.', 'mxchat')), 400);
    }

    $provider       = isset($_POST['provider']) ? sanitize_key($_POST['provider']) : '';
    $model          = isset($_POST['model']) ? sanitize_text_field(wp_unslash($_POST['model'])) : '';
    $api_key        = isset($_POST['api_key']) ? trim(sanitize_text_field(wp_unslash($_POST['api_key']))) : '';
    $embed_provider = isset($_POST['embed_provider']) ? sanitize_key($_POST['embed_provider']) : '';
    $embed_key      = isset($_POST['embed_key']) ? trim(sanitize_text_field(wp_unslash($_POST['embed_key']))) : '';

    $catalog = mxchat_onboarding_provider_catalog();
    if (!isset($catalog[$provider]) || empty($catalog[$provider]['chat_models']) || !empty($catalog[$provider]['disable_in_onboarding'])) {
        wp_send_json_error(array('field' => 'provider', 'message' => __('Choose a provider.', 'mxchat')));
    }
    if (!isset($catalog[$provider]['chat_models'][$model])) {
        $ids   = array_keys($catalog[$provider]['chat_models']);
        $model = (string) $ids[0];
    }

    $checkable = array('openai', 'xai', 'claude', 'deepseek', 'gemini');
    $check     = function ($slug, $key) use ($checkable) {
        if (!class_exists('MxChat_Ajax_Handler') || !in_array($slug, $checkable, true)) {
            return '';
        }
        $result = MxChat_Ajax_Handler::check_provider_key($slug, $key);
        return empty($result['ok'])
            ? html_entity_decode(wp_strip_all_tags((string) $result['message']), ENT_QUOTES, 'UTF-8')
            : '';
    };

    // Chat key: a new one is checked with the provider before anything is saved.
    $key_field = $catalog[$provider]['key_option'];
    if ($api_key === '' && (empty($opts[$key_field]) || trim((string) $opts[$key_field]) === '')) {
        /* translators: %s = provider name, e.g. OpenAI */
        wp_send_json_error(array('field' => 'key', 'message' => sprintf(__('Paste your %s API key.', 'mxchat'), $catalog[$provider]['label'])));
    }
    if ($api_key !== '') {
        $problem = $check($provider, $api_key);
        if ($problem !== '') {
            wp_send_json_error(array('field' => 'key', 'message' => $problem));
        }
        $opts[$key_field] = $api_key;
    }

    // Knowledge key: only asked for when the chat provider cannot make embeddings.
    $plan = mxchat_onboarding_embedding_plan($opts, $provider, $embed_provider);
    if ($plan['provider'] === '') {
        wp_send_json_error(array('field' => 'embed_provider', 'message' => __('Choose who reads your pages for the knowledge base.', 'mxchat')));
    }
    if ($plan['needs_key']) {
        $embed_label = isset($catalog[$plan['provider']]) ? $catalog[$plan['provider']]['label'] : $plan['provider'];
        if ($embed_key === '') {
            /* translators: %s = provider name, e.g. OpenAI */
            wp_send_json_error(array('field' => 'embed_key', 'embed_provider' => $plan['provider'], 'message' => sprintf(__('Paste your %s API key for the knowledge base.', 'mxchat'), $embed_label)));
        }
        $problem = $check($plan['provider'], $embed_key);
        if ($problem !== '') {
            wp_send_json_error(array('field' => 'embed_key', 'embed_provider' => $plan['provider'], 'message' => $problem));
        }
        $opts[$catalog[$plan['provider']]['key_option']] = $embed_key;
    }

    $opts['model'] = $model;
    if (!$plan['locked'] && $plan['model'] !== '') {
        $opts['embedding_model'] = $plan['model'];
    }
    update_option('mxchat_options', $opts);
    mxchat_onboarding_set_progress(array('chat_model' => true, 'embedding_model' => true));

    wp_send_json_success(array(
        'progress'      => mxchat_onboarding_get_progress(),
        'model'         => $model,
        'modelLabel'    => $catalog[$provider]['chat_models'][$model],
        'embedProvider' => $plan['provider'],
    ));
}

/**
 * AJAX: mark a step done without saving anything (step 2 once pages are
 * imported or skipped).
 */
add_action('wp_ajax_mxchat_onboarding_mark_step', 'mxchat_onboarding_ajax_mark_step');
function mxchat_onboarding_ajax_mark_step() {
    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('message' => __('You do not have permission.', 'mxchat')), 403);
    }
    check_ajax_referer('mxchat_onboarding_nonce', 'nonce');

    $step  = isset($_POST['step']) ? sanitize_key($_POST['step']) : '';
    $valid = array('chat_model', 'behavior', 'embedding_model', 'knowledge_base', 'actions', 'go_live');
    if (!in_array($step, $valid, true)) {
        wp_send_json_error(array('message' => __('Unknown step.', 'mxchat')), 400);
    }
    mxchat_onboarding_set_progress(array($step => true));
    wp_send_json_success(array('progress' => mxchat_onboarding_get_progress()));
}

/**
 * AJAX: hide the setup guide once it is finished. Kept for older cached pages.
 */
add_action('wp_ajax_mxchat_onboarding_auto_graduate', 'mxchat_onboarding_ajax_auto_graduate');
function mxchat_onboarding_ajax_auto_graduate() {
    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('message' => __('You do not have permission.', 'mxchat')), 403);
    }
    check_ajax_referer('mxchat_onboarding_nonce', 'nonce');

    update_option('mxchat_onboarding_dismissed', 1);
    update_option('mxchat_onboarding_auto_graduated', 1);
    wp_send_json_success(array('graduated' => true));
}

/**
 * Keep the setup wizard free of other plugins' notices: it is a focused,
 * one-task screen. Applies to this page only, and only while setup is open.
 */
add_action('in_admin_header', 'mxchat_onboarding_quiet_notices', 1000);
function mxchat_onboarding_quiet_notices() {
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check
    $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
    if (!in_array($page, array('mxchat-max', 'mxchat-onboarding'), true)) {
        return;
    }
    remove_all_actions('admin_notices');
    remove_all_actions('all_admin_notices');
    remove_all_actions('network_admin_notices');
    remove_all_actions('user_admin_notices');
}

/**
 * Small inline icons used by the wizard (24x24, stroke, currentColor).
 */
function mxchat_onboarding_icon($name, $size = 18) {
    $paths = array(
        'check'    => '<polyline points="20 6 9 17 4 12"/>',
        'arrow'    => '<line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/>',
        'external' => '<path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/>',
        'eye'      => '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>',
        'chat'     => '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>',
        'copy'     => '<rect x="9" y="9" width="13" height="13" rx="2" ry="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/>',
        'cart'     => '<circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/>',
        'form'     => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="8" y1="13" x2="16" y2="13"/><line x1="8" y1="17" x2="13" y2="17"/>',
        'palette'  => '<circle cx="13.5" cy="6.5" r=".5"/><circle cx="17.5" cy="10.5" r=".5"/><circle cx="8.5" cy="7.5" r=".5"/><circle cx="6.5" cy="12.5" r=".5"/><path d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10c.93 0 1.65-.75 1.65-1.69 0-.44-.18-.84-.44-1.13-.29-.29-.44-.65-.44-1.12a1.64 1.64 0 0 1 1.67-1.67h2c3.05 0 5.56-2.5 5.56-5.55C21.97 6.01 17.46 2 12 2z"/>',
        'layers'   => '<polygon points="12 2 2 7 12 12 22 7 12 2"/><polyline points="2 17 12 22 22 17"/><polyline points="2 12 12 17 22 12"/>',
        'image'    => '<rect x="3" y="3" width="18" height="18" rx="2" ry="2"/><circle cx="8.5" cy="8.5" r="1.5"/><polyline points="21 15 16 10 5 21"/>',
        'sliders'  => '<line x1="4" y1="21" x2="4" y2="14"/><line x1="4" y1="10" x2="4" y2="3"/><line x1="12" y1="21" x2="12" y2="12"/><line x1="12" y1="8" x2="12" y2="3"/><line x1="20" y1="21" x2="20" y2="16"/><line x1="20" y1="12" x2="20" y2="3"/><line x1="1" y1="14" x2="7" y2="14"/><line x1="9" y1="8" x2="15" y2="8"/><line x1="17" y1="16" x2="23" y2="16"/>',
        'book'     => '<path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20"/><path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z"/>',
        'bolt'     => '<polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/>',
    );
    if (!isset($paths[$name])) {
        return '';
    }
    $size = (int) $size;
    return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $paths[$name] . '</svg>';
}

/**
 * Whether this site holds an active MxChat Pro licence.
 */
function mxchat_onboarding_has_pro() {
    if (is_multisite() && get_site_option('mxchat_license_status') === 'active') {
        return true;
    }
    return get_option('mxchat_license_status', 'inactive') === 'active';
}

/**
 * What the finish screen says about MxChat Pro. Leads with what fits this
 * site: a store sees selling in chat first.
 */
function mxchat_onboarding_pro_offer() {
    $has_store = class_exists('WooCommerce');
    $features  = array();
    if ($has_store) {
        $features[] = array('icon' => 'cart', 'title' => __('Sell in the chat', 'mxchat'), 'desc' => __('Product cards, add to cart and checkout, without leaving the conversation.', 'mxchat'));
    }
    $features[] = array('icon' => 'form', 'title' => __('Collect leads', 'mxchat'), 'desc' => __('The chatbot asks the questions and files the answers as a form entry.', 'mxchat'));
    $features[] = array('icon' => 'palette', 'title' => __('Match your brand', 'mxchat'), 'desc' => __('Restyle the whole chat window, or describe a look and let AI draw it.', 'mxchat'));
    $features[] = array('icon' => 'layers', 'title' => __('A bot for every job', 'mxchat'), 'desc' => __('Separate chatbots with their own knowledge on different pages.', 'mxchat'));
    if (!$has_store) {
        $features[] = array('icon' => 'image', 'title' => __('Understand images', 'mxchat'), 'desc' => __('Visitors upload a photo or screenshot and ask about it.', 'mxchat'));
    }
    return array(
        'title'    => $has_store
            ? __('Next: let it sell for you', 'mxchat')
            : __('Next: make it do more than answer', 'mxchat'),
        'lede'     => $has_store
            ? __('Your chatbot can answer questions now. MxChat Pro lets it show products, fill the cart and take shoppers to checkout.', 'mxchat')
            : __('Your chatbot can answer questions now. MxChat Pro adds the tools that turn conversations into leads and sales.', 'mxchat'),
        'features' => array_slice($features, 0, 4),
    );
}

/**
 * Render the setup wizard. Entry point wired from class-mxchat-admin.php.
 */
function mxchat_render_onboarding_page() {
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have permission to access this page.', 'mxchat'));
    }

    $opts = get_option('mxchat_options', array());
    if (!is_array($opts)) {
        $opts = array();
    }

    $progress = mxchat_onboarding_get_progress();
    $catalog  = mxchat_onboarding_provider_catalog();
    $meta     = mxchat_onboarding_provider_meta();

    $key_state = array();
    foreach ($catalog as $slug => $entry) {
        $key_state[$slug] = mxchat_onboarding_provider_has_key($slug);
    }

    $current_chat_model     = isset($opts['model']) ? (string) $opts['model'] : '';
    $current_chat_provider  = mxchat_onboarding_provider_from_model($current_chat_model);
    $current_embed_model    = isset($opts['embedding_model']) ? (string) $opts['embedding_model'] : '';
    $current_embed_provider = mxchat_onboarding_provider_from_embedding_model($current_embed_model);
    $current_instructions   = isset($opts['system_prompt_instructions']) ? (string) $opts['system_prompt_instructions'] : '';
    $kb_count               = mxchat_onboarding_kb_count();
    $show_on_site           = (isset($opts['append_to_body']) && $opts['append_to_body'] === 'on');

    // Credit steps that Settings already covers, so a configured site is not
    // walked through questions it has answered.
    $chat_ready  = ($current_chat_model !== '' && $current_chat_provider !== '' && !empty($key_state[$current_chat_provider]));
    $embed_ready = ($current_embed_model !== '' && $current_embed_provider !== '' && !empty($key_state[$current_embed_provider]));
    $credit      = array();
    if ($chat_ready && !$progress['chat_model'])                   $credit['chat_model'] = true;
    if ($embed_ready && !$progress['embedding_model'])             $credit['embedding_model'] = true;
    if (!$progress['behavior'] && !mxchat_onboarding_instructions_are_stock($current_instructions)) $credit['behavior'] = true;
    if (!$progress['knowledge_base'] && $kb_count > 0)             $credit['knowledge_base'] = true;
    if (!empty($credit)) {
        $progress = mxchat_onboarding_set_progress($credit);
    }

    // Four steps. Step 1 needs both the chat model and the knowledge model.
    $connected = ($progress['chat_model'] && $progress['embedding_model'] && $chat_ready);
    if (!$connected)                       $initial_step = 1;
    elseif (!$progress['knowledge_base'])  $initial_step = 2;
    elseif (!$progress['behavior'])        $initial_step = 3;
    elseif (!$progress['go_live'])         $initial_step = 4;
    else                                   $initial_step = 5; // finish screen

    // Provider tiles, in display order.
    $chat_providers = array();
    foreach (array_keys($meta) as $slug) {
        if (isset($catalog[$slug]) && !empty($catalog[$slug]['chat_models']) && empty($catalog[$slug]['disable_in_onboarding'])) {
            $chat_providers[] = $slug;
        }
    }
    foreach ($catalog as $slug => $entry) {
        if (!in_array($slug, $chat_providers, true) && !empty($entry['chat_models']) && empty($entry['disable_in_onboarding'])) {
            $chat_providers[] = $slug;
        }
    }
    $embed_providers = array();
    foreach (array('openai', 'gemini', 'voyage') as $slug) {
        if (isset($catalog[$slug]) && !empty($catalog[$slug]['embedding_models'])) {
            $embed_providers[] = $slug;
        }
    }
    $selected_provider = in_array($current_chat_provider, $chat_providers, true)
        ? $current_chat_provider
        : (isset($chat_providers[0]) ? $chat_providers[0] : '');

    $js_catalog = array();
    foreach ($catalog as $slug => $entry) {
        $js_catalog[$slug] = array(
            'label'       => $entry['label'],
            'chatModels'  => $entry['chat_models'],
            'embeds'      => !empty($entry['embedding_models']),
            'hasKey'      => $key_state[$slug],
            'keyUrl'      => isset($meta[$slug]['key_url']) ? $meta[$slug]['key_url'] : '',
        );
    }

    $embed_locked   = ($current_embed_provider !== '' && mxchat_onboarding_kb_is_seeded())
        || (isset($opts['custom_provider_for_embeddings']) && $opts['custom_provider_for_embeddings'] === 'on');
    $content_groups = mxchat_onboarding_content_choices();
    $presets        = mxchat_onboarding_role_presets();
    $site_name      = trim(wp_strip_all_tags(get_bloginfo('name')));
    $stock_intro    = __('Hello! How can I assist you today?', 'mxchat');
    $saved_intro    = isset($opts['intro_message']) ? trim(wp_strip_all_tags((string) $opts['intro_message'])) : '';
    // A site whose name is still its web address gets a plain greeting.
    $name_is_usable  = ($site_name !== '' && strlen($site_name) <= 40 && !preg_match('/^\S+\.\S+$/', $site_name));
    $suggested_intro = ($saved_intro !== '' && $saved_intro !== $stock_intro)
        ? $saved_intro
        : ($name_is_usable
            /* translators: %s = site name */
            ? sprintf(__('Hi! I\'m the %s assistant. How can I help?', 'mxchat'), $site_name)
            : __('Hi there! How can I help you today?', 'mxchat'));

    // Which role is selected when the step opens.
    $active_preset = 'helpful';
    if (!mxchat_onboarding_instructions_are_stock($current_instructions)) {
        $active_preset = 'custom';
        foreach ($presets as $preset_key => $preset) {
            if (trim($preset['text']) === trim($current_instructions)) {
                $active_preset = $preset_key;
            }
        }
    }
    $instructions_value = ($active_preset === 'custom') ? $current_instructions : $presets[$active_preset]['text'];

    $has_pro   = mxchat_onboarding_has_pro();
    $pro_offer = mxchat_onboarding_pro_offer();
    $pro_url   = class_exists('MxChat_Utils') && method_exists('MxChat_Utils', 'pro_url')
        ? MxChat_Utils::pro_url('onboarding-finish')
        : 'https://mxchat.ai/product/mxchat-pro/';

    $urls = array(
        'kb'          => admin_url('admin.php?page=mxchat-prompts'),
        'actions'     => admin_url('admin.php?page=mxchat-actions'),
        'transcripts' => admin_url('admin.php?page=mxchat-transcripts'),
        'apiKeys'     => admin_url('admin.php?page=mxchat-settings&tab=api-keys'),
        'display'     => admin_url('admin.php?page=mxchat-settings#chatbot-display'),
        'settings'    => admin_url('admin.php?page=mxchat-settings'),
        'pro'         => admin_url('admin.php?page=mxchat-activation'),
        'homepage'    => home_url('/'),
    );

    $steps_meta = array(
        1 => __('Connect', 'mxchat'),
        2 => __('Teach', 'mxchat'),
        3 => __('Personality', 'mxchat'),
        4 => __('Go live', 'mxchat'),
    );

    $wizard_config = array(
        'ajaxUrl'       => admin_url('admin-ajax.php'),
        'nonce'         => wp_create_nonce('mxchat_onboarding_nonce'),
        'importNonce'   => wp_create_nonce('mxchat_content_selector_nonce'),
        'dismissNonce'  => wp_create_nonce('mxchat_dismiss_onboarding'),
        'catalog'       => $js_catalog,
        'initialStep'   => (int) $initial_step,
        'progress'      => $progress,
        'provider'      => $selected_provider,
        // Until an AI is connected the saved model is only the install default,
        // so the picker starts on the provider's recommended model instead.
        'model'         => $chat_ready ? $current_chat_model : '',
        'embedProvider' => $current_embed_provider,
        'embedLocked'   => (bool) $embed_locked,
        'chatReady'     => (bool) $chat_ready,
        'showOnSite'    => (bool) $show_on_site,
        'kbCount'       => (int) $kb_count,
        'presets'       => array_map(function ($p) { return $p['text']; }, $presets),
        'urls'          => $urls,
        'strings'       => array(
            /* translators: %s = provider name, e.g. OpenAI */
            'apiKeyLabel'     => __('%s API key', 'mxchat'),
            /* translators: %s = provider name */
            'getKey'          => __('Get a key from %s', 'mxchat'),
            /* translators: %s = provider name */
            'keySaved'        => __('%s key saved', 'mxchat'),
            /* translators: %s = provider name, e.g. Anthropic Claude */
            'needsSecondKey'  => __('%s writes the replies. To read your pages, MxChat also needs a key from one of these.', 'mxchat'),
            /* translators: %s = provider name */
            'needsLockedKey'  => __('Your knowledge base was built with %s, so it needs that key too.', 'mxchat'),
            'recommended'     => __('Recommended', 'mxchat'),
            'connect'         => __('Connect', 'mxchat'),
            'continue'        => __('Continue', 'mxchat'),
            'skip'            => __('Skip for now', 'mxchat'),
            'checking'        => __('Checking your key', 'mxchat'),
            'saving'          => __('Saving', 'mxchat'),
            'saveError'       => __('That did not save. Check your connection and try again.', 'mxchat'),
            'show'            => __('Show', 'mxchat'),
            'hide'            => __('Hide', 'mxchat'),
            /* translators: %d = number of selected items */
            'teachOne'        => __('Teach it %d page', 'mxchat'),
            /* translators: %d = number of selected items */
            'teachMany'       => __('Teach it %d pages', 'mxchat'),
            'teachNone'       => __('Choose at least one page', 'mxchat'),
            /* translators: 1: number done, 2: total */
            'learning'        => __('Reading %1$d of %2$d', 'mxchat'),
            /* translators: %d = number of pages */
            'learnedOne'      => __('Done. Your chatbot has read %d page.', 'mxchat'),
            /* translators: %d = number of pages */
            'learnedMany'     => __('Done. Your chatbot has read %d pages.', 'mxchat'),
            /* translators: %d = number of pages that could not be read */
            'learnSkipped'    => __('%d could not be read and were skipped.', 'mxchat'),
            'learnNone'       => __('Nothing could be read. Check your key in Step 1, or skip this for now.', 'mxchat'),
            'rowLearned'      => __('Learned', 'mxchat'),
            'rowSkipped'      => __('Skipped', 'mxchat'),
            /* translators: %s = page title */
            'askAbout'        => __('Tell me about %s', 'mxchat'),
            'previewLocked'   => __('Waiting for your AI key', 'mxchat'),
            'previewLive'     => __('Live preview', 'mxchat'),
            'goLive'          => __('Go live', 'mxchat'),
            'finish'          => __('Finish setup', 'mxchat'),
            'copied'          => __('Copied', 'mxchat'),
            'copy'            => __('Copy', 'mxchat'),
            'liveTitle'       => __('Your chatbot is live.', 'mxchat'),
            'liveLede'        => __('Visitors can see it on every page of your site, starting now.', 'mxchat'),
            'readyTitle'      => __('Your chatbot is ready.', 'mxchat'),
            'readyLede'       => __('It is not on your site yet. Paste a shortcode where you want it, or switch it on for every page in Display settings.', 'mxchat'),
            'selectAll'       => __('Select all', 'mxchat'),
            'selectNone'      => __('Select none', 'mxchat'),
            /* translators: %s = provider name, e.g. OpenAI */
            'keyMissing'      => __('Paste your %s API key to continue.', 'mxchat'),
            'askGeneric1'     => __('What can you help me with?', 'mxchat'),
            'askGeneric2'     => __('What is this site about?', 'mxchat'),
        ),
    );
    ?>
    <div class="mxch-onboarding-wrapper mxch-onboarding-wizard-wrapper">
        <main class="mxch-content">
            <div class="mxch-ob" id="mxch-onboarding-wizard" data-step="<?php echo (int) $initial_step; ?>">

                <header class="mxch-ob-top">
                    <div class="mxch-ob-brand">
                        <span class="mxch-ob-brand-name"><?php esc_html_e('MxChat setup', 'mxchat'); ?></span>
                    </div>
                    <ol class="mxch-ob-steps" aria-label="<?php esc_attr_e('Setup steps', 'mxchat'); ?>">
                        <?php foreach ($steps_meta as $num => $label): ?>
                            <li class="mxch-ob-steps-item">
                                <button type="button" class="mxch-ob-stepbtn" data-ob-goto="<?php echo (int) $num; ?>" disabled>
                                    <span class="mxch-ob-stepnum" aria-hidden="true">
                                        <span class="mxch-ob-stepnum-text"><?php echo (int) $num; ?></span>
                                        <?php echo mxchat_onboarding_icon('check', 12); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                                    </span>
                                    <span class="mxch-ob-steplabel"><?php echo esc_html($label); ?></span>
                                </button>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                    <button type="button" class="mxch-ob-exit" data-ob-exit><?php esc_html_e('Exit setup', 'mxchat'); ?></button>
                </header>

                <div class="mxch-ob-body">
                    <div class="mxch-ob-main">

                        <!-- STEP 1: connect an AI -->
                        <section class="mxch-ob-step" data-ob-step="1" hidden>
                            <p class="mxch-ob-kicker"><?php esc_html_e('Step 1 of 4', 'mxchat'); ?></p>
                            <h1 class="mxch-ob-title" tabindex="-1"><?php esc_html_e('Connect your AI', 'mxchat'); ?></h1>
                            <p class="mxch-ob-lede"><?php esc_html_e('MxChat runs on your own AI account, so there are no MxChat message fees. Pick a provider and paste its key.', 'mxchat'); ?></p>

                            <fieldset class="mxch-ob-field">
                                <legend class="mxch-ob-label"><?php esc_html_e('Provider', 'mxchat'); ?></legend>
                                <div class="mxch-ob-providers">
                                    <?php foreach ($chat_providers as $index => $slug): ?>
                                        <label class="mxch-ob-provider">
                                            <input type="radio" name="mxch-ob-provider" value="<?php echo esc_attr($slug); ?>" <?php checked($selected_provider, $slug); ?> />
                                            <span class="mxch-ob-provider-body">
                                                <span class="mxch-ob-provider-name">
                                                    <?php echo esc_html($catalog[$slug]['label']); ?>
                                                    <?php if ($index === 0): ?>
                                                        <span class="mxch-ob-tag"><?php esc_html_e('Recommended', 'mxchat'); ?></span>
                                                    <?php endif; ?>
                                                </span>
                                                <?php if (!empty($meta[$slug]['blurb'])): ?>
                                                    <span class="mxch-ob-provider-desc"><?php echo esc_html($meta[$slug]['blurb']); ?></span>
                                                <?php endif; ?>
                                            </span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                                <p class="mxch-ob-hint"><?php echo wp_kses(sprintf(
                                    /* translators: %s = link to API Keys settings */
                                    __('Using OpenRouter or your own endpoint? Set it up in %s.', 'mxchat'),
                                    '<a href="' . esc_url($urls['apiKeys']) . '">' . esc_html__('Settings, API Keys', 'mxchat') . '</a>'
                                ), array('a' => array('href' => array()))); ?></p>
                            </fieldset>

                            <div class="mxch-ob-field" data-ob-keyfield="chat">
                                <div class="mxch-ob-labelrow">
                                    <label class="mxch-ob-label" for="mxch-ob-key" data-ob-keylabel></label>
                                    <a class="mxch-ob-getkey" href="#" target="_blank" rel="noopener noreferrer" data-ob-getkey>
                                        <span data-ob-getkey-text></span>
                                        <?php echo mxchat_onboarding_icon('external', 13); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                                    </a>
                                </div>
                                <div class="mxch-ob-keysaved" data-ob-keysaved hidden>
                                    <span class="mxch-ob-keysaved-mark"><?php echo mxchat_onboarding_icon('check', 14); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
                                    <span data-ob-keysaved-text></span>
                                    <button type="button" class="mxch-ob-linkbtn" data-ob-replacekey><?php esc_html_e('Replace', 'mxchat'); ?></button>
                                </div>
                                <div class="mxch-ob-inputwrap" data-ob-keyinput>
                                    <input type="password" id="mxch-ob-key" class="mxch-ob-input" autocomplete="off" spellcheck="false" data-lpignore="true" data-1p-ignore placeholder="<?php esc_attr_e('Paste your key here', 'mxchat'); ?>" />
                                    <button type="button" class="mxch-ob-reveal" data-ob-reveal="mxch-ob-key" aria-pressed="false"><?php esc_html_e('Show', 'mxchat'); ?></button>
                                </div>
                                <p class="mxch-ob-hint"><?php esc_html_e('Your key is stored on this site only. It is sent to your AI provider and nowhere else.', 'mxchat'); ?></p>
                                <p class="mxch-ob-error" data-ob-error="key" role="alert" hidden></p>
                            </div>

                            <div class="mxch-ob-field">
                                <label class="mxch-ob-label" for="mxch-ob-model"><?php esc_html_e('Model', 'mxchat'); ?></label>
                                <div class="mxch-ob-selectwrap">
                                    <select id="mxch-ob-model" class="mxch-ob-select"></select>
                                </div>
                                <p class="mxch-ob-hint"><?php esc_html_e('The recommended model is a good balance of quality, speed and cost. You can change it any time.', 'mxchat'); ?></p>
                            </div>

                            <div class="mxch-ob-field mxch-ob-second" data-ob-embed hidden>
                                <p class="mxch-ob-label"><?php esc_html_e('One more key, for the knowledge base', 'mxchat'); ?></p>
                                <p class="mxch-ob-second-why" data-ob-embed-why></p>
                                <div class="mxch-ob-segment" role="radiogroup" aria-label="<?php esc_attr_e('Knowledge base provider', 'mxchat'); ?>" data-ob-embed-choices>
                                    <?php foreach ($embed_providers as $index => $slug): ?>
                                        <label class="mxch-ob-segment-item">
                                            <input type="radio" name="mxch-ob-embed-provider" value="<?php echo esc_attr($slug); ?>" <?php checked($index, 0); ?> />
                                            <span><?php echo esc_html($catalog[$slug]['label']); ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                                <div class="mxch-ob-labelrow">
                                    <label class="mxch-ob-label mxch-ob-label-sub" for="mxch-ob-embed-key" data-ob-embed-keylabel></label>
                                    <a class="mxch-ob-getkey" href="#" target="_blank" rel="noopener noreferrer" data-ob-embed-getkey>
                                        <span data-ob-embed-getkey-text></span>
                                        <?php echo mxchat_onboarding_icon('external', 13); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                                    </a>
                                </div>
                                <div class="mxch-ob-inputwrap">
                                    <input type="password" id="mxch-ob-embed-key" class="mxch-ob-input" autocomplete="off" spellcheck="false" data-lpignore="true" data-1p-ignore placeholder="<?php esc_attr_e('Paste your key here', 'mxchat'); ?>" />
                                    <button type="button" class="mxch-ob-reveal" data-ob-reveal="mxch-ob-embed-key" aria-pressed="false"><?php esc_html_e('Show', 'mxchat'); ?></button>
                                </div>
                                <p class="mxch-ob-error" data-ob-error="embed_key" role="alert" hidden></p>
                            </div>

                            <p class="mxch-ob-error" data-ob-error="connect" role="alert" hidden></p>

                            <div class="mxch-ob-actions">
                                <button type="button" class="mxch-ob-btn mxch-ob-btn-primary" data-ob-connect>
                                    <span data-ob-btntext><?php esc_html_e('Connect', 'mxchat'); ?></span>
                                </button>
                            </div>
                        </section>

                        <!-- STEP 2: teach it the site -->
                        <section class="mxch-ob-step" data-ob-step="2" hidden>
                            <p class="mxch-ob-kicker"><?php esc_html_e('Step 2 of 4', 'mxchat'); ?></p>
                            <h1 class="mxch-ob-title" tabindex="-1"><?php esc_html_e('Teach it your site', 'mxchat'); ?></h1>
                            <p class="mxch-ob-lede"><?php esc_html_e('Choose what your chatbot should read. It answers from these pages instead of guessing.', 'mxchat'); ?></p>

                            <?php if (empty($content_groups)): ?>
                                <div class="mxch-ob-empty">
                                    <p><?php esc_html_e('This site has no published pages yet. Skip this for now and add content later under Knowledge.', 'mxchat'); ?></p>
                                </div>
                            <?php else: ?>
                                <div class="mxch-ob-content" data-ob-content>
                                    <?php foreach ($content_groups as $group): ?>
                                        <div class="mxch-ob-group">
                                            <div class="mxch-ob-group-head">
                                                <span class="mxch-ob-group-name"><?php echo esc_html($group['label']); ?></span>
                                                <button type="button" class="mxch-ob-linkbtn" data-ob-toggle-group><?php esc_html_e('Select all', 'mxchat'); ?></button>
                                            </div>
                                            <ul class="mxch-ob-list">
                                                <?php foreach ($group['items'] as $item): ?>
                                                    <li class="mxch-ob-row<?php echo $item['learned'] ? ' is-learned' : ''; ?>" data-ob-row="<?php echo (int) $item['id']; ?>">
                                                        <label class="mxch-ob-check">
                                                            <input type="checkbox" value="<?php echo (int) $item['id']; ?>" data-ob-title="<?php echo esc_attr($item['title']); ?>" <?php checked($group['checked'] && !$item['learned']); ?> <?php disabled($item['learned']); ?> />
                                                            <span class="mxch-ob-check-box" aria-hidden="true"><?php echo mxchat_onboarding_icon('check', 12); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
                                                            <span class="mxch-ob-check-text"><?php echo esc_html($item['title']); ?><?php if (!empty($item['home'])): ?> <span class="mxch-ob-muted"><?php esc_html_e('Home page', 'mxchat'); ?></span><?php endif; ?></span>
                                                        </label>
                                                        <span class="mxch-ob-row-state" data-ob-rowstate aria-live="polite"><?php echo $item['learned'] ? esc_html__('Learned', 'mxchat') : ''; ?></span>
                                                    </li>
                                                <?php endforeach; ?>
                                            </ul>
                                        </div>
                                    <?php endforeach; ?>
                                </div>

                                <div class="mxch-ob-progress" data-ob-progress hidden>
                                    <div class="mxch-ob-progress-track"><div class="mxch-ob-progress-fill" data-ob-progress-fill></div></div>
                                    <p class="mxch-ob-progress-text" data-ob-progress-text aria-live="polite"></p>
                                </div>
                                <p class="mxch-ob-success" data-ob-learn-done role="status" hidden></p>
                                <p class="mxch-ob-error" data-ob-error="learn" role="alert" hidden></p>
                            <?php endif; ?>

                            <p class="mxch-ob-hint"><?php echo wp_kses(sprintf(
                                /* translators: %s = link to the Knowledge page */
                                __('Reading pages uses a small amount of your AI credit. PDFs, sitemaps and everything else can be added later under %s.', 'mxchat'),
                                '<a href="' . esc_url($urls['kb']) . '">' . esc_html__('Knowledge', 'mxchat') . '</a>'
                            ), array('a' => array('href' => array()))); ?></p>

                            <div class="mxch-ob-actions">
                                <?php if (!empty($content_groups)): ?>
                                    <button type="button" class="mxch-ob-btn mxch-ob-btn-primary" data-ob-learn>
                                        <span data-ob-btntext></span>
                                    </button>
                                <?php endif; ?>
                                <button type="button" class="mxch-ob-btn mxch-ob-btn-primary" data-ob-learn-continue hidden><?php esc_html_e('Continue', 'mxchat'); ?></button>
                                <button type="button" class="mxch-ob-btn mxch-ob-btn-quiet" data-ob-learn-skip><?php esc_html_e('Skip for now', 'mxchat'); ?></button>
                                <button type="button" class="mxch-ob-btn mxch-ob-btn-quiet mxch-ob-back" data-ob-back><?php esc_html_e('Back', 'mxchat'); ?></button>
                            </div>
                        </section>

                        <!-- STEP 3: personality -->
                        <section class="mxch-ob-step" data-ob-step="3" hidden>
                            <p class="mxch-ob-kicker"><?php esc_html_e('Step 3 of 4', 'mxchat'); ?></p>
                            <h1 class="mxch-ob-title" tabindex="-1"><?php esc_html_e('Give it a personality', 'mxchat'); ?></h1>
                            <p class="mxch-ob-lede"><?php esc_html_e('Set how it greets visitors and what kind of help it gives. Watch the preview change as you type.', 'mxchat'); ?></p>

                            <div class="mxch-ob-field">
                                <label class="mxch-ob-label" for="mxch-ob-intro"><?php esc_html_e('First message', 'mxchat'); ?></label>
                                <input type="text" id="mxch-ob-intro" class="mxch-ob-input" maxlength="300" value="<?php echo esc_attr($suggested_intro); ?>" />
                            </div>

                            <fieldset class="mxch-ob-field">
                                <legend class="mxch-ob-label"><?php esc_html_e('Role', 'mxchat'); ?></legend>
                                <div class="mxch-ob-roles">
                                    <?php foreach ($presets as $preset_key => $preset): ?>
                                        <label class="mxch-ob-role">
                                            <input type="radio" name="mxch-ob-role" value="<?php echo esc_attr($preset_key); ?>" <?php checked($active_preset, $preset_key); ?> />
                                            <span class="mxch-ob-role-body">
                                                <span class="mxch-ob-role-name"><?php echo esc_html($preset['title']); ?></span>
                                                <span class="mxch-ob-role-desc"><?php echo esc_html($preset['desc']); ?></span>
                                            </span>
                                        </label>
                                    <?php endforeach; ?>
                                    <label class="mxch-ob-role">
                                        <input type="radio" name="mxch-ob-role" value="custom" <?php checked($active_preset, 'custom'); ?> />
                                        <span class="mxch-ob-role-body">
                                            <span class="mxch-ob-role-name"><?php esc_html_e('My own', 'mxchat'); ?></span>
                                            <span class="mxch-ob-role-desc"><?php esc_html_e('Write the instructions yourself.', 'mxchat'); ?></span>
                                        </span>
                                    </label>
                                </div>
                            </fieldset>

                            <div class="mxch-ob-field">
                                <label class="mxch-ob-label" for="mxch-ob-instructions"><?php esc_html_e('Instructions', 'mxchat'); ?></label>
                                <textarea id="mxch-ob-instructions" class="mxch-ob-textarea" rows="6"><?php echo esc_textarea($instructions_value); ?></textarea>
                                <p class="mxch-ob-hint"><?php esc_html_e('This is what your chatbot is told before every conversation. Edit it freely, here or later under Settings, Behavior.', 'mxchat'); ?></p>
                            </div>

                            <p class="mxch-ob-error" data-ob-error="behavior" role="alert" hidden></p>

                            <div class="mxch-ob-actions">
                                <button type="button" class="mxch-ob-btn mxch-ob-btn-primary" data-ob-behavior>
                                    <span data-ob-btntext><?php esc_html_e('Continue', 'mxchat'); ?></span>
                                </button>
                                <button type="button" class="mxch-ob-btn mxch-ob-btn-quiet mxch-ob-back" data-ob-back><?php esc_html_e('Back', 'mxchat'); ?></button>
                            </div>
                        </section>

                        <!-- STEP 4: go live -->
                        <section class="mxch-ob-step" data-ob-step="4" hidden>
                            <p class="mxch-ob-kicker"><?php esc_html_e('Step 4 of 4', 'mxchat'); ?></p>
                            <h1 class="mxch-ob-title" tabindex="-1"><?php esc_html_e('Put it on your site', 'mxchat'); ?></h1>
                            <p class="mxch-ob-lede"><?php esc_html_e('Try a few questions in the preview first. When you are happy with the answers, choose where visitors will find it.', 'mxchat'); ?></p>

                            <fieldset class="mxch-ob-field">
                                <legend class="mxch-ob-label"><?php esc_html_e('Where it appears', 'mxchat'); ?></legend>
                                <div class="mxch-ob-roles mxch-ob-roles-stack">
                                    <label class="mxch-ob-role">
                                        <input type="radio" name="mxch-ob-display" value="everywhere" checked />
                                        <span class="mxch-ob-role-body">
                                            <span class="mxch-ob-role-name"><?php esc_html_e('On every page', 'mxchat'); ?> <span class="mxch-ob-tag"><?php esc_html_e('Recommended', 'mxchat'); ?></span></span>
                                            <span class="mxch-ob-role-desc"><?php esc_html_e('A chat button in the bottom corner of your whole site.', 'mxchat'); ?></span>
                                        </span>
                                    </label>
                                    <label class="mxch-ob-role">
                                        <input type="radio" name="mxch-ob-display" value="manual" />
                                        <span class="mxch-ob-role-body">
                                            <span class="mxch-ob-role-name"><?php esc_html_e('Only where I place it', 'mxchat'); ?></span>
                                            <span class="mxch-ob-role-desc"><?php esc_html_e('Paste a shortcode into the pages you choose.', 'mxchat'); ?></span>
                                        </span>
                                    </label>
                                </div>
                            </fieldset>

                            <div class="mxch-ob-shortcodes" data-ob-shortcodes hidden>
                                <?php
                                $shortcodes = array(
                                    '[mxchat_chatbot floating="yes"]' => __('Floating button in the corner', 'mxchat'),
                                    '[mxchat_chatbot floating="no"]'  => __('Chat window inside the page', 'mxchat'),
                                );
                                foreach ($shortcodes as $code => $caption): ?>
                                    <div class="mxch-ob-shortcode">
                                        <span class="mxch-ob-shortcode-caption"><?php echo esc_html($caption); ?></span>
                                        <span class="mxch-ob-shortcode-row">
                                            <code><?php echo esc_html($code); ?></code>
                                            <button type="button" class="mxch-ob-copy" data-ob-copy="<?php echo esc_attr($code); ?>">
                                                <?php echo mxchat_onboarding_icon('copy', 14); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                                                <span data-ob-copytext><?php esc_html_e('Copy', 'mxchat'); ?></span>
                                            </button>
                                        </span>
                                    </div>
                                <?php endforeach; ?>
                            </div>

                            <p class="mxch-ob-error" data-ob-error="golive" role="alert" hidden></p>

                            <div class="mxch-ob-actions">
                                <button type="button" class="mxch-ob-btn mxch-ob-btn-primary" data-ob-golive>
                                    <span data-ob-btntext><?php esc_html_e('Go live', 'mxchat'); ?></span>
                                </button>
                                <button type="button" class="mxch-ob-btn mxch-ob-btn-quiet mxch-ob-back" data-ob-back><?php esc_html_e('Back', 'mxchat'); ?></button>
                            </div>
                        </section>

                        <!-- FINISH -->
                        <section class="mxch-ob-step mxch-ob-finish" data-ob-step="5" hidden>
                            <span class="mxch-ob-finish-mark"><?php echo mxchat_onboarding_icon('check', 22); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
                            <h1 class="mxch-ob-title" tabindex="-1" data-ob-finish-title><?php echo esc_html($show_on_site ? $wizard_config['strings']['liveTitle'] : $wizard_config['strings']['readyTitle']); ?></h1>
                            <p class="mxch-ob-lede" data-ob-finish-lede><?php echo esc_html($show_on_site ? $wizard_config['strings']['liveLede'] : $wizard_config['strings']['readyLede']); ?></p>

                            <div class="mxch-ob-actions mxch-ob-actions-finish">
                                <a class="mxch-ob-btn mxch-ob-btn-primary" href="<?php echo esc_url($urls['homepage']); ?>" target="_blank" rel="noopener noreferrer" data-ob-viewsite>
                                    <?php esc_html_e('See it on my site', 'mxchat'); ?>
                                    <?php echo mxchat_onboarding_icon('external', 14); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                                </a>
                                <a class="mxch-ob-btn mxch-ob-btn-quiet" href="<?php echo esc_url($urls['settings']); ?>"><?php esc_html_e('Go to settings', 'mxchat'); ?></a>
                            </div>

                            <ul class="mxch-ob-next">
                                <li>
                                    <a href="<?php echo esc_url($urls['display']); ?>">
                                        <span class="mxch-ob-next-icon"><?php echo mxchat_onboarding_icon('sliders', 16); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
                                        <span class="mxch-ob-next-text"><strong><?php esc_html_e('Change how it looks', 'mxchat'); ?></strong><span><?php esc_html_e('Colours, title, position and which pages show it.', 'mxchat'); ?></span></span>
                                    </a>
                                </li>
                                <li>
                                    <a href="<?php echo esc_url($urls['kb']); ?>">
                                        <span class="mxch-ob-next-icon"><?php echo mxchat_onboarding_icon('book', 16); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
                                        <span class="mxch-ob-next-text"><strong><?php esc_html_e('Teach it more', 'mxchat'); ?></strong><span><?php esc_html_e('Add PDFs, a sitemap, or the rest of your content.', 'mxchat'); ?></span></span>
                                    </a>
                                </li>
                                <li>
                                    <a href="<?php echo esc_url($urls['transcripts']); ?>">
                                        <span class="mxch-ob-next-icon"><?php echo mxchat_onboarding_icon('chat', 16); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
                                        <span class="mxch-ob-next-text"><strong><?php esc_html_e('Read the conversations', 'mxchat'); ?></strong><span><?php esc_html_e('See what visitors ask and how it answers.', 'mxchat'); ?></span></span>
                                    </a>
                                </li>
                            </ul>
                        </section>
                    </div>

                    <!-- LIVE PREVIEW: the real chatbot, usable as soon as a key is saved -->
                    <aside class="mxch-ob-preview" data-ob-preview data-state="<?php echo $chat_ready ? 'live' : 'locked'; ?>" aria-label="<?php esc_attr_e('Chatbot preview', 'mxchat'); ?>">
                        <div class="mxch-ob-preview-head">
                            <span class="mxch-ob-preview-dot" aria-hidden="true"></span>
                            <span class="mxch-ob-preview-title" data-ob-preview-title><?php echo esc_html($chat_ready ? $wizard_config['strings']['previewLive'] : $wizard_config['strings']['previewLocked']); ?></span>
                        </div>
                        <div class="mxch-ob-preview-stage">
                            <div class="mxch-testing-chatbot-scope mxch-ob-chat" data-ob-chat<?php echo $chat_ready ? '' : ' inert'; ?>>
                                <?php echo do_shortcode('[mxchat_chatbot floating="no" bot_id="testing"]'); ?>
                            </div>
                            <div class="mxch-ob-veil" data-ob-veil>
                                <span class="mxch-ob-veil-icon"><?php echo mxchat_onboarding_icon('chat', 22); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
                                <p class="mxch-ob-veil-title"><?php esc_html_e('Your chatbot wakes up here', 'mxchat'); ?></p>
                                <p class="mxch-ob-veil-text"><?php esc_html_e('Connect an AI and you can talk to it straight away.', 'mxchat'); ?></p>
                            </div>
                        </div>
                        <div class="mxch-ob-suggest" data-ob-suggest hidden>
                            <span class="mxch-ob-suggest-label"><?php esc_html_e('Try asking', 'mxchat'); ?></span>
                            <div class="mxch-ob-suggest-chips" data-ob-suggest-chips></div>
                        </div>
                        <p class="mxch-ob-preview-note"><?php esc_html_e('This is your real chatbot. What you see here is what visitors get.', 'mxchat'); ?></p>
                    </aside>
                </div>

                <!-- PRO: shown on the finish screen only -->
                <section class="mxch-ob-pro" data-ob-pro hidden aria-labelledby="mxch-ob-pro-title">
                    <?php if ($has_pro): ?>
                        <div class="mxch-ob-pro-head">
                            <p class="mxch-ob-pro-label"><?php esc_html_e('MxChat Pro', 'mxchat'); ?></p>
                            <h2 class="mxch-ob-pro-title" id="mxch-ob-pro-title"><?php esc_html_e('Your Pro licence is active', 'mxchat'); ?></h2>
                            <p class="mxch-ob-pro-lede"><?php esc_html_e('Every add-on is included. Install the ones you want and they switch on here.', 'mxchat'); ?></p>
                        </div>
                        <div class="mxch-ob-pro-cta">
                            <a class="mxch-ob-btn mxch-ob-btn-ink" href="<?php echo esc_url($urls['pro']); ?>"><?php esc_html_e('Choose add-ons', 'mxchat'); ?></a>
                        </div>
                    <?php else: ?>
                        <div class="mxch-ob-pro-head">
                            <p class="mxch-ob-pro-label"><?php esc_html_e('MxChat Pro', 'mxchat'); ?></p>
                            <h2 class="mxch-ob-pro-title" id="mxch-ob-pro-title"><?php echo esc_html($pro_offer['title']); ?></h2>
                            <p class="mxch-ob-pro-lede"><?php echo esc_html($pro_offer['lede']); ?></p>
                        </div>
                        <ul class="mxch-ob-pro-list">
                            <?php foreach ($pro_offer['features'] as $feature): ?>
                                <li>
                                    <span class="mxch-ob-pro-icon"><?php echo mxchat_onboarding_icon($feature['icon'], 18); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
                                    <span class="mxch-ob-pro-text"><strong><?php echo esc_html($feature['title']); ?></strong><span><?php echo esc_html($feature['desc']); ?></span></span>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                        <div class="mxch-ob-pro-cta">
                            <a class="mxch-ob-btn mxch-ob-btn-ink" href="<?php echo esc_url($pro_url); ?>" target="_blank" rel="noopener noreferrer">
                                <?php esc_html_e('See MxChat Pro', 'mxchat'); ?>
                                <?php echo mxchat_onboarding_icon('external', 14); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                            </a>
                            <p class="mxch-ob-pro-terms"><?php esc_html_e('One payment. Every add-on. No subscription.', 'mxchat'); ?></p>
                        </div>
                    <?php endif; ?>
                </section>

                <footer class="mxch-ob-foot">
                    <span><?php esc_html_e('Need a hand?', 'mxchat'); ?></span>
                    <a href="https://mxchat.ai/documentation-bot/" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Ask the docs bot', 'mxchat'); ?></a>
                    <a href="https://wordpress.org/support/plugin/mxchat-basic/" target="_blank" rel="noopener noreferrer"><?php esc_html_e('Open a support ticket', 'mxchat'); ?></a>
                </footer>
            </div>
        </main>
    </div>

    <script>
        window.MxChatOnboardingWizard = <?php echo wp_json_encode($wizard_config); ?>;
    </script>
    <?php
}
