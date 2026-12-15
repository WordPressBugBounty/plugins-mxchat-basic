<?php
/**
 * File: admin/class-knowledge-manager.php
 * 
 * Handles all knowledge base content processing for MxChat
 * Including PDF, sitemap, content processing, and WordPress post management
 */
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

class MxChat_Knowledge_Manager {

    private $options;

    // Post IDs whose vectors were already deleted by mxchat_handle_status_transition this
    // request, so the transient-based branch in mxchat_handle_post_update can skip the
    // redundant (idempotent but network-visible) second deletion.
    private $transition_deleted_posts = array();

    // Post IDs already INDEXED by mxchat_handle_status_transition's arrival edge this
    // request. Normal editor publishes fire transition_post_status first, then
    // post_updated — without this guard every editor publish would embed twice.
    private $transition_indexed_posts = array();

    // Post IDs core has announced an in-flight UPDATE for. pre_post_update fires only
    // inside wp_insert_post's update branch and always before wp_transition_post_status,
    // so this is an exact "a post_updated is coming later this request" signal — which is
    // what makes it safe to arm transition_indexed_posts (plan a664f3).
    private $pending_post_update = array();

    // Synced patterns whose text changed this request, waiting for the shutdown re-sync of
    // the pages that use them (plan 3f95de): pattern id => $index_seq when it changed.
    private $pattern_resync_queue = array();
    private $pattern_resync_hooked = false;

    // Synced patterns force-deleted this request whose pages were looked up while the pattern
    // still existed (plan 171aa2): pattern id => post ids, for the shutdown re-sync.
    private $pattern_resync_captured = array();

    // Synced patterns changed this request on a large site (plan 171aa2): pattern id => array(job
    // revision, $index_seq when it changed). Their job and event are written; at shutdown a short
    // look may find that only a handful of pages use the pattern, which are then re-synced at once.
    private $pattern_resync_look = array();

    // Post id => $index_seq of its last auto-sync write this request, so a page written
    // AFTER a pattern changed (it already carries the new text) is not embedded again by
    // that pattern's re-sync, while a page written BEFORE it still is (plan 3f95de).
    private $indexed_in_request = array();
    private $index_seq = 0;

    // When this request's batches of the synced-pattern cron re-sync stop starting pages
    // (M6): set by the first batch, shared by every pattern's batch in the same request.
    private $pattern_resync_until = null;

    // Post id => true when this request saw the post's entry under its previous address just
    // before a slug change removed it, so "Keep imported entries up to date only" still
    // treats the post as imported when it is written under the new address (plan 9dd0da).
    private $existing_only_known = array();

    // Post id => what the rendered-page fallback fetched (plan c26d40), kept only while the
    // Re-import tool builds one entry's routes, so a page is fetched once, not once per route.
    // Null at every other time: a later save in the same process fetches the page again.
    private $rendered_page_memo = null;

    // The queue item in this request's hands, so that the shutdown handler can write down why the
    // request died (plan 2704af); null when there is none. The block of memory is let go first, so
    // the handler can still work after an out of memory error.
    private $queue_item_run = null;
    private $queue_item_reserve = null;
    private $queue_item_hooked = false;

    /**
     * Constructor - Register hooks for content processing
     */
public function __construct() {
    $this->options = get_option('mxchat_options', array());
    $this->mxchat_init_hooks();
    
    $this->mxchat_init_role_hooks();
}
    
/**
 * Initialize WordPress hooks for content processing
 *
 */
private function mxchat_init_hooks() {
    // Admin post handlers for form submissions
    add_action('admin_post_mxchat_submit_content', array($this, 'mxchat_handle_content_submission'));
    add_action('admin_post_mxchat_submit_sitemap', array($this, 'mxchat_handle_sitemap_submission'));
    add_action('admin_post_mxchat_submit_pdf_file', array($this, 'mxchat_handle_pdf_file_submission'));
    add_action('admin_post_mxchat_submit_document_file', array($this, 'mxchat_handle_document_file_submission'));
    add_action('admin_post_mxchat_submit_youtube', array($this, 'mxchat_handle_youtube_submission'));
    add_action('admin_post_mxchat_stop_processing', array($this, 'mxchat_stop_processing'));
    
    // AJAX handlers for real-time processing and status updates
    add_action('wp_ajax_mxchat_get_status_updates', array($this, 'mxchat_ajax_get_status_updates'));
    add_action('wp_ajax_mxchat_dismiss_completed_status', array($this, 'mxchat_ajax_dismiss_completed_status'));
    add_action('wp_ajax_mxchat_get_content_list', array($this, 'ajax_mxchat_get_content_list'));
    add_action('wp_ajax_mxchat_count_indexed_words', array($this, 'ajax_mxchat_count_indexed_words'));
    add_action('wp_ajax_mxchat_process_selected_content', array($this, 'ajax_mxchat_process_selected_content'));
    add_action('wp_ajax_mxchat_save_inline_prompt', array($this, 'mxchat_save_inline_prompt'));
    add_action('admin_post_mxchat_delete_pinecone_prompt', array($this, 'mxchat_handle_pinecone_prompt_delete'));
    add_action('wp_ajax_mxchat_delete_pinecone_prompt', array($this, 'ajax_mxchat_delete_pinecone_prompt'));
    add_action('wp_ajax_mxchat_delete_chunks_by_url', array($this, 'ajax_mxchat_delete_chunks_by_url'));
    add_action('wp_ajax_mxchat_delete_wordpress_prompt', array($this, 'ajax_mxchat_delete_wordpress_prompt'));
    add_action('wp_ajax_mxchat_bulk_delete_knowledge', array($this, 'ajax_mxchat_bulk_delete_knowledge'));
    add_action('wp_ajax_mxchat_update_role_restriction', array($this, 'ajax_mxchat_update_role_restriction'));
    
    //   Queue-based processing AJAX handlers
    add_action('wp_ajax_mxchat_get_next_queue_item', array($this, 'ajax_mxchat_get_next_queue_item'));
    add_action('wp_ajax_mxchat_process_queue_item', array($this, 'ajax_mxchat_process_queue_item'));
    add_action('wp_ajax_mxchat_get_queue_status', array($this, 'ajax_mxchat_get_queue_status'));
    add_action('wp_ajax_mxchat_clear_queue', array($this, 'ajax_mxchat_clear_queue'));
    add_action('wp_ajax_mxchat_retry_failed', array($this, 'ajax_mxchat_retry_failed'));
    add_action('wp_ajax_mxchat_get_recent_entries', array($this, 'ajax_mxchat_get_recent_entries'));
    add_action('wp_ajax_mxchat_detect_sitemaps', array($this, 'ajax_mxchat_detect_sitemaps'));
    add_action('wp_ajax_mxchat_refresh_pinecone_entries', array($this, 'ajax_mxchat_refresh_pinecone_entries'));
    add_action('wp_ajax_mxchat_paginate_entries', array($this, 'ajax_mxchat_paginate_entries'));
    add_action('wp_ajax_mxchat_get_entry_content', array($this, 'ajax_mxchat_get_entry_content'));
    add_action('wp_ajax_mxchat_save_entry_content', array($this, 'ajax_mxchat_save_entry_content'));
    add_action('wp_ajax_mxchat_inspect_entry', array($this, 'ajax_mxchat_inspect_entry'));

    // WordPress post management hooks
    add_action('pre_post_update', array($this, 'mxchat_store_pre_update_status'), 10, 2);
    add_action('post_updated', array($this, 'mxchat_handle_post_update'), 10, 3);
    add_action('post_updated', array($this, 'mxchat_handle_pattern_update'), 10, 3);
    add_action('transition_post_status', array($this, 'mxchat_handle_pattern_unpublish'), 10, 3);
    add_action('before_delete_post', array($this, 'mxchat_handle_pattern_delete'), 10, 2);
    add_action('mxchat_pattern_resync', array($this, 'mxchat_run_pattern_resync_batch'));
    // The knowledge base's own read of a published page (plan c26d40) is kept out of page
    // caches: every read carries a unique cache-busting argument, so a cached copy would
    // never be served again and would only fill the cache.
    add_action('init', array($this, 'mxchat_rendered_fetch_no_cache'), 1);
    add_action('before_delete_post', array($this, 'mxchat_handle_post_delete'));
    add_action('wp_trash_post', array($this, 'mxchat_handle_post_delete'));
    // Authoritative unpublish detection: core hands this hook the REAL previous status, so
    // removal no longer depends on the mxchat_prev_status_* transients (evictable by persistent
    // object caches, never written by paths that bypass wp_update_post, e.g. plugins flipping
    // post_status directly and calling wp_transition_post_status themselves).
    add_action('transition_post_status', array($this, 'mxchat_handle_status_transition'), 10, 3);

    // Media-library attachments (plan 01010a). Attachments never reach the post
    // hooks above in a usable state — post_updated fires but post_status is
    // 'inherit', not 'publish', so the indexing branch always returns early — and
    // wp_delete_attachment() fires ONLY 'delete_attachment' (wp_delete_post()
    // delegates to it before its own before_delete_post), so the post-delete
    // handler never sees one. Both paths therefore need their own hook, and both
    // are gated on the SAME 'mxchat_auto_sync_attachment' toggle the Advanced
    // Custom Post Sync Settings list already renders for Media.
    add_action('add_attachment', array($this, 'mxchat_handle_attachment_change'));
    add_action('edit_attachment', array($this, 'mxchat_handle_attachment_change'));
    add_action('delete_attachment', array($this, 'mxchat_handle_attachment_delete'));

    // ACF hook - fires AFTER ACF fields are saved, ensuring ACF data is available
    // Priority 20 to run after ACF's own save (which runs at priority 10)
    add_action('acf/save_post', array($this, 'mxchat_handle_acf_save'), 20);

    // One-time cleanup for vectors orphaned by unpublishes that predate the
    // transition_post_status handler (plan 816fb1): wp mxchat prune-unpublished
    if (defined('WP_CLI') && WP_CLI) {
        WP_CLI::add_command('mxchat prune-unpublished', array($this, 'cli_prune_unpublished'));
        // In-place repair for RTL KB rows imported in visual order before the
        // 32bf9e normalizer existed: wp mxchat rtl-repair (plan d1e6f7)
        WP_CLI::add_command('mxchat rtl-repair', array($this, 'cli_rtl_repair'));
        // One command for the entries that five import fixes left behind:
        // wp mxchat kb-reimport (plan 89739b)
        WP_CLI::add_command('mxchat kb-reimport', array($this, 'cli_kb_reimport'));
    }
    add_action('wp_ajax_mxchat_kb_reimport', array($this, 'ajax_mxchat_kb_reimport'));

    add_action('wp_ajax_mxchat_mark_queue_complete', array($this, 'ajax_mxchat_mark_queue_complete'));

    // The text read from a PDF once for all its pages (plan 2704af): leftovers of abandoned imports,
    // and everything on deactivation (which always comes before an uninstall).
    add_action('mxchat_pdf_text_sweep', array($this, 'mxchat_pdf_text_sweep'));
    register_deactivation_hook(dirname(dirname(__FILE__)) . '/mxchat-basic.php', array($this, 'mxchat_pdf_text_remove_all'));
    add_action('admin_enqueue_scripts', array($this, 'mxchat_localize_queue_text'), 20);

    // WooCommerce product hooks (if WooCommerce is active)
    if (class_exists('WooCommerce')) {
        add_action('pre_post_update', array($this, 'mxchat_store_pre_update_status'), 10, 2);
        add_action('save_post_product', array($this, 'mxchat_handle_product_change'), 10, 3);
        add_action('wp_trash_post', array($this, 'mxchat_handle_product_delete'));
        add_action('before_delete_post', array($this, 'mxchat_handle_product_delete'));
    }
}
    
    /**
     * Get current options (refreshed)
     */
    private function mxchat_get_options() {
        if (empty($this->options)) {
            $this->options = get_option('mxchat_options', array());
        }
        return $this->options;
    }
    

    // ========================================
    // MAIN CONTENT SUBMISSION HANDLERS
    // ========================================
    
public function mxchat_handle_content_submission() {
    // Check if the form was submitted and the user has permission.
    if (!isset($_POST['submit_content']) || !current_user_can('manage_options')) {
        return;
    }
    
    // Verify the nonce.
    $nonce = isset($_POST['mxchat_submit_content_nonce']) ? sanitize_text_field(wp_unslash($_POST['mxchat_submit_content_nonce'])) : '';
    if (!wp_verify_nonce($nonce, 'mxchat_submit_content_action')) {
        wp_die(esc_html__('Nonce verification failed.', 'mxchat'));
    }
    
    // Sanitize the inputs.
    // Use wp_kses_post to allow safe HTML and wp_unslash to remove WordPress added slashes
    $article_content = wp_kses_post(wp_unslash($_POST['article_content']));
    $article_url = isset($_POST['article_url']) ? esc_url_raw($_POST['article_url']) : '';
    
    //  Get bot_id from form submission
    $bot_id = isset($_POST['bot_id']) ? sanitize_key($_POST['bot_id']) : 'default';
    
    //  Get bot-specific options and API key
    $bot_options = $this->get_bot_options($bot_id);
    $options = !empty($bot_options) ? $bot_options : get_option('mxchat_options');

    // Custom-provider-aware decision; keyless custom sites must pass (plan cbd5fd).
    $preflight = MxChat_Utils::embedding_preflight($options);
    if (!$preflight['ok']) {
        set_transient('mxchat_admin_notice_error', esc_html($preflight['reason']), 30);
        wp_safe_redirect(esc_url(admin_url('admin.php?page=mxchat-prompts')));
        exit;
    }
    $api_key = $preflight['api_key'];
    
    //  Use centralized utility function with bot_id
    $result = MxChat_Utils::submit_content_to_db($article_content, $article_url, $api_key, null, $bot_id);
    
    if (is_wp_error($result)) {
        set_transient('mxchat_admin_notice_error',
            esc_html__('Error storing content: ', 'mxchat') . $result->get_error_message(),
            30
        );
    } else {
        set_transient('mxchat_admin_notice_success',
            esc_html__('Content successfully submitted!', 'mxchat'),
            30
        );
    }
    
    wp_safe_redirect(esc_url(admin_url('admin.php?page=mxchat-prompts')));
    exit;
}

/**
 * Handle the "YouTube" KB import source (admin-post form submission).
 *
 * Per-video description mode:
 *  - auto:   fetch oEmbed metadata (reliable) + best-effort captions transcript.
 *            If no usable transcript, index the metadata anyway, tell the admin,
 *            and bounce back with the manual box pre-filled (never fail silently).
 *  - manual: the admin's own description is what gets indexed; metadata rides along.
 *
 * The row is stored with content_type 'youtube' and source_url = the canonical
 * watch URL, so re-importing the same video UPDATES the entry (source_url
 * duplicate handling in MxChat_Utils::store_in_wordpress_db) — that is also the
 * "augment a metadata-only entry" path.
 */
public function mxchat_handle_youtube_submission() {
    if (!isset($_POST['submit_youtube']) || !current_user_can('manage_options')) {
        wp_die(esc_html__('Unauthorized access', 'mxchat'));
    }

    check_admin_referer('mxchat_submit_youtube_action', 'mxchat_submit_youtube_nonce');

    $redirect_url = admin_url('admin.php?page=mxchat-prompts');

    $youtube_url = isset($_POST['youtube_url']) ? esc_url_raw(wp_unslash($_POST['youtube_url'])) : '';
    $video_id = MxChat_Utils::parse_youtube_id($youtube_url);

    if (empty($video_id)) {
        set_transient('mxchat_admin_notice_error',
            esc_html__('That does not look like a link to a single YouTube video. Please paste a watch, youtu.be, or Shorts URL.', 'mxchat'),
            30
        );
        wp_safe_redirect(esc_url($redirect_url));
        exit;
    }

    $canonical_url = 'https://www.youtube.com/watch?v=' . $video_id;

    $description_mode = (isset($_POST['youtube_description_mode']) && $_POST['youtube_description_mode'] === 'manual') ? 'manual' : 'auto';
    $manual_description = isset($_POST['youtube_description']) ? trim(wp_kses_post(wp_unslash($_POST['youtube_description']))) : '';

    $bot_id = isset($_POST['bot_id']) ? sanitize_key($_POST['bot_id']) : 'default';

    // Resolve the embedding decision exactly like the sibling handlers —
    // custom-provider-aware (plan cbd5fd).
    $bot_options = $this->get_bot_options($bot_id);
    $options = !empty($bot_options) ? $bot_options : get_option('mxchat_options');

    $preflight = MxChat_Utils::embedding_preflight($options);
    if (!$preflight['ok']) {
        set_transient('mxchat_admin_notice_error', esc_html($preflight['reason']), 30);
        wp_safe_redirect(esc_url($redirect_url));
        exit;
    }
    $api_key = $preflight['api_key'];

    // Metadata is fetched in BOTH modes — it is the reliable half of auto, and in
    // manual mode it enriches the indexed text with the real title/channel.
    $meta = $this->mxchat_fetch_youtube_oembed($video_id);
    $video_title = isset($meta['title']) ? sanitize_text_field($meta['title']) : '';
    $video_channel = isset($meta['author_name']) ? sanitize_text_field($meta['author_name']) : '';

    $header_lines = 'YouTube Video: ' . ($video_title !== '' ? $video_title : $canonical_url) . "\n";
    if ($video_channel !== '') {
        $header_lines .= 'Channel: ' . $video_channel . "\n";
    }
    $header_lines .= 'URL: ' . $canonical_url . "\n\n";

    $transcript_missing = false;

    if ($description_mode === 'manual') {
        if ($manual_description === '') {
            set_transient('mxchat_admin_notice_error',
                esc_html__('Please write a description for the video, or switch to auto-fetch.', 'mxchat'),
                30
            );
            wp_safe_redirect(esc_url($redirect_url));
            exit;
        }
        $indexed_text = $header_lines . $manual_description;
    } else {
        $transcript = $this->mxchat_fetch_youtube_transcript($video_id);

        if (strlen($transcript) >= 200) {
            $indexed_text = $header_lines . $transcript;
        } else {
            // Graceful fallback: captions disabled / blocked / no speech. Auto
            // reliably gets metadata; it does NOT guarantee a transcript.
            $transcript_missing = true;

            if ($video_title === '' && $video_channel === '') {
                // Both halves failed — nothing meaningful to index.
                set_transient('mxchat_admin_notice_error',
                    esc_html__('Could not retrieve any information for that video (no metadata and no captions). Please check the URL, or use the manual description option.', 'mxchat'),
                    30
                );
                wp_safe_redirect(esc_url($redirect_url));
                exit;
            }

            $indexed_text = $header_lines . sprintf(
                /* translators: 1: video title, 2: channel name */
                __('A YouTube video titled "%1$s" from the channel %2$s.', 'mxchat'),
                $video_title !== '' ? $video_title : $canonical_url,
                $video_channel !== '' ? $video_channel : 'YouTube'
            );
        }
    }

    $result = MxChat_Utils::submit_content_to_db($indexed_text, $canonical_url, $api_key, null, $bot_id, 'youtube');

    if (is_wp_error($result)) {
        set_transient('mxchat_admin_notice_error',
            esc_html__('Error storing video in the knowledge base: ', 'mxchat') . $result->get_error_message(),
            30
        );
        wp_safe_redirect(esc_url($redirect_url));
        exit;
    }

    if ($transcript_missing) {
        set_transient('mxchat_admin_notice_success',
            esc_html__('Video indexed from its title and channel — no captions were available for a transcript. The form below is pre-filled: write your own description and import again to improve matching (it updates the same entry).', 'mxchat'),
            30
        );
        // Bounce back with prefill args so the page reopens the YouTube form in
        // manual mode with the URL + fetched title ready to augment.
        $redirect_url = add_query_arg(array(
            'mxchat_yt_prefill' => '1',
            'yt_url'            => rawurlencode($canonical_url),
            'yt_title'          => rawurlencode($video_title),
        ), $redirect_url);
    } else {
        set_transient('mxchat_admin_notice_success',
            esc_html__('YouTube video successfully added to the knowledge base!', 'mxchat'),
            30
        );
    }

    wp_safe_redirect(esc_url_raw($redirect_url));
    exit;
}

/**
 * Fetch YouTube oEmbed metadata for a video (no API key required).
 * Returns the decoded array (title, author_name, thumbnail_url, ...) or array().
 */
private function mxchat_fetch_youtube_oembed($video_id) {
    $oembed_url = 'https://www.youtube.com/oembed?url=' . rawurlencode('https://www.youtube.com/watch?v=' . $video_id) . '&format=json';
    $response = wp_remote_get($oembed_url, array('timeout' => 15));
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
        return array();
    }
    $data = json_decode(wp_remote_retrieve_body($response), true);
    return is_array($data) ? $data : array();
}

/**
 * Best-effort captions transcript for a video. Deliberately ISOLATED: this uses
 * YouTube's unofficial timedtext route (the caption track list embedded in the
 * watch page), which YouTube has broken before and will break again. Every
 * failure mode returns '' so a break degrades to the metadata-only import path
 * instead of erroring the whole submission. Do not let anything in here throw.
 */
private function mxchat_fetch_youtube_transcript($video_id) {
    $watch_url = 'https://www.youtube.com/watch?v=' . $video_id . '&hl=en';

    // First try the honest ingest UA; some responses omit the player config for
    // bot UAs, so retry once with a browser UA before giving up.
    $user_agents = array(
        mxchat_ingest_user_agent(),
        'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
    );

    $tracks = array();
    foreach ($user_agents as $ua) {
        $response = wp_remote_get($watch_url, array(
            'timeout'    => 20,
            'user-agent' => $ua,
        ));
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            continue;
        }
        $body = wp_remote_retrieve_body($response);
        if (!is_string($body) || $body === '' || !preg_match('/"captionTracks":(\[.*?\])(?=,")/s', $body, $m)) {
            continue;
        }
        $decoded = json_decode($m[1], true);
        if (is_array($decoded) && !empty($decoded)) {
            $tracks = $decoded;
            break;
        }
    }

    if (empty($tracks)) {
        return '';
    }

    // Prefer an English track, else take the first offered.
    $chosen = null;
    foreach ($tracks as $track) {
        if (isset($track['languageCode']) && strpos($track['languageCode'], 'en') === 0) {
            $chosen = $track;
            break;
        }
    }
    if ($chosen === null) {
        $chosen = $tracks[0];
    }
    if (empty($chosen['baseUrl']) || !is_string($chosen['baseUrl'])) {
        return '';
    }

    $timedtext = wp_remote_get($chosen['baseUrl'], array('timeout' => 20));
    if (is_wp_error($timedtext) || wp_remote_retrieve_response_code($timedtext) !== 200) {
        return '';
    }
    $xml = wp_remote_retrieve_body($timedtext);
    if (!is_string($xml) || strpos($xml, '<text') === false) {
        return '';
    }

    // <text start=".." dur="..">caption</text> — strip tags, decode the
    // double-encoded entities timedtext ships, collapse whitespace.
    $text = preg_replace('/<[^>]+>/', ' ', $xml);
    $text = html_entity_decode(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim(preg_replace('/\s+/u', ' ', $text));

    return $text;
}

public function mxchat_is_pdf_url($url, $response) {
    $content_type = wp_remote_retrieve_header($response, 'content-type');
    $file_extension = strtolower(pathinfo($url, PATHINFO_EXTENSION));

    // Check Content-Disposition header for .pdf filename (Google Drive sends this)
    $disposition = wp_remote_retrieve_header($response, 'content-disposition');
    $has_pdf_disposition = ! empty($disposition) && stripos($disposition, '.pdf') !== false;

    return strpos($content_type, 'pdf') !== false || $file_extension === 'pdf' || $has_pdf_disposition;
}


public function mxchat_handle_pdf_for_knowledge_base($pdf_url, $response, $bot_id = 'default') {
    if (!current_user_can('manage_options')) {
        return false;
    }

    $pdf_url = esc_url_raw($pdf_url);
    $upload_dir = wp_upload_dir();

    if (isset($upload_dir['error']) && $upload_dir['error'] !== false) {
        return false;
    }

    $pdf_filename = sanitize_file_name('mxchat_kb_' . time() . '.pdf');
    $pdf_path = trailingslashit($upload_dir['path']) . $pdf_filename;

    $response_body = wp_remote_retrieve_body($response);
    if (empty($response_body)) {
        return false;
    }

    if (!wp_mkdir_p(dirname($pdf_path))) {
        return false;
    }

    try {
        file_put_contents($pdf_path, $response_body);

        if (!file_exists($pdf_path)) {
            throw new Exception(__('Failed to save PDF file', 'mxchat'));
        }

        $total_pages = $this->mxchat_validate_and_count_pdf_pages($pdf_path);
        
        if ($total_pages === false || $total_pages < 1) {
            throw new Exception(__('Invalid PDF: Unable to parse or no pages found', 'mxchat'));
        }

        // Create unique queue ID
        $queue_id = 'pdf_' . md5($pdf_url . time());

        // Create array of pages to process
        $pages = array();
        for ($i = 1; $i <= $total_pages; $i++) {
            $pages[] = array(
                'pdf_path' => $pdf_path,
                'pdf_url' => $pdf_url,
                'page_number' => $i,
                'total_pages' => $total_pages
            );
        }

        // Add pages to queue
        $queued_count = $this->mxchat_add_to_queue($queue_id, 'pdf_page', $pages, $bot_id);

        if ($queued_count === 0) {
            wp_delete_file($pdf_path);
            throw new Exception(__('Failed to add PDF pages to processing queue', 'mxchat'));
        }

        // Store queue metadata
        $this->mxchat_set_queue_meta($queue_id, 'source_url', $pdf_url);
        $this->mxchat_set_queue_meta($queue_id, 'queue_type', 'pdf');
        $this->mxchat_set_queue_meta($queue_id, 'total_items', $total_pages);
        $this->mxchat_set_queue_meta($queue_id, 'bot_id', $bot_id);
        $this->mxchat_set_queue_meta($queue_id, 'pdf_path', $pdf_path);
        $this->mxchat_set_queue_meta($queue_id, 'created_at', current_time('mysql'));

        // Store queue ID in transient for status tracking
        set_transient('mxchat_active_queue_pdf', $queue_id, DAY_IN_SECONDS);
        set_transient('mxchat_last_pdf_url', $pdf_url, DAY_IN_SECONDS);

        return 'queued';

    } catch (Exception $e) {
        if (file_exists($pdf_path)) {
            wp_delete_file($pdf_path);
        }
        return $e->getMessage();
    }
}

/**
 * Handle direct PDF file upload from the knowledge base page
 */
public function mxchat_handle_pdf_file_submission() {
    if (!isset($_POST['submit_pdf_file']) || !current_user_can('manage_options')) {
        wp_die(esc_html__('Unauthorized access', 'mxchat'));
    }

    check_admin_referer('mxchat_submit_pdf_file_action', 'mxchat_submit_pdf_file_nonce');

    $redirect_url = admin_url('admin.php?page=mxchat-prompts');

    // Validate file upload
    if (empty($_FILES['pdf_file']) || $_FILES['pdf_file']['error'] !== UPLOAD_ERR_OK) {
        $error_code = isset($_FILES['pdf_file']['error']) ? $_FILES['pdf_file']['error'] : UPLOAD_ERR_NO_FILE;
        $error_messages = array(
            UPLOAD_ERR_INI_SIZE   => __('The uploaded file exceeds the server upload_max_filesize limit.', 'mxchat'),
            UPLOAD_ERR_FORM_SIZE  => __('The uploaded file exceeds the form MAX_FILE_SIZE limit.', 'mxchat'),
            UPLOAD_ERR_PARTIAL    => __('The file was only partially uploaded.', 'mxchat'),
            UPLOAD_ERR_NO_FILE    => __('No file was uploaded. Please select a PDF file.', 'mxchat'),
            UPLOAD_ERR_NO_TMP_DIR => __('Server missing temporary folder.', 'mxchat'),
            UPLOAD_ERR_CANT_WRITE => __('Server failed to write file to disk.', 'mxchat'),
        );
        $error_msg = isset($error_messages[$error_code]) ? $error_messages[$error_code] : __('Unknown upload error.', 'mxchat');
        set_transient('mxchat_admin_notice_error', $error_msg, 30);
        wp_safe_redirect(esc_url($redirect_url));
        exit;
    }

    $file = $_FILES['pdf_file'];

    // Validate MIME type
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime_type = finfo_file($finfo, $file['tmp_name']);
    if (PHP_VERSION_ID < 80100) {
        finfo_close($finfo); // a resource before PHP 8.1; an object freed by itself since, and the call is deprecated from 8.5
    }

    if ($mime_type !== 'application/pdf') {
        set_transient('mxchat_admin_notice_error',
            esc_html__('Invalid file type. Only PDF files are accepted.', 'mxchat'),
            30
        );
        wp_safe_redirect(esc_url($redirect_url));
        exit;
    }

    // Validate extension
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if ($ext !== 'pdf') {
        set_transient('mxchat_admin_notice_error',
            esc_html__('Invalid file extension. Only .pdf files are accepted.', 'mxchat'),
            30
        );
        wp_safe_redirect(esc_url($redirect_url));
        exit;
    }

    $bot_id = isset($_POST['bot_id']) ? sanitize_key($_POST['bot_id']) : 'default';
    $original_filename = sanitize_file_name($file['name']);

    $upload_dir = wp_upload_dir();
    if (isset($upload_dir['error']) && $upload_dir['error'] !== false) {
        set_transient('mxchat_admin_notice_error',
            esc_html__('WordPress upload directory is not writable.', 'mxchat'),
            30
        );
        wp_safe_redirect(esc_url($redirect_url));
        exit;
    }

    $pdf_filename = sanitize_file_name('mxchat_kb_' . time() . '.pdf');
    $pdf_path = trailingslashit($upload_dir['path']) . $pdf_filename;

    if (!wp_mkdir_p(dirname($pdf_path))) {
        set_transient('mxchat_admin_notice_error',
            esc_html__('Failed to create upload directory.', 'mxchat'),
            30
        );
        wp_safe_redirect(esc_url($redirect_url));
        exit;
    }

    // Move uploaded file
    if (!move_uploaded_file($file['tmp_name'], $pdf_path)) {
        set_transient('mxchat_admin_notice_error',
            esc_html__('Failed to save uploaded PDF file.', 'mxchat'),
            30
        );
        wp_safe_redirect(esc_url($redirect_url));
        exit;
    }

    try {
        $total_pages = $this->mxchat_validate_and_count_pdf_pages($pdf_path);

        if ($total_pages === false || $total_pages < 1) {
            throw new Exception(__('Invalid PDF: Unable to parse or no pages found', 'mxchat'));
        }

        // Use original filename as the source identifier
        $source_label = 'upload://' . $original_filename;

        // Optional page the PDF is cited as (plans 025ea2 / dcc19d). Kept
        // beside the file's upload:// identity, which every page carries, so a
        // re-upload still replaces the pages; leaving the field empty on a
        // re-upload clears an earlier page.
        MxChat_Utils::set_upload_source_url(
            $source_label,
            $bot_id,
            isset($_POST['source_page_url']) ? wp_unslash($_POST['source_page_url']) : ''
        );

        $queue_id = 'pdf_' . md5($source_label . time());

        $pages = array();
        for ($i = 1; $i <= $total_pages; $i++) {
            $pages[] = array(
                'pdf_path'    => $pdf_path,
                'pdf_url'     => $source_label,
                'page_number' => $i,
                'total_pages' => $total_pages,
            );
        }

        $queued_count = $this->mxchat_add_to_queue($queue_id, 'pdf_page', $pages, $bot_id);

        if ($queued_count === 0) {
            wp_delete_file($pdf_path);
            throw new Exception(__('Failed to add PDF pages to processing queue', 'mxchat'));
        }

        $this->mxchat_set_queue_meta($queue_id, 'source_url', $source_label);
        $this->mxchat_set_queue_meta($queue_id, 'queue_type', 'pdf');
        $this->mxchat_set_queue_meta($queue_id, 'total_items', $total_pages);
        $this->mxchat_set_queue_meta($queue_id, 'bot_id', $bot_id);
        $this->mxchat_set_queue_meta($queue_id, 'pdf_path', $pdf_path);
        $this->mxchat_set_queue_meta($queue_id, 'created_at', current_time('mysql'));

        set_transient('mxchat_active_queue_pdf', $queue_id, DAY_IN_SECONDS);
        set_transient('mxchat_last_pdf_url', $source_label, DAY_IN_SECONDS);

        set_transient('mxchat_admin_notice_success',
            sprintf(
                esc_html__('PDF "%s" (%d pages) queued for processing. Processing will start automatically.', 'mxchat'),
                esc_html($original_filename),
                $total_pages
            ),
            30
        );

    } catch (Exception $e) {
        if (file_exists($pdf_path)) {
            wp_delete_file($pdf_path);
        }
        set_transient('mxchat_admin_notice_error',
            esc_html__('Failed to process uploaded PDF: ', 'mxchat') . esc_html($e->getMessage()),
            30
        );
    }

    wp_safe_redirect(esc_url($redirect_url));
    exit;
}

/**
 * Long documents (plan 15eaa6). Document Upload and the media-library importer estimate a
 * document's length in pages of about 2,500 characters (the .docx cleaner collapses every newline,
 * so a paragraph count reads 1 for any Word file). Up to DOCUMENT_SYNC_MAX_PAGES a document still
 * imports in the one request that receives it, exactly as before: that is the most the visitor
 * chat PDF setting (pdf_max_pages, 1-69) ever let through, so nothing that imported before changes
 * path. Above it, Document Upload queues the document's chunks and the Knowledge screen stores them
 * one request at a time, as it does PDF pages. The import limit is its own number, filterable, and
 * pdf_max_pages governs only visitor chat uploads again.
 */
const DOCUMENT_PAGE_CHARS       = 2500;
const DOCUMENT_SYNC_MAX_PAGES   = 69;
const DOCUMENT_IMPORT_MAX_PAGES = 1000;

/**
 * The most pages a Word, text or Markdown document may have to be imported (plan 15eaa6).
 *
 * @return int
 */
private static function mxchat_document_import_max_pages() {
    /**
     * Filter the longest document, in estimated pages of about 2,500 characters, that Document
     * Upload and the media-library importer accept. Visitor chat uploads keep their own setting.
     *
     * @param int $max_pages Default 1000. A value below 1 keeps the default.
     */
    $max_pages = (int) apply_filters('mxchat_document_import_max_pages', self::DOCUMENT_IMPORT_MAX_PAGES);
    return $max_pages > 0 ? $max_pages : self::DOCUMENT_IMPORT_MAX_PAGES;
}

/**
 * A document's length in estimated pages: bytes / 2,500, as the size cap has always counted.
 */
private static function mxchat_document_estimated_pages($text) {
    return (int) ceil(strlen((string) $text) / self::DOCUMENT_PAGE_CHARS);
}

/**
 * Handle direct document upload (.docx / .txt / .md) from the knowledge base
 * page (plan 0485e5). Unlike PDF Upload there is no per-page queue: the text
 * extracts in one pass and routes through submit_content_to_db, whose chunker
 * takes over for long content. The uploaded file is read from the PHP temp
 * file and never persisted — only its extracted text enters the KB.
 *
 * Source identity matches PDF Upload's scheme: upload://<filename>, stable
 * across re-uploads so a re-import REPLACES (delete_chunks_for_url + upsert
 * per identity) instead of duplicating.
 */
public function mxchat_handle_document_file_submission() {
    if (!isset($_POST['submit_document_file']) || !current_user_can('manage_options')) {
        wp_die(esc_html__('Unauthorized access', 'mxchat'));
    }

    check_admin_referer('mxchat_submit_document_file_action', 'mxchat_submit_document_file_nonce');

    $redirect_url = admin_url('admin.php?page=mxchat-prompts');

    if (empty($_FILES['document_file']) || $_FILES['document_file']['error'] !== UPLOAD_ERR_OK) {
        $error_code = isset($_FILES['document_file']['error']) ? $_FILES['document_file']['error'] : UPLOAD_ERR_NO_FILE;
        $error_messages = array(
            UPLOAD_ERR_INI_SIZE   => __('The uploaded file exceeds the server upload_max_filesize limit.', 'mxchat'),
            UPLOAD_ERR_FORM_SIZE  => __('The uploaded file exceeds the form MAX_FILE_SIZE limit.', 'mxchat'),
            UPLOAD_ERR_PARTIAL    => __('The file was only partially uploaded.', 'mxchat'),
            UPLOAD_ERR_NO_FILE    => __('No file was uploaded. Please select a document.', 'mxchat'),
            UPLOAD_ERR_NO_TMP_DIR => __('Server missing temporary folder.', 'mxchat'),
            UPLOAD_ERR_CANT_WRITE => __('Server failed to write file to disk.', 'mxchat'),
        );
        $error_msg = isset($error_messages[$error_code]) ? $error_messages[$error_code] : __('Unknown upload error.', 'mxchat');
        set_transient('mxchat_admin_notice_error', $error_msg, 30);
        wp_safe_redirect(esc_url($redirect_url));
        exit;
    }

    $file = $_FILES['document_file'];
    $ext  = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime_type = finfo_file($finfo, $file['tmp_name']);
    if (PHP_VERSION_ID < 80100) {
        finfo_close($finfo); // a resource before PHP 8.1; an object freed by itself since, and the call is deprecated from 8.5
    }

    // Per-extension MIME expectations. finfo commonly reports .docx as
    // application/zip (it IS a Zip container) and .md as plain text.
    $mime_ok = false;
    if ($ext === 'docx') {
        $mime_ok = in_array($mime_type, array(
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/zip',
        ), true);
    } elseif ($ext === 'txt' || $ext === 'md') {
        $mime_ok = (strpos((string) $mime_type, 'text/') === 0);
    }

    if (!$mime_ok) {
        set_transient('mxchat_admin_notice_error',
            esc_html__('Invalid or unreadable document. Accepted types: .docx, .txt, .md.', 'mxchat'),
            30
        );
        wp_safe_redirect(esc_url($redirect_url));
        exit;
    }

    $bot_id = isset($_POST['bot_id']) ? sanitize_key($_POST['bot_id']) : 'default';
    $original_filename = sanitize_file_name($file['name']);

    // ---- Extract text (ONE extractor for .docx — the word handler's) ----
    if ($ext === 'docx') {
        $text = MXChat_Word_Handler::extract_docx_text($file['tmp_name']);
        if ($text === false) {
            set_transient('mxchat_admin_notice_error',
                esc_html__('The .docx file could not be read. It may be corrupt, empty, or not a real Word document.', 'mxchat'),
                30
            );
            wp_safe_redirect(esc_url($redirect_url));
            exit;
        }
    } else {
        // .txt / .md read as-is. Markdown keeps its syntax on purpose —
        // headings are useful retrieval signal.
        $text = (string) file_get_contents($file['tmp_name']);
        $text = wp_check_invalid_utf8($text);
        $text = trim($text);
    }

    if ($text === '') {
        set_transient('mxchat_admin_notice_error',
            esc_html__('The uploaded document contains no readable text.', 'mxchat'),
            30
        );
        wp_safe_redirect(esc_url($redirect_url));
        exit;
    }

    // Size cap: the document import limit (plan 15eaa6), no longer the visitor chat
    // PDF setting it used to share. Estimated by CHARACTERS (~2500/page): the .docx
    // cleaner collapses all newlines to spaces, so a paragraph count reads 1 for
    // any Word file.
    $options = get_option('mxchat_options', array());
    $max_pages = self::mxchat_document_import_max_pages();
    $estimated_pages = self::mxchat_document_estimated_pages($text);
    if ($estimated_pages > $max_pages) {
        set_transient('mxchat_admin_notice_error',
            sprintf(
                /* translators: 1: estimated page count, 2: the document import limit in pages */
                esc_html__('The document is too large to import (about %1$d pages; the import limit is %2$d pages). Split it into smaller files.', 'mxchat'),
                $estimated_pages,
                $max_pages
            ),
            30
        );
        wp_safe_redirect(esc_url($redirect_url));
        exit;
    }

    // Embedding API key — bot-aware, same shape as the direct-content handler.
    $api_key = '';
    if ($bot_id !== 'default' && class_exists('MxChat_Multi_Bot_Manager')) {
        $bot_options = apply_filters('mxchat_get_bot_options', array(), $bot_id);
        $api_key = $bot_options['api_key'] ?? '';
    }
    if (empty($api_key)) {
        $api_key = $options['api_key'] ?? '';
    }

    // Stable identity — PDF Upload's scheme. A re-upload of the same filename
    // replaces: clear old chunks first (covers a doc shrinking below the chunk
    // threshold, where the single-vector path would not clean them), then
    // submit — the chunked path re-deletes harmlessly.
    $source_label = 'upload://' . $original_filename;

    // A long document (plan 15eaa6): its chunks are queued and the Knowledge screen
    // stores them one request at a time, under the identity, chunk ids and metadata a
    // whole import gives them. Up to DOCUMENT_SYNC_MAX_PAGES, or with chunking turned
    // off (one embedding, nothing to queue), it is imported right here as before.
    if ($estimated_pages > self::DOCUMENT_SYNC_MAX_PAGES && MxChat_Chunker::from_settings()->should_chunk($text)) {
        $queued = $this->mxchat_queue_document($text, $source_label, $bot_id, 'document');
        if (is_wp_error($queued)) {
            set_transient('mxchat_admin_notice_error',
                esc_html__('Failed to import the document: ', 'mxchat') . esc_html($queued->get_error_message()),
                30
            );
        } else {
            // Optional page the document is cited as (plan 025ea2), kept now, as PDF Upload does.
            MxChat_Utils::set_upload_source_url(
                $source_label,
                $bot_id,
                isset($_POST['source_page_url']) ? wp_unslash($_POST['source_page_url']) : ''
            );
            set_transient('mxchat_admin_notice_success',
                sprintf(
                    /* translators: 1: file name, 2: estimated page count */
                    esc_html__('Document "%1$s" (about %2$d pages) queued for processing. Processing will start automatically.', 'mxchat'),
                    esc_html($original_filename),
                    $estimated_pages
                ),
                30
            );
        }
        wp_safe_redirect(esc_url($redirect_url));
        exit;
    }

    MxChat_Utils::delete_chunks_for_url($source_label, $bot_id);
    $result = MxChat_Utils::submit_content_to_db($text, $source_label, $api_key, null, $bot_id, 'document');

    // Optional page the document is cited as (plan 025ea2). Stored beside the
    // entry, not as its identity; an empty field on a re-upload clears it.
    if (!is_wp_error($result)) {
        MxChat_Utils::set_upload_source_url(
            $source_label,
            $bot_id,
            isset($_POST['source_page_url']) ? wp_unslash($_POST['source_page_url']) : ''
        );
    }

    if (is_wp_error($result)) {
        set_transient('mxchat_admin_notice_error',
            esc_html__('Failed to import the document: ', 'mxchat') . esc_html($result->get_error_message()),
            30
        );
    } else {
        set_transient('mxchat_admin_notice_success',
            sprintf(
                esc_html__('Document "%s" imported into the knowledge base.', 'mxchat'),
                esc_html($original_filename)
            ),
            30
        );
    }

    wp_safe_redirect(esc_url($redirect_url));
    exit;
}

/**
 *   Validate PDF and count pages with multiple parser attempts
 */
private function mxchat_validate_and_count_pdf_pages($pdf_path) {
    // Method 1: Try with Smalot PDF Parser (your current method)
    try {
        mxchat_load_pdf_parser();
        $parser = new \Smalot\PdfParser\Parser();
        $pdf = $parser->parseFile($pdf_path);
        $pages = $pdf->getPages();
        $page_count = count($pages);
        
        if ($page_count > 0) {
            //error_log('PDF parsed successfully with Smalot parser: ' . $page_count . ' pages');
            return $page_count;
        }
    } catch (Exception $e) {
        //error_log('Smalot PDF parser failed: ' . $e->getMessage());
    }

    // Method 2: Try with pdfinfo command (if available)
    if (function_exists('shell_exec') && !$this->mxchat_is_shell_disabled()) {
        try {
            $command = 'pdfinfo ' . escapeshellarg($pdf_path) . ' 2>&1';
            $output = shell_exec($command);
            
            if ($output && preg_match('/Pages:\s*(\d+)/', $output, $matches)) {
                $page_count = intval($matches[1]);
                if ($page_count > 0) {
                    //error_log('PDF parsed successfully with pdfinfo: ' . $page_count . ' pages');
                    return $page_count;
                }
            }
        } catch (Exception $e) {
            //error_log('pdfinfo command failed: ' . $e->getMessage());
        }
    }

    // Method 3: Try to repair PDF and parse again
    try {
        $repaired_path = $this->mxchat_attempt_pdf_repair($pdf_path);
        if ($repaired_path && $repaired_path !== $pdf_path) {
            mxchat_load_pdf_parser();
            $parser = new \Smalot\PdfParser\Parser();
            $pdf = $parser->parseFile($repaired_path);
            $pages = $pdf->getPages();
            $page_count = count($pages);
            
            if ($page_count > 0) {
                // Replace original with repaired version
                copy($repaired_path, $pdf_path);
                unlink($repaired_path);
                //error_log('PDF repaired and parsed successfully: ' . $page_count . ' pages');
                return $page_count;
            }
            
            // Clean up repaired file if it didn't work
            unlink($repaired_path);
        }
    } catch (Exception $e) {
        //error_log('PDF repair attempt failed: ' . $e->getMessage());
    }

    // Method 4: Manual PDF structure analysis (basic page count)
    try {
        $page_count = $this->mxchat_manual_pdf_page_count($pdf_path);
        if ($page_count > 0) {
            //error_log('PDF page count determined manually: ' . $page_count . ' pages');
            return $page_count;
        }
    } catch (Exception $e) {
        //error_log('Manual PDF analysis failed: ' . $e->getMessage());
    }

    //error_log('All PDF parsing methods failed for: ' . $pdf_path);
    return false;
}

/**
 *   Check if shell_exec is disabled
 */
private function mxchat_is_shell_disabled() {
    $disabled = explode(',', ini_get('disable_functions'));
    return in_array('shell_exec', $disabled);
}

/**
 *   Attempt to repair PDF using basic methods
 */
private function mxchat_attempt_pdf_repair($pdf_path) {
    try {
        $content = file_get_contents($pdf_path);
        if (!$content) {
            return false;
        }

        // Check if PDF starts with proper header
        if (substr($content, 0, 4) !== '%PDF') {
            // Try to find PDF header in the content
            $header_pos = strpos($content, '%PDF');
            if ($header_pos !== false && $header_pos < 1024) {
                // Remove junk before PDF header
                $content = substr($content, $header_pos);
                $repaired_path = $pdf_path . '.repaired';
                file_put_contents($repaired_path, $content);
                return $repaired_path;
            }
        }

        // Check for EOF marker
        $content = rtrim($content);
        if (!preg_match('/%%EOF\s*$/', $content)) {
            // Add EOF marker if missing
            $content .= "\n%%EOF";
            $repaired_path = $pdf_path . '.repaired';
            file_put_contents($repaired_path, $content);
            return $repaired_path;
        }

    } catch (Exception $e) {
        //error_log('PDF repair error: ' . $e->getMessage());
    }

    return false;
}

/**
 *   Manual PDF page counting by analyzing PDF structure
 */
private function mxchat_manual_pdf_page_count($pdf_path) {
    try {
        $content = file_get_contents($pdf_path);
        if (!$content) {
            return 0;
        }

        // Method 1: Count /Type /Page objects
        $page_count = preg_match_all('/\/Type\s*\/Page[^s]/', $content);
        if ($page_count > 0) {
            return $page_count;
        }

        // Method 2: Look for /Count in pages object
        if (preg_match('/\/Type\s*\/Pages.*?\/Count\s+(\d+)/', $content, $matches)) {
            return intval($matches[1]);
        }

        // Method 3: Count page references
        $page_count = preg_match_all('/\d+\s+0\s+obj\s*<<[^>]*\/Type\s*\/Page/', $content);
        if ($page_count > 0) {
            return $page_count;
        }

    } catch (Exception $e) {
        //error_log('Manual PDF analysis error: ' . $e->getMessage());
    }

    return 0;
}


public function mxchat_save_inline_prompt() {
    // DEBUG: Log what we're receiving
    //error_log('=== MXCHAT DEBUG ===');
    //error_log('POST data: ' . print_r($_POST, true));
    //error_log('Nonce from POST: ' . ($_POST['_ajax_nonce'] ?? 'NOT FOUND'));
    
    // Check for nonce security
    check_ajax_referer('mxchat_save_inline_nonce', '_ajax_nonce');
    
    // If we get here, nonce passed
    //error_log('Nonce verification PASSED');
    
    // Verify permissions
    if (!current_user_can('manage_options')) {
        wp_send_json_error(esc_html__('Permission denied.', 'mxchat'));
        return;
    }
    
    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_system_prompt_content';
    
    // Validate and sanitize input data
    $prompt_id = isset($_POST['id']) ? absint($_POST['id']) : 0;
    $article_content = isset($_POST['article_content']) ? wp_kses_post(wp_unslash($_POST['article_content'])) : '';
    $article_url = isset($_POST['article_url']) ? esc_url_raw($_POST['article_url']) : '';
    
    if ($prompt_id > 0 && !empty($article_content)) {
        // Re-generate the embedding vector for the updated content
        $embedding_vector = $this->mxchat_generate_embedding($article_content);
        if (is_array($embedding_vector)) {
            // Serialize the embedding vector before storing it
            $embedding_vector_serialized = serialize($embedding_vector);
            // Update the prompt in the database
            $updated = $wpdb->update(
                $table_name,
                array(
                    'article_content'   => $article_content,
                    'embedding_vector'  => $embedding_vector_serialized,
                    'source_url'        => $article_url,
                ),
                array('id' => $prompt_id),
                array('%s', '%s', '%s'),
                array('%d')
            );
            if ($updated !== false) {
                wp_send_json_success();
            } else {
                MxChat_Admin::mxchat_log_debug('knowledge_error', 'Database update failed when saving knowledge entry');
                wp_send_json_error(esc_html__('Database update failed.', 'mxchat'));
            }
        } else {
            MxChat_Admin::mxchat_log_debug('embedding_error', 'Embedding generation failed for knowledge entry');
            wp_send_json_error(esc_html__('Embedding generation failed.', 'mxchat'));
        }
    } else {
        wp_send_json_error(esc_html__('Invalid data.', 'mxchat'));
    }
}


/**
 * AJAX: Get full content for editing — reassembles chunks if needed.
 * Works for both WordPress DB and Pinecone entries.
 */
/**
 * Sanitize a knowledge entry's source_url from an AJAX request WITHOUT destroying
 * its identity. sanitize_text_field() strips percent-encoded octets (%20, %D7%A9…),
 * so a percent-encoded URL — every non-ASCII permalink — would md5 to a DIFFERENT
 * id than the one it was stored under: reads miss the entry and saves write an
 * orphan copy while the original keeps its stale text. URLs get esc_url_raw
 * (identity-preserving, matches what import stored); non-URL keys (mxchat://,
 * _ungrouped_) keep the old sanitizer.
 */
private function sanitize_entry_source_url( $raw ) {
    $raw = trim( (string) $raw );
    if ( preg_match( '#^https?://#i', $raw ) ) {
        return esc_url_raw( $raw );
    }
    return sanitize_text_field( $raw );
}

public function ajax_mxchat_get_entry_content() {
    check_ajax_referer('mxchat_edit_entry_nonce', 'nonce');

    if ( ! current_user_can('manage_options') ) {
        wp_send_json_error( array( 'message' => 'Permission denied.' ) );
    }

    $source_url  = $this->sanitize_entry_source_url( isset($_POST['source_url']) ? wp_unslash($_POST['source_url']) : '' );
    $entry_id    = isset($_POST['entry_id']) ? absint($_POST['entry_id']) : 0;
    $data_source = isset($_POST['data_source']) ? sanitize_key($_POST['data_source']) : 'wordpress';
    $bot_id      = isset($_POST['bot_id']) ? sanitize_key($_POST['bot_id']) : 'default';

    if ( $data_source === 'pinecone' ) {
        // Pinecone ids are strings (md5 hashes, manual_* ids) — absint() would
        // destroy them, so re-read the raw value for this branch only.
        $vector_id = isset($_POST['entry_id']) ? sanitize_text_field( wp_unslash($_POST['entry_id']) ) : '';
        // Pinecone: fetch vectors by source_url, reassemble chunks
        $content = $this->get_pinecone_entry_content( $source_url, $vector_id, $bot_id );
    } else {
        // WordPress DB
        $content = $this->get_wordpress_entry_content( $source_url, $entry_id );
    }

    if ( is_wp_error( $content ) ) {
        wp_send_json_error( array( 'message' => $content->get_error_message() ) );
    }

    wp_send_json_success( $content );
}

/**
 * Get content from WordPress DB — reassembles chunks by source_url.
 */
private function get_wordpress_entry_content( $source_url, $entry_id ) {
    global $wpdb;
    $table = $wpdb->prefix . 'mxchat_system_prompt_content';

    // If we have a source_url, check for chunks
    if ( ! empty( $source_url ) && strpos( $source_url, 'mxchat://' ) !== 0 ) {
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, article_content, source_url, content_type FROM {$table} WHERE source_url = %s ORDER BY id ASC",
            $source_url
        ) );

        if ( $rows && count( $rows ) > 1 ) {
            // Multiple rows = chunked. Reassemble.
            $chunks = array();
            foreach ( $rows as $row ) {
                $parsed = MxChat_Chunker::parse_stored_chunk( $row->article_content );
                $index  = isset( $parsed['metadata']['chunk_index'] ) ? intval( $parsed['metadata']['chunk_index'] ) : count( $chunks );
                $chunks[ $index ] = $parsed['text'];
            }
            ksort( $chunks );
            return array(
                'content'      => implode( "\n\n", $chunks ),
                'source_url'   => $source_url,
                'is_chunked'   => true,
                'chunk_count'  => count( $chunks ),
                'content_type' => $rows[0]->content_type,
            );
        } elseif ( $rows && count( $rows ) === 1 ) {
            $parsed = MxChat_Chunker::parse_stored_chunk( $rows[0]->article_content );
            return array(
                'content'      => $parsed['text'],
                'source_url'   => $source_url,
                'entry_id'     => $rows[0]->id,
                'is_chunked'   => false,
                'content_type' => $rows[0]->content_type,
            );
        }
    }

    // Fallback: fetch by ID
    if ( $entry_id > 0 ) {
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, article_content, source_url, content_type FROM {$table} WHERE id = %d",
            $entry_id
        ) );
        if ( $row ) {
            $parsed = MxChat_Chunker::parse_stored_chunk( $row->article_content );
            return array(
                'content'      => $parsed['text'],
                'source_url'   => $row->source_url,
                'entry_id'     => $row->id,
                'is_chunked'   => false,
                'content_type' => $row->content_type,
            );
        }
    }

    return new WP_Error( 'not_found', 'Entry not found.' );
}

/**
 * Get content from Pinecone — fetches vectors by source_url, reassembles chunks.
 */
private function get_pinecone_entry_content( $source_url, $entry_id, $bot_id ) {
    if ( ! class_exists('MxChat_Pinecone_Manager') ) {
        return new WP_Error( 'pinecone_unavailable', 'Pinecone manager not available.' );
    }

    // Get Pinecone config
    if ( $bot_id === 'default' || ! class_exists('MxChat_Multi_Bot_Manager') ) {
        $pinecone_options = get_option('mxchat_pinecone_addon_options');
        $api_key   = $pinecone_options['mxchat_pinecone_api_key'] ?? '';
        $host      = $pinecone_options['mxchat_pinecone_host'] ?? '';
        $namespace = $pinecone_options['mxchat_pinecone_namespace'] ?? '';
    } else {
        $bot_config = apply_filters('mxchat_get_bot_pinecone_config', array(), $bot_id);
        $api_key   = $bot_config['api_key'] ?? '';
        $host      = $bot_config['host'] ?? '';
        $namespace = $bot_config['namespace'] ?? '';
    }

    if ( empty($host) || empty($api_key) ) {
        return new WP_Error( 'pinecone_config', 'Pinecone not configured.' );
    }

    // Document index (plan 362c31): same ids, read through the documents API.
    if ( class_exists('MxChat_Pinecone_Documents') && MxChat_Pinecone_Documents::is_document_index( $bot_id ) ) {
        $docs_cfg = array( 'api_key' => $api_key, 'host' => $host, 'namespace' => $namespace );
        if ( ( empty($source_url) || strpos($source_url, '_ungrouped_') === 0 ) && ! empty($entry_id) && is_string($entry_id) ) {
            $doc_ids = array( $entry_id );
        } else {
            $doc_ids = array_merge( array( md5( $source_url ) ), MxChat_Pinecone_Documents::list_ids( md5( $source_url ) . '_chunk_', $docs_cfg ) );
        }
        $docs = MxChat_Pinecone_Documents::fetch( $doc_ids, $docs_cfg, array( 'text', 'chunk_index', 'type' ) );
        if ( empty($docs) ) {
            return new WP_Error( 'not_found', 'Entry not found in Pinecone.' );
        }
        $doc_chunks = array();
        $doc_type   = 'content';
        foreach ( $docs as $doc ) {
            $doc_meta = $doc['metadata'] ?? array();
            $doc_chunks[ intval( $doc_meta['chunk_index'] ?? 0 ) ] = $doc_meta['text'] ?? '';
            $doc_type = $doc_meta['type'] ?? 'content';
        }
        ksort( $doc_chunks );
        return array(
            'content'      => implode( "\n\n", $doc_chunks ),
            'source_url'   => $source_url,
            'is_chunked'   => count($doc_chunks) > 1,
            'chunk_count'  => count($doc_chunks),
            'content_type' => $doc_type,
        );
    }

    // Manual entries carry no source_url (their vector id is a minted manual_* string,
    // not md5 of anything the row can hand us) — fetch the exact vector instead.
    // '_ungrouped_' is the table view's synthetic display key for such rows.
    if ( ( empty($source_url) || strpos($source_url, '_ungrouped_') === 0 ) && ! empty($entry_id) && is_string($entry_id) ) {
        $vector_ids = array( $entry_id );
    } else {
        // List vectors with the source_url prefix
        $base_id = md5( $source_url );
        $vector_ids = array( $base_id );

        // Find chunk vectors
        // NOTE: Pinecone's /vectors/list is a GET endpoint with query parameters.
        // A POST is answered 200-with-an-empty-body, which reads as "no vectors".
        $list_url    = "https://{$host}/vectors/list";
        $list_params = array( 'prefix' => $base_id . '_chunk_', 'limit' => 100 );
        if ( ! empty($namespace) ) {
            $list_params['namespace'] = $namespace;
        }

        $list_resp = wp_remote_get( $list_url . '?' . http_build_query( $list_params ), array(
            'headers' => array( 'Api-Key' => $api_key, 'accept' => 'application/json' ),
            'timeout' => 15,
        ) );

        if ( ! is_wp_error($list_resp) ) {
            $list_data = json_decode( wp_remote_retrieve_body($list_resp), true );
            if ( ! empty($list_data['vectors']) ) {
                foreach ( $list_data['vectors'] as $v ) {
                    $vector_ids[] = $v['id'];
                }
            }
        }
    }

    // Fetch vectors with metadata
    // NOTE: /vectors/fetch is a GET endpoint too, and Pinecone expects the ids
    // repeated (ids=a&ids=b) — http_build_query would emit ids[0]=a, so build
    // the query string explicitly.
    $fetch_query = array();
    foreach ( $vector_ids as $fetch_vid ) {
        $fetch_query[] = 'ids=' . rawurlencode( $fetch_vid );
    }
    if ( ! empty($namespace) ) {
        $fetch_query[] = 'namespace=' . rawurlencode( $namespace );
    }

    $fetch_resp = wp_remote_get( "https://{$host}/vectors/fetch?" . implode( '&', $fetch_query ), array(
        'headers' => array( 'Api-Key' => $api_key, 'accept' => 'application/json' ),
        'timeout' => 15,
    ) );

    if ( is_wp_error($fetch_resp) ) {
        return new WP_Error( 'pinecone_fetch', 'Failed to fetch from Pinecone.' );
    }

    $fetch_data = json_decode( wp_remote_retrieve_body($fetch_resp), true );
    $vectors    = $fetch_data['vectors'] ?? array();

    if ( empty($vectors) ) {
        return new WP_Error( 'not_found', 'Entry not found in Pinecone.' );
    }

    // Reassemble chunks
    $chunks = array();
    $content_type = 'content';
    foreach ( $vectors as $vid => $vector ) {
        $meta  = $vector['metadata'] ?? array();
        $text  = $meta['text'] ?? '';
        $index = $meta['chunk_index'] ?? 0;
        $content_type = $meta['type'] ?? 'content';
        $chunks[ intval($index) ] = $text;
    }
    ksort( $chunks );

    return array(
        'content'      => implode( "\n\n", $chunks ),
        'source_url'   => $source_url,
        'is_chunked'   => count($chunks) > 1,
        'chunk_count'  => count($chunks),
        'content_type' => $content_type,
    );
}

/**
 * AJAX: Inspect a knowledge entry — returns the per-chunk stored text + metadata
 * WITHOUT collapsing it, so a site owner can see exactly what was indexed for an
 * entry (plan-mxchat-20260628-d8cb4b). READ-ONLY: never re-embeds or mutates.
 */
public function ajax_mxchat_inspect_entry() {
    check_ajax_referer('mxchat_inspect_entry_nonce', 'nonce');

    if ( ! current_user_can('manage_options') ) {
        wp_send_json_error( array( 'message' => esc_html__('Permission denied.', 'mxchat') ) );
    }

    // Same identity-preserving read the Edit path uses: sanitize_text_field()
    // strips percent-encoded octets, so a non-ASCII permalink would look up a
    // different string (WordPress DB) and md5 to a different id (Pinecone).
    $source_url  = $this->sanitize_entry_source_url( isset($_POST['source_url']) ? wp_unslash($_POST['source_url']) : '' );
    $entry_id    = isset($_POST['entry_id']) ? absint($_POST['entry_id']) : 0;
    $data_source = isset($_POST['data_source']) ? sanitize_key($_POST['data_source']) : 'wordpress';
    $bot_id      = isset($_POST['bot_id']) ? sanitize_key($_POST['bot_id']) : 'default';

    if ( $data_source === 'pinecone' ) {
        // Pinecone ids are strings (md5 hashes, manual_* ids) — absint() would
        // destroy them, so re-read the raw value for this branch only.
        $vector_id = isset($_POST['entry_id']) ? sanitize_text_field( wp_unslash($_POST['entry_id']) ) : '';
        $result = $this->inspect_pinecone_entry( $source_url, $vector_id, $bot_id );
    } else {
        $result = $this->inspect_wordpress_entry( $source_url, $entry_id );
    }

    if ( is_wp_error( $result ) ) {
        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
    }

    wp_send_json_success( $result );
}

/**
 * Read-only inspector for WordPress-DB entries. Mirrors get_wordpress_entry_content()
 * but returns each STORED chunk's exact text + length (no implode), plus the assembled
 * embedded text. This shows what is actually in the index, not a re-derivation from the post.
 */
private function inspect_wordpress_entry( $source_url, $entry_id ) {
    global $wpdb;
    $table = $wpdb->prefix . 'mxchat_system_prompt_content';

    $rows = array();

    // Group by the real stored source_url — this INCLUDES "mxchat://" manual
    // Direct Content entries (the spec's manual-entry case), which share one
    // source_url across their chunk rows. Only the synthetic "_ungrouped_<id>"
    // display key (invented by the table view for rows with no source_url) is
    // excluded; those fall through to the entry_id lookup below.
    if ( ! empty( $source_url ) && strpos( $source_url, '_ungrouped_' ) !== 0 ) {
        $rows = $wpdb->get_results( $wpdb->prepare(
            "SELECT id, article_content, source_url, content_type FROM {$table} WHERE source_url = %s ORDER BY id ASC",
            $source_url
        ) );
    }

    // Fallback / manual "Direct Content" entries: fetch the single row by id.
    if ( empty( $rows ) && $entry_id > 0 ) {
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT id, article_content, source_url, content_type FROM {$table} WHERE id = %d",
            $entry_id
        ) );
        if ( $row ) {
            $rows = array( $row );
        }
    }

    if ( empty( $rows ) ) {
        return new WP_Error( 'not_found', esc_html__('Entry not found in the local knowledge database.', 'mxchat') );
    }

    $chunks       = array();
    $content_type = '';
    foreach ( $rows as $row ) {
        $parsed = MxChat_Chunker::parse_stored_chunk( $row->article_content );
        $text   = isset( $parsed['text'] ) ? $parsed['text'] : '';
        $index  = isset( $parsed['metadata']['chunk_index'] ) ? intval( $parsed['metadata']['chunk_index'] ) : count( $chunks );
        $content_type = $row->content_type;
        $chunks[] = array(
            'index'  => $index,
            'text'   => $text,
            'length' => function_exists('mb_strlen') ? mb_strlen( $text ) : strlen( $text ),
            'row_id' => intval( $row->id ),
        );
    }

    usort( $chunks, function( $a, $b ) { return $a['index'] - $b['index']; } );

    $assembled = implode( "\n\n", wp_list_pluck( $chunks, 'text' ) );

    return array(
        'store'            => 'wordpress',
        'source_url'       => $source_url,
        'content_type'     => $content_type,
        'is_chunked'       => count( $chunks ) > 1,
        'chunk_count'      => count( $chunks ),
        'assembled'        => $assembled,
        'assembled_length' => function_exists('mb_strlen') ? mb_strlen( $assembled ) : strlen( $assembled ),
        'chunks'           => array_values( $chunks ),
        // WP-DB storage carries no separate vector metadata; surface that fact
        // rather than letting the owner guess (the spec's taxonomy question).
        'metadata'         => array(),
        'metadata_note'    => esc_html__('Stored in the local WordPress database. Only the assembled text shown here is embedded — there are no separate vector metadata fields (e.g. taxonomy terms are not stored unless they were injected into the text itself).', 'mxchat'),
    );
}

/**
 * Read-only inspector for Pinecone entries. Mirrors get_pinecone_entry_content()
 * but keeps each vector's text + metadata instead of imploding, so the owner can
 * confirm exactly which metadata fields (text/source_url/type/last_updated/created_at/bot_id)
 * are present per chunk. READ-ONLY.
 */
private function inspect_pinecone_entry( $source_url, $entry_id, $bot_id ) {
    if ( ! class_exists('MxChat_Pinecone_Manager') ) {
        return new WP_Error( 'pinecone_unavailable', esc_html__('Pinecone manager not available.', 'mxchat') );
    }

    if ( $bot_id === 'default' || ! class_exists('MxChat_Multi_Bot_Manager') ) {
        $pinecone_options = get_option('mxchat_pinecone_addon_options');
        $api_key   = $pinecone_options['mxchat_pinecone_api_key'] ?? '';
        $host      = $pinecone_options['mxchat_pinecone_host'] ?? '';
        $namespace = $pinecone_options['mxchat_pinecone_namespace'] ?? '';
    } else {
        $bot_config = apply_filters('mxchat_get_bot_pinecone_config', array(), $bot_id);
        $api_key   = $bot_config['api_key'] ?? '';
        $host      = $bot_config['host'] ?? '';
        $namespace = $bot_config['namespace'] ?? '';
    }

    if ( empty($host) || empty($api_key) ) {
        return new WP_Error( 'pinecone_config', esc_html__('Pinecone not configured.', 'mxchat') );
    }

    // Document index (plan 362c31): the documents API hands back the same
    // id => {metadata} map the classic fetch does, so the inspection below is shared.
    // Manual entries carry no source_url (their vector id is a minted manual_* string,
    // not md5 of anything the row can hand us) — fetch the exact vector instead, the
    // way get_pinecone_entry_content() does. '_ungrouped_' is the table view's
    // synthetic display key for such rows.
    $exact_id = ( ( empty($source_url) || strpos($source_url, '_ungrouped_') === 0 ) && ! empty($entry_id) && is_string($entry_id) );

    if ( class_exists('MxChat_Pinecone_Documents') && MxChat_Pinecone_Documents::is_document_index( $bot_id ) ) {
        $docs_cfg   = array( 'api_key' => $api_key, 'host' => $host, 'namespace' => $namespace );
        if ( $exact_id ) {
            $vector_ids = array( $entry_id );
        } else {
            $vector_ids = array_merge( array( md5( $source_url ) ), MxChat_Pinecone_Documents::list_ids( md5( $source_url ) . '_chunk_', $docs_cfg ) );
        }
        $vectors    = MxChat_Pinecone_Documents::fetch( $vector_ids, $docs_cfg );
        if ( empty($vectors) ) {
            return new WP_Error( 'not_found', esc_html__('Entry not found in Pinecone.', 'mxchat') );
        }
    } else {
    if ( $exact_id ) {
        $vector_ids = array( $entry_id );
    } else {
    $base_id    = md5( $source_url );
    $vector_ids = array( $base_id );

    // NOTE: Pinecone's /vectors/list is a GET endpoint with query parameters.
    // A POST is answered 200-with-an-empty-body, which reads as "no vectors".
    $list_url    = "https://{$host}/vectors/list";
    $list_params = array( 'prefix' => $base_id . '_chunk_', 'limit' => 100 );
    if ( ! empty($namespace) ) {
        $list_params['namespace'] = $namespace;
    }

    $list_resp = wp_remote_get( $list_url . '?' . http_build_query( $list_params ), array(
        'headers' => array( 'Api-Key' => $api_key, 'accept' => 'application/json' ),
        'timeout' => 15,
    ) );

    if ( ! is_wp_error($list_resp) ) {
        $list_data = json_decode( wp_remote_retrieve_body($list_resp), true );
        if ( ! empty($list_data['vectors']) ) {
            foreach ( $list_data['vectors'] as $v ) {
                $vector_ids[] = $v['id'];
            }
        }
    }
    } // end md5(source_url) + chunk-prefix ids

    // NOTE: /vectors/fetch is a GET endpoint too, and Pinecone expects the ids
    // repeated (ids=a&ids=b) — http_build_query would emit ids[0]=a, so build
    // the query string explicitly.
    $fetch_query = array();
    foreach ( $vector_ids as $fetch_vid ) {
        $fetch_query[] = 'ids=' . rawurlencode( $fetch_vid );
    }
    if ( ! empty($namespace) ) {
        $fetch_query[] = 'namespace=' . rawurlencode( $namespace );
    }

    $fetch_resp = wp_remote_get( "https://{$host}/vectors/fetch?" . implode( '&', $fetch_query ), array(
        'headers' => array( 'Api-Key' => $api_key, 'accept' => 'application/json' ),
        'timeout' => 15,
    ) );

    if ( is_wp_error($fetch_resp) ) {
        return new WP_Error( 'pinecone_fetch', esc_html__('Failed to fetch from Pinecone.', 'mxchat') );
    }

    $fetch_data = json_decode( wp_remote_retrieve_body($fetch_resp), true );
    $vectors    = $fetch_data['vectors'] ?? array();

    if ( empty($vectors) ) {
        return new WP_Error( 'not_found', esc_html__('Entry not found in Pinecone.', 'mxchat') );
    }
    } // end classic (vector index) read

    // Whitelisted metadata fields the spec calls out — shown so devs can confirm
    // what is (and is NOT) stored per vector.
    $meta_fields  = array( 'text', 'source_url', 'type', 'last_updated', 'created_at', 'bot_id', 'chunk_index', 'total_chunks' );
    $chunks       = array();
    $content_type = '';
    foreach ( $vectors as $vid => $vector ) {
        $meta  = isset($vector['metadata']) && is_array($vector['metadata']) ? $vector['metadata'] : array();
        $text  = $meta['text'] ?? '';
        $index = isset($meta['chunk_index']) ? intval($meta['chunk_index']) : count($chunks);
        $content_type = $meta['type'] ?? $content_type;

        $clean_meta = array();
        foreach ( $meta_fields as $field ) {
            if ( array_key_exists( $field, $meta ) && $field !== 'text' ) {
                $clean_meta[ $field ] = is_scalar( $meta[ $field ] ) ? (string) $meta[ $field ] : wp_json_encode( $meta[ $field ] );
            }
        }

        $chunks[] = array(
            'index'     => $index,
            'text'      => $text,
            'length'    => function_exists('mb_strlen') ? mb_strlen( $text ) : strlen( $text ),
            'vector_id' => (string) $vid,
            'metadata'  => $clean_meta,
        );
    }

    usort( $chunks, function( $a, $b ) { return $a['index'] - $b['index']; } );

    $assembled = implode( "\n\n", wp_list_pluck( $chunks, 'text' ) );

    return array(
        'store'            => 'pinecone',
        'source_url'       => $source_url,
        'content_type'     => $content_type,
        'is_chunked'       => count( $chunks ) > 1,
        'chunk_count'      => count( $chunks ),
        'assembled'        => $assembled,
        'assembled_length' => function_exists('mb_strlen') ? mb_strlen( $assembled ) : strlen( $assembled ),
        'chunks'           => array_values( $chunks ),
        'metadata'         => array(),
        'metadata_note'    => esc_html__('Stored in Pinecone. Each chunk above lists the vector metadata fields actually present — if a field you expect (such as taxonomy terms) is missing here, it was not stored as metadata and is only searchable if it appears in the embedded text.', 'mxchat'),
    );
}

/**
 * AJAX: Save edited content — re-chunks and re-embeds as needed.
 * Works for both WordPress DB and Pinecone entries.
 */
public function ajax_mxchat_save_entry_content() {
    check_ajax_referer('mxchat_edit_entry_nonce', 'nonce');

    if ( ! current_user_can('manage_options') ) {
        wp_send_json_error( array( 'message' => 'Permission denied.' ) );
    }

    $source_url   = $this->sanitize_entry_source_url( isset($_POST['source_url']) ? wp_unslash($_POST['source_url']) : '' );
    $entry_id     = isset($_POST['entry_id']) ? absint($_POST['entry_id']) : 0;
    $content      = isset($_POST['content']) ? wp_kses_post( wp_unslash($_POST['content']) ) : '';
    $data_source  = isset($_POST['data_source']) ? sanitize_key($_POST['data_source']) : 'wordpress';
    $bot_id       = isset($_POST['bot_id']) ? sanitize_key($_POST['bot_id']) : 'default';
    $content_type = isset($_POST['content_type']) ? sanitize_key($_POST['content_type']) : 'content';

    if ( empty($content) ) {
        wp_send_json_error( array( 'message' => 'Content cannot be empty.' ) );
    }

    // Get the embedding API key
    $options = get_option('mxchat_options', array());
    $api_key = '';

    if ( $bot_id !== 'default' && class_exists('MxChat_Multi_Bot_Manager') ) {
        $bot_options = apply_filters('mxchat_get_bot_options', array(), $bot_id);
        $api_key = $bot_options['api_key'] ?? '';
    }
    if ( empty($api_key) ) {
        $api_key = $options['api_key'] ?? '';
    }

    if ( $data_source === 'pinecone' ) {
        // Pinecone branch. The WP-DB manual-entry delete below must never run here:
        // Pinecone ids are strings, and absint() on a digit-leading md5 hash would
        // yield a real (unrelated) WP row id.
        $raw_vector_id     = isset($_POST['entry_id']) ? sanitize_text_field( wp_unslash($_POST['entry_id']) ) : '';
        $is_manual_single  = empty($source_url) || strpos($source_url, '_ungrouped_') === 0;
        $is_manual_chunked = strpos($source_url, 'mxchat://') === 0;

        if ( $is_manual_single || $is_manual_chunked ) {
            // Manual content: remove the old vectors first, then store as fresh manual
            // content — submit_content_to_db mints a new unique identity (manual_* id
            // for a single vector, an mxchat:// chunk prefix if it now chunks).
            if ( $is_manual_chunked ) {
                // Minted identity: base + chunk vectors share the md5(mxchat://...) prefix.
                MxChat_Utils::delete_chunks_for_url( $source_url, $bot_id );
            } elseif ( ! empty($raw_vector_id) && class_exists('MxChat_Pinecone_Manager') ) {
                $pinecone_manager = MxChat_Pinecone_Manager::get_instance();
                $pinecone_options = $pinecone_manager->mxchat_get_bot_pinecone_options( $bot_id );
                if ( ! empty($pinecone_options['mxchat_pinecone_api_key']) && ! empty($pinecone_options['mxchat_pinecone_host']) ) {
                    $pinecone_manager->mxchat_delete_from_pinecone_by_vector_id(
                        $raw_vector_id,
                        $pinecone_options['mxchat_pinecone_api_key'],
                        $pinecone_options['mxchat_pinecone_host'],
                        $pinecone_options['mxchat_pinecone_namespace'] ?? ''
                    );
                }
            }
            $result = MxChat_Utils::submit_content_to_db( $content, '', $api_key, null, $bot_id, $content_type );
        } else {
            // URL-sourced entry: identity is md5(source_url). submit_content_to_db
            // handles delete-old-chunks → re-chunk → re-embed → store, and sweeps
            // stale chunk vectors when the content now fits in a single vector.
            $result = MxChat_Utils::submit_content_to_db( $content, $source_url, $api_key, md5($source_url), $bot_id, $content_type );
        }
    } else {
        global $wpdb;
        $table = $wpdb->prefix . 'mxchat_system_prompt_content';

        // If source_url is empty but we have an entry_id, look it up
        if ( empty($source_url) && $entry_id > 0 ) {
            $row = $wpdb->get_row( $wpdb->prepare( "SELECT source_url FROM {$table} WHERE id = %d", $entry_id ) );
            if ( $row && ! empty($row->source_url) ) {
                $source_url = $row->source_url;
            }
        }

        // For manual entries (no source_url or mxchat:// prefix), delete the old entry by ID first
        // so submit_content_to_db creates a replacement instead of a duplicate
        // Also treat legacy mxchat.ai source URLs as manual — old bug assigned the site URL to manual entries
        $is_legacy_manual = !empty($source_url) && strpos($source_url, 'mxchat.ai') !== false && strpos($source_url, 'mxchat://') !== 0;
        if ( $entry_id > 0 && (empty($source_url) || strpos($source_url, 'mxchat://') === 0 || $is_legacy_manual) ) {
            $wpdb->delete( $table, array( 'id' => $entry_id ), array( '%d' ) );
            // Clear legacy URL so submit_content_to_db generates a unique mxchat:// identifier
            // instead of reusing the shared URL (which would mass-delete other entries with the same URL)
            if ( $is_legacy_manual ) {
                $source_url = '';
            }
        }

        // Use the existing submit_content_to_db which handles chunking, Pinecone, and WP DB
        $vector_id = ! empty($source_url) ? md5($source_url) : md5('mxchat_manual_' . $entry_id);

        // submit_content_to_db already handles: delete old chunks → re-chunk → re-embed → store
        $result = MxChat_Utils::submit_content_to_db( $content, $source_url, $api_key, $vector_id, $bot_id, $content_type );
    }

    if ( is_wp_error($result) ) {
        wp_send_json_error( array( 'message' => $result->get_error_message() ) );
    }

    wp_send_json_success( array( 'message' => 'Content saved and re-embedded successfully.' ) );
}

public function mxchat_get_pdf_processing_status($pdf_url) {
    $pdf_url = esc_url_raw($pdf_url);
    $status = get_transient(sanitize_key('mxchat_pdf_status_' . md5($pdf_url)));

    if (!$status || !is_array($status)) {
        return false;
    }

    // Check for stalled processing (no updates for 5 minutes)
    if ($status['status'] === 'processing' && (time() - absint($status['last_update'])) > 300) {
        $status['status'] = 'error';
        $status['error'] = __('PDF processing appears to be stalled. No updates for over 5 minutes.', 'mxchat');
        
        // Save the updated status
        set_transient(
            sanitize_key('mxchat_pdf_status_' . md5($pdf_url)),
            array_map('sanitize_text_field', $status),
            DAY_IN_SECONDS
        );
    }

    $result = array(
        'total_pages' => absint($status['total_pages']),
        'processed_pages' => absint($status['processed_pages']),
        'failed_pages' => absint($status['failed_pages'] ?? 0),
        'percentage' => ($status['total_pages'] > 0)
            ? round((absint($status['processed_pages']) / absint($status['total_pages'])) * 100)
            : 0,
        'status' => sanitize_text_field($status['status']),
        'last_update' => human_time_diff(absint($status['last_update']), time()) . ' ' . esc_html__('ago', 'mxchat'),
        'failed_pages_list' => isset($status['failed_pages_list']) ? $status['failed_pages_list'] : array(),
        'completion_summary' => isset($status['completion_summary']) ? $status['completion_summary'] : null
    );
    
    // Add error message if present
    if (isset($status['error']) && !empty($status['error'])) {
        $result['error'] = sanitize_text_field($status['error']);
    }
    
    return $result;
}

    
public function mxchat_handle_sitemap_submission() {
    // Check if the form was submitted and verify permissions
    if (!isset($_POST['submit_sitemap']) || !current_user_can('manage_options')) {
        wp_die(esc_html__('Unauthorized access', 'mxchat'));
    }

    // Verify nonce
    check_admin_referer('mxchat_submit_sitemap_action', 'mxchat_submit_sitemap_nonce');

    // Validate URL
    if (!isset($_POST['sitemap_url']) || empty($_POST['sitemap_url'])) {
        set_transient('mxchat_admin_notice_error',
            esc_html__('Please provide a valid URL.', 'mxchat'),
            30
        );
        wp_safe_redirect(esc_url(admin_url('admin.php?page=mxchat-prompts')));
        exit;
    }

    $submitted_url = esc_url_raw($_POST['sitemap_url']);

    // Convert Google Drive sharing URLs to direct download URLs
    if ( strpos($submitted_url, 'drive.google.com') !== false ) {
        $file_id = '';
        if ( preg_match('/[?&]id=([a-zA-Z0-9_-]+)/', $submitted_url, $m) ) {
            $file_id = $m[1];
        } elseif ( preg_match('#/file/d/([a-zA-Z0-9_-]+)#', $submitted_url, $m) ) {
            $file_id = $m[1];
        }
        if ( ! empty($file_id) ) {
            $submitted_url = 'https://drive.google.com/uc?export=download&id=' . $file_id;
        }
    }

    // Get bot_id from form submission
    $bot_id = isset($_POST['bot_id']) ? sanitize_key($_POST['bot_id']) : 'default';

    // Get bot-specific options and validate the embedding decision —
    // custom-provider-aware (plan cbd5fd).
    $bot_options = $this->get_bot_options($bot_id);
    $options = !empty($bot_options) ? $bot_options : get_option('mxchat_options');

    $preflight = MxChat_Utils::embedding_preflight($options);
    if (!$preflight['ok']) {
        set_transient('mxchat_admin_notice_error', esc_html($preflight['reason']), 30);
        wp_safe_redirect(esc_url(admin_url('admin.php?page=mxchat-prompts')));
        exit;
    }
    $api_key = $preflight['api_key'];

    // Fetch URL — send an honest, versioned MXChat crawler UA (not a spoofed
    // browser). Stale browser UAs are exactly what WAFs like SiteGround's
    // ModSecurity flag as scrapers, 403-ing the fetch (including PDFs served
    // from the site's own media library, which route through this same call).
    // See mxchat_ingest_user_agent(). Accept is kept for content negotiation;
    // the browser-only Accept-Language fingerprint is dropped so it stays
    // coherent with a bot identity.
    $response = wp_remote_get($submitted_url, array(
        'timeout' => 30,
        'sslverify' => false,
        'user-agent' => mxchat_ingest_user_agent(),
        'headers' => array(
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        ),
    ));

    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
        $error_message = is_wp_error($response) ? $response->get_error_message() : 'HTTP Status: ' . wp_remote_retrieve_response_code($response);
        set_transient('mxchat_admin_notice_error',
            sprintf(
                esc_html__('Failed to fetch the URL: %s', 'mxchat'),
                esc_html($error_message)
            ),
            30
        );
        wp_safe_redirect(esc_url(admin_url('admin.php?page=mxchat-prompts')));
        exit;
    }

    $content_type = wp_remote_retrieve_header($response, 'content-type');
    $body_content = wp_remote_retrieve_body($response);

    if (empty($body_content)) {
        set_transient('mxchat_admin_notice_error',
            esc_html__('Empty response received from URL.', 'mxchat'),
            30
        );
        wp_safe_redirect(esc_url(admin_url('admin.php?page=mxchat-prompts')));
        exit;
    }

    // Handle PDF URL
    if ($this->mxchat_is_pdf_url($submitted_url, $response)) {
        $result = $this->mxchat_handle_pdf_for_knowledge_base($submitted_url, $response, $bot_id);

        if ($result === 'queued') {
            set_transient('mxchat_admin_notice_success',
                esc_html__('PDF queued for processing. Processing will start automatically.', 'mxchat'),
                30
            );
        } else {
            set_transient('mxchat_admin_notice_error',
                esc_html__('Failed to queue PDF processing: ', 'mxchat') . esc_html($result),
                30
            );
        }

        wp_safe_redirect(esc_url(admin_url('admin.php?page=mxchat-prompts')));
        exit;
    }

    // Handle Sitemap XML
    if (strpos($content_type, 'xml') !== false || strpos($body_content, '<urlset') !== false) {
        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body_content);
        $xml_errors = libxml_get_errors();
        libxml_clear_errors();

        if ($xml === false || !empty($xml_errors)) {
            set_transient('mxchat_admin_notice_error',
                esc_html__('Invalid sitemap XML. Please provide a valid sitemap.', 'mxchat'),
                30
            );
            wp_safe_redirect(esc_url(admin_url('admin.php?page=mxchat-prompts')));
            exit;
        }

        $result = $this->mxchat_handle_sitemap_for_knowledge_base($xml, $submitted_url, $bot_id);

        if ($result === 'queued') {
            set_transient('mxchat_admin_notice_success',
                esc_html__('Sitemap queued for processing. Processing will start automatically.', 'mxchat'),
                30
            );
        } else {
            // Surface the reason the handler already computed (embedding pre-flight,
            // empty sitemap, queue failure). The old message pointed at the status
            // area, which is empty on this path — nothing was ever queued.
            if (is_string($result) && $result !== '') {
                set_transient('mxchat_admin_notice_error',
                    esc_html__('Failed to queue sitemap processing: ', 'mxchat') . esc_html($result),
                    30
                );
            } else {
                set_transient('mxchat_admin_notice_error',
                    esc_html__('Failed to queue sitemap processing.', 'mxchat'),
                    30
                );
            }
        }

        wp_safe_redirect(esc_url(admin_url('admin.php?page=mxchat-prompts')));
        exit;
    }

    // Handle Regular URL (single page)
    $page_content = $this->mxchat_extract_main_content($body_content);
    $sanitized_content = $this->mxchat_sanitize_content_for_api($page_content);

    //error_log('[MXCHAT-URL-DEBUG] URL: ' . $submitted_url);
    //error_log('[MXCHAT-URL-DEBUG] Extracted page_content length: ' . strlen($page_content));
    //error_log('[MXCHAT-URL-DEBUG] Sanitized content length: ' . strlen($sanitized_content));
    //error_log('[MXCHAT-URL-DEBUG] Content preview: ' . substr($sanitized_content, 0, 500));

    if (empty($sanitized_content)) {
        set_transient('mxchat_admin_notice_error',
            esc_html__('No valid content found on the provided URL.', 'mxchat'),
            30
        );
        wp_safe_redirect(esc_url(admin_url('admin.php?page=mxchat-prompts')));
        exit;
    }

    // For single URLs, process immediately using submit_content_to_db
    // This handles chunking automatically for large content
    $db_result = MxChat_Utils::submit_content_to_db(
        $sanitized_content,
        $submitted_url,
        $api_key,
        null,
        $bot_id,
        'url', // content_type
        MxChat_Utils::extract_page_title($body_content) // the page's own title (plan d9ee66)
    );

    if (is_wp_error($db_result)) {
        $error_message = esc_html__('Failed to store content in database: ', 'mxchat') . esc_html($db_result->get_error_message());
        set_transient('mxchat_admin_notice_error', $error_message, 30);
    } else {
        $success_message = esc_html__('URL content successfully submitted!', 'mxchat');
        set_transient('mxchat_admin_notice_success', $success_message, 30);
    }

    wp_safe_redirect(esc_url(admin_url('admin.php?page=mxchat-prompts')));
    exit;
}


public function mxchat_get_single_url_status() {
    $status = get_transient('mxchat_single_url_status');
    if (!$status) {
        return null;
    }
    
    // Add human-readable time
    if (isset($status['timestamp'])) {
        $status['human_time'] = human_time_diff(strtotime($status['timestamp']), current_time('timestamp')) . ' ' . __('ago', 'mxchat');
    }
    
    return $status;
}

public function mxchat_handle_sitemap_for_knowledge_base($xml, $sitemap_url, $bot_id = 'default') {
    if (!current_user_can('manage_options')) {
        return false;
    }

    try {
        $sitemap_url = esc_url_raw($sitemap_url);

        if (!$xml || !is_object($xml)) {
            throw new Exception(__('Invalid XML object provided', 'mxchat'));
        }

        // Get bot-specific embedding API for validation
        $bot_options = $this->get_bot_options($bot_id);
        $options = !empty($bot_options) ? $bot_options : get_option('mxchat_options');
        
        // Test the embedding API before processing
        $test_phrase = "Test embedding generation for MxChat";
        $test_result = $this->mxchat_generate_embedding($test_phrase, $bot_id);
        
        if (is_string($test_result)) {
            throw new Exception(__('Embedding API validation failed: ', 'mxchat') . $test_result);
        }
        
        if (!is_array($test_result)) {
            throw new Exception(__('Embedding API returned unexpected result type. Please check your configuration.', 'mxchat'));
        }

        // Extract URLs from sitemap
        $urls = array();
        foreach ($xml->url as $url_element) {
            $url = esc_url_raw((string)$url_element->loc);
            if ($url) {
                $urls[] = array('url' => $url);
            }
        }

        $total_urls = count($urls);

        if ($total_urls < 1) {
            throw new Exception(__('No valid URLs found in sitemap', 'mxchat'));
        }

        // Create unique queue ID
        $queue_id = 'sitemap_' . md5($sitemap_url . time());

        // Add URLs to queue
        $queued_count = $this->mxchat_add_to_queue($queue_id, 'url', $urls, $bot_id);

        if ($queued_count === 0) {
            throw new Exception(__('Failed to add URLs to processing queue', 'mxchat'));
        }

        // Store queue metadata
        $this->mxchat_set_queue_meta($queue_id, 'source_url', $sitemap_url);
        $this->mxchat_set_queue_meta($queue_id, 'queue_type', 'sitemap');
        $this->mxchat_set_queue_meta($queue_id, 'total_items', $total_urls);
        $this->mxchat_set_queue_meta($queue_id, 'bot_id', $bot_id);
        $this->mxchat_set_queue_meta($queue_id, 'created_at', current_time('mysql'));

        // Store queue ID in transient for status tracking
        set_transient('mxchat_active_queue_sitemap', $queue_id, DAY_IN_SECONDS);
        set_transient('mxchat_last_sitemap_url', $sitemap_url, DAY_IN_SECONDS);

        return 'queued';

    } catch (Exception $e) {
        $error_message = $e->getMessage();
        //error_log(sprintf(esc_html__('Error preparing sitemap for processing: %s', 'mxchat'), esc_html($error_message)));
        
        return $error_message;
    }
    
}

/**
 * Remove shortcode tags but preserve the content inside them
 * Example: [vc_column]Hello World[/vc_column] becomes "Hello World"
 *
 * @param string $content The content containing shortcodes
 * @return string Content with shortcode tags removed but inner content preserved
 */
/**
 * Single-pass HTML entity decode for text entering the knowledge base.
 * The corpus should hold what a human reads: a stored `&amp;` consumes
 * extra tokens, distorts the vector away from the form a visitor's
 * question uses, and can be quoted back verbatim in an answer.
 * Deliberately NOT looped to a fixed point — a stored `&amp;amp;` is a
 * legitimate literal `&amp;` and must not collapse further (data loss).
 * UTF-8 charset keeps multibyte (CJK/RTL) text untouched. Both assembly
 * paths call this at their output points so the treatment cannot drift.
 * (Plan d2c92e.)
 */
private function mxchat_decode_entities_for_indexing($text) {
    return html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * Price lines for a product's indexed text, pinned to the store's BASE currency.
 *
 * The four product assembly paths each used to call get_woocommerce_currency_symbol()
 * with no argument, which resolves the currency active on the CURRENT request.
 * Multi-currency plugins (CURCY, WOOCS, Aelia, WPML Multicurrency) filter that per
 * request, so whichever currency the store happened to be serving when an import ran
 * was frozen into every product it indexed. The amounts have the mirror problem: the
 * woocommerce_product_get_* filters convert prices in the 'view' context but not in
 * 'edit', so a converted amount could be paired with an unconverted symbol and produce
 * a price that is not merely wrong but incoherent.
 *
 * Base currency option + 'edit' context makes both halves agree and makes the output
 * independent of when the import ran. The currency CODE is emitted alongside the symbol
 * so the model cannot read a bare "$" as USD on a store whose plugin swapped symbols.
 * (Plan 7403ec.)
 *
 * Two developer filters (plan 66cd11), for stores whose stored price is not what a
 * visitor should be told (quote-only products kept at 0, for example):
 *   mxchat_product_index_prices ( array $prices, WC_Product $product ) - the three
 *     amounts read below, keys regular_price / sale_price / price. '' for a key leaves
 *     its line out, as an empty price does. A non-array return, or a missing or
 *     non-scalar key, keeps the stored value.
 *   mxchat_product_price_lines ( string $lines, WC_Product $product, array $prices ) -
 *     the finished lines. A non-string return keeps them as built.
 * Every product path (import, auto-sync, re-import) builds its price lines here.
 */
private function mxchat_product_price_lines($product) {
    if (!is_object($product) || !method_exists($product, 'get_regular_price')) {
        return '';
    }

    $currency = get_option('woocommerce_currency');
    $currency = is_string($currency) ? trim($currency) : '';
    $symbol   = ($currency !== '')
        ? get_woocommerce_currency_symbol($currency)
        : get_woocommerce_currency_symbol();
    $symbol   = $this->mxchat_decode_entities_for_indexing($symbol);

    $regular_price = $product->get_regular_price('edit');
    $sale_price    = $product->get_sale_price('edit');
    $price         = $product->get_price('edit');

    $prices = array(
        'regular_price' => $regular_price,
        'sale_price'    => $sale_price,
        'price'         => $price,
    );
    $filtered = apply_filters('mxchat_product_index_prices', $prices, $product);
    if (is_array($filtered)) {
        foreach ($prices as $key => $value) {
            if (array_key_exists($key, $filtered) && is_scalar($filtered[$key]) && $filtered[$key] !== $value) {
                $prices[$key] = (string) $filtered[$key];
            }
        }
    }
    $regular_price = $prices['regular_price'];
    $sale_price    = $prices['sale_price'];
    $price         = $prices['price'];

    $lines = '';

    if (!empty($regular_price)) {
        $lines .= "Price: " . $this->mxchat_format_indexed_price($regular_price, $currency, $symbol) . "\n";
    } elseif (!empty($price)) {
        $lines .= "Price: " . $this->mxchat_format_indexed_price($price, $currency, $symbol) . "\n";
    }

    if (!empty($sale_price) && $sale_price !== $regular_price) {
        $lines .= "Sale Price: " . $this->mxchat_format_indexed_price($sale_price, $currency, $symbol) . "\n";
    }

    if ($product->is_type('variable')) {
        list($min_price, $max_price) = $this->mxchat_variation_price_range($product);
        if ($min_price !== null && $max_price !== null && (float) $min_price !== (float) $max_price) {
            $lines .= "Price Range: " . $this->mxchat_format_indexed_price($min_price, $currency, $symbol)
                . " - " . $this->mxchat_format_indexed_price($max_price, $currency, $symbol) . "\n";
        }
    }

    $filtered_lines = apply_filters('mxchat_product_price_lines', $lines, $product, $prices);

    return is_string($filtered_lines) ? $filtered_lines : $lines;
}

/**
 * One indexed price amount, labelled with its currency code.
 *
 * "INR 1299.00 (Rs.1299.00)" — the code is what the model should reason from; the symbol
 * is kept so a quoted price still reads naturally. Falls back to the old symbol-only
 * shape when WooCommerce has no base currency configured, and drops the parenthetical
 * when the symbol is absent or IS the code (several currencies have no distinct glyph).
 */
private function mxchat_format_indexed_price($amount, $currency, $symbol) {
    $amount = (string) $amount;

    if ($currency === '') {
        return $symbol . $amount;
    }

    if ($symbol === '' || $symbol === $currency) {
        return $currency . ' ' . $amount;
    }

    return $currency . ' ' . $amount . ' (' . $symbol . $amount . ')';
}

/**
 * Min/max variation price read from the variations themselves in 'edit' context.
 *
 * get_variation_price() reads WooCommerce's display price cache, which multi-currency
 * plugins populate with converted values — the same defect the rest of this helper
 * exists to remove. Returns raw stored strings (not floats) so the indexed text keeps
 * the store's own price formatting, and (null, null) when no variation carries a price.
 */
private function mxchat_variation_price_range($product) {
    $min_raw = null;
    $max_raw = null;
    $min_val = null;
    $max_val = null;

    $children = method_exists($product, 'get_children') ? $product->get_children() : array();

    foreach ($children as $child_id) {
        $variation = wc_get_product($child_id);
        if (!$variation) {
            continue;
        }
        $raw = $variation->get_price('edit');
        if ($raw === '' || $raw === null) {
            continue;
        }
        $val = (float) $raw;
        if ($min_val === null || $val < $min_val) {
            $min_val = $val;
            $min_raw = $raw;
        }
        if ($max_val === null || $val > $max_val) {
            $max_val = $val;
            $max_raw = $raw;
        }
    }

    return array($min_raw, $max_raw);
}

private function strip_shortcode_tags_preserve_content($content) {
    // Single-pass regex removes all shortcode brackets: [tag], [tag attr="val"], [/tag], [tag /]
    // Content between tags is inherently preserved since only brackets are targeted
    $result = preg_replace('/\[\/?\w[\w-]*[^\]]*\]/', '', $content);
    return ($result !== null) ? $result : $content;
}

/**
 * Text a page pulls in by REFERENCE, resolved by lookup, never rendered (plan 735943).
 *
 * A synced pattern is stored as a self-closing block comment that names a
 * wp_block post (wp:block with a ref), and theme block shortcodes such as
 * WoodMart's HTML Block name another post by id. The assembler never runs
 * the_content (that would execute every shortcode on the site inside a bulk
 * admin request), so both references stripped to nothing and the chatbot
 * never saw text the visitor reads on the page. Each reference is replaced
 * with the referenced post's own post_content when that post exists, is
 * published and has no password; the usual shortcode strip and tag strip
 * then run over the inlined markup exactly as over the page's own.
 *
 * Guards: depth 3 (a pattern may hold a pattern, which may hold one more),
 * the chain of ids being inlined ends a self-reference or a cycle, and the
 * text inlined per page is capped (mxchat_reference_inline_cap, 200,000
 * characters). A reference that does not resolve is left in place and is
 * removed by the strips exactly as before.
 *
 * The shortcode map is filterable (mxchat_reference_shortcodes): shortcode
 * name => the attribute that carries the post id. Default: html_block / id.
 *
 * @param string $content Raw post_content.
 * @param int    $depth   0 at the page itself.
 * @param array  $chain   Ids being inlined on the current chain (cycle guard).
 * @param int    $budget  Characters still allowed on this page.
 * @return string
 */
private function mxchat_inline_referenced_content($content, $depth = 0, $chain = array(), &$budget = null) {
    if (!is_string($content) || $content === '') {
        return (string) $content;
    }
    if ($budget === null) {
        $budget = max(0, (int) apply_filters('mxchat_reference_inline_cap', 200000));
    }
    if ($depth >= 3 || $budget <= 0) {
        return $content;
    }

    $self    = $this;
    $resolve = function ($id) use ($self, $depth, $chain, &$budget) {
        $id = (int) $id;
        if ($id <= 0 || in_array($id, $chain, true) || $budget <= 0) {
            return null;
        }
        $ref = get_post($id);
        if (!($ref instanceof WP_Post) || $ref->post_status !== 'publish' || (string) $ref->post_password !== '') {
            return null;
        }
        $text = (string) $ref->post_content;
        if (strlen($text) > $budget) {
            $text = function_exists('mb_strcut') ? mb_strcut($text, 0, $budget) : substr($text, 0, $budget);
        }
        $budget -= strlen($text);
        $next = $chain;
        $next[] = $id;
        $r = new ReflectionMethod($self, 'mxchat_inline_referenced_content');
        if (PHP_VERSION_ID < 80100) {
            $r->setAccessible(true); // needed before PHP 8.1, deprecated from 8.5
        }
        return "\n" . $r->invokeArgs($self, array($text, $depth + 1, $next, &$budget)) . "\n";
    };

    // The shapes, in order (synced patterns first, then the reference shortcodes), come
    // from one list that the synced-pattern re-sync reads too (plan 3f95de).
    foreach ($this->mxchat_reference_shapes() as $shape) {
        if (strpos($content, $shape['needle']) === false) {
            continue;
        }
        $content = preg_replace_callback($shape['regex'], function ($m) use ($resolve, $shape) {
            $id   = self::mxchat_reference_match_id($shape, $m);
            $text = $id ? $resolve($id) : null;
            return ($text === null) ? $m[0] : $text;
        }, $content);
    }

    return $content;
}

/**
 * The shapes in which a page pulls in another post's text by reference, listed once
 * (plan 3f95de) so the import (mxchat_inline_referenced_content, plan 735943) and the
 * synced-pattern re-sync (mxchat_find_pattern_users) can never read different lists.
 *
 * Each shape: 'needle' (text every match contains: the cheap pre-test), 'regex' (one
 * reference; group 1 holds its attributes), 'attr' (null for the block comment, whose
 * JSON carries 'ref'; otherwise the shortcode attribute that carries the post id).
 *
 *   1. Synced patterns: <!-- wp:block {"ref":123} /--> (pattern overrides keep the ref).
 *   2. Reference shortcodes: [html_block id="123"] and whatever the filter adds
 *      (mxchat_reference_shortcodes: shortcode name => attribute; default html_block / id).
 *
 * @return array[]
 */
private function mxchat_reference_shapes() {
    $shapes = array(
        array('needle' => 'wp:block', 'regex' => '/<!--\s*wp:block\s+(\{.*?\})\s*\/-->/s', 'attr' => null),
    );
    $map = apply_filters('mxchat_reference_shortcodes', array('html_block' => 'id'));
    foreach ((array) $map as $tag => $attr) {
        if (!is_string($tag) || !is_string($attr) || !preg_match('/^[A-Za-z0-9_-]+$/', $tag) || !preg_match('/^[A-Za-z0-9_-]+$/', $attr)) {
            continue;
        }
        $shapes[] = array('needle' => '[' . $tag, 'regex' => '/\[' . preg_quote($tag, '/') . '(\s[^\]]*)?\]/', 'attr' => $attr);
    }
    return $shapes;
}

/**
 * The post id one reference names (0 when it names none).
 *
 * @param array $shape One entry of mxchat_reference_shapes().
 * @param array $m     The regex match.
 * @return int
 */
private static function mxchat_reference_match_id($shape, $m) {
    if ($shape['attr'] === null) {
        $attrs = json_decode($m[1], true);
        return (is_array($attrs) && isset($attrs['ref'])) ? (int) $attrs['ref'] : 0;
    }
    $atts = shortcode_parse_atts(isset($m[1]) ? trim(rtrim(trim($m[1]), '/')) : '');
    return (is_array($atts) && isset($atts[$shape['attr']])) ? (int) $atts[$shape['attr']] : 0;
}

public function mxchat_sanitize_content_for_api($content) {
    //error_log('[MXCHAT-SANITIZE] Original content preview: ' . substr($content, 0, 500) . '...');

    // Remove shortcode tags but PRESERVE content inside them
    $content = $this->strip_shortcode_tags_preserve_content($content);

    // Remove script, style tags, and HTML comments
    $content = preg_replace('/<script\b[^>]*>(.*?)<\/script>/is', '', $content);
    $content = preg_replace('/<style\b[^>]*>(.*?)<\/style>/is', '', $content);
    $content = preg_replace('/<!--(.|\s)*?-->/', '', $content);

    // Remove all HTML tags and decode HTML entities
    $content = wp_strip_all_tags($content);
    $content = html_entity_decode($content, ENT_QUOTES | ENT_HTML5);
    
    // Normalize whitespace but preserve paragraph breaks
    // First, normalize line endings to \n
    $content = str_replace(["\r\n", "\r"], "\n", $content);
    // Replace multiple spaces/tabs with single space, but preserve newlines
    $content = preg_replace('/[ \t]+/', ' ', $content);
    // Replace 3+ newlines with 2 newlines (max 2 blank lines)
    $content = preg_replace('/\n{3,}/', "\n\n", $content);
    // Trim each line
    $lines = explode("\n", $content);
    $lines = array_map('trim', $lines);
    $content = implode("\n", $lines);
    // Final trim
    $content = trim($content);
    
    // Remove control characters (which can cause database issues) but preserve \n (0x0A) and \r (0x0D)
    $content = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $content);
    
    // Remove NULL bytes which can cause database errors
    $content = str_replace("\0", "", $content);
    
    // Ensure valid UTF-8 encoding
    $content = wp_check_invalid_utf8($content);
    
    // Remove extremely long runs with no whitespace (base64 blobs, minified JS).
    // Counts CHARACTERS (/u), and never strips a run containing characters from a
    // script written without spaces — Japanese, Chinese, Thai, Khmer, Lao, Myanmar —
    // where a normal paragraph is legitimately one unbroken run.
    $content = preg_replace_callback('/\S{300,}/u', function ($m) {
        return preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Khmer}\p{Lao}\p{Myanmar}]/u', $m[0]) ? $m[0] : ' ';
    }, $content);

    // Remove emoji/symbol blocks only — not the whole supplementary plane, which
    // also holds CJK Extension B ideographs used in real Chinese/Japanese names.
    // A ZWJ (U+200D) BETWEEN stripped pictographs is consumed with them, so a
    // family sequence like 👨‍👩‍👧 leaves no invisible zero-width residue behind
    // (the joiner between NON-emoji characters — Hindi conjuncts — is untouched).
    $content = preg_replace('/[\x{1F000}-\x{1F0FF}\x{1F300}-\x{1FAFF}](?:\x{200D}[\x{1F000}-\x{1F0FF}\x{1F300}-\x{1FAFF}])*/u', '', $content);

    // There is deliberately NO catch-all character allowlist here (plan 209e57;
    // one existed until 3.2.20). Every genuinely dangerous byte is already gone:
    // control characters, null bytes, invalid UTF-8 and the emoji blocks are all
    // stripped above. The allowlist's only remaining effect was to damage scripts
    // nobody thought to enumerate — Unicode Cf (Format) was missing, so it
    // replaced the zero-width joiner/non-joiner with spaces and silently split
    // Persian words (می‌روم → می روم) and broke Hindi conjuncts (क्‍ष → क् ष).
    // Do not add one back; the failure mode of an allowlist is exactly this.

    // Limit to reasonable length if needed (byte limit — MySQL TEXT is byte-sized,
    // but cut on a character boundary so a multibyte char is never split mid-sequence)
    $max_length = 65000; // Just under MySQL TEXT field limit
    if (strlen($content) > $max_length) {
        $content = mb_strcut($content, 0, $max_length, 'UTF-8');
    }
    
    //error_log('[MXCHAT-SANITIZE] Sanitized content preview: ' . substr($content, 0, 500) . '...');
    return $content;
}
public function mxchat_extract_main_content($html) {
    if (empty($html)) {
        return '';
    }
    try {
        $dom = new DOMDocument;
        libxml_use_internal_errors(true); // Suppress HTML parsing errors
        @$dom->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'), LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        $xpath = new DOMXPath($dom);
        
        // For debugging purposes
        $debugEnabled = true; // Set to true to enable debugging output
        $debug = function($message) use ($debugEnabled) {
            if ($debugEnabled) {
                //error_log('[MXCHAT-EXTRACT-DEBUG] ' . $message);
            }
        };
        
        // Direct targeting for Gerow theme posts
        $post_text = $xpath->query('//div[contains(@class, "post-text")]');
        if ($post_text && $post_text->length > 0) {
            $debug("Found post-text directly");
            $content = '';
            foreach ($post_text as $node) {
                $content .= $dom->saveHTML($node);
            }
            if (!empty($content)) {
                $debug("Returning post-text content");
                return $content;
            }
        }
        
        // Try to get the blog details content which contains the post-text
        $blog_details = $xpath->query('//div[contains(@class, "blog-details-content")]');
        if ($blog_details && $blog_details->length > 0) {
            $debug("Found blog-details-content");
            $content = '';
            foreach ($blog_details as $node) {
                $content .= $dom->saveHTML($node);
            }
            if (!empty($content)) {
                $debug("Returning blog-details-content");
                return $content;
            }
        }
        
        // Try to get the article which contains the blog details
        $article = $xpath->query('//article[contains(@class, "blog-details-wrap")]');
        if ($article && $article->length > 0) {
            $debug("Found article with blog-details-wrap");
            $content = '';
            foreach ($article as $node) {
                $content .= $dom->saveHTML($node);
            }
            if (!empty($content)) {
                $debug("Returning article content");
                return $content;
            }
        }
        
        // Try even broader with the blog-item-wrap
        $blog_item = $xpath->query('//div[contains(@class, "blog-item-wrap")]');
        if ($blog_item && $blog_item->length > 0) {
            $debug("Found blog-item-wrap");
            $content = '';
            foreach ($blog_item as $node) {
                $content .= $dom->saveHTML($node);
            }
            if (!empty($content)) {
                $debug("Returning blog-item-wrap content");
                return $content;
            }
        }
        
        // Specific Gerow theme path
        $gerow_path = $xpath->query('//section[contains(@class, "blog-area")]//div[contains(@class, "post-text")]');
        if ($gerow_path && $gerow_path->length > 0) {
            $debug("Found Gerow theme path to post-text");
            $content = '';
            foreach ($gerow_path as $node) {
                $content .= $dom->saveHTML($node);
            }
            if (!empty($content)) {
                $debug("Returning Gerow post-text content");
                return $content;
            }
        }
        
        // Generic blog post selectors
        $selectors = [
            // Bricks: the whole page body (its Post Content element alone would match "post-content" below)
            '//main[@id="brx-content"]',
            // Blog post specific selectors
            '//div[contains(@class, "post-text")]',
            '//article[contains(@class, "blog-post-item")]//div[contains(@class, "post-text")]',
            '//div[contains(@class, "blog-details-content")]',
            '//article[contains(@class, "blog-details-wrap")]',
            '//div[contains(@class, "entry-content")]',
            '//div[contains(@class, "blog-content")]',
            '//div[contains(@class, "blog-item-wrap")]',
            
            // More general content selectors
            '//div[contains(@class, "page__content")]',
            '//div[contains(@class, "elementor-widget-container")]',
            '//div[contains(@class, "elementor-text-editor")]',
            '//div[contains(@class, "elementor-widget-text-editor")]',
            '//*[contains(@class, "entry-content")]',
            '//*[contains(@class, "post-content")]',
            '//*[contains(@class, "article-content")]',
            '//*[@id="content"]',
            '//*[@id="main-content"]',
            '//section[contains(@class, "blog-area")]',
            '//article',
            '//main',
            '//div[contains(@class, "content")]'
        ];
        
        // First handle Elementor content - get only leaf widget containers to avoid duplicates
        $debug("Checking for Elementor content");
        // Get widget containers that are direct children of widgets (not nested inside other widget containers)
        $elementor_widgets = $xpath->query('//div[contains(@class, "elementor-widget")]//div[contains(@class, "elementor-widget-container")]');
        if ($elementor_widgets && $elementor_widgets->length > 0) {
            $debug("Found Elementor widgets");
            $seen_content = array(); // Track seen content to avoid duplicates
            $combined_content = '';
            foreach ($elementor_widgets as $widget) {
                $widget_content = $dom->saveHTML($widget);
                if (!empty($widget_content)) {
                    // Create a hash of the content to detect duplicates
                    $content_hash = md5($widget_content);
                    if (!isset($seen_content[$content_hash])) {
                        $seen_content[$content_hash] = true;
                        $combined_content .= $widget_content;
                    }
                }
            }
            if (!empty($combined_content)) {
                $debug("Returning Elementor content");
                return $combined_content;
            }
        }
        
        // Try standard selectors one by one
        foreach ($selectors as $selector) {
            $debug("Trying selector: " . $selector);
            $nodes = $xpath->query($selector);
            if ($nodes && $nodes->length > 0) {
                $debug("Found " . $nodes->length . " matches for selector: " . $selector);
                // Only take the FIRST matching node to avoid duplicate content
                // (pages often have nested or multiple containers with same class)
                $content = $dom->saveHTML($nodes->item(0));
                if (!empty($content)) {
                    $debug("Returning content from selector: " . $selector . " (first match only)");
                    return $content;
                }
            }
        }
        
        // Manual regex fallback for post-text if DOM methods fail
        $debug("Trying regex fallback");
        if (preg_match('/<div class="post-text">(.*?)<\/div>\s*<\/div>\s*<\/div>/s', $html, $matches)) {
            $debug("Found post-text via regex");
            return '<div class="post-text">' . $matches[1] . '</div>';
        }
        
        // Try to extract the blog section as a whole
        $blog_section = $xpath->query('//section[contains(@class, "blog-area")]');
        if ($blog_section && $blog_section->length > 0) {
            $debug("Found blog-area section");
            $content = '';
            foreach ($blog_section as $node) {
                $content .= $dom->saveHTML($node);
            }
            if (!empty($content)) {
                $debug("Returning blog-area section content");
                return $content;
            }
        }

        // Generic container selectors for non-CMS sites (like .asp pages)
        $debug("Trying generic container selectors");
        $generic_selectors = [
            '//div[@id="main"]',
            '//div[@id="wrapper"]',
            '//div[@id="page"]',
            '//div[@id="site-content"]',
            '//div[contains(@class, "main-content")]',
            '//div[contains(@class, "page-content")]',
            '//div[contains(@class, "site-content")]',
        ];

        foreach ($generic_selectors as $selector) {
            $debug("Trying generic selector: " . $selector);
            $nodes = $xpath->query($selector);
            if ($nodes && $nodes->length > 0) {
                $content = $dom->saveHTML($nodes->item(0));
                if (!empty($content)) {
                    $debug("Returning content from generic selector: " . $selector);
                    return $content;
                }
            }
        }

        // Paragraph-based content detection - find regions with substantial text
        $debug("Trying paragraph-based content detection");
        $paragraphs = $xpath->query('//p[string-length(normalize-space()) > 50]');
        if ($paragraphs && $paragraphs->length >= 3) {
            $debug("Found " . $paragraphs->length . " substantial paragraphs");
            // Collect all substantial paragraphs and their content
            $paragraph_content = '';
            foreach ($paragraphs as $p) {
                $paragraph_content .= $dom->saveHTML($p) . "\n";
            }
            if (!empty($paragraph_content)) {
                $debug("Returning paragraph-based content");
                return $paragraph_content;
            }
        }

        // Improved body fallback - strip nav/header/footer elements first
        $debug("Using improved body fallback");
        $body = $dom->getElementsByTagName('body');
        if ($body->length > 0) {
            // Clone the body to avoid modifying the original DOM
            $body_clone = $body->item(0)->cloneNode(true);

            // Remove common non-content elements by tag name
            $remove_tags = ['nav', 'header', 'footer', 'aside', 'script', 'style', 'noscript'];
            foreach ($remove_tags as $tag) {
                $elements = $body_clone->getElementsByTagName($tag);
                // Iterate backwards to safely remove elements
                for ($i = $elements->length - 1; $i >= 0; $i--) {
                    $el = $elements->item($i);
                    if ($el && $el->parentNode) {
                        $el->parentNode->removeChild($el);
                    }
                }
            }

            // Remove elements with common non-content class names using XPath on the cloned body
            $temp_dom = new DOMDocument();
            @$temp_dom->appendChild($temp_dom->importNode($body_clone, true));
            $temp_xpath = new DOMXPath($temp_dom);

            $remove_class_patterns = [
                '//*[contains(@class, "nav")]',
                '//*[contains(@class, "menu")]',
                '//*[contains(@class, "sidebar")]',
                '//*[contains(@class, "footer")]',
                '//*[contains(@class, "header")]',
                '//*[contains(@id, "nav")]',
                '//*[contains(@id, "menu")]',
                '//*[contains(@id, "sidebar")]',
                '//*[contains(@id, "footer")]',
                '//*[contains(@id, "header")]',
            ];

            foreach ($remove_class_patterns as $pattern) {
                $elements = $temp_xpath->query($pattern);
                if ($elements) {
                    for ($i = $elements->length - 1; $i >= 0; $i--) {
                        $el = $elements->item($i);
                        if ($el && $el->parentNode) {
                            $el->parentNode->removeChild($el);
                        }
                    }
                }
            }

            $cleaned_content = $temp_dom->saveHTML();
            if (!empty($cleaned_content)) {
                $debug("Returning cleaned body content");
                return $cleaned_content;
            }
        }

        // Last resort: return the original HTML
        $debug("Returning original HTML");
        return $html;
    } catch (Exception $e) {
        //error_log('[MXCHAT-ERROR] Content extraction failed: ' . $e->getMessage());
        return $html; // Return original HTML if parsing fails
    } finally {
        libxml_clear_errors();
    }
}
public function mxchat_get_sitemap_processing_status($sitemap_url) {
    $sitemap_url = esc_url_raw($sitemap_url);
    $status_key = sanitize_key('mxchat_sitemap_status_' . md5($sitemap_url));
    $status = get_transient($status_key);
    
    if (!$status || !is_array($status)) {
        return false;
    }
    
    // Auto-complete check: if all URLs are processed but status isn't complete
    if (isset($status['processed_urls']) && isset($status['total_urls']) && 
        $status['processed_urls'] >= $status['total_urls'] && 
        isset($status['status']) && $status['status'] !== 'complete' && 
        $status['status'] !== 'error') {
        
        // Mark as complete
        $status['status'] = 'complete';
        $status['processed_urls'] = $status['total_urls']; // Ensure exact match
        
        // Update the transient with the corrected status
        set_transient($status_key, $status, DAY_IN_SECONDS);
    }
    
    return array(
        'total_urls' => absint($status['total_urls']),
        'processed_urls' => absint($status['processed_urls']),
        'failed_urls' => absint($status['failed_urls'] ?? 0),
        'percentage' => ($status['total_urls'] > 0)
            ? round((absint($status['processed_urls']) / absint($status['total_urls'])) * 100)
            : 0,
        'status' => sanitize_text_field($status['status']),
        'last_update' => human_time_diff(absint($status['last_update']), time()) . ' ' . esc_html__('ago', 'mxchat'),
        'error' => isset($status['error']) ? sanitize_text_field($status['error']) : '',
        'last_error' => isset($status['last_error']) ? sanitize_text_field($status['last_error']) : '',
        'failed_urls_list' => isset($status['failed_urls_list']) ? $status['failed_urls_list'] : array()
    );
}

public function mxchat_ajax_get_status_updates() {
    try {
        // Verify the request
        check_ajax_referer('mxchat_status_nonce', 'nonce');
        
        // Get active queue IDs (the transient, else the newest unfinished queue: plan 495b92)
        $sitemap_queue_id = $this->mxchat_get_active_queue_id('sitemap');
        $pdf_queue_id = $this->mxchat_get_active_queue_id('pdf');
        // A long document imported a chunk at a time (plan 15eaa6), looked up the same way.
        $document_queue_id = $this->mxchat_get_active_queue_id('document');
        $document_status = $document_queue_id ? $this->mxchat_get_queue_status_data($document_queue_id, 'document') : false;
        
        $sitemap_status = false;
        $pdf_status = false;
        
        // Get sitemap queue status
        if ($sitemap_queue_id) {
            $sitemap_status = $this->mxchat_get_queue_status_data($sitemap_queue_id, 'sitemap');
        }
        
        // Get PDF queue status
        if ($pdf_queue_id) {
            $pdf_status = $this->mxchat_get_queue_status_data($pdf_queue_id, 'pdf');
        }
        
        $is_active_processing = 
            ($sitemap_status && $sitemap_status['status'] === 'processing') || 
            ($pdf_status && $pdf_status['status'] === 'processing') ||
            ($document_status && $document_status['status'] === 'processing');
        
        // Return JSON response with the status data
        wp_send_json(array(
            'pdf_status' => $pdf_status,
            'sitemap_status' => $sitemap_status,
            'is_processing' => $is_active_processing,
            'sitemap_queue_id' => $sitemap_queue_id,
            'pdf_queue_id' => $pdf_queue_id
        ) + ($document_queue_id ? array(
            // Only while there is a document queue, so the answer is otherwise unchanged (plan 15eaa6).
            'document_status' => $document_status,
            'document_queue_id' => $document_queue_id
        ) : array()));
        
    } catch (Exception $e) {
        //error_log('MxChat Status Update Error: ' . $e->getMessage());
        
        wp_send_json_error(array(
            'message' => 'Error getting status updates: ' . $e->getMessage(),
            'status' => 'error'
        ));
    }
}

/**
 * Helper function to get queue status data
 */
private function mxchat_get_queue_status_data($queue_id, $type = 'sitemap') {
    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_processing_queue';
    
    // Get counts by status
    $counts = $wpdb->get_results($wpdb->prepare(
        "SELECT status, COUNT(*) as count 
        FROM $table_name 
        WHERE queue_id = %s 
        GROUP BY status",
        $queue_id
    ), OBJECT_K);
    
    $total = 0;
    $completed = 0;
    $failed = 0;
    $processing = 0;
    $pending = 0;
    
    foreach ($counts as $status => $data) {
        $count = absint($data->count);
        $total += $count;
        
        switch ($status) {
            case 'completed':
                $completed = $count;
                break;
            case 'failed':
                $failed = $count;
                break;
            case 'processing':
                $processing = $count;
                break;
            case 'pending':
                $pending = $count;
                break;
        }
    }

    // A row stuck in 'processing' past the stale cutoff is a dead request: it counts as
    // pending, and the next get-next call reclaims it (plan 495b92).
    if ($processing > 0) {
        $stale = min($processing, $this->mxchat_count_stale_processing($queue_id));
        $processing -= $stale;
        $pending += $stale;
    }
    
    if ($total === 0) {
        return false;
    }
    
    // Calculate percentage
    $percentage = round((($completed + $failed) / $total) * 100);
    
    // Get failed items details (limit to 50)
    $failed_items = array();
    if ($failed > 0) {
        $failed_results = $wpdb->get_results($wpdb->prepare(
            "SELECT item_type, item_data, error_message, attempts, completed_at 
            FROM $table_name 
            WHERE queue_id = %s 
            AND status = 'failed'
            AND attempts >= max_attempts
            ORDER BY id DESC
            LIMIT 50",
            $queue_id
        ));
        
        foreach ($failed_results as $item) {
            $data = json_decode($item->item_data, true);
            $url = $type === 'pdf' ? ($data['pdf_url'] ?? '') : ($data['url'] ?? '');
            
            $failed_entry = array(
                'url' => $url,
                'page' => $type === 'pdf' ? ($data['page_number'] ?? 0) : 0,
                'error' => $item->error_message,
                'retries' => $item->attempts,
                // A failed row has no completed_at; (string) keeps the same false without the
                // PHP 8.1 null deprecation, now that "Timed out" rows are listed here (plan 495b92).
                'time' => strtotime((string) $item->completed_at)
            );
            if ($type === 'document') {
                // A failed chunk of a long document (plan 15eaa6): the document, and the chunk numbered from 1.
                $failed_entry['url'] = $data['source_url'] ?? '';
                $failed_entry['chunk'] = ((int) ($data['chunk_index'] ?? 0)) + 1;
            }
            $failed_items[] = $failed_entry;
        }
    }
    
    // Get queue metadata
    $source_url = $this->mxchat_get_queue_meta($queue_id, 'source_url');
    
    // Determine if queue is complete
    $is_complete = ($pending === 0 && $processing === 0);
    
    // Get last update time
    $last_update = $wpdb->get_var($wpdb->prepare(
        "SELECT MAX(UNIX_TIMESTAMP(COALESCE(completed_at, started_at, created_at))) 
        FROM $table_name 
        WHERE queue_id = %s",
        $queue_id
    ));
    
    $last_update_text = $last_update ? human_time_diff($last_update, time()) . ' ' . __('ago', 'mxchat') : __('Just now', 'mxchat');
    
    // Requests of this queue that did not finish, only when there are any (plan 2704af).
    $problems = $this->mxchat_queue_problems($queue_id);
    $extra = $problems === null ? array() : array('problems' => $problems);

    // Format based on type
    if ($type === 'document') {
        // A long document imported a chunk at a time (plan 15eaa6).
        $source_url = (string) $source_url;
        return array(
            'total_chunks' => $total,
            'processed_chunks' => $completed + $failed,
            'failed_chunks' => $failed,
            'percentage' => $percentage,
            'status' => $is_complete ? 'complete' : 'processing',
            'last_update' => $last_update_text,
            'failed_chunks_list' => $failed_items,
            'document_url' => $source_url,
            'document_name' => MxChat_Utils::is_upload_source($source_url) ? MxChat_Utils::upload_source_name($source_url) : $source_url,
            'queue_id' => $queue_id
        ) + $extra;
    }
    if ($type === 'pdf') {
        return array(
            'total_pages' => $total,
            'processed_pages' => $completed + $failed,
            'failed_pages' => $failed,
            'percentage' => $percentage,
            'status' => $is_complete ? 'complete' : 'processing',
            'last_update' => $last_update_text,
            'failed_pages_list' => $failed_items,
            'pdf_url' => $source_url,
            'queue_id' => $queue_id
        ) + $extra;
    } else {
        return array(
            'total_urls' => $total,
            'processed_urls' => $completed + $failed,
            'failed_urls' => $failed,
            'percentage' => $percentage,
            'status' => $is_complete ? 'complete' : 'processing',
            'last_update' => $last_update_text,
            'failed_urls_list' => $failed_items,
            'sitemap_url' => $source_url,
            'queue_id' => $queue_id
        ) + $extra;
    }
}

/**
 * Public method to get processing status for both sitemap and PDF queues
 * Used by admin pages to display processing status
 *
 * @return array Array with 'sitemap_status', 'pdf_status', and 'is_processing' keys
 */
public function mxchat_get_processing_statuses() {
    // Text kept from PDFs of abandoned imports, where WP-Cron does not get to it (plan 2704af)
    $sweep = wp_next_scheduled('mxchat_pdf_text_sweep');
    if ($sweep && $sweep < time() - HOUR_IN_SECONDS) {
        wp_clear_scheduled_hook('mxchat_pdf_text_sweep');
        $this->mxchat_pdf_text_sweep();
    }

    // The transient, else the newest unfinished queue (plan 495b92)
    $sitemap_queue_id = $this->mxchat_get_active_queue_id('sitemap');
    $pdf_queue_id = $this->mxchat_get_active_queue_id('pdf');
    $document_status = $this->mxchat_get_document_processing_status();

    $sitemap_status = false;
    $pdf_status = false;

    if ($sitemap_queue_id) {
        $sitemap_status = $this->mxchat_get_queue_status_data($sitemap_queue_id, 'sitemap');
    }

    if ($pdf_queue_id) {
        $pdf_status = $this->mxchat_get_queue_status_data($pdf_queue_id, 'pdf');
    }

    $is_processing =
        ($sitemap_status && $sitemap_status['status'] === 'processing') ||
        ($pdf_status && $pdf_status['status'] === 'processing') ||
        ($document_status && $document_status['status'] === 'processing');

    return array(
        'sitemap_status' => $sitemap_status,
        'pdf_status' => $pdf_status,
        'document_status' => $document_status,
        'is_processing' => $is_processing
    );
}

/**
 * Status of the document queue (plan 15eaa6), for the Knowledge screen's Document Processing
 * card: the transient, else the newest unfinished document queue, as for PDFs and sitemaps.
 * The page asks for it itself because its caller hands it only the PDF and sitemap statuses.
 *
 * @return array|false
 */
public function mxchat_get_document_processing_status() {
    $queue_id = $this->mxchat_get_active_queue_id('document');
    return $queue_id ? $this->mxchat_get_queue_status_data($queue_id, 'document') : false;
}

/**
 * AJAX handler to get recent knowledge entries for real-time table updates
 * UPDATED: Now supports both WordPress DB and Pinecone data sources
 */
public function ajax_mxchat_get_recent_entries() {
    check_ajax_referer('mxchat_entries_nonce', 'nonce');

    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('message' => 'Unauthorized'));
        return;
    }

    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_system_prompt_content';

    // Get parameters
    $last_id = isset($_POST['last_id']) ? absint($_POST['last_id']) : 0;
    $limit = isset($_POST['limit']) ? min(absint($_POST['limit']), 50) : 10;
    $bot_id = isset($_POST['bot_id']) ? sanitize_text_field($_POST['bot_id']) : 'default';

    // Check if Pinecone is enabled for this bot
    $pinecone_manager = $this->mxchat_get_pinecone_manager();
    $pinecone_options = $pinecone_manager ? $pinecone_manager->mxchat_get_bot_pinecone_options($bot_id) : array();
    $use_pinecone = ($pinecone_options['mxchat_use_pinecone'] ?? '0') === '1';
    $has_pinecone_api = !empty($pinecone_options['mxchat_pinecone_api_key']);

    if ($use_pinecone && $has_pinecone_api) {
        // PINECONE DATA SOURCE - Get grouped entry count (not raw vector count)
        // Use mxchat_fetch_pinecone_records which returns total_unique_entries
        $records = $pinecone_manager->mxchat_fetch_pinecone_records($pinecone_options, '', 1, 10, $bot_id, '');
        $total_count = $records['total'] ?? 0;

        // For Pinecone, we don't return individual entries during polling
        // (entries are already displayed on page load via mxchat_fetch_pinecone_records)
        // We just return the updated count. Over 500 vectors that is the live
        // index / namespace vector count climbing during an import (plan dd6e10).
        wp_send_json_success(array(
            'entries' => array(),
            'total_count' => absint($total_count),
            'count_unit' => $records['count_unit'] ?? '',
            'max_id' => $last_id,
            'data_source' => 'pinecone'
        ));
        return;
    }

    // WORDPRESS DB DATA SOURCE
    // Build query to get entries newer than last_id
    $where_clauses = array('1=1');
    $where_values = array();

    if ($last_id > 0) {
        $where_clauses[] = 'id > %d';
        $where_values[] = $last_id;
    }

    // Note: WordPress DB table doesn't have bot_id column
    // Multi-bot filtering is handled via Pinecone namespaces

    $where_sql = implode(' AND ', $where_clauses);

    // Get recent entries
    $query = "SELECT id, article_content, source_url, timestamp
              FROM $table_name
              WHERE $where_sql
              ORDER BY id DESC
              LIMIT %d";

    $where_values[] = $limit;

    $entries = $wpdb->get_results($wpdb->prepare($query, $where_values));

    // Get total count of GROUPED entries (by source_url) - matches pagination display
    // Count unique source_urls (excluding mxchat:// internal refs) + count of ungrouped rows
    $total_count = $wpdb->get_var(
        "SELECT (SELECT COUNT(DISTINCT source_url) FROM {$table_name} WHERE source_url != '' AND source_url NOT LIKE 'mxchat://%') +
                (SELECT COUNT(*) FROM {$table_name} WHERE source_url = '' OR source_url IS NULL OR source_url LIKE 'mxchat://%')"
    );

    // Format entries for response
    $formatted_entries = array();
    $preview_length = 150;
    foreach ($entries as $entry) {
        // Parse chunk metadata using the proper chunker method (same as initial page load)
        if (class_exists('MxChat_Chunker')) {
            $chunk_meta = MxChat_Chunker::parse_stored_chunk($entry->article_content);
            $display_content = $chunk_meta['text'];
            $chunk_metadata = $chunk_meta['metadata'];
        } else {
            $display_content = $entry->article_content;
            $chunk_metadata = array();
        }

        $content_preview = mb_strlen($display_content) > $preview_length
            ? mb_substr($display_content, 0, $preview_length) . '...'
            : $display_content;

        $formatted_entries[] = array(
            'id' => $entry->id,
            'preview' => esc_html($content_preview),
            'full_content' => wp_kses_post(wpautop($display_content)),
            'content_length' => mb_strlen($display_content),
            'preview_length' => $preview_length,
            'source_url' => $entry->source_url,
            'has_link' => !empty($entry->source_url) && strpos($entry->source_url, 'mxchat://') !== 0 && !MxChat_Utils::is_upload_source($entry->source_url),
            'source_html' => self::mxchat_source_cell_html($entry->source_url, $entry->bot_id ?? 'default', false),
            'chunk_metadata' => $chunk_metadata,
            'bot_id' => $entry->bot_id ?? 'default',
            'edit_nonce' => wp_create_nonce('mxchat_edit_entry_nonce'),
            'delete_nonce' => wp_create_nonce('mxchat_delete_prompt_nonce')
        );
    }

    wp_send_json_success(array(
        'entries' => $formatted_entries,
        'total_count' => absint($total_count),
        'max_id' => !empty($entries) ? $entries[0]->id : $last_id,
        'data_source' => 'wordpress'
    ));
}

/**
 * Get Pinecone total count from stats API
 * Helper function for ajax_mxchat_get_recent_entries
 */
private function mxchat_get_pinecone_count_from_stats($pinecone_options) {
    $api_key = $pinecone_options['mxchat_pinecone_api_key'] ?? '';
    $host = $pinecone_options['mxchat_pinecone_host'] ?? '';
    $namespace = $pinecone_options['mxchat_pinecone_namespace'] ?? '';

    if (empty($api_key) || empty($host)) {
        return 0;
    }

    // Document index (plan 362c31).
    if (class_exists('MxChat_Pinecone_Documents') && MxChat_Pinecone_Documents::is_document_options($pinecone_options)) {
        return MxChat_Pinecone_Documents::count(MxChat_Pinecone_Documents::cfg_from_options($pinecone_options));
    }

    try {
        $stats_url = "https://{$host}/describe_index_stats";

        $response = wp_remote_post($stats_url, array(
            'headers' => array(
                'Api-Key' => $api_key,
                'Content-Type' => 'application/json'
            ),
            'body' => '{}',
            'timeout' => 10
        ));

        if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200) {
            $body = wp_remote_retrieve_body($response);
            $stats_data = json_decode($body, true);

            // If namespace is specified, get count from that specific namespace
            if (!empty($namespace) && isset($stats_data['namespaces'][$namespace]['vectorCount'])) {
                return intval($stats_data['namespaces'][$namespace]['vectorCount']);
            }

            // If no namespace specified or namespace not found in response, use total
            return intval($stats_data['totalVectorCount'] ?? 0);
        }

        return 0;

    } catch (Exception $e) {
        return 0;
    }
}

/**
 * AJAX handler to refresh Pinecone entries table via AJAX
 * Returns the table HTML for updating the UI without a full page reload
 */
public function ajax_mxchat_refresh_pinecone_entries() {
    check_ajax_referer('mxchat_entries_nonce', 'nonce');

    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('message' => 'Unauthorized'));
        return;
    }

    $bot_id = isset($_POST['bot_id']) ? sanitize_text_field($_POST['bot_id']) : 'default';
    $page = isset($_POST['page']) ? absint($_POST['page']) : 1;
    $per_page = 25;
    $search_query = isset($_POST['search']) ? sanitize_text_field($_POST['search']) : '';
    $content_type_filter = isset($_POST['content_type']) ? sanitize_key($_POST['content_type']) : '';

    // Get Pinecone manager and options
    $pinecone_manager = $this->mxchat_get_pinecone_manager();
    if (!$pinecone_manager) {
        wp_send_json_error(array('message' => 'Pinecone manager not available'));
        return;
    }

    $pinecone_options = $pinecone_manager->mxchat_get_bot_pinecone_options($bot_id);
    $use_pinecone = ($pinecone_options['mxchat_use_pinecone'] ?? '0') === '1';
    $pinecone_api_key = $pinecone_options['mxchat_pinecone_api_key'] ?? '';

    if (!$use_pinecone || empty($pinecone_api_key)) {
        wp_send_json_error(array('message' => 'Pinecone not configured'));
        return;
    }

    // Fetch records from Pinecone
    $records = $pinecone_manager->mxchat_fetch_pinecone_records($pinecone_options, $search_query, $page, $per_page, $bot_id, $content_type_filter);
    $prompts = $records['data'] ?? array();
    $total_records = $records['total'] ?? 0;

    // Preprocess Pinecone records — set chunk_metadata and display_content
    // (matches admin-knowledge-page.php preprocessing)
    foreach ($prompts as $prompt) {
        if (isset($prompt->chunk_index) && $prompt->chunk_index !== null) {
            $prompt->chunk_metadata = array(
                'chunk_index' => intval($prompt->chunk_index),
                'total_chunks' => isset($prompt->total_chunks) ? intval($prompt->total_chunks) : null,
                'is_chunked' => isset($prompt->is_chunked) ? (bool) $prompt->is_chunked : true,
                'source_url' => $prompt->source_url ?? ''
            );
            $prompt->display_content = $prompt->article_content;
        } else {
            $prompt->chunk_metadata = array();
            $prompt->display_content = $prompt->article_content ?? '';
        }
    }

    // Group prompts by source_url
    $grouped_prompts = array();
    foreach ($prompts as $prompt) {
        $source_url = '';
        if (!empty($prompt->chunk_metadata['source_url'])) {
            $source_url = $prompt->chunk_metadata['source_url'];
        } elseif (!empty($prompt->source_url)) {
            $source_url = $prompt->source_url;
        }

        if (!empty($source_url)) {
            if (!isset($grouped_prompts[$source_url])) {
                $grouped_prompts[$source_url] = array();
            }
            $grouped_prompts[$source_url][] = $prompt;
        } else {
            $grouped_prompts['_ungrouped_' . $prompt->id] = array($prompt);
        }
    }

    // Sort each group by chunk_index
    foreach ($grouped_prompts as $source_url => &$group) {
        usort($group, function($a, $b) {
            $index_a = isset($a->chunk_metadata['chunk_index']) ? intval($a->chunk_metadata['chunk_index']) : 0;
            $index_b = isset($b->chunk_metadata['chunk_index']) ? intval($b->chunk_metadata['chunk_index']) : 0;
            return $index_a - $index_b;
        });
    }
    unset($group);

    // Build HTML for the table rows - must match admin-knowledge-page.php structure exactly
    ob_start();
    $display_index = 0;
    $current_page = $page;
    $data_source = 'pinecone';
    $current_bot_id = $bot_id;
    $preview_length = 150;

    if (empty($grouped_prompts)) {
        echo '<tr><td colspan="4" style="padding: 40px; text-align: center; color: var(--mxch-text-muted);">';
        esc_html_e('No knowledge entries found in Pinecone.', 'mxchat');
        echo '</td></tr>';
    } else {
        foreach ($grouped_prompts as $source_url => $group) {
            $chunk_count = count($group);
            $first_prompt = $group[0];
            $display_index++;

            if ($chunk_count > 1) {
                // Multiple chunks - show grouped row with expand button
                $group_id = 'group-' . md5($source_url);
                ?>
                <tr id="prompt-<?php echo esc_attr($first_prompt->id); ?>"
                    class="mxchat-chunk-group-header"
                    data-source="<?php echo esc_attr($data_source); ?>"
                    data-group-id="<?php echo esc_attr($group_id); ?>"
                    style="border-bottom: 1px solid var(--mxch-card-border); background: rgba(33, 150, 243, 0.02);">
                    <td style="padding: 12px 16px; text-align: center;">
                        <input type="checkbox"
                               class="mxchat-entry-checkbox"
                               data-entry-id="<?php echo esc_attr($first_prompt->id); ?>"
                               data-source="<?php echo esc_attr($data_source); ?>"
                               data-source-url="<?php echo esc_attr($source_url); ?>"
                               data-is-group="true"
                               data-chunk-count="<?php echo esc_attr($chunk_count); ?>">
                    </td>
                    <td style="padding: 12px 16px; font-size: 13px;">
                        <?php echo esc_html($display_index + (($current_page - 1) * $per_page)); ?>
                    </td>
                    <td class="mxchat-content-cell" style="padding: 12px 16px; font-size: 13px;">
                        <div class="mxchat-chunk-group-info">
                            <button type="button" class="mxchat-chunk-toggle" data-group-id="<?php echo esc_attr($group_id); ?>">
                                <span class="dashicons dashicons-arrow-right-alt2"></span>
                            </button>
                            <span class="mxchat-chunk-badge"><?php echo esc_html($chunk_count); ?> <?php esc_html_e('chunks', 'mxchat'); ?></span>
                            <span class="mxchat-chunk-preview">
                                <?php
                                $parent_content = isset($first_prompt->display_content) ? $first_prompt->display_content : (isset($first_prompt->article_content) ? $first_prompt->article_content : '');
                                $content_preview = mb_substr($parent_content, 0, 100);
                                echo esc_html($content_preview . '...');
                                ?>
                            </span>
                        </div>
                    </td>
                    <td class="mxchat-url-cell" style="padding: 12px 16px; font-size: 13px;">
                        <?php echo self::mxchat_source_cell_html($source_url, $current_bot_id, true); ?>
                    </td>
                    <td class="mxchat-actions-cell" style="padding: 12px 16px; white-space: nowrap;">
                        <button type="button"
                                class="mxch-btn mxch-btn-ghost mxch-btn-sm mxchat-inspect-entry-btn"
                                data-source-url="<?php echo esc_attr($source_url); ?>"
                                data-entry-id="<?php echo esc_attr($first_prompt->id); ?>"
                                data-data-source="<?php echo esc_attr($data_source); ?>"
                                data-bot-id="<?php echo esc_attr($current_bot_id); ?>"
                                data-nonce="<?php echo wp_create_nonce('mxchat_inspect_entry_nonce'); ?>"
                                title="<?php esc_attr_e('View indexed content', 'mxchat'); ?>">
                            <span class="dashicons dashicons-visibility" style="font-size: 14px;"></span>
                        </button>
                        <button type="button"
                                class="mxch-btn mxch-btn-ghost mxch-btn-sm mxchat-edit-entry-btn"
                                data-source-url="<?php echo esc_attr($source_url); ?>"
                                data-entry-id="<?php echo esc_attr($first_prompt->id); ?>"
                                data-data-source="<?php echo esc_attr($data_source); ?>"
                                data-bot-id="<?php echo esc_attr($current_bot_id); ?>"
                                data-nonce="<?php echo wp_create_nonce('mxchat_edit_entry_nonce'); ?>"
                                title="<?php esc_attr_e('Edit content', 'mxchat'); ?>">
                            <span class="dashicons dashicons-edit" style="font-size: 14px;"></span>
                        </button>
                        <button type="button"
                                class="mxch-btn mxch-btn-ghost mxch-btn-sm delete-button-group"
                                data-source-url="<?php echo esc_attr($source_url); ?>"
                                data-chunk-count="<?php echo esc_attr($chunk_count); ?>"
                                data-data-source="<?php echo esc_attr($data_source); ?>"
                                data-bot-id="<?php echo esc_attr($current_bot_id); ?>"
                                data-nonce="<?php echo wp_create_nonce('mxchat_delete_chunks_nonce'); ?>"
                                style="color: var(--mxch-error);"
                                title="<?php esc_attr_e('Delete all chunks', 'mxchat'); ?>">
                            <span class="dashicons dashicons-trash" style="font-size: 14px;"></span>
                        </button>
                    </td>
                </tr>
                <?php
                // Render hidden chunk rows
                foreach ($group as $chunk_index => $chunk) {
                    $meta_chunk_index = isset($chunk->chunk_metadata['chunk_index']) ? intval($chunk->chunk_metadata['chunk_index']) : $chunk_index;
                    $meta_total_chunks = isset($chunk->chunk_metadata['total_chunks']) ? intval($chunk->chunk_metadata['total_chunks']) : $chunk_count;
                    $content = isset($chunk->display_content) ? $chunk->display_content : (isset($chunk->article_content) ? $chunk->article_content : '');
                    $content_preview = mb_strlen($content) > $preview_length
                        ? mb_substr($content, 0, $preview_length) . '...'
                        : $content;
                    ?>
                    <tr id="prompt-<?php echo esc_attr($chunk->id); ?>"
                        class="mxchat-chunk-row <?php echo esc_attr($group_id); ?>"
                        data-source="<?php echo esc_attr($data_source); ?>"
                        style="display: none; background: #f8f9fa; border-bottom: 1px solid var(--mxch-card-border);">
                        <td style="padding: 12px 16px; text-align: center;">
                            <!-- Checkbox column placeholder for chunks (managed by group) -->
                        </td>
                        <td style="padding: 12px 16px 12px 30px; font-size: 13px;">
                            <!-- Hidden ID column for chunks -->
                        </td>
                        <td class="mxchat-content-cell" style="padding: 12px 16px; font-size: 13px;">
                            <div class="mxchat-accordion-wrapper">
                                <div class="mxchat-content-preview">
                                    <span class="mxchat-chunk-indicator" style="margin-right: 10px; color: var(--mxch-text-secondary); font-size: 12px;">
                                        <?php printf(esc_html__('Chunk %d of %d', 'mxchat'), $meta_chunk_index + 1, $meta_total_chunks); ?>
                                    </span>
                                    <span class="preview-text"><?php echo esc_html($content_preview); ?></span>
                                    <?php if (mb_strlen($content) > $preview_length) : ?>
                                        <button class="mxchat-expand-toggle" type="button">
                                            <span class="dashicons dashicons-arrow-down-alt2"></span>
                                        </button>
                                    <?php endif; ?>
                                </div>
                                <div class="mxchat-content-full" style="display: none;">
                                    <div class="content-view">
                                        <?php
                                        if (preg_match('/[\x{0590}-\x{05FF}]/u', $content)) {
                                            echo '<div dir="rtl" lang="he" class="rtl-content">';
                                            echo wp_kses_post(wpautop($content));
                                            echo '</div>';
                                        } else {
                                            echo wp_kses_post(wpautop($content));
                                        }
                                        ?>
                                    </div>
                                </div>
                            </div>
                        </td>
                        <td class="mxchat-url-cell" style="padding: 12px 16px; font-size: 13px;">
                            <span class="mxchat-chunk-label" style="color: var(--mxch-text-muted);"><?php esc_html_e('Same as parent', 'mxchat'); ?></span>
                        </td>
                        <td class="mxchat-actions-cell" style="padding: 12px 16px;">
                            <span class="mxchat-chunk-label" style="color: var(--mxch-text-muted);"><?php esc_html_e('Managed by group', 'mxchat'); ?></span>
                        </td>
                    </tr>
                    <?php
                }
            } else {
                // Single entry - display normally with accordion
                $prompt = $first_prompt;
                $content = isset($prompt->display_content) ? $prompt->display_content : (isset($prompt->article_content) ? $prompt->article_content : '');
                $content_preview = mb_strlen($content) > $preview_length
                    ? mb_substr($content, 0, $preview_length) . '...'
                    : $content;
                ?>
                <tr id="prompt-<?php echo esc_attr($prompt->id); ?>"
                    data-source="<?php echo esc_attr($data_source); ?>"
                    style="border-bottom: 1px solid var(--mxch-card-border); background: rgba(33, 150, 243, 0.02);">
                    <td style="padding: 12px 16px; text-align: center;">
                        <input type="checkbox"
                               class="mxchat-entry-checkbox"
                               data-entry-id="<?php echo esc_attr($prompt->id); ?>"
                               data-source="<?php echo esc_attr($data_source); ?>"
                               data-source-url="<?php echo esc_attr($prompt->source_url ?? ''); ?>"
                               data-is-group="false"
                               data-chunk-count="1">
                    </td>
                    <td style="padding: 12px 16px; font-size: 13px;">
                        <?php echo esc_html($display_index + (($current_page - 1) * $per_page)); ?>
                    </td>
                    <td class="mxchat-content-cell" style="padding: 12px 16px; font-size: 13px;">
                        <div class="mxchat-accordion-wrapper">
                            <div class="mxchat-content-preview">
                                <span class="preview-text"><?php echo esc_html($content_preview); ?></span>
                                <?php if (mb_strlen($content) > $preview_length) : ?>
                                    <button class="mxchat-expand-toggle" type="button">
                                        <span class="dashicons dashicons-arrow-down-alt2"></span>
                                    </button>
                                <?php endif; ?>
                            </div>
                            <div class="mxchat-content-full" style="display: none;">
                                <div class="content-view">
                                    <?php
                                    if (preg_match('/[\x{0590}-\x{05FF}]/u', $content)) {
                                        echo '<div dir="rtl" lang="he" class="rtl-content">';
                                        echo wp_kses_post(wpautop($content));
                                        echo '</div>';
                                    } else {
                                        echo wp_kses_post(wpautop($content));
                                    }
                                    ?>
                                </div>
                            </div>
                        </div>
                    </td>
                    <td class="mxchat-url-cell" style="padding: 12px 16px; font-size: 13px;">
                        <?php
                        $actual_source = $source_url;
                        if (strpos($source_url, '_ungrouped_') === 0) {
                            $actual_source = $prompt->source_url ?? '';
                        }
                        echo self::mxchat_source_cell_html($actual_source, $current_bot_id, false);
                        ?>
                    </td>
                    <td style="padding: 12px 16px; white-space: nowrap;">
                        <button type="button"
                                class="mxch-btn mxch-btn-ghost mxch-btn-sm mxchat-inspect-entry-btn"
                                data-source-url="<?php echo esc_attr($prompt->source_url ?? ''); ?>"
                                data-entry-id="<?php echo esc_attr($prompt->id); ?>"
                                data-data-source="<?php echo esc_attr($data_source); ?>"
                                data-bot-id="<?php echo esc_attr($current_bot_id); ?>"
                                data-nonce="<?php echo wp_create_nonce('mxchat_inspect_entry_nonce'); ?>"
                                title="<?php esc_attr_e('View indexed content', 'mxchat'); ?>">
                            <span class="dashicons dashicons-visibility" style="font-size: 14px;"></span>
                        </button>
                        <button type="button"
                                class="mxch-btn mxch-btn-ghost mxch-btn-sm mxchat-edit-entry-btn"
                                data-source-url="<?php echo esc_attr($prompt->source_url ?? ''); ?>"
                                data-entry-id="<?php echo esc_attr($prompt->id); ?>"
                                data-data-source="<?php echo esc_attr($data_source); ?>"
                                data-bot-id="<?php echo esc_attr($current_bot_id); ?>"
                                data-nonce="<?php echo wp_create_nonce('mxchat_edit_entry_nonce'); ?>"
                                title="<?php esc_attr_e('Edit content', 'mxchat'); ?>">
                            <span class="dashicons dashicons-edit" style="font-size: 14px;"></span>
                        </button>
                        <button type="button" class="mxch-btn mxch-btn-ghost mxch-btn-sm delete-button-ajax" data-vector-id="<?php echo esc_attr($prompt->id); ?>" data-bot-id="<?php echo esc_attr($current_bot_id); ?>" data-nonce="<?php echo wp_create_nonce('mxchat_delete_pinecone_prompt_nonce'); ?>" style="color: var(--mxch-error);">
                            <span class="dashicons dashicons-trash" style="font-size: 14px;"></span>
                        </button>
                    </td>
                </tr>
                <?php
            }
        }
    }
    $html = ob_get_clean();

    // Generate pagination HTML for Pinecone
    $total_pages = ceil($total_records / $per_page);
    $count_unit = $records['count_unit'] ?? '';
    $cursor_pagination = !empty($records['cursor_pagination']);
    $has_next = !empty($records['has_next']);
    $pagination_html = '';
    if ($cursor_pagination) {
        // Plan dd6e10: cursor path — Previous / Next only, no numbered pages.
        $pagination_html = self::mxchat_cursor_pagination_html($page, $has_next, $search_query, $content_type_filter);
    } elseif ($total_pages > 1) {
        $pagination_html = '<div class="mxchat-ajax-pagination" data-current-page="' . esc_attr($page) . '" data-total-pages="' . esc_attr($total_pages) . '" data-search="' . esc_attr($search_query) . '" data-content-type="' . esc_attr($content_type_filter) . '">';

        // Previous button
        if ($page > 1) {
            $pagination_html .= '<a href="#" class="mxchat-page-link" data-page="' . ($page - 1) . '">' . esc_html__('&laquo; Previous', 'mxchat') . '</a> ';
        }

        // Page numbers
        $start_page = max(1, $page - 2);
        $end_page = min($total_pages, $page + 2);

        if ($start_page > 1) {
            $pagination_html .= '<a href="#" class="mxchat-page-link" data-page="1">1</a> ';
            if ($start_page > 2) {
                $pagination_html .= '<span class="mxchat-page-dots">...</span> ';
            }
        }

        for ($i = $start_page; $i <= $end_page; $i++) {
            if ($i == $page) {
                $pagination_html .= '<span class="mxchat-page-current">' . $i . '</span> ';
            } else {
                $pagination_html .= '<a href="#" class="mxchat-page-link" data-page="' . $i . '">' . $i . '</a> ';
            }
        }

        if ($end_page < $total_pages) {
            if ($end_page < $total_pages - 1) {
                $pagination_html .= '<span class="mxchat-page-dots">...</span> ';
            }
            $pagination_html .= '<a href="#" class="mxchat-page-link" data-page="' . $total_pages . '">' . $total_pages . '</a> ';
        }

        // Next button
        if ($page < $total_pages) {
            $pagination_html .= '<a href="#" class="mxchat-page-link" data-page="' . ($page + 1) . '">' . esc_html__('Next &raquo;', 'mxchat') . '</a>';
        }

        $pagination_html .= '</div>';
    }

    wp_send_json_success(array(
        'html' => $html,
        'pagination_html' => $pagination_html,
        'total_count' => $total_records,
        'count_unit' => $count_unit,
        'total_pages' => $total_pages,
        'page' => $page,
        'per_page' => $per_page,
        'data_source' => 'pinecone'
    ));
}

/**
 * Previous / Next markup for the Pinecone cursor path (plan dd6e10).
 *
 * Pinecone's /vectors/list has no random access, so numbered pages would be a
 * fiction; the page number here is only the cursor step, which the manager
 * maps to a stored paginationToken. Used by the page template on first render
 * and by the AJAX paginator, so the two can never drift.
 */
/**
 * The Source column of the Knowledge list, one helper for its five render
 * sites (plan b339c0). A web source links; an uploaded file (upload://) is
 * named in plain text ("Uploaded file: manual.pdf, page 3"), and when it has
 * a Source URL that page gets the existing View Source link beside the name;
 * manual content keeps its muted label. esc_url() empties upload://, which
 * used to leave those rows with a View Source link whose address was empty.
 *
 * @param string $source_url Stored source identity.
 * @param string $bot_id     Bot the entry belongs to (Source URLs are kept per bot).
 * @param bool   $long       "View Source" / "Manual Content" (grouped rows) or "View" / "Manual" (single rows).
 * @return string HTML.
 */
public static function mxchat_source_cell_html($source_url, $bot_id = 'default', $long = true) {
    $view   = $long ? __('View Source', 'mxchat') : __('View', 'mxchat');
    $manual = $long ? __('Manual Content', 'mxchat') : __('Manual', 'mxchat');
    $muted  = '<span style="color: var(--mxch-text-muted);">%s</span>';
    $link   = '<a href="%s" target="_blank" style="color: var(--mxch-primary); text-decoration: none;"><span class="dashicons dashicons-external" style="font-size: 14px;"></span> %s</a>';

    if (empty($source_url) || !is_string($source_url) || strpos($source_url, 'mxchat://') === 0 || strpos($source_url, '_ungrouped_') === 0) {
        return sprintf($muted, esc_html($manual));
    }

    if (MxChat_Utils::is_upload_source($source_url)) {
        $name  = MxChat_Utils::upload_source_name($source_url);
        $page  = MxChat_Utils::upload_source_page($source_url);
        $label = $page > 0
            /* translators: 1: file name, 2: page number */
            ? sprintf(__('Uploaded file: %1$s, page %2$d', 'mxchat'), $name, $page)
            /* translators: %s: file name */
            : sprintf(__('Uploaded file: %s', 'mxchat'), $name);
        $html  = sprintf($muted, esc_html($label));
        $page_url = MxChat_Utils::get_upload_source_url($source_url, $bot_id);
        if ($page_url !== '') {
            $html .= ' ' . sprintf($link, esc_url($page_url), esc_html($view));
        }
        return $html;
    }

    return sprintf($link, esc_url($source_url), esc_html($view));
}

public static function mxchat_cursor_pagination_html($page, $has_next, $search_query = '', $content_type_filter = '') {
    $page = max(1, absint($page));
    if ($page <= 1 && !$has_next) {
        return '';
    }
    $html  = '<div class="mxchat-ajax-pagination mxchat-cursor-pagination" data-current-page="' . esc_attr($page) . '" data-total-pages="" data-search="' . esc_attr($search_query) . '" data-content-type="' . esc_attr($content_type_filter) . '">';
    if ($page > 1) {
        $html .= '<a href="#" class="mxchat-page-link" data-page="' . ($page - 1) . '">' . esc_html__('&laquo; Previous', 'mxchat') . '</a> ';
    }
    $html .= '<span class="mxchat-page-current">' . esc_html($page) . '</span> ';
    if ($has_next) {
        $html .= '<a href="#" class="mxchat-page-link" data-page="' . ($page + 1) . '">' . esc_html__('Next &raquo;', 'mxchat') . '</a>';
    }
    $html .= '</div>';
    return $html;
}

/**
 * AJAX handler for pagination - handles both WordPress DB and Pinecone data sources
 * Returns paginated entries without requiring a full page reload
 */
public function ajax_mxchat_paginate_entries() {
    check_ajax_referer('mxchat_entries_nonce', 'nonce');

    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('message' => 'Unauthorized'));
        return;
    }

    $bot_id = isset($_POST['bot_id']) ? sanitize_text_field($_POST['bot_id']) : 'default';
    $page = isset($_POST['page']) ? absint($_POST['page']) : 1;
    $search_query = isset($_POST['search']) ? sanitize_text_field($_POST['search']) : '';
    $content_type_filter = isset($_POST['content_type']) ? sanitize_key($_POST['content_type']) : '';
    $per_page = 25;

    // Check if Pinecone is enabled for this bot
    $pinecone_manager = $this->mxchat_get_pinecone_manager();
    $pinecone_options = $pinecone_manager ? $pinecone_manager->mxchat_get_bot_pinecone_options($bot_id) : array();
    $use_pinecone = ($pinecone_options['mxchat_use_pinecone'] ?? '0') === '1';
    $has_pinecone_api = !empty($pinecone_options['mxchat_pinecone_api_key']);

    if ($use_pinecone && $has_pinecone_api) {
        // Delegate to Pinecone pagination handler (pass search params)
        $_POST['page'] = $page;
        $_POST['search'] = $search_query;
        $_POST['content_type'] = $content_type_filter;
        $this->ajax_mxchat_refresh_pinecone_entries();
        return;
    }

    // WordPress DB pagination - MUST match initial page load logic exactly
    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_system_prompt_content';
    $offset = ($page - 1) * $per_page;

    // Build WHERE clause for search and content type filtering
    $where_clauses = array();
    $where_values = array();

    if ($search_query) {
        $where_clauses[] = "article_content LIKE %s";
        $where_values[] = '%' . $wpdb->esc_like($search_query) . '%';
    }

    if ($content_type_filter) {
        switch ($content_type_filter) {
            case 'manual':
                $where_clauses[] = "(source_url = '' OR source_url IS NULL OR source_url LIKE 'mxchat://%')";
                break;
            case 'pdf':
                // A PDF's pages are stored as <pdf>#page=<n>, so the address
                // alone never ended in .pdf and this filter found no page of
                // any PDF (plan b339c0). The stored content_type is the honest
                // test; the two LIKEs keep rows written before it existed.
                $where_clauses[] = "(content_type = 'pdf' OR source_url LIKE '%.pdf' OR source_url LIKE '%.pdf#page=%')";
                break;
            case 'url':
                // Everything with a web address: not manual content, not a PDF
                // page, not an uploaded file (upload://, which has no address).
                $where_clauses[] = "source_url != '' AND source_url IS NOT NULL AND source_url NOT LIKE 'mxchat://%' AND source_url NOT LIKE 'upload://%' AND NOT (content_type = 'pdf' OR source_url LIKE '%.pdf' OR source_url LIKE '%.pdf#page=%')";
                break;
        }
    }

    $where_sql = !empty($where_clauses) ? 'WHERE ' . implode(' AND ', $where_clauses) : '';

    // Count grouped entries with filters applied
    if (!empty($where_values)) {
        $count_args = array_merge($where_values, $where_values);
        $count_query = $wpdb->prepare(
            "SELECT (SELECT COUNT(DISTINCT source_url) FROM {$table_name} {$where_sql} AND source_url != '' AND source_url NOT LIKE 'mxchat://%') +
                    (SELECT COUNT(*) FROM {$table_name} {$where_sql} AND (source_url = '' OR source_url IS NULL OR source_url LIKE 'mxchat://%'))",
            ...$count_args
        );
        $total_records = $wpdb->get_var($count_query);
    } else if (!empty($where_sql)) {
        // Content type filter only (no search), no prepared values needed
        $total_records = $wpdb->get_var(
            "SELECT (SELECT COUNT(DISTINCT source_url) FROM {$table_name} {$where_sql} AND source_url != '' AND source_url NOT LIKE 'mxchat://%') +
                    (SELECT COUNT(*) FROM {$table_name} {$where_sql} AND (source_url = '' OR source_url IS NULL OR source_url LIKE 'mxchat://%'))"
        );
    } else {
        // No filters
        $total_records = $wpdb->get_var(
            "SELECT (SELECT COUNT(DISTINCT source_url) FROM {$table_name} WHERE source_url != '' AND source_url NOT LIKE 'mxchat://%') +
                    (SELECT COUNT(*) FROM {$table_name} WHERE source_url = '' OR source_url IS NULL OR source_url LIKE 'mxchat://%')"
        );
    }
    $total_pages = ceil($total_records / $per_page);

    // Step 1: Get unique source_urls for this page (ordered by latest timestamp) with filters
    if (!empty($where_values)) {
        $query_args = array_merge($where_values, array($per_page, $offset));
        $urls_query = $wpdb->prepare(
            "SELECT source_url, MAX(timestamp) as latest_ts FROM {$table_name}
             {$where_sql}
             GROUP BY source_url ORDER BY latest_ts DESC LIMIT %d OFFSET %d",
            ...$query_args
        );
    } else if (!empty($where_sql)) {
        $urls_query = $wpdb->prepare(
            "SELECT source_url, MAX(timestamp) as latest_ts FROM {$table_name}
             {$where_sql}
             GROUP BY source_url ORDER BY latest_ts DESC LIMIT %d OFFSET %d",
            $per_page, $offset
        );
    } else {
        $urls_query = $wpdb->prepare(
            "SELECT source_url, MAX(timestamp) as latest_ts FROM {$table_name}
             GROUP BY source_url ORDER BY latest_ts DESC LIMIT %d OFFSET %d",
            $per_page, $offset
        );
    }
    $page_urls = $wpdb->get_results($urls_query);

    // Step 2: Build list of source_urls to fetch
    $url_list = array();
    $url_order_map = array();
    $order_index = 0;
    foreach ($page_urls as $url_row) {
        $url = $url_row->source_url;
        $url_list[] = $url;
        $url_order_map[$url] = $order_index++;
    }

    // Step 3: Fetch all rows for these source_urls (with search filter if applicable)
    $prompts = array();
    if (!empty($url_list)) {
        $placeholders = implode(',', array_fill(0, count($url_list), '%s'));
        if ($search_query) {
            // Include search filter in the final fetch
            $prompts_query = $wpdb->prepare(
                "SELECT id, article_content, source_url, timestamp, role_restriction
                 FROM {$table_name}
                 WHERE source_url IN ($placeholders) AND article_content LIKE %s
                 ORDER BY timestamp DESC",
                ...array_merge($url_list, ['%' . $wpdb->esc_like($search_query) . '%'])
            );
        } else {
            $prompts_query = $wpdb->prepare(
                "SELECT id, article_content, source_url, timestamp, role_restriction
                 FROM {$table_name}
                 WHERE source_url IN ($placeholders)
                 ORDER BY timestamp DESC",
                $url_list
            );
        }
        $prompts = $wpdb->get_results($prompts_query);
    }

    // Group prompts by source_url for chunk display
    $grouped_prompts = array();
    foreach ($prompts as $prompt) {
        $source_url = $prompt->source_url ?? '';

        // Parse chunk metadata using the proper chunker method (same as initial page load)
        if (class_exists('MxChat_Chunker')) {
            $chunk_meta = MxChat_Chunker::parse_stored_chunk($prompt->article_content);
            $prompt->chunk_metadata = $chunk_meta['metadata'];
            $prompt->display_content = $chunk_meta['text'];
        } else {
            $prompt->chunk_metadata = array();
            $prompt->display_content = $prompt->article_content;
        }

        if (!empty($source_url) && strpos($source_url, 'mxchat://') !== 0) {
            if (!isset($grouped_prompts[$source_url])) {
                $grouped_prompts[$source_url] = array();
            }
            $grouped_prompts[$source_url][] = $prompt;
        } else {
            // Ungrouped entries
            $grouped_prompts['_ungrouped_' . $prompt->id] = array($prompt);
        }
    }

    // Sort groups by the original URL order (newest first)
    uksort($grouped_prompts, function($a, $b) use ($url_order_map) {
        $order_a = isset($url_order_map[$a]) ? $url_order_map[$a] : PHP_INT_MAX;
        $order_b = isset($url_order_map[$b]) ? $url_order_map[$b] : PHP_INT_MAX;
        return $order_a - $order_b;
    });

    // Sort each group internally by chunk_index
    foreach ($grouped_prompts as $source_url => &$group) {
        usort($group, function($a, $b) {
            $index_a = isset($a->chunk_metadata['chunk_index']) ? intval($a->chunk_metadata['chunk_index']) : 0;
            $index_b = isset($b->chunk_metadata['chunk_index']) ? intval($b->chunk_metadata['chunk_index']) : 0;
            return $index_a - $index_b;
        });
    }
    unset($group);

    // Build HTML for the table rows
    ob_start();
    $display_index = 0;
    $current_page = $page;
    $data_source = 'wordpress';
    $current_bot_id = $bot_id;
    $preview_length = 150;

    if (empty($grouped_prompts)) {
        echo '<tr><td colspan="5" style="padding: 40px; text-align: center; color: var(--mxch-text-muted);">';
        esc_html_e('No knowledge entries found. Use the Import Options to add content.', 'mxchat');
        echo '</td></tr>';
    } else {
        foreach ($grouped_prompts as $source_url => $group) {
            $chunk_count = count($group);
            $first_prompt = $group[0];
            $display_index++;

            if ($chunk_count > 1) {
                // Multiple chunks - show grouped row with expand button
                $group_id = 'group-' . md5($source_url);
                ?>
                <tr id="prompt-<?php echo esc_attr($first_prompt->id); ?>"
                    class="mxchat-chunk-group-header"
                    data-source="<?php echo esc_attr($data_source); ?>"
                    data-group-id="<?php echo esc_attr($group_id); ?>"
                    style="border-bottom: 1px solid var(--mxch-card-border);">
                    <td style="padding: 12px 16px; text-align: center;">
                        <input type="checkbox"
                               class="mxchat-entry-checkbox"
                               data-entry-id="<?php echo esc_attr($first_prompt->id); ?>"
                               data-source="<?php echo esc_attr($data_source); ?>"
                               data-source-url="<?php echo esc_attr($source_url); ?>"
                               data-is-group="true"
                               data-chunk-count="<?php echo esc_attr($chunk_count); ?>">
                    </td>
                    <td style="padding: 12px 16px; font-size: 13px;">
                        <?php echo esc_html($first_prompt->id); ?>
                    </td>
                    <td class="mxchat-content-cell" style="padding: 12px 16px; font-size: 13px;">
                        <div class="mxchat-chunk-group-info">
                            <button type="button" class="mxchat-chunk-toggle" data-group-id="<?php echo esc_attr($group_id); ?>">
                                <span class="dashicons dashicons-arrow-right-alt2"></span>
                            </button>
                            <span class="mxchat-chunk-badge"><?php echo esc_html($chunk_count); ?> <?php esc_html_e('chunks', 'mxchat'); ?></span>
                            <span class="mxchat-chunk-preview">
                                <?php
                                $parent_content = isset($first_prompt->display_content) ? $first_prompt->display_content : $first_prompt->article_content;
                                $content_preview = mb_substr($parent_content, 0, 100);
                                echo esc_html($content_preview . '...');
                                ?>
                            </span>
                        </div>
                    </td>
                    <td class="mxchat-url-cell" style="padding: 12px 16px; font-size: 13px;">
                        <?php echo self::mxchat_source_cell_html($source_url, $current_bot_id, true); ?>
                    </td>
                    <td class="mxchat-actions-cell" style="padding: 12px 16px; white-space: nowrap;">
                        <?php if ($data_source !== 'pinecone') : ?>
                        <button type="button"
                                class="mxch-btn mxch-btn-ghost mxch-btn-sm mxchat-edit-entry-btn"
                                data-source-url="<?php echo esc_attr($source_url); ?>"
                                data-entry-id="<?php echo esc_attr($first_prompt->id); ?>"
                                data-data-source="<?php echo esc_attr($data_source); ?>"
                                data-bot-id="<?php echo esc_attr($current_bot_id); ?>"
                                data-nonce="<?php echo wp_create_nonce('mxchat_edit_entry_nonce'); ?>"
                                title="<?php esc_attr_e('Edit content', 'mxchat'); ?>">
                            <span class="dashicons dashicons-edit" style="font-size: 14px;"></span>
                        </button>
                        <?php endif; ?>
                        <button type="button"
                                class="mxch-btn mxch-btn-ghost mxch-btn-sm delete-button-group"
                                data-source-url="<?php echo esc_attr($source_url); ?>"
                                data-chunk-count="<?php echo esc_attr($chunk_count); ?>"
                                data-data-source="<?php echo esc_attr($data_source); ?>"
                                data-bot-id="<?php echo esc_attr($current_bot_id); ?>"
                                data-nonce="<?php echo wp_create_nonce('mxchat_delete_chunks_nonce'); ?>"
                                style="color: var(--mxch-error);"
                                title="<?php esc_attr_e('Delete all chunks', 'mxchat'); ?>">
                            <span class="dashicons dashicons-trash" style="font-size: 14px;"></span>
                        </button>
                    </td>
                </tr>
                <?php
                // Render hidden chunk rows
                foreach ($group as $chunk_index => $chunk) {
                    $meta_chunk_index = isset($chunk->chunk_metadata['chunk_index']) ? intval($chunk->chunk_metadata['chunk_index']) : $chunk_index;
                    $meta_total_chunks = isset($chunk->chunk_metadata['total_chunks']) ? intval($chunk->chunk_metadata['total_chunks']) : $chunk_count;
                    $content = isset($chunk->display_content) ? $chunk->display_content : $chunk->article_content;
                    $content_preview = mb_strlen($content) > $preview_length
                        ? mb_substr($content, 0, $preview_length) . '...'
                        : $content;
                    ?>
                    <tr id="prompt-<?php echo esc_attr($chunk->id); ?>"
                        class="mxchat-chunk-row <?php echo esc_attr($group_id); ?>"
                        data-source="<?php echo esc_attr($data_source); ?>"
                        style="display: none; background: #f8f9fa; border-bottom: 1px solid var(--mxch-card-border);">
                        <td style="padding: 12px 16px; text-align: center;">
                            <!-- Checkbox column placeholder for chunks (managed by group) -->
                        </td>
                        <td style="padding: 12px 16px 12px 30px; font-size: 13px;">
                            <!-- Hidden ID column for chunks -->
                        </td>
                        <td class="mxchat-content-cell" style="padding: 12px 16px; font-size: 13px;">
                            <div class="mxchat-accordion-wrapper">
                                <div class="mxchat-content-preview">
                                    <span class="mxchat-chunk-indicator" style="margin-right: 10px; color: var(--mxch-text-secondary); font-size: 12px;">
                                        <?php printf(esc_html__('Chunk %d of %d', 'mxchat'), $meta_chunk_index + 1, $meta_total_chunks); ?>
                                    </span>
                                    <span class="preview-text"><?php echo esc_html($content_preview); ?></span>
                                    <?php if (mb_strlen($content) > $preview_length) : ?>
                                        <button class="mxchat-expand-toggle" type="button">
                                            <span class="dashicons dashicons-arrow-down-alt2"></span>
                                        </button>
                                    <?php endif; ?>
                                </div>
                                <div class="mxchat-content-full" style="display: none;">
                                    <div class="content-view">
                                        <?php
                                        if (preg_match('/[\x{0590}-\x{05FF}]/u', $content)) {
                                            echo '<div dir="rtl" lang="he" class="rtl-content">';
                                            echo wp_kses_post(wpautop($content));
                                            echo '</div>';
                                        } else {
                                            echo wp_kses_post(wpautop($content));
                                        }
                                        ?>
                                    </div>
                                </div>
                            </div>
                        </td>
                        <td class="mxchat-url-cell" style="padding: 12px 16px; font-size: 13px;">
                            <span class="mxchat-chunk-label" style="color: var(--mxch-text-muted);"><?php esc_html_e('Same as parent', 'mxchat'); ?></span>
                        </td>
                        <td class="mxchat-actions-cell" style="padding: 12px 16px;">
                            <span class="mxchat-chunk-label" style="color: var(--mxch-text-muted);"><?php esc_html_e('Managed by group', 'mxchat'); ?></span>
                        </td>
                    </tr>
                    <?php
                }
            } else {
                // Single entry - display normally with accordion
                $prompt = $first_prompt;
                $content = isset($prompt->display_content) ? $prompt->display_content : $prompt->article_content;
                $content_preview = mb_strlen($content) > $preview_length
                    ? mb_substr($content, 0, $preview_length) . '...'
                    : $content;
                ?>
                <tr id="prompt-<?php echo esc_attr($prompt->id); ?>"
                    data-source="<?php echo esc_attr($data_source); ?>"
                    style="border-bottom: 1px solid var(--mxch-card-border);">
                    <td style="padding: 12px 16px; text-align: center;">
                        <input type="checkbox"
                               class="mxchat-entry-checkbox"
                               data-entry-id="<?php echo esc_attr($prompt->id); ?>"
                               data-source="<?php echo esc_attr($data_source); ?>"
                               data-source-url="<?php echo esc_attr($source_url); ?>"
                               data-is-group="false">
                    </td>
                    <td style="padding: 12px 16px; font-size: 13px;">
                        <?php echo esc_html($prompt->id); ?>
                    </td>
                    <td class="mxchat-content-cell" style="padding: 12px 16px; font-size: 13px;">
                        <div class="mxchat-accordion-wrapper">
                            <div class="mxchat-content-preview">
                                <span class="preview-text"><?php echo esc_html($content_preview); ?></span>
                                <?php if (mb_strlen($content) > $preview_length) : ?>
                                    <button class="mxchat-expand-toggle" type="button">
                                        <span class="dashicons dashicons-arrow-down-alt2"></span>
                                    </button>
                                <?php endif; ?>
                            </div>
                            <div class="mxchat-content-full" style="display: none;">
                                <div class="content-view">
                                    <?php
                                    if (preg_match('/[\x{0590}-\x{05FF}]/u', $content)) {
                                        echo '<div dir="rtl" lang="he" class="rtl-content">';
                                        echo wp_kses_post(wpautop($content));
                                        echo '</div>';
                                    } else {
                                        echo wp_kses_post(wpautop($content));
                                    }
                                    ?>
                                </div>
                            </div>
                        </div>
                    </td>
                    <td class="mxchat-url-cell" style="padding: 12px 16px; font-size: 13px;">
                        <?php
                        $actual_source = $source_url;
                        if (strpos($source_url, '_ungrouped_') === 0) {
                            $actual_source = $prompt->source_url ?? '';
                        }
                        echo self::mxchat_source_cell_html($actual_source, $current_bot_id, false);
                        ?>
                    </td>
                    <td style="padding: 12px 16px; white-space: nowrap;">
                        <button type="button"
                                class="mxch-btn mxch-btn-ghost mxch-btn-sm mxchat-edit-entry-btn"
                                data-source-url="<?php echo esc_attr($prompt->source_url ?? ''); ?>"
                                data-entry-id="<?php echo esc_attr($prompt->id); ?>"
                                data-data-source="<?php echo esc_attr($data_source); ?>"
                                data-bot-id="<?php echo esc_attr($current_bot_id); ?>"
                                data-nonce="<?php echo wp_create_nonce('mxchat_edit_entry_nonce'); ?>"
                                title="<?php esc_attr_e('Edit content', 'mxchat'); ?>">
                            <span class="dashicons dashicons-edit" style="font-size: 14px;"></span>
                        </button>
                        <button type="button" class="mxch-btn mxch-btn-ghost mxch-btn-sm delete-button-wordpress" data-entry-id="<?php echo esc_attr($prompt->id); ?>" data-bot-id="<?php echo esc_attr($current_bot_id); ?>" data-nonce="<?php echo wp_create_nonce('mxchat_delete_wordpress_prompt_nonce'); ?>" style="color: var(--mxch-error);">
                            <span class="dashicons dashicons-trash" style="font-size: 14px;"></span>
                        </button>
                    </td>
                </tr>
                <?php
            }
        }
    }
    $html = ob_get_clean();

    // Generate pagination HTML (include search/filter data for subsequent pages)
    $pagination_html = '';
    if ($total_pages > 1) {
        $pagination_html = '<div class="mxchat-ajax-pagination" data-current-page="' . esc_attr($page) . '" data-total-pages="' . esc_attr($total_pages) . '" data-search="' . esc_attr($search_query) . '" data-content-type="' . esc_attr($content_type_filter) . '">';

        // Previous button
        if ($page > 1) {
            $pagination_html .= '<a href="#" class="mxchat-page-link" data-page="' . ($page - 1) . '">' . esc_html__('&laquo; Previous', 'mxchat') . '</a> ';
        }

        // Page numbers
        $start_page = max(1, $page - 2);
        $end_page = min($total_pages, $page + 2);

        if ($start_page > 1) {
            $pagination_html .= '<a href="#" class="mxchat-page-link" data-page="1">1</a> ';
            if ($start_page > 2) {
                $pagination_html .= '<span class="mxchat-page-dots">...</span> ';
            }
        }

        for ($i = $start_page; $i <= $end_page; $i++) {
            if ($i == $page) {
                $pagination_html .= '<span class="mxchat-page-current">' . $i . '</span> ';
            } else {
                $pagination_html .= '<a href="#" class="mxchat-page-link" data-page="' . $i . '">' . $i . '</a> ';
            }
        }

        if ($end_page < $total_pages) {
            if ($end_page < $total_pages - 1) {
                $pagination_html .= '<span class="mxchat-page-dots">...</span> ';
            }
            $pagination_html .= '<a href="#" class="mxchat-page-link" data-page="' . $total_pages . '">' . $total_pages . '</a> ';
        }

        // Next button
        if ($page < $total_pages) {
            $pagination_html .= '<a href="#" class="mxchat-page-link" data-page="' . ($page + 1) . '">' . esc_html__('Next &raquo;', 'mxchat') . '</a>';
        }

        $pagination_html .= '</div>';
    }

    wp_send_json_success(array(
        'html' => $html,
        'pagination_html' => $pagination_html,
        'total_count' => $total_records,
        'total_pages' => $total_pages,
        'page' => $page,
        'per_page' => $per_page,
        'data_source' => 'wordpress'
    ));
}

/**
 * AJAX handler to detect available sitemaps on the site
 * Optimized for speed - only checks primary sitemap indexes first
 */
public function ajax_mxchat_detect_sitemaps() {
    check_ajax_referer('mxchat_detect_sitemaps_nonce', 'nonce');

    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('message' => 'Unauthorized'));
        return;
    }

    $site_url = get_site_url();
    $sitemaps = array();
    $found_index = false;

    // Only check the main sitemap index files first (much faster)
    // These are the primary entry points that contain sub-sitemaps
    $primary_indexes = array(
        'sitemap_index.xml' => 'Yoast SEO / Rank Math',  // Yoast & Rank Math
        'wp-sitemap.xml' => 'WordPress Core',            // WordPress Core
        'sitemap.xml' => 'Standard',                     // Generic/AIOSEO
    );

    foreach ($primary_indexes as $path => $source) {
        $url = trailingslashit($site_url) . $path;

        $response = wp_remote_head($url, array(
            'timeout' => 10,
            'sslverify' => false,
            'redirection' => 1,
            'user-agent' => mxchat_ingest_user_agent(),
        ));

        if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200) {
            // Found a sitemap index - parse it to get sub-sitemaps
            $sub_sitemaps = $this->parse_sitemap_index($url);
            if (!empty($sub_sitemaps)) {
                $sitemaps[] = array(
                    'url' => $url,
                    'type' => 'index',
                    'source' => $source,
                    'sub_sitemaps' => $sub_sitemaps
                );
                $found_index = true;
                // Found a valid index, no need to check others
                break;
            }
        }
    }

    // If no sitemap index found, check for standalone sitemaps
    if (!$found_index) {
        $standalone_sitemaps = array(
            'post-sitemap.xml' => array('type' => 'content', 'source' => 'Yoast SEO'),
            'page-sitemap.xml' => array('type' => 'content', 'source' => 'Yoast SEO'),
        );

        foreach ($standalone_sitemaps as $path => $info) {
            $url = trailingslashit($site_url) . $path;

            $response = wp_remote_head($url, array(
                'timeout' => 2,
                'sslverify' => false
            ));

            if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200) {
                $sitemaps[] = array(
                    'url' => $url,
                    'type' => $info['type'],
                    'source' => $info['source'],
                    'url_count' => 0  // Skip URL count for speed
                );
            }
        }
    }

    wp_send_json_success(array(
        'sitemaps' => $sitemaps,
        'site_url' => $site_url
    ));
}

/**
 * Parse a sitemap index to get sub-sitemaps
 * Optimized: doesn't fetch URL count for each sub-sitemap (too slow)
 */
private function parse_sitemap_index($url) {
    $sub_sitemaps = array();

    $response = wp_remote_get($url, array(
        'timeout' => 30,
        'sslverify' => false,
        'user-agent' => mxchat_ingest_user_agent(),
        'headers' => array(
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        ),
    ));

    if (is_wp_error($response)) {
        return $sub_sitemaps;
    }

    $body = wp_remote_retrieve_body($response);
    if (empty($body)) {
        return $sub_sitemaps;
    }

    // Suppress XML errors
    libxml_use_internal_errors(true);
    $xml = simplexml_load_string($body);
    libxml_clear_errors();

    if ($xml === false) {
        return $sub_sitemaps;
    }

    // Check if it's a sitemap index (contains <sitemap> elements)
    if (isset($xml->sitemap)) {
        foreach ($xml->sitemap as $sitemap) {
            $loc = (string) $sitemap->loc;
            if (!empty($loc)) {
                // Try to determine the type from the URL
                $type = 'content';
                if (strpos($loc, 'category') !== false || strpos($loc, 'tag') !== false || strpos($loc, 'taxonomy') !== false) {
                    $type = 'taxonomy';
                } elseif (strpos($loc, 'author') !== false || strpos($loc, 'user') !== false) {
                    $type = 'author';
                }

                // Skip URL count - too slow to fetch for each sitemap
                $sub_sitemaps[] = array(
                    'url' => $loc,
                    'type' => $type,
                    'url_count' => 0,  // Don't fetch - takes too long
                    'name' => basename(parse_url($loc, PHP_URL_PATH))
                );
            }
        }
    }

    return $sub_sitemaps;
}

/**
 * Get URL count from a sitemap
 */
private function get_sitemap_url_count($url) {
    $response = wp_remote_get($url, array(
        'timeout' => 30,
        'sslverify' => false,
        'user-agent' => mxchat_ingest_user_agent(),
        'headers' => array(
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        ),
    ));

    if (is_wp_error($response)) {
        return 0;
    }

    $body = wp_remote_retrieve_body($response);
    if (empty($body)) {
        return 0;
    }

    // Count <url> or <loc> elements
    $count = preg_match_all('/<url>/i', $body, $matches);
    return $count ?: 0;
}

/**
 * Get sitemaps declared in robots.txt
 */
private function get_sitemaps_from_robots($site_url) {
    $sitemaps = array();
    $robots_url = trailingslashit($site_url) . 'robots.txt';

    $response = wp_remote_get($robots_url, array(
        'timeout' => 15,
        'sslverify' => false,
        'user-agent' => mxchat_ingest_user_agent(),
    ));

    if (is_wp_error($response)) {
        return $sitemaps;
    }

    $body = wp_remote_retrieve_body($response);
    if (empty($body)) {
        return $sitemaps;
    }

    // Find Sitemap: declarations
    if (preg_match_all('/^Sitemap:\s*(.+)$/mi', $body, $matches)) {
        foreach ($matches[1] as $sitemap_url) {
            $sitemap_url = trim($sitemap_url);
            if (filter_var($sitemap_url, FILTER_VALIDATE_URL)) {
                $sitemaps[] = $sitemap_url;
            }
        }
    }

    return $sitemaps;
}

public function mxchat_stop_processing() {
    // Verify permissions
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('Unauthorized access', 'mxchat'));
    }

    // Verify nonce
    check_admin_referer('mxchat_stop_processing_action', 'mxchat_stop_processing_nonce');

    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_processing_queue';
    
    // Get active queue IDs
    $sitemap_queue_id = get_transient('mxchat_active_queue_sitemap');
    $pdf_queue_id = get_transient('mxchat_active_queue_pdf');
    $document_queue_id = get_transient('mxchat_active_queue_document');
    
    // Delete all pending items from active queues
    if ($sitemap_queue_id) {
        $wpdb->delete(
            $table_name,
            array(
                'queue_id' => $sitemap_queue_id,
                'status' => 'pending'
            ),
            array('%s', '%s')
        );
        // Rows still 'processing' go too: left behind, they would go stale and the
        // stalled-queue recovery would resume a stopped queue (plan 495b92).
        $wpdb->delete(
            $table_name,
            array(
                'queue_id' => $sitemap_queue_id,
                'status' => 'processing'
            ),
            array('%s', '%s')
        );
        
        // Text read from PDFs found in the sitemap (plan 2704af).
        $this->mxchat_pdf_text_delete($sitemap_queue_id);

        delete_transient('mxchat_active_queue_sitemap');
        delete_transient('mxchat_last_sitemap_url');
    }
    
    if ($pdf_queue_id) {
        // Get PDF path before deleting
        $pdf_path = $this->mxchat_get_queue_meta($pdf_queue_id, 'pdf_path');
        
        $wpdb->delete(
            $table_name,
            array(
                'queue_id' => $pdf_queue_id,
                'status' => 'pending'
            ),
            array('%s', '%s')
        );
        // Rows still 'processing' go too (see the sitemap branch, plan 495b92).
        $wpdb->delete(
            $table_name,
            array(
                'queue_id' => $pdf_queue_id,
                'status' => 'processing'
            ),
            array('%s', '%s')
        );
        
        // Delete PDF file
        if ($pdf_path && file_exists($pdf_path)) {
            wp_delete_file($pdf_path);
        }
        // And the text read from it, after the file: a request still reading the PDF looks for the
        // file once it has written its text, and takes the text away again (plan 2704af).
        $this->mxchat_pdf_text_delete($pdf_queue_id);
        
        delete_transient('mxchat_active_queue_pdf');
        delete_transient('mxchat_last_pdf_url');
    }

    // A document queue (plan 15eaa6) stops the same way: its pending and in-flight rows go,
    // the chunks already stored stay, and the copy of its text kept for the Vector Store
    // mirror goes with the queue.
    if ($document_queue_id) {
        $wpdb->delete($table_name, array('queue_id' => $document_queue_id, 'status' => 'pending'), array('%s', '%s'));
        $wpdb->delete($table_name, array('queue_id' => $document_queue_id, 'status' => 'processing'), array('%s', '%s'));
        $wpdb->delete($wpdb->prefix . 'mxchat_queue_meta', array('queue_id' => $document_queue_id, 'meta_key' => 'document_text'), array('%s', '%s'));
        delete_transient('mxchat_active_queue_document');
    }

    // Redirect back with a success message
    set_transient('mxchat_admin_notice_success',
        esc_html__('Processing has been stopped successfully.', 'mxchat'),
        30
    );
    wp_safe_redirect(admin_url('admin.php?page=mxchat-prompts'));
    exit;
}

/**
 * Get content list for processing
 */
public function ajax_mxchat_get_content_list() {
    // Verify the nonce
    check_ajax_referer('mxchat_content_selector_nonce', 'nonce');
    
    if (!current_user_can('manage_options')) {
        wp_send_json_error(__('Unauthorized access', 'mxchat'));
    }
    
    $page = isset($_GET['page']) ? absint($_GET['page']) : 1;
    $per_page = isset($_GET['per_page']) ? absint($_GET['per_page']) : 100;
    $search = isset($_GET['search']) ? sanitize_text_field($_GET['search']) : '';
    $post_type = isset($_GET['post_type']) ? sanitize_text_field($_GET['post_type']) : 'all';
    $post_status = isset($_GET['post_status']) ? sanitize_text_field($_GET['post_status']) : 'publish';
    $processed_filter = isset($_GET['processed_filter']) ? sanitize_text_field($_GET['processed_filter']) : 'all';
    // The list shows the data of the bot selected on the Knowledge screen (plan e869bf).
    $bot_id = isset($_GET['bot_id']) ? sanitize_key($_GET['bot_id']) : 'default';
    if ($bot_id === '') {
        $bot_id = 'default';
    }

    // Build query args
    $args = array(
        'posts_per_page' => $per_page,
        'paged' => $page,
        'post_status' => $post_status !== 'all' ? $post_status : array('publish', 'draft', 'pending'),
        'orderby' => 'date',
        'order' => 'DESC',
    );
    
    // Supported media types, and the one-shot WHERE filter that scopes the MIME gate
    // to attachment rows when this query spans several post types (plan 01010a).
    $attachment_mimes = self::mxchat_supported_attachment_mime_types();
    $attachment_where = null;

    // Handle post types - IMPROVED VERSION
    if ($post_type !== 'all') {
        $args['post_type'] = $post_type;

        // Media is offered by the dropdown above (attachment is a public post type)
        // but could never return a row: attachments are stored with post_status
        // 'inherit' and this query asks for publish/draft/pending, so the list was
        // empty by construction. Force the status attachments actually use, and
        // offer only the file types we can extract text from (plan 01010a).
        if ($post_type === 'attachment') {
            $args['post_status']    = 'inherit';
            $args['post_mime_type'] = $attachment_mimes;
        }
    } else {
        // Get all available post types that might contain content
        $all_post_types = array();
        
        // First get all public post types
        $public_types = get_post_types(array('public' => true), 'names');
        $all_post_types = array_merge($all_post_types, $public_types);
        
        // Add common forum/community post types
        $forum_types = array('topic', 'reply', 'forum', 'wpforo_topic', 'wpforo_post');
        foreach ($forum_types as $forum_type) {
            if (post_type_exists($forum_type)) {
                $all_post_types[] = $forum_type;
            }
        }
        
        // Add other commonly used post types
        $common_types = array('product', 'job_listing', 'event', 'portfolio');
        foreach ($common_types as $common_type) {
            if (post_type_exists($common_type)) {
                $all_post_types[] = $common_type;
            }
        }
        
        // Remove duplicates and ensure we have at least some post types
        $all_post_types = array_unique($all_post_types);
        
        if (empty($all_post_types)) {
            // Fallback to basic post types
            $all_post_types = array('post', 'page');
        }
        
        // Attachments in the "All Content Types" view (plan 01010a). Two things have
        // to happen at once and neither can ride $args on its own:
        //
        //  - 'inherit' has to join the status list, because WP_Query takes ONE status
        //    set for the whole query. Only attachments and revisions use it, and
        //    revisions are not in $all_post_types, so nothing else widens.
        //  - the MIME gate CANNOT be $args['post_mime_type'] here — that clause is
        //    applied to every row, and an ordinary post has an empty post_mime_type,
        //    so it would empty the entire listing rather than filter the media half.
        //    A scoped WHERE is the only shape that filters attachments alone.
        //
        // Media joins this view under the default Published filter and under All
        // Statuses; picking Drafts deliberately drops it, because a file has no draft
        // state and answering a draft filter with published media is a wrong answer.
        $wants_attachments = in_array('attachment', $all_post_types, true)
            && ($post_status === 'publish' || $post_status === 'all');

        if ($wants_attachments) {
            $statuses = array_values(array_unique(array_merge((array) $args['post_status'], array('inherit'))));
            $args['post_status'] = $statuses;

            global $wpdb;
            $mime_placeholders = implode(', ', array_fill(0, count($attachment_mimes), '%s'));
            $mime_clause = $wpdb->prepare(
                " AND ({$wpdb->posts}.post_type <> 'attachment' OR {$wpdb->posts}.post_mime_type IN ($mime_placeholders))",
                $attachment_mimes
            );
            $attachment_where = function ($where) use ($mime_clause) {
                return $where . $mime_clause;
            };
            add_filter('posts_where', $attachment_where);
        } else {
            $all_post_types = array_values(array_diff($all_post_types, array('attachment')));
        }

        $args['post_type'] = $all_post_types;

        // Debug logging to see what post types are being queried
        //error_log('MxChat Debug: Querying post types: ' . implode(', ', $all_post_types));
    }
    
    if (!empty($search)) {
        $args['s'] = $search;
    }
    
    // Get processed data from storage
    $processed_data = array();
    
    $pinecone_options = $this->mxchat_content_list_pinecone_options($bot_id);

    $filtered_by_status = in_array($processed_filter, array('processed', 'unprocessed'), true);

    if ($pinecone_options !== null) {
        // All Content reads Pinecone after the query below, for the posts on this page only
        // (plan e869bf). The two filters need the set before the query, so they keep the
        // scan; a scan that could not read Pinecone says so instead of reading as empty.
        if ($filtered_by_status) {
            $scan_error = '';
            $processed_data = $this->mxchat_scan_pinecone_for_processed_content($pinecone_options, $scan_error, $bot_id);
            if ($scan_error !== '') {
                wp_send_json_success(array(
                    'items' => array(),
                    'total' => 0,
                    'total_pages' => 0,
                    'current_page' => $page,
                    'processed_count' => 0,
                    'status_error' => $this->mxchat_content_list_status_error($scan_error)
                ));
                exit;
            }
        }
    } else {
        // WordPress DB checking with better URL matching for all post types
        global $wpdb;
        $table_name = $wpdb->prefix . 'mxchat_system_prompt_content';
        $processed_items = $wpdb->get_results("SELECT id, source_url, article_content, timestamp FROM {$table_name}");

        // Group items by source_url to count chunks
        $url_chunk_counts = array();
        $url_latest_timestamp = array();
        $url_first_id = array();

        if (!empty($processed_items)) {
            foreach ($processed_items as $item) {
                $url = $item->source_url;
                if (empty($url)) continue;

                // Count chunks per URL
                if (!isset($url_chunk_counts[$url])) {
                    $url_chunk_counts[$url] = 0;
                    $url_latest_timestamp[$url] = $item->timestamp;
                    $url_first_id[$url] = $item->id;
                }
                $url_chunk_counts[$url]++;

                // Track latest timestamp
                if (strtotime($item->timestamp) > strtotime($url_latest_timestamp[$url])) {
                    $url_latest_timestamp[$url] = $item->timestamp;
                }
            }

            // Now build processed_data with chunk counts
            foreach ($url_chunk_counts as $url => $chunk_count) {
                $post_id = $this->mxchat_url_to_post_id_improved($url);

                if ($post_id) {
                    $processed_data[$post_id] = array(
                        'db_id' => $url_first_id[$url],
                        'timestamp' => $url_latest_timestamp[$url],
                        'url' => $url,
                        'source' => 'wordpress',
                        'chunk_count' => $chunk_count
                    );
                }
            }
        }
    }
    
    // Get processed IDs as a simple array for in_array checks
    $processed_ids = array_keys($processed_data);
    
    // Handle processed/unprocessed filter
    if ($processed_filter === 'processed') {
        // Nothing in the knowledge base lists nothing, not every post (plan e869bf).
        $args['post__in'] = !empty($processed_ids) ? $processed_ids : array(0);
    } elseif ($processed_filter === 'unprocessed' && !empty($processed_ids)) {
        $args['post__not_in'] = $processed_ids;
    }
    
    // Run the query
    $query = new WP_Query($args);

    // Scoped to this one query — leaving it attached would MIME-filter every later
    // WP_Query in the request.
    if ($attachment_where) {
        remove_filter('posts_where', $attachment_where);
    }

    // Pinecone: look up this page's posts by vector id (plan e869bf). The answer beats the
    // scan on a filtered page, whose chunk counts stop at what its random queries returned.
    $status_unknown = false;
    $status_error = '';
    if ($pinecone_options !== null && !empty($query->posts)) {
        $fetch_error = '';
        $page_status = $this->mxchat_get_pinecone_manager()->mxchat_scan_pinecone_for_processed_content($pinecone_options, wp_list_pluck($query->posts, 'ID'), $fetch_error);
        $processed_data = $page_status + $processed_data;
        $processed_ids = array_keys($processed_data);
        if ($fetch_error !== '' && !$filtered_by_status) {
            $status_unknown = true;
            $status_error = $this->mxchat_content_list_status_error($fetch_error);
        }
    }

    $content_items = array();

    if ($query->have_posts()) {
        while ($query->have_posts()) {
            $query->the_post();
            $id = get_the_ID();
            $post_date = get_the_date();
            $excerpt = wp_trim_words(get_the_excerpt(), 20, '...');
            $word_count = str_word_count(strip_tags(get_the_content()));
            // A page built from ACF Blocks keeps its text in the block comments, which the
            // strip above removes: count the block text the import will index (plan d99057).
            $acf_block_text = $this->mxchat_acf_block_fields_text((string) get_post_field('post_content', $id, 'raw'));
            if ($acf_block_text['text'] !== '') {
                $word_count += str_word_count($acf_block_text['text']);
            }
            // A page whose text the import reads from its published page (page builders, very
            // short pages; plan c26d40) shows the words of that text (M6): the count an earlier
            // import, save or count remembered while the page is unchanged, otherwise the
            // modal asks for it after the list is shown (mxchat_count_indexed_words). The
            // list itself never reads a published page.
            $words_pending = false;
            if (get_post_status() === 'publish' && get_post_type() !== 'attachment') {
                $row_post = get_post($id);
                $parts    = $this->mxchat_post_body_parts($id, (string) $row_post->post_content);
                // A Bricks page (3.2.32): count the builder text the import reads. The
                // post_content count above is 0 or the page's pre-Bricks text.
                if ($parts['bricks']) {
                    $word_count = str_word_count($parts['body']) + ($parts['acf_blocks']['text'] !== '' ? str_word_count($parts['acf_blocks']['text']) : 0);
                    if (!has_excerpt($id)) {
                        $excerpt = $this->mxchat_indexed_excerpt($parts['body'], $parts['acf_blocks']['text']);
                    }
                }
                if ($this->mxchat_rendered_page_wanted($row_post, mb_strlen($this->mxchat_rendered_norm($parts['known']), 'UTF-8'))) {
                    // The excerpt comes from the same text as the count (plan 4e8976), unless the
                    // owner wrote one. Until the count arrives it is the saved body as the import
                    // reads it (never get_the_excerpt's run-together tag strip); a record from
                    // before 4e8976 holds no excerpt, so that row is counted once more.
                    $manual     = has_excerpt($id);
                    $remembered = $this->mxchat_indexed_memory($row_post);
                    if ($remembered !== null && ($manual || isset($remembered['excerpt']))) {
                        $word_count = (int) $remembered['words'];
                        if (!$manual) {
                            $excerpt = (string) $remembered['excerpt'];
                        }
                    } else {
                        $words_pending = true;
                        if (!$manual) {
                            $excerpt = $this->mxchat_indexed_excerpt($parts['body'], $parts['acf_blocks']['text']);
                        }
                    }
                }
            }

            $is_processed = in_array($id, $processed_ids);
            $processed_date = '';
            $db_record_id = 0;
            $data_source = 'none';
            
            if ($is_processed && isset($processed_data[$id])) {
                $item_data = $processed_data[$id];
                $data_source = $item_data['source'];
                
                if ($data_source === 'wordpress' && isset($item_data['timestamp'])) {
                    // WordPress DB format
                    $timestamp = strtotime($item_data['timestamp']);
                    $processed_date = human_time_diff($timestamp, current_time('timestamp')) . ' ago';
                    $db_record_id = $item_data['db_id'];
                } elseif ($data_source === 'pinecone') {
                    // Pinecone format
                    $processed_date = $item_data['processed_date'];
                    $db_record_id = $item_data['db_id'];
                }
            }
            
            // Get chunk count for this item
            $chunk_count = 0;
            if ($is_processed && isset($processed_data[$id]['chunk_count'])) {
                $chunk_count = intval($processed_data[$id]['chunk_count']);
            }

            // Media rows describe themselves differently (plan 01010a): the link has
            // to be the FILE, not the attachment page nobody wants; "attachment" and
            // "0 words" tell the user nothing, so the row carries the file type and
            // its size instead. Word count is deliberately NOT computed — that would
            // mean parsing every PDF in the library just to render a list.
            $permalink  = get_permalink();
            $type_label = get_post_type();
            $size_label = '';

            if (get_post_type() === 'attachment') {
                $file_url   = wp_get_attachment_url($id);
                $permalink  = $file_url ? $file_url : $permalink;
                $type_label = self::mxchat_attachment_type_label(get_post_mime_type($id));

                $file_path = get_attached_file($id);
                $file_size = ($file_path && file_exists($file_path)) ? @filesize($file_path) : false;
                if ($file_size !== false) {
                    $size_label = size_format($file_size, 0);
                }

                if ($excerpt === '') {
                    $excerpt = $file_url ? wp_basename($file_url) : '';
                }
            }

            $content_items[] = array(
                'id' => $id,
                'title' => get_the_title(),
                'permalink' => $permalink,
                'date' => $post_date,
                'type' => get_post_type(),
                'type_label' => $type_label,
                'size_label' => $size_label,
                'status' => get_post_status(),
                'excerpt' => $excerpt,
                'word_count' => $word_count,
                'word_count_pending' => $words_pending,
                'already_processed' => $is_processed,
                'processed_date' => $processed_date,
                'db_record_id' => $db_record_id,
                'data_source' => $data_source,
                'chunk_count' => $chunk_count,
                'status_unknown' => $status_unknown && !$is_processed
            );
        }
        wp_reset_postdata();
    }

    $response = array(
        'items' => $content_items,
        'total' => $query->found_posts,
        'total_pages' => $query->max_num_pages,
        'current_page' => $page,
        'processed_count' => count($processed_ids),
        'status_error' => $status_error
    );

    wp_send_json_success($response);
    exit;
}

/**
 * The Pinecone options the import list reads for a bot, or null when that bot's content goes
 * to the WordPress table (plan e869bf). Same decision as the store itself: a bot Multi-Bot
 * gives a host reads its own index and namespace, a bot on the shared database reads the
 * table, and a bot Multi-Bot does not know falls back to the site's own setting.
 *
 * @param string $bot_id
 * @return array|null
 */
private function mxchat_content_list_pinecone_options($bot_id) {
    $config = $this->get_bot_pinecone_config($bot_id);
    if (empty($config)) {
        $config = $this->get_bot_pinecone_config('default');
    }
    if (empty($config['use_pinecone']) || empty($config['api_key']) || empty($config['host'])) {
        return null;
    }
    return $this->mxchat_get_pinecone_manager()->mxchat_get_bot_pinecone_options($bot_id);
}

/**
 * The list's message when Pinecone could not be read (plan e869bf).
 *
 * @param string $reason What the request answered, for example HTTP 401.
 * @return string
 */
private function mxchat_content_list_status_error($reason) {
    return sprintf(
        /* translators: %s: what Pinecone answered, for example HTTP 401 */
        __('Pinecone could not be read (%s), so this list cannot show what is already in the knowledge base. Nothing was changed. Check your Pinecone settings and try again.', 'mxchat'),
        $reason
    );
}

/** Post meta holding the import list's word count for a page read from its published page (M6). */
const INDEXED_WORDS_META = '_mxchat_kb_words';

/**
 * AJAX: the word counts the import list could not show from memory (M6). Takes up to 10
 * post ids and answers with the words each one's import would index, reading the published
 * page where the import would. Stops starting new posts after about 6 seconds; the modal
 * asks again for any id the answer leaves out.
 */
public function ajax_mxchat_count_indexed_words() {
    check_ajax_referer('mxchat_content_selector_nonce', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(__('Unauthorized access', 'mxchat'));
    }
    $ids = isset($_POST['post_ids']) ? (array) wp_unslash($_POST['post_ids']) : array();
    $ids = array_slice(array_values(array_unique(array_filter(array_map('absint', $ids)))), 0, 10);
    $until    = microtime(true) + 6;
    $counts   = array();
    $excerpts = array();
    foreach ($ids as $id) {
        if (!empty($counts) && microtime(true) >= $until) {
            break;
        }
        $post    = get_post($id);
        $excerpt = null;
        $counts[$id] = ($post instanceof WP_Post && $post->post_type !== 'attachment') ? $this->mxchat_count_indexed_words($post, $excerpt) : null;
        // The row's excerpt from the same text (plan 4e8976); a manual excerpt is the owner's own.
        if ($excerpt !== null && !has_excerpt($post)) {
            $excerpts[$id] = $excerpt;
        }
    }
    wp_send_json_success(array('counts' => (object) $counts, 'excerpts' => (object) $excerpts));
}

/**
 * Words in the text the WordPress importer would index for a post's body: the published
 * page's text where the rendered-page fallback uses it, otherwise the saved body, plus the
 * ACF Block lines (M6). The same reading as the import itself (raw post fields).
 *
 * @param WP_Post     $post
 * @param string|null $excerpt Set to the row's excerpt from the same text (plan 4e8976).
 * @return int
 */
private function mxchat_count_indexed_words($post, &$excerpt = null) {
    $parts    = $this->mxchat_post_body_parts((int) $post->ID, (string) $post->post_content);
    $rendered = $this->mxchat_rendered_page_body($post, $parts['known']);
    $body     = $rendered['used'] ? $rendered['text'] : $parts['body'];
    $words    = str_word_count($body) + ($parts['acf_blocks']['text'] !== '' ? str_word_count($parts['acf_blocks']['text']) : 0);
    $excerpt  = $this->mxchat_indexed_excerpt($body, $parts['acf_blocks']['text']);
    // A passing failure (a busy or blocked loopback, a server error) is not remembered: the
    // saved body's count is shown and the next view asks again.
    if ($rendered['settled']) {
        $this->mxchat_remember_indexed_words((int) $post->ID, $words, $excerpt);
    }
    return $words;
}

/**
 * Remember a post's indexed word count for the import list (M6), with the post's modified
 * time, and since plan 4e8976 the row's excerpt from the same text. Written only after the
 * published page was read; an unchanged record is rewritten at most once an hour, so a save
 * that changes nothing does not write every time.
 */
private function mxchat_remember_indexed_words($post_id, $words, $excerpt = null) {
    $modified = (string) get_post_field('post_modified_gmt', $post_id, 'raw');
    $was      = get_post_meta($post_id, self::INDEXED_WORDS_META, true);
    if (is_array($was) && isset($was['words'], $was['modified'], $was['time'])
        && (int) $was['words'] === (int) $words && (string) $was['modified'] === $modified
        && ($excerpt === null || (isset($was['excerpt']) && (string) $was['excerpt'] === (string) $excerpt))
        && (time() - (int) $was['time']) < HOUR_IN_SECONDS) {
        return;
    }
    $record = array('words' => (int) $words, 'modified' => $modified, 'time' => time());
    if ($excerpt !== null) {
        $record['excerpt'] = (string) $excerpt;
    }
    update_post_meta($post_id, self::INDEXED_WORDS_META, $record);
}

/**
 * The remembered word count (M6), or null when there is none, the post was modified since,
 * or it is more than a week old (a page builder's template or a synced pattern can change the
 * published page without touching the post).
 *
 * @param WP_Post $post
 * @return int|null
 */
private function mxchat_indexed_words_remembered($post) {
    $was = $this->mxchat_indexed_memory($post);
    return $was === null ? null : (int) $was['words'];
}

/**
 * The whole remembered record (M6; 'excerpt' since plan 4e8976, absent from older records),
 * under the same rules as mxchat_indexed_words_remembered(), or null.
 *
 * @param WP_Post $post
 * @return array|null
 */
private function mxchat_indexed_memory($post) {
    $was = get_post_meta($post->ID, self::INDEXED_WORDS_META, true);
    if (!is_array($was) || !isset($was['words'], $was['modified'], $was['time'])) {
        return null;
    }
    if ((string) $was['modified'] !== (string) $post->post_modified_gmt || (time() - (int) $was['time']) > WEEK_IN_SECONDS) {
        return null;
    }
    return $was;
}


/**
 * This function handles various WooCommerce URL formats and permalink structures
 */
private function mxchat_url_to_post_id_improved($url) {
    // First try the standard WordPress function
    $post_id = url_to_postid($url);

    if ($post_id > 0) {
        return $post_id;
    }

    // Media entries are stored under the FILE url (…/wp-content/uploads/…), which is
    // not a permalink — url_to_postid() never resolves one, and every slug fallback
    // below excludes 'attachment' explicitly. Without this, an imported media file
    // renders as "Not In Knowledge Base" forever and re-imports as new every time
    // (plan 01010a). attachment_url_to_postid() matches on _wp_attached_file and
    // returns 0 for anything outside the uploads directory, so post permalinks are
    // unaffected.
    $attachment_id = (int) attachment_url_to_postid($url);
    if ($attachment_id > 0) {
        return $attachment_id;
    }

    // If that fails, try more aggressive URL matching
    // Remove trailing slashes and query parameters for better matching
    $clean_url = rtrim($url, '/');
    $clean_url = strtok($clean_url, '?'); // Remove query parameters
    
    // Try again with cleaned URL
    $post_id = url_to_postid($clean_url);
    if ($post_id > 0) {
        return $post_id;
    }
    
    // For bbPress forum topics, try extracting slug from URL
    if (strpos($url, '/topic/') !== false || strpos($url, '/forums/') !== false) {
        // Handle bbPress URLs: /forums/topic/topic-name/
        if (preg_match('/\/forums\/topic\/([^\/\?]+)/', $url, $matches)) {
            $topic_slug = $matches[1];
            
            // Look up topic by slug
            $topic = get_page_by_path($topic_slug, OBJECT, 'topic');
            if ($topic) {
                return $topic->ID;
            }
            
            // Alternative method: query by post_name
            global $wpdb;
            $post_id = $wpdb->get_var($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = 'topic' AND post_status IN ('publish', 'closed')",
                $topic_slug
            ));
            
            if ($post_id) {
                return intval($post_id);
            }
        }
        
        // Handle simpler topic URLs: /topic/topic-name/
        if (preg_match('/\/topic\/([^\/\?]+)/', $url, $matches)) {
            $topic_slug = $matches[1];
            
            global $wpdb;
            $post_id = $wpdb->get_var($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = 'topic' AND post_status IN ('publish', 'closed')",
                $topic_slug
            ));
            
            if ($post_id) {
                return intval($post_id);
            }
        }
    }
    
    // For WooCommerce products
    if (strpos($url, '/product/') !== false || strpos($url, 'product=') !== false) {
        // Extract product slug from various URL formats
        $product_slug = '';
        
        // Handle pretty permalinks: /product/product-name/
        if (preg_match('/\/product\/([^\/\?]+)/', $url, $matches)) {
            $product_slug = $matches[1];
        }
        // Handle query parameters: ?product=product-name
        elseif (preg_match('/[\?&]product=([^&]+)/', $url, $matches)) {
            $product_slug = $matches[1];
        }
        
        if (!empty($product_slug)) {
            // Look up product by slug
            $product = get_page_by_path($product_slug, OBJECT, 'product');
            if ($product) {
                return $product->ID;
            }
            
            // Alternative method: query by post_name
            global $wpdb;
            $post_id = $wpdb->get_var($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = 'product' AND post_status = 'publish'",
                $product_slug
            ));
            
            if ($post_id) {
                return intval($post_id);
            }
        }
    }
    
    // Generic approach: try to extract slug and match against all post types
    $parsed_url = wp_parse_url($clean_url);
    $path = $parsed_url['path'] ?? '';
    
    if (!empty($path)) {
        // Get the last part of the path as potential slug
        $path_parts = array_filter(explode('/', trim($path, '/')));
        $potential_slug = end($path_parts);
        
        if (!empty($potential_slug)) {
            global $wpdb;
            
            // Try to find any post with this slug
            $post_id = $wpdb->get_var($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} 
                 WHERE post_name = %s 
                 AND post_status IN ('publish', 'closed', 'private') 
                 AND post_type NOT IN ('revision', 'attachment', 'nav_menu_item')
                 ORDER BY CASE 
                    WHEN post_type = 'post' THEN 1
                    WHEN post_type = 'page' THEN 2
                    WHEN post_type = 'topic' THEN 3
                    WHEN post_type = 'product' THEN 4
                    ELSE 5
                 END
                 LIMIT 1",
                $potential_slug
            ));
            
            if ($post_id) {
                return intval($post_id);
            }
        }
    }
    
    // ADDITIONAL: Try direct database lookup by URL variations
    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_system_prompt_content';
    
    // Try variations of the URL (with/without trailing slash, http/https)
    $url_variations = array(
        $url,
        rtrim($url, '/'),
        $url . '/',
        str_replace('http://', 'https://', $url),
        str_replace('https://', 'http://', $url),
        str_replace('http://', 'https://', rtrim($url, '/')),
        str_replace('https://', 'http://', rtrim($url, '/'))
    );
    
    // Remove duplicates
    $url_variations = array_unique($url_variations);
    
    foreach ($url_variations as $variation) {
        $existing_record = $wpdb->get_row($wpdb->prepare(
            "SELECT id, source_url FROM $table_name WHERE source_url = %s",
            $variation
        ));
        
        if ($existing_record) {
            // Try to get post ID from this stored URL
            $stored_post_id = url_to_postid($existing_record->source_url);
            if ($stored_post_id > 0) {
                return $stored_post_id;
            }
        }
    }
    
    return 0; // No match found
}
/**
 * Process selected content via AJAX
 */
public function ajax_mxchat_process_selected_content() {
    // Basic request validation
    if (!check_ajax_referer('mxchat_content_selector_nonce', 'nonce', false)) {
        wp_send_json_error('Invalid nonce');
        exit;
    }
    
    if (!current_user_can('manage_options')) {
        wp_send_json_error('Unauthorized access');
        exit;
    }
    
    // Get post IDs - safely parse the array
    $post_ids = array();
    if (isset($_POST['post_ids']) && is_array($_POST['post_ids'])) {
        foreach ($_POST['post_ids'] as $id) {
            $post_ids[] = absint($id);
        }
    }
    
    if (empty($post_ids)) {
        wp_send_json_error('No content selected');
        exit;
    }
    
    //  Get bot_id from request
    $bot_id = isset($_POST['bot_id']) ? sanitize_key($_POST['bot_id']) : 'default';

    // ACF→PDF extraction is an install-level setting (Knowledge → ACF Fields,
    // plan 11720c). The import modal shows a passive status line pointing
    // there; the old per-batch checkbox and its remembered default are gone.
    $extract_acf_pdfs = get_option('mxchat_acf_pdf_extraction', '0') === '1';

    // Process only ONE post at a time to avoid request size issues
    $post_id = reset($post_ids);
    $post = get_post($post_id);
    
    if (!$post) {
        wp_send_json_error('Post not found');
        exit;
    }

    // A developer filter can leave a post out of the knowledge base (plan 9dd0da):
    // mxchat_should_index_post first, for every kind of post including Media files.
    if (!$this->mxchat_post_index_allowed($post, 'import')) {
        $this->mxchat_send_import_excluded($post, $bot_id);
    }

    // Media-library attachments take their own route (plan 01010a) — different source
    // URL (the file, not the attachment page), different body (an extractor, not
    // post_content), and a file that yields no text is refused with a reason instead
    // of stored empty. Sends its own response and exits.
    if ($post->post_type === 'attachment') {
        $this->mxchat_import_attachment($post, $bot_id);
    }

    // mxchat_before_process_post (documented on mxchat_index_filters()): returning
    // exactly false skips the post; any other non-post return keeps the old fallback.
    $filtered = $this->mxchat_index_filters($post, 'import', $bot_id, true);
    if ($filtered === null) {
        $this->mxchat_send_import_excluded($post, $bot_id);
    }
    $post = $filtered;

    // Assemble the indexable text via the shared post-kind assembler (a3d60c).
    // Bulk import reads raw post fields, has always included product custom tabs,
    // and passes the install-level ACF→PDF option.
    $prepared = $this->mxchat_prepare_post_content_for_indexing($post_id, $post, array(
        'read_display'         => false,
        'extract_acf_pdfs'     => $extract_acf_pdfs,
        'include_product_tabs' => true,
    ));
    $content             = $prepared['content'];
    $pdf_extracted_count = $prepared['pdf_extracted_count'];

    // Debug logging for WordPress Import content
    //error_log('[MXCHAT-WP-IMPORT-DEBUG] Post ID: ' . $post_id . ' Title: ' . $post->post_title);
    //error_log('[MXCHAT-WP-IMPORT-DEBUG] Raw post_content length: ' . strlen($post->post_content));
    //error_log('[MXCHAT-WP-IMPORT-DEBUG] Final content length: ' . strlen($content));
    //error_log('[MXCHAT-WP-IMPORT-DEBUG] Content preview: ' . substr($content, 0, 300));

    // Note: Removed 10,000 char limit - chunking now handles large content properly

    //  Get bot-specific embedding decision — custom-provider-aware (plan cbd5fd)
    $bot_options = $this->get_bot_options($bot_id);
    $options = !empty($bot_options) ? $bot_options : get_option('mxchat_options');

    $preflight = MxChat_Utils::embedding_preflight($options);
    if (!$preflight['ok']) {
        MxChat_Admin::mxchat_log_debug('api_error', $preflight['reason'] . ' (knowledge processing)');
        wp_send_json_error($preflight['reason']);
        exit;
    }
    $api_key = $preflight['api_key'];
    
    $source_url = get_permalink($post_id);
    $vector_id = md5($source_url); // Vector ID for Pinecone
    
    //  Check for existing content in bot-specific storage
    $is_update = false;
    
    // Get bot-specific Pinecone configuration
    $bot_pinecone_config = $this->get_bot_pinecone_config($bot_id);
    $use_pinecone = !empty($bot_pinecone_config) && ($bot_pinecone_config['use_pinecone'] ?? false);
    
    // On Pinecone an import upserts over the same ids whether or not the post is already
    // there, so nothing is looked up per post (plan e869bf). The lookup that sat here passed
    // option keys it could not read, returned before any request, and left this false.
    if (!$use_pinecone || empty($bot_pinecone_config['api_key'])) {
        // Check WordPress DB (same as before since it's shared)
        global $wpdb;
        $table_name = $wpdb->prefix . 'mxchat_system_prompt_content';
        $existing_record = $wpdb->get_row($wpdb->prepare(
            "SELECT id FROM $table_name WHERE source_url = %s",
            $source_url
        ));
        
        if ($existing_record) {
            $is_update = true;
        }
    }

    // UPDATED 2.5.6: Determine content type based on post_type
    $post_type = $post->post_type;
    $content_type = 'content'; // Default fallback

    // Map WordPress post types to content types
    switch ($post_type) {
        case 'post':
            $content_type = 'post';
            break;
        case 'page':
            $content_type = 'page';
            break;
        case 'product':
            $content_type = 'product';
            break;
        default:
            // For custom post types, use the post type name
            $content_type = sanitize_key($post_type);
            break;
    }

    //  Use the centralized utility function with bot_id and content_type
    $result = MxChat_Utils::submit_content_to_db(
        $content,
        $source_url,
        $api_key,
        $vector_id,
        $bot_id,
        $content_type
    );

    if (is_wp_error($result)) {
        MxChat_Admin::mxchat_log_debug('storage_error', 'Knowledge storage failed: ' . $result->get_error_message(), array('source_url' => $source_url));
        wp_send_json_error('Storage failed: ' . $result->get_error_message());
        exit;
    }

    //   Automatically apply role restriction based on tags
    $this->apply_role_restriction_to_post($post_id, $source_url);

    // The import list shows this page's word count from now on without reading it (M6).
    if (!empty($prepared['page_settled'])) {
        $this->mxchat_remember_indexed_words($post_id, $prepared['body_words'], $prepared['body_excerpt']);
    }

    $operation_type = $is_update ? 'update' : 'new';

    // Count ACF fields for debugging
    $acf_field_count = $prepared['acf_fields_found'];
    
    // Success response with minimal data
    $response_data = array(
        'message' => $operation_type === 'update' ? 'Content updated successfully' : 'Content processed successfully',
        'post_id' => $post_id,
        'title'   => $post->post_title,
        'operation_type' => $operation_type,
        'vector_id' => $vector_id,
        'acf_fields_found' => $acf_field_count,
        'pdf_extracted_count' => (int) $pdf_extracted_count,
        'content_preview' => substr($content, 0, 100) . '...',
        'bot_id' => $bot_id
    );
    // Rendered-page fallback (plan c26d40): whether the published page's text was used,
    // and if it was read but not used, why. Present only when the page was read.
    if (!empty($prepared['rendered_page'])) {
        $response_data['rendered_page'] = $prepared['rendered_page'];
    }
    wp_send_json_success($response_data);
    exit;
}

/**
 * The developer filters that decide whether a post goes into the knowledge base, in
 * the order every indexing route applies them (plan 9dd0da): the WordPress content
 * importer, Auto-Sync (saves, publishes, scheduled publishes, a synced pattern's
 * re-sync, the WooCommerce product writer) and the Re-import tool.
 *
 *   mxchat_should_index_post( bool $index, WP_Post $post, string $context )
 *     Return false to leave the post out. $context is 'import', 'auto_sync' or
 *     'reimport'.
 *
 *   mxchat_before_process_post( WP_Post $post, string $bot_id )
 *     Change the post before it is indexed. Returning exactly false leaves it out
 *     too; any other value that is not a post (null, an array) is a broken callback,
 *     and the post is indexed unfiltered, as it always was.
 *
 * Only an exact false excludes, on both filters, so a callback that forgets to
 * return (null) can never empty a knowledge base.
 *
 * @param WP_Post $post
 * @param string  $context     'import' | 'auto_sync' | 'reimport'
 * @param string  $bot_id      Bot context handed to mxchat_before_process_post.
 * @param bool    $skip_should True when the caller already asked mxchat_should_index_post.
 * @return WP_Post|null The post to index (filtered), or null when a filter excludes it.
 */
private function mxchat_index_filters($post, $context, $bot_id, $skip_should = false) {
    if (!$skip_should && !$this->mxchat_post_index_allowed($post, $context)) {
        return null;
    }
    /**
     * Allow developers to modify post data before processing into the knowledge base,
     * or to leave the post out by returning false (since 3.2.26).
     *
     * @param WP_Post $post   The post about to be indexed.
     * @param string  $bot_id Bot context ('default' on Auto-Sync).
     */
    $filtered = apply_filters('mxchat_before_process_post', $post, $bot_id);
    if ($filtered === false) {
        return null;
    }
    if (!($filtered instanceof WP_Post)) {
        $fresh    = get_post($post->ID); // defend against a bad callback return
        $filtered = ($fresh instanceof WP_Post) ? $fresh : $post;
    }
    return $filtered;
}

/**
 * mxchat_should_index_post: false leaves the post out of the knowledge base (plan 9dd0da).
 *
 * @param WP_Post $post
 * @param string  $context 'import' | 'auto_sync' | 'reimport'
 * @return bool
 */
private function mxchat_post_index_allowed($post, $context) {
    if (!($post instanceof WP_Post)) {
        return true;
    }
    /**
     * Decide whether a post goes into the knowledge base. Return false to leave it out.
     *
     * @since 3.2.26
     * @param bool    $index   Whether to index the post. Default true.
     * @param WP_Post $post    The post.
     * @param string  $context 'import' (WordPress content importer), 'auto_sync' (Auto-Sync)
     *                         or 'reimport' (the Re-import tool).
     */
    return false !== apply_filters('mxchat_should_index_post', true, $post, (string) $context);
}

/**
 * The importer's answer for a post a filter left out (plan 9dd0da): not an error, a
 * skip with its reason, so the results list can say so. Sends JSON and exits.
 */
private function mxchat_send_import_excluded($post, $bot_id) {
    $title  = (string) $post->post_title;
    $reason = __('excluded by a filter', 'mxchat');
    wp_send_json_success(array(
        'skipped'        => true,
        'reason'         => $reason,
        /* translators: 1: post title, 2: reason the post was skipped */
        'message'        => sprintf(__('Skipped "%1$s": %2$s', 'mxchat'), $title, $reason),
        'post_id'        => (int) $post->ID,
        'title'          => $title,
        'operation_type' => 'skipped',
        'bot_id'         => $bot_id,
    ));
    exit;
}

/**
 * Remove the default-bot entry of a post a filter now excludes (plan 9dd0da): it was
 * indexed before the exclusion, and Auto-Sync keeps the knowledge base in step with
 * the post. Reads first, so a post that was never indexed costs one lookup, not a
 * delete round-trip to every store.
 */
private function mxchat_remove_excluded_entry($source_url) {
    if ($source_url && MxChat_Utils::count_chunks_for_url($source_url, 'default') > 0) {
        MxChat_Utils::delete_chunks_for_url($source_url, 'default');
    }
}

/**
 * The option-name stem Auto-Sync uses for a post type: 'posts' and 'pages' for the two
 * built-in types (their historical option names), the post type itself otherwise.
 */
private static function mxchat_auto_sync_key($post_type) {
    if ($post_type === 'post') {
        return 'posts';
    }
    if ($post_type === 'page') {
        return 'pages';
    }
    return (string) $post_type;
}

/**
 * The option holding a post type's "Keep imported entries up to date only" switch
 * (plan 9dd0da). Public for the Auto-Sync settings screen.
 */
public static function mxchat_existing_only_option($post_type) {
    return 'mxchat_auto_sync_existing_only_' . self::mxchat_auto_sync_key($post_type);
}

/**
 * Whether Auto-Sync for a post type only updates or removes entries that are already in
 * the knowledge base, and never adds new posts (plan 9dd0da). Default off.
 */
private function mxchat_auto_sync_existing_only($post_type) {
    return get_option(self::mxchat_existing_only_option($post_type)) === '1';
}

/**
 * Whether the default-bot knowledge base already holds an entry for this address, read
 * from the store auto-sync writes to (Pinecone or the WordPress table).
 */
private function mxchat_kb_has_entry($source_url, $post_id = 0) {
    if ($post_id && (!empty($this->existing_only_known[$post_id]) || get_post_meta($post_id, self::KB_UNPUBLISHED_META, true) === '1')) {
        return true;
    }
    return $source_url && MxChat_Utils::count_chunks_for_url($source_url, 'default') > 0;
}

/**
 * Post meta set when Auto-Sync removes a post's entry because the post left 'publish' while
 * its type keeps imported entries up to date only (plan 8e8c75): the post was in the
 * knowledge base, so publishing it again adds it back. Cleared when the entry is written
 * again or a developer filter excludes the post.
 */
const KB_UNPUBLISHED_META = '_mxchat_kb_unpublished_entry';

/**
 * Before Auto-Sync removes the entry of a post that is leaving 'publish' (plan 8e8c75):
 * under "Keep imported entries up to date only", remember that the post had one.
 *
 * @param WP_Post  $post
 * @param string[] $urls The addresses about to be removed.
 */
private function mxchat_remember_unpublished_entry($post, array $urls) {
    if (!($post instanceof WP_Post) || !$this->mxchat_auto_sync_existing_only($post->post_type)) {
        return;
    }
    foreach (array_unique(array_filter($urls)) as $url) {
        if (MxChat_Utils::count_chunks_for_url($url, 'default') > 0) {
            update_post_meta($post->ID, self::KB_UNPUBLISHED_META, '1');
            return;
        }
    }
}

/**
 * Whether the default-bot entry for this address already holds what storing $content
 * would write: the same text (chunks joined the way the entry readers join them),
 * embedded with the embedding model selected now. Auto-Sync then skips the write and its
 * embedding request: the block editor saves twice per click (its REST request, then the
 * meta-box form it posts to post.php), and only the first can change the text.
 */
private function mxchat_kb_entry_is_current($source_url, $content) {
    if (MxChat_Utils::get_active_embedding_model() !== MxChat_Utils::get_selected_embedding_model()) {
        return false;
    }
    $text    = $this->mxchat_reimport_storable($content);
    $chunker = MxChat_Chunker::from_settings();
    if ($chunker->should_chunk($text)) {
        $text = implode("\n\n", $chunker->chunk_text($text));
    }
    $stored = $this->mxchat_reimport_stored_text(array(
        'store'      => $this->mxchat_reimport_store('default'),
        'source_url' => $source_url,
        'id'         => 0,
    ), 'default');
    return is_string($stored) && $stored === $text;
}

private function apply_role_restriction_to_post($post_id, $source_url) {
    $highest_role = 'public';

    // Tag-derived restriction. Tags only exist on posts, which is why pages
    // could never be restricted from the Role Restrictions screen (plan 6ab002).
    $mappings = get_option('mxchat_tag_role_mappings', array());
    if (!empty($mappings)) {
        $post_tags = wp_get_post_tags($post_id, array('fields' => 'slugs'));
        if (!empty($post_tags)) {
            foreach ($post_tags as $tag_slug) {
                if (isset($mappings[$tag_slug])) {
                    $highest_role = self::mxchat_stricter_role($highest_role, $mappings[$tag_slug]);
                }
            }
        }
    }

    // Per-entry restriction set on the post itself, which works for pages and
    // every other public post type. The stricter of the two wins.
    $meta_role = get_post_meta($post_id, '_mxchat_kb_role_restriction', true);
    if (is_string($meta_role) && $meta_role !== '') {
        $highest_role = self::mxchat_stricter_role($highest_role, $meta_role);
    }

    // Nothing restricts this entry — leave it public.
    if ($highest_role === 'public' || $highest_role === '') {
        return;
    }

    // Update the role restriction in the database
    global $wpdb;
    
    // Check if using Pinecone
    $pinecone_options = get_option('mxchat_pinecone_addon_options', array());
    $use_pinecone = ($pinecone_options['mxchat_use_pinecone'] ?? '0') === '1';
    
    if ($use_pinecone && !empty($pinecone_options['mxchat_pinecone_api_key'])) {
        // Update Pinecone role restriction
        $roles_table = $wpdb->prefix . 'mxchat_pinecone_roles';
        $vector_id = md5($source_url);
        
        $wpdb->replace(
            $roles_table,
            array(
                'vector_id' => $vector_id,
                'role_restriction' => $highest_role,
                'updated_at' => current_time('mysql')
            ),
            array('%s', '%s', '%s')
        );
    } else {
        // Update WordPress DB
        $table_name = $wpdb->prefix . 'mxchat_system_prompt_content';

        $wpdb->update(
            $table_name,
            array('role_restriction' => $highest_role),
            array('source_url' => $source_url),
            array('%s'),
            array('%s')
        );
    }

    // The entry's restriction just changed — keep the OpenAI Vector Store
    // mirror consistent: non-public pulls the file (file_search has no
    // per-role filtering), public re-mirrors it (plan 15b5c6).
    if (class_exists('MxChat_Vectorstore_Manager')) {
        MxChat_Vectorstore_Manager::handle_role_change($source_url, 'default', $highest_role);
    }
}

public function mxchat_get_public_post_types() {
    // Get all public post types
    $post_types = get_post_types(array('public' => true), 'objects');
    $post_type_options = array();
    
    foreach ($post_types as $post_type) {
        $post_type_options[$post_type->name] = $post_type->label;
    }
    
    // Also include common forum/community post types that might not be marked as public
    $additional_types = array(
        'topic' => 'Forum Topics (bbPress)',
        'reply' => 'Forum Replies (bbPress)', 
        'forum' => 'Forums (bbPress)',
        'wpforo_topic' => 'wpForo Topics',
        'wpforo_post' => 'wpForo Posts'
    );
    
    foreach ($additional_types as $type_name => $type_label) {
        if (post_type_exists($type_name) && !isset($post_type_options[$type_name])) {
            $post_type_options[$type_name] = $type_label;
        }
    }
    
    return $post_type_options;
}

/**
 * Retrieves processed content from Pinecone API
 */
public function mxchat_get_pinecone_processed_content($pinecone_options) {
    $api_key = $pinecone_options['mxchat_pinecone_api_key'] ?? '';
    $host = $pinecone_options['mxchat_pinecone_host'] ?? '';

    if (empty($api_key) || empty($host)) {
        return array();
    }

    $pinecone_data = array();

    try {
        // Always get fresh data from Pinecone
        $pinecone_data = $this->mxchat_scan_pinecone_for_processed_content($pinecone_options);

        // Method 2: Final fallback - try stats endpoint (if available)
        if (empty($pinecone_data)) {
            $stats_url = "https://{$host}/describe_index_stats";

            $response = wp_remote_post($stats_url, array(
                'headers' => array(
                    'Api-Key' => $api_key,
                    'Content-Type' => 'application/json'
                ),
                'body' => json_encode(array()),
                'timeout' => 30
            ));

            if (!is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200) {
                $body = wp_remote_retrieve_body($response);
                $stats_data = json_decode($body, true);
            }
        }

    } catch (Exception $e) {
        // Log error but return fresh data only
    }

    return $pinecone_data;
}
public function mxchat_fetch_pinecone_vectors_by_ids($pinecone_options, $vector_ids) {
    $api_key = $pinecone_options['mxchat_pinecone_api_key'] ?? '';
    $host = $pinecone_options['mxchat_pinecone_host'] ?? '';
    $namespace = $pinecone_options['mxchat_pinecone_namespace'] ?? '';

    if (empty($api_key) || empty($host) || empty($vector_ids)) {
        return array();
    }

    try {
        // NOTE (plan 793b82): /vectors/fetch is a GET endpoint with the ids
        // repeated in the query string (ids=a&ids=b — http_build_query would
        // emit ids[0]=a); the old POST here was answered 200-with-an-empty-body,
        // which read as "nothing indexed". Chunked at 100 ids to stay well
        // under the measured HTTP 414 URL-length boundary.
        $vectors = array();
        // Document index (plan 362c31): documents/fetch instead of the GET loop (same id => vector shape).
        if (class_exists('MxChat_Pinecone_Documents') && MxChat_Pinecone_Documents::is_document_options($pinecone_options)) {
            $vectors = MxChat_Pinecone_Documents::fetch(array_values($vector_ids), MxChat_Pinecone_Documents::cfg_from_options($pinecone_options), array('source_url', 'created_at'));
        } else
        foreach (array_chunk(array_values($vector_ids), 100) as $chunk) {
            $fetch_query = array();
            foreach ($chunk as $fetch_vid) {
                $fetch_query[] = 'ids=' . rawurlencode($fetch_vid);
            }
            if (!empty($namespace)) {
                $fetch_query[] = 'namespace=' . rawurlencode($namespace);
            }

            $response = wp_remote_get("https://{$host}/vectors/fetch?" . implode('&', $fetch_query), array(
                'headers' => array(
                    'Api-Key' => $api_key,
                    'accept' => 'application/json'
                ),
                'timeout' => 30
            ));

            if (is_wp_error($response)) {
                error_log('MxChat Pinecone: mxchat_fetch_pinecone_vectors_by_ids GET failed: ' . $response->get_error_message());
                continue;
            }

            if (wp_remote_retrieve_response_code($response) !== 200) {
                error_log('MxChat Pinecone: mxchat_fetch_pinecone_vectors_by_ids GET returned HTTP ' . wp_remote_retrieve_response_code($response));
                continue;
            }

            $data = json_decode(wp_remote_retrieve_body($response), true);
            if (isset($data['vectors']) && is_array($data['vectors'])) {
                $vectors += $data['vectors'];
            }
        }

        if (empty($vectors)) {
            return array();
        }

        $processed_data = array();

        foreach ($vectors as $vector_id => $vector_data) {
            $metadata = $vector_data['metadata'] ?? array();
            $source_url = $metadata['source_url'] ?? '';

            if (!empty($source_url)) {
                $post_id = url_to_postid($source_url);
                // A media entry is stored under its FILE url, which url_to_postid() cannot
                // resolve — without this the Pinecone read reports every imported
                // attachment as unprocessed while the WordPress-DB read (which goes
                // through mxchat_url_to_post_id_improved) reports it correctly (plan 01010a).
                if (!$post_id) {
                    $post_id = (int) attachment_url_to_postid($source_url);
                }
                if ($post_id) {
                    $created_at = $metadata['created_at'] ?? '';
                    $processed_date = 'Recently';

                    if (!empty($created_at)) {
                        $timestamp = is_numeric($created_at) ? $created_at : strtotime($created_at);
                        if ($timestamp) {
                            $processed_date = human_time_diff($timestamp, current_time('timestamp')) . ' ago';
                        }
                    }

                    $processed_data[$post_id] = array(
                        'db_id' => $vector_id,
                        'processed_date' => $processed_date,
                        'url' => $source_url,
                        'source' => 'pinecone',
                        'timestamp' => $timestamp ?? current_time('timestamp')
                    );
                }
            }
        }

        //error_log('DEBUG: Processed ' . count($processed_data) . ' vectors from fetch');
        return $processed_data;

    } catch (Exception $e) {
        //error_log('DEBUG: Exception in fetch_pinecone_vectors_by_ids: ' . $e->getMessage());
        return array();
    }
}

/**
 * Get embedding dimensions based on the selected model.
 */
private function mxchat_get_embedding_dimensions($bot_id = 'default') {
    // See MxChat_Pinecone_Manager::mxchat_get_embedding_dimensions() — same answer (plan 418afd).
    $bot_options = $this->get_bot_options($bot_id);
    $options = !empty($bot_options) ? $bot_options : get_option('mxchat_options', array());
    $dimension = MxChat_Utils::expected_embedding_dimension($options);
    if (!is_wp_error($dimension) && (int) $dimension > 0) {
        return (int) $dimension;
    }
    return MxChat_Utils::standard_embedding_dimension($options);
}

/**
 * Scan Pinecone for processed content
 *
 * The import list's two status filters use this (plan e869bf); All Content looks posts up by
 * vector id instead. Random queries cannot see past 10,000 records each.
 *
 * @param array       $pinecone_options
 * @param string|null $error  Set to the reason when no query could read Pinecone, '' otherwise.
 * @param string      $bot_id The bot whose embedding model sizes the query vector.
 * @return array Processed data keyed by post ID
 */
public function mxchat_scan_pinecone_for_processed_content($pinecone_options, &$error = null, $bot_id = 'default') {
    $error = '';
    $api_key = $pinecone_options['mxchat_pinecone_api_key'] ?? '';
    $host = $pinecone_options['mxchat_pinecone_host'] ?? '';
    // plan 793b82: this scan was namespace-blind — on a namespaced setup it
    // surveyed the default namespace and reported the wrong content as indexed.
    $namespace = $pinecone_options['mxchat_pinecone_namespace'] ?? '';

    if (empty($api_key) || empty($host)) {
        return array();
    }

    try {
        // Use multiple random vectors to get better coverage
        $all_matches = array();
        $seen_ids = array();

        // Get correct dimensions for the configured embedding model
        $dimensions = $this->mxchat_get_embedding_dimensions($bot_id);
        $answered = 0;
        $last_error = '';

        // Try 3 different random vectors to get better coverage
        for ($i = 0; $i < 3; $i++) {
            $query_url = "https://{$host}/query";

            // Generate a random unit vector instead of zeros
            $random_vector = array();
            for ($j = 0; $j < $dimensions; $j++) {
                $random_vector[] = (rand(-1000, 1000) / 1000.0);
            }

            // Normalize the vector to unit length
            $magnitude = sqrt(array_sum(array_map(function($x) { return $x * $x; }, $random_vector)));
            if ($magnitude > 0) {
                $random_vector = array_map(function($x) use ($magnitude) { return $x / $magnitude; }, $random_vector);
            }

            $query_data = array(
                'includeMetadata' => true,
                'includeValues' => false,
                'topK' => 10000,
                'vector' => $random_vector
            );

            if (!empty($namespace)) {
                $query_data['namespace'] = $namespace;
            }

            // Document index (plan 362c31): same random-vector sweep through documents/search.
            if (class_exists('MxChat_Pinecone_Documents') && MxChat_Pinecone_Documents::is_document_options($pinecone_options)) {
                $doc_hits = MxChat_Pinecone_Documents::search_dense($random_vector, 10000, null, MxChat_Pinecone_Documents::cfg_from_options($pinecone_options), array('source_url', 'created_at'));
                if (is_wp_error($doc_hits)) {
                    $last_error = $doc_hits->get_error_message();
                    continue;
                }
                $answered++;
                foreach ($doc_hits as $match) {
                    $match_id = $match['id'] ?? '';
                    if (!empty($match_id) && !isset($seen_ids[$match_id])) {
                        $all_matches[] = $match;
                        $seen_ids[$match_id] = true;
                    }
                }
                // Fewer than the ceiling means this query already saw every record.
                if (count($doc_hits) < 10000) {
                    break;
                }
                continue;
            }

            // plan 8b8651: a companion plugin may answer from its own vector store.
            $data = MxChat_Utils::pre_vector_query($query_data, array('source' => 'content_scan', 'bot_id' => $bot_id, 'namespace' => $namespace));

            if ($data === null) {
                $response = wp_remote_post($query_url, array(
                    'headers' => array(
                        'Api-Key' => $api_key,
                        'Content-Type' => 'application/json'
                    ),
                    'body' => json_encode($query_data),
                    'timeout' => 30
                ));

                if (is_wp_error($response)) {
                    $last_error = $response->get_error_message();
                    continue;
                }

                $response_code = wp_remote_retrieve_response_code($response);

                if ($response_code !== 200) {
                    $last_error = 'HTTP ' . $response_code;
                    continue;
                }

                $body = wp_remote_retrieve_body($response);
                $data = json_decode($body, true);
                unset($body);
            }

            if (!is_array($data)) {
                $last_error = 'HTTP 200 with an unreadable answer';
                continue;
            }
            $answered++;

            if (isset($data['matches'])) {
                foreach ($data['matches'] as $match) {
                    $match_id = $match['id'] ?? '';
                    if (!empty($match_id) && !isset($seen_ids[$match_id])) {
                        // Keep only what the list reads: each match also carries its chunk text (plan e869bf).
                        $match['metadata'] = array_intersect_key($match['metadata'] ?? array(), array('source_url' => 1, 'created_at' => 1, 'last_updated' => 1));
                        $all_matches[] = $match;
                        $seen_ids[$match_id] = true;
                    }
                }
                // Fewer than the ceiling means this query already saw every record.
                if (count($data['matches']) < 10000) {
                    break;
                }
            }
            unset($data);
        }

        if ($answered === 0) {
            $error = $last_error;
            return array();
        }

        // Convert matches to processed data format, grouping by URL to count chunks
        $processed_data = array();
        $url_chunk_counts = array();

        foreach ($all_matches as $match) {
            $metadata = $match['metadata'] ?? array();
            $source_url = $metadata['source_url'] ?? '';
            $match_id = $match['id'] ?? '';

            if (!empty($source_url) && !empty($match_id)) {
                $post_id = url_to_postid($source_url);
                // A media entry is stored under its FILE url, which url_to_postid() cannot
                // resolve — without this the Pinecone read reports every imported
                // attachment as unprocessed while the WordPress-DB read (which goes
                // through mxchat_url_to_post_id_improved) reports it correctly (plan 01010a).
                if (!$post_id) {
                    $post_id = (int) attachment_url_to_postid($source_url);
                }
                if ($post_id) {
                    // Count chunks per post_id
                    if (!isset($url_chunk_counts[$post_id])) {
                        $url_chunk_counts[$post_id] = 0;
                    }
                    $url_chunk_counts[$post_id]++;

                    $created_at = $metadata['created_at'] ?? '';
                    $processed_date = 'Recently';

                    if (!empty($created_at)) {
                        $timestamp = is_numeric($created_at) ? $created_at : strtotime($created_at);
                        if ($timestamp) {
                            $processed_date = human_time_diff($timestamp, current_time('timestamp')) . ' ago';
                        }
                    }

                    // Only store if not already set, or update with newer timestamp
                    if (!isset($processed_data[$post_id]) ||
                        ($timestamp ?? 0) > ($processed_data[$post_id]['timestamp'] ?? 0)) {
                        $processed_data[$post_id] = array(
                            'db_id' => $match_id,
                            'processed_date' => $processed_date,
                            'url' => $source_url,
                            'source' => 'pinecone',
                            'timestamp' => $timestamp ?? current_time('timestamp')
                        );
                    }
                }
            }
        }

        // Add chunk counts to processed data
        foreach ($url_chunk_counts as $post_id => $chunk_count) {
            if (isset($processed_data[$post_id])) {
                $processed_data[$post_id]['chunk_count'] = $chunk_count;
            }
        }

        return $processed_data;

    } catch (Exception $e) {
        $error = $e->getMessage();
        return array();
    }
}
/**
 *  Generate embeddings from input text for MXChat with bot support
 */
private function mxchat_generate_embedding($text, $bot_id = 'default') {
    // Enable detailed logging for debugging
    //error_log('[MXCHAT-EMBED] Starting embedding generation for bot: ' . $bot_id . '. Text length: ' . strlen($text) . ' bytes');
    //error_log('[MXCHAT-EMBED] Text preview: ' . substr($text, 0, 100) . '...');

    //  Get bot-specific options
    $bot_options = $this->get_bot_options($bot_id);
    $options = !empty($bot_options) ? $bot_options : get_option('mxchat_options');

    // Opt-in: when the custom provider is selected for embeddings, index through
    // the same custom endpoint the query path uses so stored vectors and query
    // vectors share a model. Returns the vector array on success, or an error
    // string on failure (this function's existing failure contract).
    if (isset($options['custom_provider_for_embeddings']) && $options['custom_provider_for_embeddings'] === 'on') {
        if (!class_exists('MxChat_Utils')) {
            require_once dirname(__FILE__) . '/../includes/class-mxchat-utils.php';
        }
        return MxChat_Utils::generate_embedding_custom($text, $options);
    }

    $selected_model = $options['embedding_model'] ?? 'text-embedding-ada-002';
    //error_log('[MXCHAT-EMBED] Selected embedding model for bot ' . $bot_id . ': ' . $selected_model);

    // Determine provider and endpoint
    if (strpos($selected_model, 'voyage') === 0) {
        $api_key = $options['voyage_api_key'] ?? '';
        $endpoint = 'https://api.voyageai.com/v1/embeddings';
        $provider_name = 'Voyage AI';
        //error_log('[MXCHAT-EMBED] Using Voyage AI API for bot ' . $bot_id);
    } elseif (strpos($selected_model, 'gemini-embedding') === 0) {
        $api_key = $options['gemini_api_key'] ?? '';
        $endpoint = 'https://generativelanguage.googleapis.com/v1beta/models/' . $selected_model . ':embedContent';
        $provider_name = 'Google Gemini';
        //error_log('[MXCHAT-EMBED] Using Google Gemini API for bot ' . $bot_id);
    } else {
        $api_key = $options['api_key'] ?? '';
        $endpoint = 'https://api.openai.com/v1/embeddings';
        $provider_name = 'OpenAI';
        //error_log('[MXCHAT-EMBED] Using OpenAI API for bot ' . $bot_id);
    }

    //error_log('[MXCHAT-EMBED] Using endpoint: ' . $endpoint);

    if (empty($api_key)) {
        $error_message = sprintf('Missing %s API key for bot %s. Please configure your API key in the bot settings.', $provider_name, $bot_id);
        //error_log('[MXCHAT-EMBED] Error: ' . $error_message);
        return $error_message;
    }

    // Check if text is too long (for OpenAI, roughly estimate tokens as words/0.75)
    $estimated_tokens = ceil(str_word_count($text) / 0.75);
    //error_log('[MXCHAT-EMBED] Estimated token count: ~' . $estimated_tokens);

    if ($estimated_tokens > 8000 && strpos($selected_model, 'voyage') === false && strpos($selected_model, 'gemini-embedding') === false) {
        //error_log('[MXCHAT-EMBED] Warning: Text may exceed OpenAI token limits (8K for most models)');
        // Consider truncating text here
    }

    // Prepare request body based on provider
    if (strpos($selected_model, 'gemini-embedding') === 0) {
        // Gemini API format
        $request_body = array(
            'model' => 'models/' . $selected_model,
            'content' => array(
                'parts' => array(
                    array('text' => $text)
                )
            )
        );

        // Set output dimensionality to 1536 for consistency with other models
        $request_body['outputDimensionality'] = 1536;
    } else {
        // OpenAI/Voyage API format
        $request_body = array(
            'model' => $selected_model,
            'input' => $text
        );

        // Add output_dimension for voyage-3-large model
        if ($selected_model === 'voyage-3-large') {
            $request_body['output_dimension'] = 2048;
        }
    }

    //error_log('[MXCHAT-EMBED] Request prepared with model: ' . $selected_model);

    // Prepare headers based on provider
    if (strpos($selected_model, 'gemini-embedding') === 0) {
        // Gemini takes the key in the x-goog-api-key header (plan f4c0bf), never the URL
        $headers = array(
            'Content-Type'   => 'application/json',
            'x-goog-api-key' => $api_key,
        );
    } else {
        // OpenAI/Voyage use Bearer token
        $headers = array(
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type' => 'application/json'
        );
    }

    // Make API request
    //error_log('[MXCHAT-EMBED] Sending API request to: ' . $endpoint);
    $response = wp_remote_post($endpoint, array(
        'body' => wp_json_encode($request_body),
        'headers' => $headers,
        'timeout' => 60 // Increased timeout for large inputs
    ));

    // Handle wp_remote_post errors
    if (is_wp_error($response)) {
        $error_message = $response->get_error_message();
        //error_log('[MXCHAT-EMBED] WP Remote Post Error: ' . $error_message);
        return 'Connection error: ' . $error_message;
    }

    // Get and check HTTP response code
    $http_code = wp_remote_retrieve_response_code($response);
    //error_log('[MXCHAT-EMBED] API Response Code: ' . $http_code);

    if ($http_code !== 200) {
        $error_body = wp_remote_retrieve_body($response);
        //error_log('[MXCHAT-EMBED] API Error Response Body: ' . $error_body);

        // Try to parse error for more details
        $error_json = json_decode($error_body, true);
        if (json_last_error() === JSON_ERROR_NONE && isset($error_json['error'])) {
            $error_type = $error_json['error']['type'] ?? 'unknown';
            $error_message = $error_json['error']['message'] ?? 'No message';
            //error_log('[MXCHAT-EMBED] API Error Type: ' . $error_type);
            //error_log('[MXCHAT-EMBED] API Error Message: ' . $error_message);

            // Keep the provider's own diagnostic — a restricted-key 401 names the
            // exact missing scope, and replacing it with "check your API key" sent
            // a customer to regenerate two keys (plan 46b596). Same shape as
            // MxChat_Utils::embedding_failure_error() so both ingestion paths read
            // identically. Key never appears in provider messages, but scrub anyway.
            if ($error_type === 'invalid_request_error' || $error_type === 'authentication_error') {
                if (is_string($api_key) && $api_key !== '') {
                    $error_message = str_replace($api_key, '[redacted]', $error_message);
                }
                $error_message = sprintf(
                    'Embedding failed (%s, HTTP %d): %s',
                    $selected_model,
                    $http_code,
                    substr($error_message, 0, 300)
                );
            }

            //error_log('[MXCHAT-EMBED] Returning error: ' . $error_message);
            return $error_message;
        }

        $error_message = sprintf("API Error (HTTP %d): Unable to generate embedding for bot %s", $http_code, $bot_id);
        //error_log('[MXCHAT-EMBED] Returning error: ' . $error_message);
        return $error_message;
    }

    // Parse response body
    $response_body = wp_remote_retrieve_body($response);
    //error_log('[MXCHAT-EMBED] Received response length: ' . strlen($response_body) . ' bytes');

    $response_data = json_decode($response_body, true);

    if (json_last_error() !== JSON_ERROR_NONE) {
        $error = json_last_error_msg();
        //error_log('[MXCHAT-EMBED] JSON Parse Error: ' . $error);
        //error_log('[MXCHAT-EMBED] Response preview: ' . substr($response_body, 0, 200));
        return "Failed to parse API response: $error";
    }

    // Handle different response formats based on provider
    if (strpos($selected_model, 'gemini-embedding') === 0) {
        // Gemini API response format
        if (isset($response_data['embedding']['values'])) {
            $embedding_dimensions = count($response_data['embedding']['values']);
            //error_log('[MXCHAT-EMBED] Successfully extracted Gemini embedding with ' . $embedding_dimensions . ' dimensions');

            // Check if embedding dimensions are as expected (should be 1536)
            if ($embedding_dimensions !== 1536) {
                //error_log('[MXCHAT-EMBED] Warning: Unexpected Gemini embedding dimensions: ' . $embedding_dimensions);
            }

            return $response_data['embedding']['values'];
        } else {
            //error_log('[MXCHAT-EMBED] Error: No embedding found in Gemini response');
            //error_log('[MXCHAT-EMBED] Response structure: ' . wp_json_encode(array_keys($response_data)));

            if (isset($response_data['error'])) {
                $error_message = "Gemini API Error in response: " . wp_json_encode($response_data['error']);
                //error_log('[MXCHAT-EMBED] ' . $error_message);
                return $error_message;
            }

            $error_message = "Invalid Gemini API response format: No embedding found";
            //error_log('[MXCHAT-EMBED] ' . $error_message);
            return $error_message;
        }
    } else {
        // OpenAI/Voyage API response format
        if (isset($response_data['data'][0]['embedding'])) {
            $embedding_dimensions = count($response_data['data'][0]['embedding']);
            //error_log('[MXCHAT-EMBED] Successfully extracted embedding with ' . $embedding_dimensions . ' dimensions');

            // Check if embedding dimensions are as expected
            if (($selected_model === 'text-embedding-ada-002' && $embedding_dimensions !== 1536) ||
                ($selected_model === 'voyage-3-large' && $embedding_dimensions !== 2048)) {
                //error_log('[MXCHAT-EMBED] Warning: Unexpected embedding dimensions');
            }

            return $response_data['data'][0]['embedding'];
        } else {
            //error_log('[MXCHAT-EMBED] Error: No embedding found in response');
            //error_log('[MXCHAT-EMBED] Response structure: ' . wp_json_encode(array_keys($response_data)));

            if (isset($response_data['error'])) {
                $error_message = "API Error in response: " . wp_json_encode($response_data['error']);
                //error_log('[MXCHAT-EMBED] ' . $error_message);
                return $error_message;
            }

            $error_message = "Invalid API response format: No embedding found";
            //error_log('[MXCHAT-EMBED] ' . $error_message);
            return $error_message;
        }
    }
}

/**
 * Get bot-specific options for multi-bot functionality
 * Falls back to default options if bot_id is 'default' or multi-bot add-on is not active
 */
private function get_bot_options($bot_id = 'default') {
    //error_log("MXCHAT DEBUG: get_bot_options called for bot: " . $bot_id);
    
    if ($bot_id === 'default' || !class_exists('MxChat_Multi_Bot_Manager')) {
        //error_log("MXCHAT DEBUG: Using default options (no multi-bot or bot is 'default')");
        return array();
    }
    
    $bot_options = apply_filters('mxchat_get_bot_options', array(), $bot_id);
    
    if (!empty($bot_options)) {
        //error_log("MXCHAT DEBUG: Got bot-specific options from filter");
        if (isset($bot_options['similarity_threshold'])) {
            //error_log("  - similarity_threshold: " . $bot_options['similarity_threshold']);
        }
    }
    
    return is_array($bot_options) ? $bot_options : array();
}

/**
 * Get bot-specific Pinecone configuration
 * Used in the knowledge retrieval functions
 */
// Also add debugging to your get_bot_pinecone_config function
private function get_bot_pinecone_config($bot_id = 'default') {
    //error_log("MXCHAT DEBUG: get_bot_pinecone_config called for bot: " . $bot_id);
    
    // If default bot or multi-bot add-on not active, use default Pinecone config
    if ($bot_id === 'default' || !class_exists('MxChat_Multi_Bot_Manager')) {
        //error_log("MXCHAT DEBUG: Using default Pinecone config (no multi-bot or bot is 'default')");
        $addon_options = get_option('mxchat_pinecone_addon_options', array());
        $config = array(
            'use_pinecone' => (isset($addon_options['mxchat_use_pinecone']) && $addon_options['mxchat_use_pinecone'] === '1'),
            'api_key' => $addon_options['mxchat_pinecone_api_key'] ?? '',
            'host' => $addon_options['mxchat_pinecone_host'] ?? '',
            'namespace' => $addon_options['mxchat_pinecone_namespace'] ?? ''
        );
        //error_log("MXCHAT DEBUG: Default config - use_pinecone: " . ($config['use_pinecone'] ? 'true' : 'false'));
        return $config;
    }
    
    //error_log("MXCHAT DEBUG: Calling filter 'mxchat_get_bot_pinecone_config' for bot: " . $bot_id);
    
    // Hook for multi-bot add-on to provide bot-specific Pinecone config
    $bot_pinecone_config = apply_filters('mxchat_get_bot_pinecone_config', array(), $bot_id);
    
    if (!empty($bot_pinecone_config)) {
        //error_log("MXCHAT DEBUG: Got bot-specific config from filter");
        //error_log("  - use_pinecone: " . (isset($bot_pinecone_config['use_pinecone']) ? ($bot_pinecone_config['use_pinecone'] ? 'true' : 'false') : 'not set'));
        //error_log("  - host: " . ($bot_pinecone_config['host'] ?? 'not set'));
        //error_log("  - namespace: " . ($bot_pinecone_config['namespace'] ?? 'not set'));
    } else {
        //error_log("MXCHAT DEBUG: Filter returned empty config!");
    }
    
    return is_array($bot_pinecone_config) ? $bot_pinecone_config : array();
}


public function mxchat_ajax_dismiss_completed_status() {
    try {
        // Verify the request
        check_ajax_referer('mxchat_status_nonce', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized access');
            exit;
        }
        
        $card_type = isset($_POST['card_type']) ? sanitize_text_field($_POST['card_type']) : '';
        
        if ($card_type === 'pdf') {
            // Clear PDF status
            $pdf_url = get_transient('mxchat_last_pdf_url');
            if ($pdf_url) {
                delete_transient('mxchat_pdf_status_' . md5($pdf_url));
                delete_transient('mxchat_last_pdf_url');
            }
        } elseif ($card_type === 'sitemap') {
            // Clear sitemap status
            $sitemap_url = get_transient('mxchat_last_sitemap_url');
            if ($sitemap_url) {
                delete_transient('mxchat_sitemap_status_' . md5($sitemap_url));
                delete_transient('mxchat_last_sitemap_url');
            }
        }
        
        wp_send_json_success(array('message' => 'Status dismissed successfully'));
        
    } catch (Exception $e) {
        wp_send_json_error(array('message' => 'Error dismissing status: ' . $e->getMessage()));
    }
}

/**
 * Render completed status cards on page load
 * This ensures completed processing status persists through page refreshes
 */
public function mxchat_render_completed_status_cards() {
    $output = '';
    
    // Check for completed PDF status
    $pdf_url = get_transient('mxchat_last_pdf_url');
    if ($pdf_url) {
        $pdf_status = $this->mxchat_get_pdf_processing_status($pdf_url);
        if ($pdf_status && ($pdf_status['status'] === 'complete' || $pdf_status['status'] === 'error')) {
            $output .= $this->mxchat_render_pdf_status_card($pdf_status, $pdf_url);
        }
    }
    
    // Check for completed sitemap status
    $sitemap_url = get_transient('mxchat_last_sitemap_url');
    if ($sitemap_url) {
        $sitemap_status = $this->mxchat_get_sitemap_processing_status($sitemap_url);
        if ($sitemap_status && ($sitemap_status['status'] === 'complete' || $sitemap_status['status'] === 'error')) {
            $output .= $this->mxchat_render_sitemap_status_card($sitemap_status, $sitemap_url);
        }
    }
    
    return $output;
}

/**
 * Render PDF status card HTML
 */
private function mxchat_render_pdf_status_card($status, $pdf_url) {
    $html = '<div class="mxchat-status-card" data-card-type="pdf">';
    $html .= '<div class="mxchat-status-header">';
    $html .= '<h4>' . esc_html__('PDF Processing Status', 'mxchat') . '</h4>';
    
    // Add dismiss button for completed status
    if ($status['status'] === 'complete' || $status['status'] === 'error') {
        $html .= '<button type="button" class="mxchat-dismiss-button">' . esc_html__('Dismiss', 'mxchat') . '</button>';
    }
    
    // Process Batch button for processing status
    if ($status['status'] === 'processing') {
        $html .= '<button type="button" class="mxchat-manual-batch-btn" 
                  data-process-type="pdf"
                  data-url="' . esc_attr($pdf_url) . '">
                  ' . esc_html__('Process Batch', 'mxchat') . '</button>';
    }
    
    // Add status badges
    if ($status['status'] === 'error') {
        $html .= '<span class="mxchat-status-badge mxchat-status-failed">' . esc_html__('Error', 'mxchat') . '</span>';
    } elseif ($status['status'] === 'complete') {
        if ($status['failed_pages'] > 0) {
            $html .= '<span class="mxchat-status-badge mxchat-status-warning">' . 
                     sprintf(esc_html__('Completed with %d failures', 'mxchat'), $status['failed_pages']) . '</span>';
        } else {
            $html .= '<span class="mxchat-status-badge mxchat-status-success">' . esc_html__('Complete', 'mxchat') . '</span>';
        }
    }
    
    $html .= '</div>'; // End header
    
    // Progress bar
    $html .= '<div class="mxchat-progress-bar">';
    $html .= '<div class="mxchat-progress-fill" style="width: ' . esc_attr($status['percentage']) . '%"></div>';
    $html .= '</div>';
    
    // Status details
    $html .= '<div class="mxchat-status-details">';
    $html .= '<p>' . sprintf(
        esc_html__('Progress: %d of %d pages (%d%%)', 'mxchat'),
        $status['processed_pages'],
        $status['total_pages'],
        $status['percentage']
    ) . '</p>';
    
    // Show failed pages count if any
    if ($status['failed_pages'] > 0) {
        $html .= '<p><strong>' . esc_html__('Failed pages:', 'mxchat') . '</strong> ' . esc_html($status['failed_pages']) . '</p>';
    }
    
    $html .= '<p><strong>' . esc_html__('Status:', 'mxchat') . '</strong> ' . esc_html(ucfirst($status['status'])) . '</p>';
    $html .= '<p><strong>' . esc_html__('Last update:', 'mxchat') . '</strong> ' . esc_html($status['last_update']) . '</p>';
    
    // Add completion summary if available AND it's an array
    if (isset($status['completion_summary']) && is_array($status['completion_summary']) && !empty($status['completion_summary'])) {
        $summary = $status['completion_summary'];
        $html .= '<div class="mxchat-completion-summary">';
        $html .= '<h5>' . esc_html__('Processing Summary', 'mxchat') . '</h5>';
        $html .= '<p><strong>' . esc_html__('Total Pages:', 'mxchat') . '</strong> ' . esc_html($summary['total_pages']) . '</p>';
        $html .= '<p><strong>' . esc_html__('Successful:', 'mxchat') . '</strong> ' . esc_html($summary['successful_pages']) . '</p>';
        $html .= '<p><strong>' . esc_html__('Failed:', 'mxchat') . '</strong> ' . esc_html($summary['failed_pages']) . '</p>';
        $html .= '<p><strong>' . esc_html__('Completed:', 'mxchat') . '</strong> ' . esc_html($summary['completion_time']) . '</p>';
        $html .= '</div>';
    }
    
    // Add failed pages list if any AND it's an array
    if (isset($status['failed_pages_list']) && is_array($status['failed_pages_list']) && !empty($status['failed_pages_list'])) {
        $html .= $this->mxchat_render_failed_pages_list($status['failed_pages_list']);
    }
    
    // Add error message if any
    if (isset($status['error']) && !empty($status['error'])) {
        $html .= '<div class="mxchat-error-notice">';
        $html .= '<p class="error">' . esc_html($status['error']) . '</p>';
        $html .= '</div>';
    }
    
    $html .= '</div>'; // End details
    $html .= '</div>'; // End card
    
    return $html;
}
/**
 * Render sitemap status card HTML
 */
private function mxchat_render_sitemap_status_card($status, $sitemap_url) {
    $html = '<div class="mxchat-status-card" data-card-type="sitemap">';
    $html .= '<div class="mxchat-status-header">';
    $html .= '<h4>' . esc_html__('Sitemap Processing Status', 'mxchat') . '</h4>';
    
    // Add dismiss button for completed status  
    if ($status['status'] === 'complete' || $status['status'] === 'error') {
        $html .= '<button type="button" class="mxchat-dismiss-button">' . esc_html__('Dismiss', 'mxchat') . '</button>';
    }
    
    // Process Batch button for processing status
    if ($status['status'] === 'processing') {
        $html .= '<button type="button" class="mxchat-manual-batch-btn" 
                  data-process-type="sitemap"
                  data-url="' . esc_attr($sitemap_url) . '">
                  ' . esc_html__('Process Batch', 'mxchat') . '</button>';
    }

    // Add status badges
    if ($status['status'] === 'error') {
        $html .= '<span class="mxchat-status-badge mxchat-status-failed">' . esc_html__('Error', 'mxchat') . '</span>';
    } elseif ($status['status'] === 'complete') {
        if ($status['failed_urls'] > 0) {
            $html .= '<span class="mxchat-status-badge mxchat-status-warning">' . 
                     sprintf(esc_html__('Completed with %d failures', 'mxchat'), $status['failed_urls']) . '</span>';
        } else {
            $html .= '<span class="mxchat-status-badge mxchat-status-success">' . esc_html__('Complete', 'mxchat') . '</span>';
        }
    }
    
    $html .= '</div>'; // End header
    
    // Progress bar
    $html .= '<div class="mxchat-progress-bar">';
    $html .= '<div class="mxchat-progress-fill" style="width: ' . esc_attr($status['percentage']) . '%"></div>';
    $html .= '</div>';
    
    // Status details
    $html .= '<div class="mxchat-status-details">';
    $html .= '<p>' . sprintf(
        esc_html__('Progress: %d of %d URLs (%d%%)', 'mxchat'),
        $status['processed_urls'],
        $status['total_urls'],
        $status['percentage']
    ) . '</p>';
    
    // Show failed URLs count if any
    if ($status['failed_urls'] > 0) {
        $html .= '<p><strong>' . esc_html__('Failed URLs:', 'mxchat') . '</strong> ' . esc_html($status['failed_urls']) . '</p>';
    }
    
    $html .= '<p><strong>' . esc_html__('Status:', 'mxchat') . '</strong> ' . esc_html(ucfirst($status['status'])) . '</p>';
    $html .= '<p><strong>' . esc_html__('Last update:', 'mxchat') . '</strong> ' . esc_html($status['last_update']) . '</p>';
    
    // Add completion summary if available AND it's an array
    if (isset($status['completion_summary']) && is_array($status['completion_summary']) && !empty($status['completion_summary'])) {
        $summary = $status['completion_summary'];
        $html .= '<div class="mxchat-completion-summary">';
        $html .= '<h5>' . esc_html__('Processing Summary', 'mxchat') . '</h5>';
        $html .= '<p><strong>' . esc_html__('Total URLs:', 'mxchat') . '</strong> ' . esc_html($summary['total_urls']) . '</p>';
        $html .= '<p><strong>' . esc_html__('Successful:', 'mxchat') . '</strong> ' . esc_html($summary['successful_urls']) . '</p>';
        $html .= '<p><strong>' . esc_html__('Failed:', 'mxchat') . '</strong> ' . esc_html($summary['failed_urls']) . '</p>';
        $html .= '<p><strong>' . esc_html__('Completed:', 'mxchat') . '</strong> ' . esc_html($summary['completion_time']) . '</p>';
        $html .= '</div>';
    }
    
    // Add error messages if any (but not the failed URLs list)
    if (!empty($status['error']) || !empty($status['last_error'])) {
        $html .= '<div class="mxchat-error-notice">';
        
        if (!empty($status['error'])) {
            $html .= '<p class="error">' . esc_html($status['error']) . '</p>';
        }
        
        if (!empty($status['last_error'])) {
            $html .= '<p class="last-error">' . esc_html__('Last error:', 'mxchat') . ' ' . esc_html($status['last_error']) . '</p>';
        }
        
        $html .= '</div>';
    }
    
    $html .= '</div>'; // End details
    $html .= '</div>'; // End card
    
    return $html;
}


/**
 * Render failed pages list
 */
private function mxchat_render_failed_pages_list($failed_pages_list) {
    // Validate that $failed_pages_list is an array and not empty
    if (!is_array($failed_pages_list) || empty($failed_pages_list)) {
        return '';
    }
    
    $html = '<div class="mxchat-error-notice">';
    $html .= '<div class="mxchat-failed-pages-container">';
    $html .= '<h5>' . sprintf(esc_html__('Failed Pages (%d)', 'mxchat'), count($failed_pages_list)) . '</h5>';
    $html .= '<details>';
    $html .= '<summary>' . esc_html__('Show Failed Pages', 'mxchat') . '</summary>';
    $html .= '<div class="mxchat-failed-pages-list">';
    
    // Create table for failed pages
    $html .= '<table class="widefat striped">';
    $html .= '<thead><tr>';
    $html .= '<th>' . esc_html__('Page', 'mxchat') . '</th>';
    $html .= '<th>' . esc_html__('Error', 'mxchat') . '</th>';
    $html .= '<th>' . esc_html__('Retries', 'mxchat') . '</th>';
    $html .= '<th>' . esc_html__('Time', 'mxchat') . '</th>';
    $html .= '</tr></thead><tbody>';
    
    // Sort failed pages by most recent
    $sorted_failed_pages = $failed_pages_list;
    usort($sorted_failed_pages, function($a, $b) {
        return ($b['time'] ?? 0) - ($a['time'] ?? 0);
    });
    
    foreach ($sorted_failed_pages as $item) {
        // Ensure $item is an array before accessing its elements
        if (!is_array($item)) {
            continue;
        }
        
        $time_ago = isset($item['time']) ? human_time_diff($item['time'], current_time('timestamp')) . ' ' . esc_html__('ago', 'mxchat') : 'Unknown';
        $html .= '<tr>';
        $html .= '<td>' . esc_html__('Page', 'mxchat') . ' ' . esc_html($item['page'] ?? 'Unknown') . '</td>';
        $html .= '<td style="word-break: break-word;">' . esc_html($item['error'] ?? 'Unknown error') . '</td>';
        $html .= '<td>' . esc_html($item['retries'] ?? 'N/A') . '</td>';
        $html .= '<td>' . esc_html($time_ago) . '</td>';
        $html .= '</tr>';
    }
    
    $html .= '</tbody></table>';
    $html .= '</div></details></div></div>';
    
    return $html;
}

/**
 * Render failed URLs list
 */
private function mxchat_render_failed_urls_list($failed_urls_list) {
    // Validate that $failed_urls_list is an array and not empty
    if (!is_array($failed_urls_list) || empty($failed_urls_list)) {
        return '';
    }
    
    $html = '<div class="mxchat-failed-urls-container">';
    $html .= '<h5>' . sprintf(esc_html__('Failed URLs (%d)', 'mxchat'), count($failed_urls_list)) . '</h5>';
    $html .= '<details>';
    $html .= '<summary>' . esc_html__('Show Failed URLs', 'mxchat') . '</summary>';
    $html .= '<div class="mxchat-failed-urls-list">';
    
    // Create table for failed URLs
    $html .= '<table class="widefat striped">';
    $html .= '<thead><tr>';
    $html .= '<th>' . esc_html__('URL', 'mxchat') . '</th>';
    $html .= '<th>' . esc_html__('Error', 'mxchat') . '</th>';
    $html .= '<th>' . esc_html__('Retries', 'mxchat') . '</th>';
    $html .= '<th>' . esc_html__('Time', 'mxchat') . '</th>';
    $html .= '</tr></thead><tbody>';
    
    // Sort failed URLs by most recent
    $sorted_failed_urls = $failed_urls_list;
    usort($sorted_failed_urls, function($a, $b) {
        return ($b['time'] ?? 0) - ($a['time'] ?? 0);
    });
    
    // Show up to 50 failed URLs
    $display_urls = array_slice($sorted_failed_urls, 0, 50);
    
    foreach ($display_urls as $item) {
        // Ensure $item is an array before accessing its elements
        if (!is_array($item)) {
            continue;
        }
        
        $url = $item['url'] ?? '';
        $time_ago = isset($item['time']) ? human_time_diff($item['time'], current_time('timestamp')) . ' ' . esc_html__('ago', 'mxchat') : 'Unknown';
        
        // Truncate URL for display
        $display_url = strlen($url) > 50 ? substr($url, 0, 47) . '...' : $url;
        
        $html .= '<tr>';
        $html .= '<td style="word-break: break-all;">';
        if (!empty($url)) {
            $html .= '<a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">' . esc_html($display_url) . '</a>';
        } else {
            $html .= esc_html__('Unknown URL', 'mxchat');
        }
        $html .= '</td>';
        $html .= '<td style="word-break: break-word;">' . esc_html($item['error'] ?? 'Unknown error') . '</td>';
        $html .= '<td>' . esc_html($item['retries'] ?? 'N/A') . '</td>';
        $html .= '<td>' . esc_html($time_ago) . '</td>';
        $html .= '</tr>';
    }
    
    $html .= '</tbody></table>';
    
    if (count($failed_urls_list) > 50) {
        $html .= '<div class="mxchat-failed-urls-more">+ ' . 
                 (count($failed_urls_list) - 50) . 
                 ' ' . esc_html__('more failed URLs not shown', 'mxchat') . '</div>';
    }
    
    $html .= '</div></details></div>';
    
    return $html;
}

/**
 * Get all ACF fields for a specific post, excluding any fields the user has disabled
 */
public function mxchat_get_acf_fields_for_post($post_id) {
    if (!function_exists('get_field_objects')) {
        return array();
    }

    // Field OBJECTS, not get_fields(): exclusion matches on the field KEY
    // (unique per field) rather than the name (shared across groups — plan
    // 30e81f). ACF's own get_fields() is implemented as get_field_objects()
    // reduced to name => value, so the un-excluded reduction below is the
    // identical shape and order the previous get_fields() call produced.
    $field_objects = get_field_objects($post_id);
    if (!$field_objects || !is_array($field_objects)) {
        return array();
    }

    $excluded_fields = get_option('mxchat_acf_excluded_fields', array());
    if (!is_array($excluded_fields)) {
        $excluded_fields = array();
    }

    $fields = array();
    foreach ($field_objects as $field_name => $field_object) {
        if (!empty($excluded_fields)) {
            $field_key = isset($field_object['key']) ? $field_object['key'] : '';
            // Legacy name entries stay honored: a stored name whose group was
            // inactive at migration time still excludes every field wearing it.
            if (in_array($field_key, $excluded_fields, true) || in_array($field_name, $excluded_fields, true)) {
                continue;
            }
        }
        $fields[$field_name] = isset($field_object['value']) ? $field_object['value'] : null;
    }

    return $fields;
}

/**
 * Text held by the ACF Blocks in a post's content (plan d99057).
 *
 * An ACF Block keeps its field values as JSON in its block comment inside post_content
 * (<!-- wp:acf/name {"name":"acf/name","data":{...}} /-->), not in post meta, so
 * mxchat_get_acf_fields_for_post() never sees them and the tag strip drops the comment.
 * Each acf/* block found by parse_blocks(), walked through innerBlocks at any depth, is
 * loaded with ACF's own block-data API (acf_setup_meta, as ACF does when it renders the
 * block), so both stored shapes work: values under field names with "_name" field-key
 * references, and values under field keys. Labels are the ACF field labels; a value whose
 * field no longer exists falls back to the humanised key. The ACF Fields exclusion list
 * applies (field key, or a legacy name entry), and values go through
 * mxchat_format_acf_field_value() like post-meta fields. Read from the stored content, so
 * drafts and private pages work and no page is fetched. Without ACF this returns nothing.
 *
 * @param string $content Raw post_content (synced patterns already inlined by the caller).
 * @return array 'text' (one "Label: value" line per field, a blank line between blocks),
 *               'count' (fields emitted) and 'pdf_ids' (Media Library PDFs chosen in the
 *               blocks' fields, for the ACF to PDF extraction opt-in; plan fe91ec).
 */
private function mxchat_acf_block_fields_text($content) {
    $result = array('text' => '', 'count' => 0, 'pdf_ids' => array());
    if (!is_string($content) || strpos($content, 'wp:acf/') === false
        || !function_exists('parse_blocks') || !function_exists('acf_setup_meta')
        || !function_exists('acf_reset_meta') || !function_exists('get_field_objects')) {
        return $result;
    }

    $excluded = get_option('mxchat_acf_excluded_fields', array());
    if (!is_array($excluded)) {
        $excluded = array();
    }

    $sections = array();
    $pdf_ids  = array();
    $this->mxchat_collect_acf_block_sections(parse_blocks($content), $excluded, $sections, 0, $pdf_ids);
    $result['pdf_ids'] = array_values(array_unique(array_map('intval', $pdf_ids)));

    foreach ($sections as $lines) {
        $result['count'] += count($lines);
    }
    $result['text'] = implode("\n\n", array_map(function ($lines) {
        return implode("\n", $lines);
    }, $sections));

    return $result;
}

/**
 * Walk parsed blocks (and their innerBlocks) in document order, collecting the
 * "Label: value" lines of every acf/* block that carries data (plan d99057).
 */
private function mxchat_collect_acf_block_sections($blocks, $excluded, &$sections, $depth, &$pdf_ids = null) {
    if (!is_array($blocks) || $depth > 20) {
        return;
    }
    foreach ($blocks as $block) {
        if (!is_array($block)) {
            continue;
        }
        $name = isset($block['blockName']) ? (string) $block['blockName'] : '';
        if (strpos($name, 'acf/') === 0 && !empty($block['attrs']['data']) && is_array($block['attrs']['data'])) {
            $lines = $this->mxchat_acf_block_lines($block['attrs']['data'], $excluded, $pdf_ids);
            if (!empty($lines)) {
                $sections[] = $lines;
            }
        }
        if (!empty($block['innerBlocks'])) {
            $this->mxchat_collect_acf_block_sections($block['innerBlocks'], $excluded, $sections, $depth + 1, $pdf_ids);
        }
    }
}

/**
 * The "Label: value" lines of one ACF Block's data (plan d99057). $pdf_ids, when given,
 * collects the Media Library PDFs held by the block's fields that are not excluded
 * (plan fe91ec), read with the same walker the post-meta fields use.
 */
private function mxchat_acf_block_lines($data, $excluded, &$pdf_ids = null) {
    // Content-addressed id in ACF's own "block_" form: ACF caches loaded values per id,
    // so a block can never be answered with another block's values.
    $block_id = 'block_' . md5(wp_json_encode($data));
    $objects  = false;
    try {
        acf_setup_meta($data, $block_id);
        $objects = get_field_objects($block_id);
    } catch (\Throwable $e) {
        $objects = false; // a failing field-type filter costs this block, never the import
    } finally {
        acf_reset_meta($block_id);
    }

    $lines   = array();
    $covered = array();
    foreach ((array) $objects as $field_name => $field) {
        if (!is_array($field)) {
            continue;
        }
        $covered[$field_name] = true;
        $field_key = isset($field['key']) ? $field['key'] : '';
        if (in_array($field_key, $excluded, true) || in_array($field_name, $excluded, true)) {
            continue;
        }
        if (is_array($pdf_ids) && isset($field['value'])) {
            $this->mxchat_collect_pdf_attachment_ids_from_acf_value($field['value'], $pdf_ids);
        }
        $value = $this->mxchat_acf_block_plain_text($this->mxchat_format_acf_field_value(isset($field['value']) ? $field['value'] : null, $field_name));
        if ($value === '') {
            continue;
        }
        $label   = isset($field['label']) ? trim(wp_strip_all_tags((string) $field['label'])) : '';
        $lines[] = ($label !== '' ? $this->mxchat_decode_entities_for_indexing($label) : ucwords(str_replace(['_', '-'], ' ', $field_name))) . ': ' . $value;
    }

    // Values ACF could not resolve to a field (the field was deleted, or the data has no
    // reference): text values keep their humanised key. Hidden "_name" references, values
    // stored under field keys, and keys whose reference ACF does know (sub fields of a
    // group or repeater, already rendered with their parent) are skipped.
    foreach ($data as $key => $value) {
        if (!is_string($key) || $key === '' || $key[0] === '_' || isset($covered[$key]) || strpos($key, 'field_') === 0) {
            continue;
        }
        $ref = (isset($data['_' . $key]) && is_string($data['_' . $key])) ? $data['_' . $key] : '';
        if (($ref !== '' && function_exists('acf_get_field') && acf_get_field($ref))
            || in_array($ref, $excluded, true) || in_array($key, $excluded, true) || !is_string($value)) {
            continue;
        }
        $text = $this->mxchat_acf_block_plain_text($value);
        if ($text !== '' && !is_numeric($text)) {
            $lines[] = ucwords(str_replace(['_', '-'], ' ', $key)) . ': ' . $text;
        }
    }

    return $lines;
}

/**
 * One block field value as plain indexable text: shortcode tags and HTML tags removed
 * (a line break kept where a paragraph, list item or break ended, so words never run
 * together), entities decoded once, blank lines collapsed (plan d99057).
 */
private function mxchat_acf_block_plain_text($value) {
    $value = (string) $value;
    if ($value === '') {
        return '';
    }
    $value = preg_replace('#<br\s*/?>|</(?:p|div|li|h[1-6]|tr|blockquote|pre)>#i', '$0' . "\n", $value);
    $value = $this->mxchat_decode_entities_for_indexing(wp_strip_all_tags($this->strip_shortcode_tags_preserve_content($value)));
    $value = preg_replace('/[ \t]*\n\s*/', "\n", $value);
    return trim((string) $value);
}

/**
 * Get all registered ACF field groups and their fields for the settings UI
 */
public function mxchat_get_all_acf_fields() {
    if (!function_exists('acf_get_field_groups') || !function_exists('acf_get_fields')) {
        return array();
    }

    // Keyed by GROUP KEY, not title (titles are not unique), and each field
    // entry carries its ACF field key — the unique identifier every toggle,
    // save, and index-time exclusion now runs on (plans 30e81f / bf57e0).
    $all_fields = array();
    $field_groups = acf_get_field_groups();

    if (!empty($field_groups)) {
        foreach ($field_groups as $group) {
            $group_fields = acf_get_fields($group['key']);
            if (!empty($group_fields)) {
                $entry = array(
                    'title'  => $group['title'],
                    'fields' => array(),
                );
                foreach ($group_fields as $field) {
                    $entry['fields'][] = array(
                        'key'   => $field['key'],
                        'name'  => $field['name'],
                        'label' => $field['label'],
                        'type'  => $field['type']
                    );
                }
                $all_fields[$group['key']] = $entry;
            }
        }
    }

    return $all_fields;
}

/**
 * Get whitelisted custom post meta for a given post
 * This allows non-ACF meta fields (like OptionTree, theme meta boxes) to be included in embeddings
 */
public function mxchat_get_whitelisted_post_meta($post_id) {
    $whitelist = get_option('mxchat_custom_meta_whitelist', '');

    if (empty($whitelist)) {
        return array();
    }

    // Parse the whitelist - one meta key per line
    $meta_keys = array_filter(array_map('trim', explode("\n", $whitelist)));

    if (empty($meta_keys)) {
        return array();
    }

    $result = array();

    foreach ($meta_keys as $key) {
        // Skip empty keys
        if (empty($key)) {
            continue;
        }

        $value = get_post_meta($post_id, $key, true);

        // Only include non-empty string values
        if (!empty($value) && is_string($value)) {
            $result[$key] = $value;
        } elseif (!empty($value) && is_array($value)) {
            // Handle array values by joining them
            $flat_value = $this->mxchat_flatten_meta_array($value);
            if (!empty($flat_value)) {
                $result[$key] = $flat_value;
            }
        }
    }

    return $result;
}

/**
 * Flatten array meta values into a readable string
 */
private function mxchat_flatten_meta_array($array, $depth = 0) {
    if ($depth > 3) {
        return ''; // Prevent infinite recursion
    }

    $parts = array();

    foreach ($array as $key => $value) {
        if (is_string($value) && !empty($value)) {
            $parts[] = $value;
        } elseif (is_array($value)) {
            $nested = $this->mxchat_flatten_meta_array($value, $depth + 1);
            if (!empty($nested)) {
                $parts[] = $nested;
            }
        }
    }

    return implode(', ', $parts);
}

/**
 * Format ACF field values for content extraction
 */
public function mxchat_format_acf_field_value($value, $field_name = '', $post_id = 0) {
    if (empty($value)) {
        return '';
    }
    
    // Handle WP_Post objects first (THIS IS THE KEY FIX)
    if ($value instanceof WP_Post) {
        return $value->post_title ?: '';
    }
    
    // Handle other WP objects
    if (is_object($value)) {
        if (isset($value->post_title)) {
            return $value->post_title;
        } elseif (isset($value->display_name)) {
            return $value->display_name;
        } elseif (isset($value->name)) {
            return $value->name;
        } elseif (method_exists($value, '__toString')) {
            try {
                return (string) $value;
            } catch (Exception $e) {
                return '';
            }
        }
        // For any other objects, return empty string
        return '';
    }
    
    // Handle different ACF field types
    if (is_array($value)) {
        // Check if it's an image/file field
        if (isset($value['url'])) {
            // Image field - return alt text, title, or caption
            if (!empty($value['alt'])) {
                return $value['alt'];
            } elseif (!empty($value['title'])) {
                return $value['title'];
            } elseif (!empty($value['caption'])) {
                return $value['caption'];
            } else {
                return ''; // Don't include just the URL
            }
        }
        
        // Check if it's a post object or relationship field
        if (isset($value['post_title'])) {
            return $value['post_title'];
        }
        
        // Check if it's a user field
        if (isset($value['display_name'])) {
            return $value['display_name'];
        }
        
        // Check if it's a taxonomy term
        if (isset($value['name']) && isset($value['taxonomy'])) {
            return $value['name'];
        }
        
        // Check if it's a select field with label
        if (isset($value['label'])) {
            return $value['label'];
        }
        
        // Check for repeater field or flexible content
        if (is_numeric(key($value))) {
            $sub_values = array();
            foreach ($value as $sub_item) {
                if (is_array($sub_item)) {
                    // For repeater/flexible content, extract text values
                    $sub_text = $this->mxchat_extract_text_from_acf_array($sub_item);
                    if (!empty($sub_text)) {
                        $sub_values[] = $sub_text;
                    }
                } elseif ($sub_item instanceof WP_Post) {
                    // Handle WP_Post objects in arrays
                    $sub_values[] = $sub_item->post_title ?: '';
                } else {
                    $sub_values[] = (string) $sub_item;
                }
            }
            return implode(', ', array_filter($sub_values));
        }
        
        // For other arrays, try to extract meaningful text
        $text_values = array();
        foreach ($value as $key => $val) {
            if (is_string($val) && !empty(trim($val))) {
                $text_values[] = trim($val);
            } elseif ($val instanceof WP_Post) {
                // Handle WP_Post objects in associative arrays
                $text_values[] = $val->post_title ?: '';
            } elseif (is_array($val) && isset($val['post_title'])) {
                $text_values[] = $val['post_title'];
            } elseif (is_array($val) && isset($val['name'])) {
                $text_values[] = $val['name'];
            }
        }
        
        return implode(', ', array_filter($text_values));
    }
    
    // Handle boolean values
    if (is_bool($value)) {
        return $value ? 'Yes' : 'No';
    }
    
    // Handle numeric values
    if (is_numeric($value)) {
        return (string) $value;
    }
    
    // Handle string values
    if (is_string($value)) {
        return trim($value);
    }
    
    // For anything else that we can't handle, return empty string
    // This prevents the "Object could not be converted to string" error
    return '';
}

/**
 * Extract text from complex ACF array structures
 */
private function mxchat_extract_text_from_acf_array($array) {
    if (!is_array($array)) {
        return '';
    }
    
    $text_parts = array();
    
    foreach ($array as $key => $value) {
        if (is_string($value) && !empty(trim($value))) {
            // Skip keys that are likely to be IDs or technical values
            if (!is_numeric($value) || strlen($value) > 10) {
                $text_parts[] = trim($value);
            }
        } elseif ($value instanceof WP_Post) {
            // Handle WP_Post objects
            $text_parts[] = $value->post_title ?: '';
        } elseif (is_array($value)) {
            if (isset($value['post_title'])) {
                $text_parts[] = $value['post_title'];
            } elseif (isset($value['name'])) {
                $text_parts[] = $value['name'];
            } elseif (isset($value['label'])) {
                $text_parts[] = $value['label'];
            }
        } elseif (is_object($value)) {
            // Handle other objects safely
            if (isset($value->post_title)) {
                $text_parts[] = $value->post_title;
            } elseif (isset($value->name)) {
                $text_parts[] = $value->name;
            } elseif (isset($value->display_name)) {
                $text_parts[] = $value->display_name;
            }
        }
    }
    
    return implode(', ', array_filter($text_parts));
}

/**
 * Walk an ACF field value tree and collect attachment IDs for any value that
 * resolves to a PDF in the WordPress media library. Handles the three shapes
 * ACF returns for File/Image/URL fields (array with ID+url, integer attachment ID,
 * plain URL string), and recurses through repeater/group/flexible content.
 *
 * @param mixed $value      The ACF field value (any depth)
 * @param array $out        Accumulator (passed by reference) for attachment IDs
 * @param int   $depth      Recursion guard
 */
private function mxchat_collect_pdf_attachment_ids_from_acf_value($value, &$out, $depth = 0) {
    if ($depth > 6) {
        return; // prevent runaway recursion on circular/very-deep structures
    }

    if (empty($value)) {
        return;
    }

    // Array shapes: ACF File/Image return value=array; repeaters/groups are arrays of arrays
    if (is_array($value)) {
        // Direct File/Image-style array (has 'url' and usually 'ID' + 'mime_type')
        $looks_like_attachment = isset($value['url']) || isset($value['ID']) || isset($value['id']);
        if ($looks_like_attachment) {
            $att_id = 0;
            if (!empty($value['ID']) && is_numeric($value['ID'])) {
                $att_id = (int) $value['ID'];
            } elseif (!empty($value['id']) && is_numeric($value['id'])) {
                $att_id = (int) $value['id'];
            } elseif (!empty($value['url']) && is_string($value['url'])) {
                $att_id = (int) attachment_url_to_postid($value['url']);
            }

            $is_pdf = false;
            if (!empty($value['mime_type']) && $value['mime_type'] === 'application/pdf') {
                $is_pdf = true;
            } elseif (!empty($value['subtype']) && strtolower((string) $value['subtype']) === 'pdf') {
                $is_pdf = true;
            } elseif (!empty($value['url']) && is_string($value['url']) && $this->mxchat_url_looks_like_pdf($value['url'])) {
                $is_pdf = true;
            } elseif ($att_id && get_post_mime_type($att_id) === 'application/pdf') {
                $is_pdf = true;
            }

            if ($is_pdf && $att_id && get_post_mime_type($att_id) === 'application/pdf') {
                $out[] = $att_id;
            }
            // An array node that represents one attachment doesn't contain other
            // attachments inside it — done with this branch.
            return;
        }

        // Recurse: repeater rows, flexible-content layouts, groups, etc.
        foreach ($value as $sub) {
            $this->mxchat_collect_pdf_attachment_ids_from_acf_value($sub, $out, $depth + 1);
        }
        return;
    }

    // Plain numeric attachment ID (ACF File field set to "Return: ID")
    if (is_numeric($value)) {
        $att_id = (int) $value;
        if ($att_id > 0 && get_post_mime_type($att_id) === 'application/pdf') {
            $out[] = $att_id;
        }
        return;
    }

    // Plain string — URL pointing at a PDF (ACF File field set to "Return: URL", or a custom URL/text field)
    if (is_string($value)) {
        $trimmed = trim($value);
        if ($trimmed !== '' && $this->mxchat_url_looks_like_pdf($trimmed)) {
            $att_id = (int) attachment_url_to_postid($trimmed);
            if ($att_id > 0 && get_post_mime_type($att_id) === 'application/pdf') {
                $out[] = $att_id;
            }
        }
        return;
    }
}

/**
 * Heuristic: does this URL/string look like a PDF reference?
 * Tolerates query strings and fragments (#page=2).
 */
private function mxchat_url_looks_like_pdf($url) {
    if (!is_string($url) || $url === '') {
        return false;
    }
    // Strip query + fragment before checking extension
    $path = preg_replace('/[?#].*$/', '', $url);
    return (bool) preg_match('/\.pdf$/i', $path);
}

/**
 * Extract text from a PDF attachment by ID using the bundled Smalot parser.
 * Reads the file directly from disk via get_attached_file (no HTTP fetch).
 * Result is cached on the attachment as post_meta keyed by file mtime so we
 * only parse the same PDF once unless the file changes on disk.
 *
 * @param int $attachment_id
 * @return string Extracted plain text, or '' on failure.
 */
private function mxchat_extract_pdf_text_by_attachment_id($attachment_id) {
    $attachment_id = (int) $attachment_id;
    if ($attachment_id <= 0) {
        return '';
    }
    if (get_post_mime_type($attachment_id) !== 'application/pdf') {
        return '';
    }

    $pdf_path = get_attached_file($attachment_id);
    if (empty($pdf_path) || !file_exists($pdf_path) || !is_readable($pdf_path)) {
        return '';
    }

    // Raw-file size cap. Parsing very large PDFs can OOM the request; skip with a log entry
    // and let the rest of the ACF content land in the KB. Filterable for users who need it bigger.
    $default_max_bytes = 25 * 1024 * 1024;
    $max_bytes = (int) apply_filters('mxchat_acf_pdf_max_bytes', $default_max_bytes, $attachment_id, $pdf_path);
    if ($max_bytes > 0) {
        $file_size = @filesize($pdf_path);
        if ($file_size !== false && $file_size > $max_bytes) {
            error_log(sprintf(
                '[mxchat] ACF PDF skipped (over size cap): attachment %d "%s" %d bytes > cap %d',
                $attachment_id,
                basename($pdf_path),
                $file_size,
                $max_bytes
            ));
            return '';
        }
    }

    $mtime = @filemtime($pdf_path);
    $cache_meta_key = '_mxchat_acf_pdf_text_v1';
    $cached = get_post_meta($attachment_id, $cache_meta_key, true);
    if (is_array($cached) && isset($cached['mtime'], $cached['text']) && (int) $cached['mtime'] === (int) $mtime) {
        return (string) $cached['text'];
    }

    $text = '';
    try {
        if (function_exists('mxchat_load_pdf_parser')) {
            mxchat_load_pdf_parser();
        }
        if (!class_exists('\\Smalot\\PdfParser\\Parser')) {
            return '';
        }
        $parser = new \Smalot\PdfParser\Parser();
        $pdf = $parser->parseFile($pdf_path);
        $pages = $pdf->getPages();
        $page_texts = array();
        $acf_page_num = 0;
        foreach ($pages as $page) {
            $acf_page_num++;
            $page_text = '';
            try {
                $page_text = $page->getText();
            } catch (\Exception $e) {
                $page_text = '';
            }
            if (!empty($page_text)) {
                $page_text = MxChat_Utils::normalize_pdf_rtl($page_text, 'acf_pdf attachment ' . $attachment_id . ' page ' . $acf_page_num);
                $page_texts[] = $page_text;
            }
        }
        $text = trim(implode("\n\n", $page_texts));
    } catch (\Exception $e) {
        error_log('[mxchat] ACF PDF extraction failed for attachment ' . $attachment_id . ': ' . $e->getMessage());
        return '';
    } catch (\Throwable $e) {
        error_log('[mxchat] ACF PDF extraction error for attachment ' . $attachment_id . ': ' . $e->getMessage());
        return '';
    }

    // Cap per-PDF text to avoid blowing up the embedding payload on enormous PDFs.
    // The chunker downstream will still split this into multiple vectors.
    $max_len = (int) apply_filters('mxchat_acf_pdf_text_max_length', 50000);
    if ($max_len > 0 && strlen($text) > $max_len) {
        $text = substr($text, 0, $max_len);
    }

    update_post_meta($attachment_id, $cache_meta_key, array(
        'mtime' => (int) $mtime,
        'text'  => $text,
    ));

    return $text;
}

/**
 * The media-library MIME types the knowledge base can actually read (plan 01010a).
 *
 * The importer's post-type dropdown is built from get_post_types(['public' => true]),
 * and 'attachment' is public — so Media has always been OFFERED as a source. What it
 * could never do is return anything, and the fix is deliberately narrower than the
 * offer: only files one of the THREE extractors already shipping in this plugin can
 * turn into text belong on that list. Images, audio and video are not listed at all
 * rather than listed and greyed out, because "nothing to import here" is a clearer
 * answer than a row you cannot select.
 *
 * text/markdown has no entry in WordPress's default wp_get_mime_types(), so a .md
 * file is only ever in the library on a site that added the mapping itself; it stays
 * on the list for those sites and costs nothing on the rest.
 *
 * @return array MIME type strings.
 */
public static function mxchat_supported_attachment_mime_types() {
    /**
     * Filter the attachment MIME types offered by the WordPress Content importer.
     *
     * Adding a type here makes it listable and importable — mxchat_extract_attachment_text()
     * reads anything text/* as plain text, so a text-shaped MIME works out of the box.
     * A binary format needs its own extractor.
     *
     * @param array $mime_types Supported MIME types.
     */
    return (array) apply_filters('mxchat_kb_attachment_mime_types', array(
        'application/pdf',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'text/plain',
        'text/markdown',
    ));
}

/**
 * Short human label for a supported attachment MIME type ("PDF", "Word", ...).
 * Used in the importer list, where "attachment" as a type and "0 words" as a size
 * would tell the user nothing about what they are about to import.
 */
public static function mxchat_attachment_type_label($mime_type) {
    $labels = array(
        'application/pdf' => __('PDF', 'mxchat'),
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => __('Word', 'mxchat'),
        'text/plain'      => __('Text', 'mxchat'),
        'text/markdown'   => __('Markdown', 'mxchat'),
    );

    return isset($labels[$mime_type]) ? $labels[$mime_type] : __('Document', 'mxchat');
}

/**
 * Extract indexable text from a media-library attachment (plan 01010a).
 *
 * Wiring, not parsing: every extractor here already ships and is already used
 * elsewhere — the Smalot path via mxchat_extract_pdf_text_by_attachment_id() (ACF
 * PDFs), MXChat_Word_Handler::extract_docx_text() and the plain-text read (both from
 * Document Upload, which is also where the character-estimated page cap comes from).
 * No new parser was added for this.
 *
 * Returns a reason instead of an empty string on failure so the caller can say WHY a
 * file was skipped; an attachment that yields no text must never be stored as an
 * empty entry.
 *
 * @param int $attachment_id
 * @return array{text: string, reason: string} reason is '' on success.
 */
private function mxchat_extract_attachment_text($attachment_id) {
    $attachment_id = (int) $attachment_id;
    $mime_type     = get_post_mime_type($attachment_id);

    if (!in_array($mime_type, self::mxchat_supported_attachment_mime_types(), true)) {
        return array(
            'text'   => '',
            'reason' => __('Unsupported file type — only PDF, Word, text and Markdown files can be imported.', 'mxchat'),
        );
    }

    // PDF: the shared extractor owns its own size cap (25 MB raw, filterable), its
    // 50,000-character output cap, the RTL normaliser and the mtime-keyed cache, so
    // re-importing the same PDF does not re-parse it.
    if ($mime_type === 'application/pdf') {
        $text = $this->mxchat_extract_pdf_text_by_attachment_id($attachment_id);
        $text = trim((string) $text);

        if ($text === '') {
            return array(
                'text'   => '',
                'reason' => __('No extractable text — the PDF is empty, scanned images only, or larger than the size limit.', 'mxchat'),
            );
        }

        return array('text' => $text, 'reason' => '');
    }

    $file_path = get_attached_file($attachment_id);
    if (empty($file_path) || !file_exists($file_path) || !is_readable($file_path)) {
        return array(
            'text'   => '',
            'reason' => __('The file could not be read from disk.', 'mxchat'),
        );
    }

    if ($mime_type === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document') {
        $text = MXChat_Word_Handler::extract_docx_text($file_path);
        if ($text === false) {
            return array(
                'text'   => '',
                'reason' => __('The Word file could not be read. It may be corrupt, empty, or not a real Word document.', 'mxchat'),
            );
        }
        $text = trim((string) $text);
    } else {
        // .txt / .md read as-is, the same way Document Upload reads them —
        // Markdown deliberately keeps its syntax, because headings are useful
        // retrieval signal.
        $text = (string) file_get_contents($file_path);
        $text = wp_check_invalid_utf8($text);
        $text = trim($text);
    }

    if ($text === '') {
        return array(
            'text'   => '',
            'reason' => __('The file contains no readable text.', 'mxchat'),
        );
    }

    // Size caps (plan 15eaa6), estimated by CHARACTERS (~2500/page) because the .docx
    // cleaner collapses newlines and a paragraph count reads 1 for any Word file. The
    // document import limit applies here as in Document Upload, no longer the visitor
    // chat PDF setting. Every caller (the Media importer, media auto-sync, the re-import
    // tool) imports in the one request it runs in, so a file longer than the synchronous
    // ceiling is refused with a pointer to Document Upload, which imports long documents
    // a chunk at a time.
    $max_pages       = self::mxchat_document_import_max_pages();
    $estimated_pages = self::mxchat_document_estimated_pages($text);
    if ($estimated_pages > $max_pages) {
        return array(
            'text'   => '',
            'reason' => sprintf(
                /* translators: 1: estimated page count, 2: the document import limit in pages */
                __('Too large (about %1$d pages; the import limit is %2$d pages). Split the file.', 'mxchat'),
                $estimated_pages,
                $max_pages
            ),
        );
    }
    if ($estimated_pages > self::DOCUMENT_SYNC_MAX_PAGES) {
        return array(
            'text'   => '',
            'reason' => sprintf(
                /* translators: 1: estimated page count, 2: pages a Media Library file can have, 3: the document import limit in pages */
                __('Too long to import from the Media Library (about %1$d pages; the limit there is %2$d pages). Import it with Document Upload, which takes documents of up to %3$d pages.', 'mxchat'),
                $estimated_pages,
                self::DOCUMENT_SYNC_MAX_PAGES,
                $max_pages
            ),
        );
    }

    return array('text' => $text, 'reason' => '');
}

/**
 * Assemble the stored text for an attachment: title first, then the extracted body.
 * Mirrors the post assembler's shape (title on its own line, blank line, content) so
 * a media entry retrieves on its filename/title the same way a post does.
 */
private function mxchat_build_attachment_content($post, $extracted_text) {
    $title = $this->mxchat_decode_entities_for_indexing($post->post_title);
    $parts = array($title);

    // The media modal's Caption and Description fields are real, editable metadata
    // and are frequently the only human-written context a file has.
    $caption = trim(wp_strip_all_tags((string) $post->post_excerpt));
    if ($caption !== '') {
        $parts[] = $this->mxchat_decode_entities_for_indexing($caption);
    }

    $description = trim(wp_strip_all_tags((string) $post->post_content));
    if ($description !== '') {
        $parts[] = $this->mxchat_decode_entities_for_indexing($description);
    }

    $parts[] = $extracted_text;

    return implode("\n\n", array_filter($parts, function ($part) {
        return $part !== '';
    }));
}

/**
 * Import one media-library attachment into the knowledge base — the attachment
 * branch of ajax_mxchat_process_selected_content (plan 01010a).
 *
 * Separate from the post path rather than folded into it because almost every step
 * differs: the source URL is the FILE url (get_permalink() on an attachment returns
 * its attachment page, which is not what anyone means by "where this document
 * lives"), the body comes from an extractor instead of post_content, and a file that
 * yields no text has to be refused with a reason rather than stored empty.
 *
 * Sends its own JSON response and exits, exactly like its caller.
 */
private function mxchat_import_attachment($post, $bot_id) {
    $post_id = (int) $post->ID;

    $extracted = $this->mxchat_extract_attachment_text($post_id);
    if ($extracted['text'] === '') {
        wp_send_json_error(sprintf(
            /* translators: 1: attachment title, 2: reason the file was skipped */
            __('Skipped "%1$s": %2$s', 'mxchat'),
            $post->post_title,
            $extracted['reason']
        ));
        exit;
    }

    $bot_options = $this->get_bot_options($bot_id);
    $options     = !empty($bot_options) ? $bot_options : get_option('mxchat_options');

    $preflight = MxChat_Utils::embedding_preflight($options);
    if (!$preflight['ok']) {
        MxChat_Admin::mxchat_log_debug('api_error', $preflight['reason'] . ' (attachment import)');
        wp_send_json_error($preflight['reason']);
        exit;
    }

    $source_url = wp_get_attachment_url($post_id);
    if (empty($source_url)) {
        wp_send_json_error(__('The file has no URL — it may be missing from the uploads folder.', 'mxchat'));
        exit;
    }

    $vector_id = md5($source_url);
    $content   = $this->mxchat_build_attachment_content($post, $extracted['text']);

    // "Already imported" read, same two-backend split the post path uses.
    $is_update           = false;
    $bot_pinecone_config = $this->get_bot_pinecone_config($bot_id);
    $use_pinecone        = !empty($bot_pinecone_config) && ($bot_pinecone_config['use_pinecone'] ?? false);

    // Nothing to look up on Pinecone: see the post path (plan e869bf).
    if (!$use_pinecone || empty($bot_pinecone_config['api_key'])) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'mxchat_system_prompt_content';
        $existing_record = $wpdb->get_row($wpdb->prepare(
            "SELECT id FROM $table_name WHERE source_url = %s",
            $source_url
        ));
        if ($existing_record) {
            $is_update = true;
        }
    }

    // content_type 'attachment' — NOT 'document'. The Knowledge screen's type filter
    // is built from public post types, so 'attachment' is exactly what its "Media"
    // option filters on; 'document' (Document Upload's label) would file these under
    // an option that dropdown does not offer.
    $result = MxChat_Utils::submit_content_to_db(
        $content,
        $source_url,
        $preflight['api_key'],
        $vector_id,
        $bot_id,
        'attachment'
    );

    if (is_wp_error($result)) {
        MxChat_Admin::mxchat_log_debug('storage_error', 'Attachment storage failed: ' . $result->get_error_message(), array('source_url' => $source_url));
        wp_send_json_error('Storage failed: ' . $result->get_error_message());
        exit;
    }

    // Attachments carry no tags, so the tag half of this is always a no-op — the
    // per-entry dropdown and the MxChat meta box on the attachment's own edit screen
    // are what restrict a media entry (plan 6ab002).
    $this->apply_role_restriction_to_post($post_id, $source_url);

    $this->mxchat_remember_attachment_signature($post_id, $source_url, $content);

    wp_send_json_success(array(
        'message'             => $is_update ? 'Content updated successfully' : 'Content processed successfully',
        'post_id'             => $post_id,
        'title'               => $post->post_title,
        'operation_type'      => $is_update ? 'update' : 'new',
        'vector_id'           => $vector_id,
        'acf_fields_found'    => 0,
        'pdf_extracted_count' => (get_post_mime_type($post_id) === 'application/pdf') ? 1 : 0,
        'content_preview'     => substr($content, 0, 100) . '...',
        'bot_id'              => $bot_id
    ));
    exit;
}

/**
 * Is media auto-sync switched on? The toggle is the generic per-post-type one the
 * Advanced Custom Post Sync Settings list already renders for Media (attachment is a
 * public post type), so there is no new setting and no new UI for it.
 */
private function mxchat_attachment_auto_sync_enabled() {
    return get_option('mxchat_auto_sync_attachment') === '1';
}

/**
 * Record what we last indexed for an attachment: the URL it was stored under and a
 * hash of the stored text.
 *
 * This exists because 'edit_attachment' is noisy — it fires on every metadata touch,
 * including ones that change nothing we index (alt text, regenerating thumbnails).
 * Without a signature, each of those would pay for a fresh embedding call. The stored
 * URL is also what lets a file REPLACEMENT clean up after itself: the old URL's
 * vectors are deleted before the new ones are written, instead of being orphaned.
 */
private function mxchat_remember_attachment_signature($attachment_id, $source_url, $content) {
    update_post_meta((int) $attachment_id, '_mxchat_kb_attachment_sig', array(
        'url'  => (string) $source_url,
        'hash' => md5((string) $content),
    ));
}

/**
 * Auto-sync an attachment on upload or edit (add_attachment / edit_attachment).
 *
 * Silent by design, like the post auto-sync path: a media upload is not a knowledge
 * base action from the user's point of view, so a file we cannot read is skipped
 * without an admin notice. The manual importer is where a skip gets a visible reason.
 */
public function mxchat_handle_attachment_change($attachment_id) {
    $attachment_id = (int) $attachment_id;

    if (!$this->mxchat_attachment_auto_sync_enabled()) {
        return;
    }

    $post = get_post($attachment_id);
    if (!$post || $post->post_type !== 'attachment') {
        return;
    }

    if (!in_array(get_post_mime_type($attachment_id), self::mxchat_supported_attachment_mime_types(), true)) {
        return;
    }

    $source_url = wp_get_attachment_url($attachment_id);
    if (empty($source_url)) {
        return;
    }

    $signature = get_post_meta($attachment_id, '_mxchat_kb_attachment_sig', true);

    // mxchat_should_index_post (plan 9dd0da; Media files never went through
    // mxchat_before_process_post): an excluded file is not read or embedded, and an
    // entry it had from before the exclusion is removed.
    if (!$this->mxchat_post_index_allowed($post, 'auto_sync')) {
        $this->mxchat_remove_excluded_entry($source_url);
        if (is_array($signature) && !empty($signature['url']) && $signature['url'] !== $source_url) {
            $this->mxchat_remove_excluded_entry($signature['url']);
        }
        return;
    }

    // "Keep imported entries up to date only" for Media: a file with no entry, under its
    // address or the one it was last indexed at, is not added (plan 9dd0da).
    if ($this->mxchat_auto_sync_existing_only('attachment')
        && !$this->mxchat_kb_has_entry($source_url)
        && !(is_array($signature) && !empty($signature['url']) && $signature['url'] !== $source_url && $this->mxchat_kb_has_entry($signature['url']))) {
        return;
    }

    $extracted = $this->mxchat_extract_attachment_text($attachment_id);
    if ($extracted['text'] === '') {
        return;
    }

    $content = $this->mxchat_build_attachment_content($post, $extracted['text']);

    if (is_array($signature) && isset($signature['url'], $signature['hash'])) {
        // Nothing we index changed — don't pay for another embedding.
        if ($signature['url'] === $source_url && $signature['hash'] === md5($content)) {
            return;
        }
        // The file was replaced under a new URL. md5(old_url) vectors would survive
        // as an entry citing a file that no longer exists there, so clear them first.
        if ($signature['url'] !== $source_url && $signature['url'] !== '') {
            MxChat_Utils::delete_chunks_for_url($signature['url'], 'default');
        }
    }

    $preflight = MxChat_Utils::embedding_preflight(get_option('mxchat_options'));
    if (!$preflight['ok']) {
        return;
    }

    $result = MxChat_Utils::submit_content_to_db(
        $content,
        $source_url,
        $preflight['api_key'],
        md5($source_url),
        'default',
        'attachment'
    );

    if (is_wp_error($result)) {
        return;
    }

    $this->apply_role_restriction_to_post($attachment_id, $source_url);
    $this->mxchat_remember_attachment_signature($attachment_id, $source_url, $content);
}

/**
 * Remove an attachment's knowledge entry when the file is deleted.
 *
 * Fires on 'delete_attachment', which is the ONLY delete hook an attachment gets —
 * wp_delete_post() hands attachments to wp_delete_attachment() before firing
 * before_delete_post, so mxchat_handle_post_delete never runs for one.
 *
 * Gated on the same auto-sync toggle as the post delete path, for the same reason it
 * is there: with auto-sync off, MxChat does not act on content changes by itself.
 */
public function mxchat_handle_attachment_delete($attachment_id) {
    $attachment_id = (int) $attachment_id;

    if (!$this->mxchat_attachment_auto_sync_enabled()) {
        return;
    }

    // Still resolvable — this hook fires before the row and the file are removed.
    $source_url = wp_get_attachment_url($attachment_id);
    $signature  = get_post_meta($attachment_id, '_mxchat_kb_attachment_sig', true);

    $urls = array();
    if (!empty($source_url)) {
        $urls[] = $source_url;
    }
    // A replaced-then-deleted file can still have vectors under the URL it was
    // last indexed at, if that differs from where it lives now.
    if (is_array($signature) && !empty($signature['url'])) {
        $urls[] = $signature['url'];
    }

    foreach (array_unique($urls) as $url) {
        MxChat_Utils::delete_chunks_for_url($url, 'default');
    }
}

/**
 * Handle ACF save - fires after ACF fields are saved
 * This ensures ACF field data is available when syncing to knowledge base
 */
public function mxchat_handle_acf_save($post_id) {
    // Skip if not a valid post
    if (!$post_id || $post_id === 'options') {
        return;
    }

    // Skip autosaves and revisions
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE || wp_is_post_revision($post_id)) {
        return;
    }

    $post = get_post($post_id);
    if (!$post) {
        return;
    }

    $post_type = $post->post_type;

    // Check if sync is enabled for this post type
    $should_sync = false;

    if ($post_type === 'post' && get_option('mxchat_auto_sync_posts') === '1') {
        $should_sync = true;
    } else if ($post_type === 'page' && get_option('mxchat_auto_sync_pages') === '1') {
        $should_sync = true;
    } else if ($post_type === 'product' && class_exists('WooCommerce')) {
        // WooCommerce products - check if WooCommerce integration is enabled
        $options = get_option('mxchat_options', array());
        if (isset($options['enable_woocommerce_integration']) &&
            ($options['enable_woocommerce_integration'] === '1' || $options['enable_woocommerce_integration'] === 'on')) {
            $should_sync = true;
        }
    } else {
        // Check custom post types
        $option_name = 'mxchat_auto_sync_' . $post_type;
        if (get_option($option_name) === '1') {
            $should_sync = true;
        }
    }

    if (!$should_sync) {
        return;
    }

    // Only process published posts
    if ($post->post_status !== 'publish') {
        return;
    }

    // Check if this post has any ACF fields - if not, no need to re-sync
    $acf_fields = $this->mxchat_get_acf_fields_for_post($post_id);
    if (empty($acf_fields)) {
        return;
    }

    // Use a transient to prevent duplicate processing (post_updated may have already run)
    $transient_key = 'mxchat_acf_synced_' . $post_id;
    if (get_transient($transient_key)) {
        return;
    }
    set_transient($transient_key, true, 60); // Prevent re-processing for 60 seconds

    // Re-run the sync with ACF data now available
    // We pass $update=true since this is effectively an update with ACF data
    $this->mxchat_handle_post_update($post_id, $post, true);
}

public function mxchat_handle_post_update($post_id, $post, $update) {
    // The in-flight-update marker has done its job the moment post_updated runs; drop it
    // before any early return so it can never outlive its own save (a failed $wpdb->update
    // inside wp_insert_post returns after pre_post_update but before the transition).
    unset($this->pending_post_update[$post_id]);

    // Basic validation checks
    if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE || wp_is_post_revision($post_id)) {
        return;
    }
    
    $post_type = $post->post_type;
    
    // Check if sync is enabled for this post type
    $should_sync = false;
    
    // Check built-in post types first
    if ($post_type === 'post' && get_option('mxchat_auto_sync_posts') === '1') {
        $should_sync = true;
    } else if ($post_type === 'page' && get_option('mxchat_auto_sync_pages') === '1') {
        $should_sync = true;
    } else {
        // Check custom post types
        $option_name = 'mxchat_auto_sync_' . $post_type;
        if (get_option($option_name) === '1') {
            $should_sync = true;
        }
    }
    
    if (!$should_sync) {
        return;
    }
    
    // Check if we have stored the previous status and URL in our transients
    $previous_status_key = 'mxchat_prev_status_' . $post_id;
    $previous_status = get_transient($previous_status_key);
    
    $previous_url_key = 'mxchat_prev_url_' . $post_id;
    $previous_url = get_transient($previous_url_key);
    
    // If the post was previously published but is now not published, remove from knowledge base
    if ($previous_status === 'publish' && $post->post_status !== 'publish') {
        // Use the stored URL from when it was published, or fall back to current permalink
        $source_url = $previous_url ?: get_permalink($post_id);

        // mxchat_handle_status_transition already deleted for this post earlier in this
        // request (it fires first inside wp_insert_post); skip the redundant round-trip.
        if ($source_url && empty($this->transition_deleted_posts[$post_id])) {
            $this->mxchat_remember_unpublished_entry($post, array($source_url));
            // Chunk-aware deletion (routes to Pinecone or WP DB and removes base + all chunks)
            MxChat_Utils::delete_chunks_for_url($source_url, 'default');
        }

        // Clean up the transients and exit early
        delete_transient($previous_status_key);
        delete_transient($previous_url_key);
        return;
    }

    // Slug/permalink rename while still published: delete the old vectors before upserting new ones.
    // Without this, md5(old_url) vectors (base + chunks) would be orphaned under the stale URL.
    if ($post->post_status === 'publish' && !empty($previous_url)) {
        $current_url = get_permalink($post_id);
        if ($current_url && $current_url !== $previous_url) {
            // "Keep imported entries up to date only" reads the entry under the NEW address,
            // which a rename has not written yet: remember the post was imported (plan 9dd0da).
            if ($this->mxchat_auto_sync_existing_only($post_type) && MxChat_Utils::count_chunks_for_url($previous_url, 'default') > 0) {
                $this->existing_only_known[$post_id] = true;
            }
            MxChat_Utils::delete_chunks_for_url($previous_url, 'default');
        }
    }

    // Store the current status for next time (if this is an update)
    if ($update) {
        set_transient($previous_status_key, $post->post_status, DAY_IN_SECONDS);

        // If the post is currently published, also store its URL
        if ($post->post_status === 'publish') {
            $current_url = get_permalink($post_id);
            set_transient($previous_url_key, $current_url, DAY_IN_SECONDS);
        }
    }
    
    // Only process currently published content for adding/updating.
    // transition_indexed_posts: mxchat_handle_status_transition's arrival edge may have
    // already indexed this post earlier in this request (editor publishes fire
    // transition_post_status first, then post_updated) — skip the duplicate embed.
    // Consume-once: the flag is cleared when honoured, so a LATER save of the same
    // post in one long-running process (WP-CLI scripts, importers) re-indexes normally.
    if ($post->post_status === 'publish') {
        if (!empty($this->transition_indexed_posts[$post_id])) {
            unset($this->transition_indexed_posts[$post_id]);
        } else {
            $this->mxchat_index_published_post($post_id, $post);
        }
    }

    // Clean up the stored previous status if not used above
    if ($previous_status !== 'publish' || $post->post_status === 'publish') {
        delete_transient($previous_status_key);
        delete_transient($previous_url_key);
    }
}

/**
 * Index a published post into the knowledge base: preprocessing filter, content
 * assembly (title/excerpt/body), WooCommerce product enrichment, job_listing meta,
 * ACF fields (+ optional PDF extraction), whitelisted custom meta, embedding and
 * upsert, then tag-based role restriction.
 *
 * Shared by the post_updated auto-sync path (mxchat_handle_post_update) and the
 * transition_post_status arrival edge (mxchat_handle_status_transition), so
 * scheduled publishes (wp_publish_post) and direct status=publish inserts index
 * identically to editor saves (plan 3055e1). Pure extraction of the former
 * publish branch — body indentation retained to keep the diff reviewable.
 *
 * @return bool True when the entry holds the post's current text (stored now, or already
 *              held, which sends no embedding request); false when it was left
 *              alone (a developer filter excluded it, "Keep imported entries up to date
 *              only" found no entry, the WooCommerce writer owns it, or storage failed).
 */
private function mxchat_index_published_post($post_id, $post) {
        $post_type = $post->post_type;

        // WooCommerce products are owned by the WC-object assembler (plan a3d60c):
        // whenever WooCommerce is active AND the integration is enabled, every
        // product save also fires save_post_product, which queues
        // mxchat_store_product_embedding on shutdown — and that writer runs LAST,
        // overwriting the same md5(permalink) row this path would write. Assembling
        // and embedding the product here was pure duplicate spend (measured: two
        // embedding calls per product save, second one wins). Skip ONLY under the
        // exact conditions the shutdown writer runs — same option read as its own
        // gate — because with the integration off (or WooCommerce inactive) this
        // path is the sole product indexer and must keep working.
        if ($post_type === 'product'
            && class_exists('WooCommerce')
            && isset($this->options['enable_woocommerce_integration'])
            && in_array($this->options['enable_woocommerce_integration'], ['1', 'on'])) {
            return false;
        }

        // Get the source URL
        $source_url = get_permalink($post_id);

        // A draft published programmatically (wp_publish_post) can reach this
        // point with an EMPTY post_name — wp_insert_post skips slug generation
        // for draft/pending — and get_permalink() then resolves to the bare
        // site root. A knowledge row keyed to the homepage cites the wrong URL
        // and answers homepage questions with this post's body, so refuse to
        // write it; the post indexes correctly on its next save, once the slug
        // exists. The empty-post_name test is what keeps a legitimate static
        // front page (which has a slug but a root permalink) indexable.
        // (Plan d138c4.)
        if ('' === $post->post_name
            && untrailingslashit($source_url) === untrailingslashit(home_url())) {
            return false;
        }

        // Developer filters (plan 9dd0da; mxchat_index_filters() documents both): the
        // same pair the importer applies, under the 'default' bot context. A post a
        // filter excludes is never embedded, and an entry it had from before the
        // exclusion is removed, so the knowledge base follows the filter.
        $filtered = $this->mxchat_index_filters($post, 'auto_sync', 'default');
        if ($filtered === null) {
            $this->mxchat_remove_excluded_entry($source_url);
            delete_post_meta($post_id, self::KB_UNPUBLISHED_META);
            return false;
        }
        $post = $filtered;

        // "Keep imported entries up to date only" (plan 9dd0da): this post type's
        // Auto-Sync updates entries that already exist and never adds a post that has none.
        if ($this->mxchat_auto_sync_existing_only($post_type) && !$this->mxchat_kb_has_entry($source_url, $post_id)) {
            return false;
        }

        // Assemble the indexable text via the shared post-kind assembler (a3d60c),
        // reading from the FILTERED post object — not re-fetched by ID, which would
        // discard it. Auto-sync reads content/excerpt in its historical
        // get_post_field() display context, appends a product's custom tabs
        // (plan f9573e — the bulk import wrote them and this save path dropped them
        // again; its product branch is reachable only with the WooCommerce
        // integration off, the state every store set up from today's screens is in),
        // and gates ACF→PDF extraction behind its own opt-in option — default OFF,
        // because re-parsing every ACF PDF on every editor save is expensive and
        // most sites don't want it (the 25 MB size cap lives in the shared
        // extractor either way).
        $prepared = $this->mxchat_prepare_post_content_for_indexing($post_id, $post, array(
            'read_display'         => true,
            'extract_acf_pdfs'     => get_option('mxchat_auto_sync_acf_pdfs', '0') === '1',
            'include_product_tabs' => true,
        ));
        $final_content = $prepared['content'];
        // The import list shows this page's word count without reading it (M6).
        if (!empty($prepared['page_settled'])) {
            $this->mxchat_remember_indexed_words($post_id, $prepared['body_words'], $prepared['body_excerpt']);
        }

        // Embedding decision — custom-provider-aware. Gating on a cloud API key
        // here silently killed auto-sync on keyless custom-embeddings sites,
        // because generate_embedding() routes custom FIRST and never needs the
        // key (plan cbd5fd). Silent-return shape preserved.
        $preflight = MxChat_Utils::embedding_preflight(get_option('mxchat_options'));
        if (!$preflight['ok']) {
            return false;
        }
        $api_key = $preflight['api_key'];
        unset($this->existing_only_known[$post_id]);

        // In-flight record for the synced-pattern re-sync (plan 3f95de): this write
        // reads every pattern as it is right now.
        $this->indexed_in_request[$post_id] = ++$this->index_seq;

        if ($this->mxchat_kb_entry_is_current($source_url, $final_content)) {
            delete_post_meta($post_id, self::KB_UNPUBLISHED_META);
            $this->apply_role_restriction_to_post($post_id, $source_url);
            return true;
        }

        // Use the centralized utility function for storage
        $result = MxChat_Utils::submit_content_to_db(
            $final_content,
            $source_url,
            $api_key,
            md5($source_url) // Vector ID for Pinecone
        );

        //   After successful storage, apply role restriction based on tags
        if (!is_wp_error($result)) {
            delete_post_meta($post_id, self::KB_UNPUBLISHED_META); // back in (plan 8e8c75)
            $this->apply_role_restriction_to_post($post_id, $source_url);
        }
        return !is_wp_error($result);
}

/**
 * Shared post-fields content assembler (plan a3d60c) — the ONE body behind both
 * post-kind ingestion paths: manual bulk import (ajax_mxchat_process_selected_content)
 * and auto-sync (mxchat_index_published_post). Behavior-preserving extraction; the
 * measured per-caller differences ride $args instead of living as drifting copies:
 *
 *   'read_display'         bool  Auto-sync historically reads content/excerpt via
 *                                get_post_field() in its default 'display' context
 *                                (the post_content / post_excerpt display filters
 *                                fire); bulk import reads the raw properties. Inert
 *                                on a stock install — preserved per-path, not converged.
 *   'extract_acf_pdfs'     bool  Each caller passes its OWN option (bulk:
 *                                mxchat_acf_pdf_extraction; auto-sync:
 *                                mxchat_auto_sync_acf_pdfs) — the two-option design
 *                                is deliberate (plan 11720c). Gates BOTH the PDF-id
 *                                collection walk and the extraction loop; the ids are
 *                                only ever read inside the extraction branch, so
 *                                gating collection is output-identical on every install.
 *   'include_product_tabs' bool  Append the yikes_woo custom tabs (own + applied
 *                                reusable) to product content. The bulk path has always
 *                                done so; the auto-sync product branch (reachable only
 *                                with the WooCommerce integration off) did not until
 *                                plan f9573e, so every editor save of a product dropped
 *                                the tabs its import had written. Both callers pass true
 *                                now; kb-reimport's 'sync' route mirrors the auto-sync
 *                                value so "what a save writes today" stays the truth it
 *                                compares against. Empty text for a product with no tabs.
 *
 * Returns array: 'content' (the assembled indexable text), 'acf_fields_found' and
 * 'pdf_extracted_count' (the bulk path reports both in its AJAX response), and
 * 'rendered_page' (plan c26d40: null when the published page was not read; otherwise
 * array('used' => bool, 'note' => string) saying whether its text was used, or why not).
 */
private function mxchat_prepare_post_content_for_indexing($post_id, $post, $args) {
    $read_display         = !empty($args['read_display']);
    $extract_acf_pdfs     = !empty($args['extract_acf_pdfs']);
    $include_product_tabs = !empty($args['include_product_tabs']);

    // Raw post_title, NOT get_the_title(): the_title applies wptexturize +
    // convert_chars and prepends the "Protected:" / "Private:" display chrome.
    // The knowledge base stores facts, not display strings. Entity decode at
    // output time (single-pass, shared helper) — a stored `&amp;` embeds worse
    // than `&` and gets quoted back to visitors (d2c92e).
    $content = $this->mxchat_decode_entities_for_indexing($post->post_title) . "\n\n";

    $raw_excerpt = $read_display ? get_post_field('post_excerpt', $post) : $post->post_excerpt;
    $raw_content = $read_display ? get_post_field('post_content', $post) : $post->post_content;

    // Add short description if it exists (WooCommerce products use post_excerpt for short description)
    // Strip FIRST, then test: an excerpt that is nothing but shortcodes strips to
    // empty, and testing the raw value emitted a bare "Short Description: " label
    // with no value after it. trim() only in the TEST — the emitted value is
    // untouched, so a populated excerpt is byte-identical to before. A
    // whitespace-only excerpt is an empty excerpt and must not produce a labelled
    // line with nothing after it.
    $clean_excerpt = $this->strip_shortcode_tags_preserve_content($raw_excerpt);
    if (trim($clean_excerpt) !== '') {
        $content .= "Short Description: " . $this->mxchat_decode_entities_for_indexing(wp_strip_all_tags($clean_excerpt)) . "\n\n";
    }

    // Main content and ACF Block lines (plans 735943, c26d40, d99057): see mxchat_post_body_text().
    // Bricks pages (3.2.31) read from the builder's own data: see mxchat_post_body_parts().
    // The rendered-page fallback below still runs and wins when clearly longer.
    $parts      = $this->mxchat_post_body_parts($post_id, $raw_content);
    $body_text  = $parts['body'];
    $acf_blocks = $parts['acf_blocks'];

    // Rendered-page fallback (plan c26d40): a page made with a page builder that keeps
    // its text outside post_content (Breakdance, Oxygen, Bricks, Divi 5), or whose body
    // is still very short once the ACF Block text above is counted, is read from the
    // published page itself. Its text replaces the body only when it is clearly longer.
    // 'read_page' => false (M6) decides whether the page would be read, without reading it.
    $rendered = $this->mxchat_rendered_page_body($post, $parts['known'], !isset($args['read_page']) || $args['read_page']);
    $saved_body = $body_text;
    if ($rendered['used']) {
        $body_text = $rendered['text'];
    }
    $head     = $content;
    $content .= $body_text;

    if ($acf_blocks['text'] !== '') {
        $content .= "\n\n" . $acf_blocks['text'];
    }

    // WooCommerce product enrichment (post-fields kind). The WC-object assembler
    // (mxchat_prepare_product_content_for_indexing) owns product rows whenever the
    // integration is on; this branch serves the bulk import (all configurations)
    // and auto-sync with the integration off.
    if (get_post_type($post_id) === 'product' && class_exists('WooCommerce')) {
        $product = wc_get_product($post_id);

        if ($product) {
            $content .= "\n";
            $content .= $this->mxchat_woo_product_summary_lines($product);
        }

        if ($include_product_tabs) {
            $content .= $this->mxchat_woo_custom_tabs_text($post_id);
        }
    }

    // For custom post types like job_listing, include additional fields
    if (get_post_type($post_id) === 'job_listing') {
        // Add job-specific meta if available
        $job_location = get_post_meta($post_id, '_job_location', true);
        if (!empty($job_location)) {
            $content .= "\n\nLocation: " . $job_location;
        }

        // Get job type terms
        $job_types = get_the_terms($post_id, 'job_listing_type');
        if (!empty($job_types) && !is_wp_error($job_types)) {
            $types = array();
            foreach ($job_types as $type) {
                $types[] = $type->name;
            }
            $content .= "\n\nJob Type: " . implode(', ', $types);
        }

        // Get company name if available
        $company_name = get_post_meta($post_id, '_company_name', true);
        if (!empty($company_name)) {
            $content .= "\n\nCompany: " . $company_name;
        }
    }

    // ADD ACF FIELDS SUPPORT
    $acf_fields = $this->mxchat_get_acf_fields_for_post($post_id);
    $pdf_extracted_count = 0;
    $pdf_attachment_ids  = array();
    if (!empty($acf_fields)) {
        $acf_content_parts = array();

        foreach ($acf_fields as $field_name => $field_value) {
            $formatted_value = $this->mxchat_format_acf_field_value($field_value, $field_name, $post_id);

            if (!empty($formatted_value)) {
                // Both separators: a hyphenated ACF name should read as words.
                $field_label = ucwords(str_replace(['_', '-'], ' ', $field_name));
                $acf_content_parts[] = $field_label . ": " . $formatted_value;
            }

            // Walk this field's value tree for any PDF attachment references and
            // queue them for extraction — only when this caller's PDF option is on.
            if ($extract_acf_pdfs) {
                $this->mxchat_collect_pdf_attachment_ids_from_acf_value($field_value, $pdf_attachment_ids);
            }
        }

        if (!empty($acf_content_parts)) {
            $content .= "\n\n" . implode("\n", $acf_content_parts);
        }
    }

    // PDFs chosen in File fields inside ACF Blocks (plan fe91ec), after the post-meta ones,
    // under the same opt-in and size cap.
    if ($extract_acf_pdfs && !empty($acf_blocks['pdf_ids'])) {
        $pdf_attachment_ids = array_merge($pdf_attachment_ids, $acf_blocks['pdf_ids']);
    }

    // Extract text from each unique PDF found in ACF fields and append as a labeled section
    if ($extract_acf_pdfs && !empty($pdf_attachment_ids)) {
        $pdf_attachment_ids = array_unique(array_filter(array_map('intval', $pdf_attachment_ids)));
        $pdf_sections = array();
        foreach ($pdf_attachment_ids as $att_id) {
            $pdf_text = $this->mxchat_extract_pdf_text_by_attachment_id($att_id);
            if (!empty($pdf_text)) {
                $pdf_title = get_the_title($att_id);
                $pdf_url = wp_get_attachment_url($att_id);
                $header = 'PDF Attachment';
                if (!empty($pdf_title)) {
                    $header .= ': ' . $pdf_title;
                }
                if (!empty($pdf_url)) {
                    $header .= ' (' . $pdf_url . ')';
                }
                $pdf_sections[] = $header . "\n" . $pdf_text;
                $pdf_extracted_count++;
            }
        }
        if (!empty($pdf_sections)) {
            $content .= "\n\nAttached PDFs:\n" . implode("\n\n", $pdf_sections);
        }
    }

    // ADD CUSTOM POST META SUPPORT (whitelisted non-ACF meta fields)
    $custom_meta = $this->mxchat_get_whitelisted_post_meta($post_id);
    if (!empty($custom_meta)) {
        $meta_content_parts = array();

        foreach ($custom_meta as $meta_key => $meta_value) {
            // Convert meta key to readable label
            $meta_label = ucwords(str_replace(array('_', '-'), ' ', $meta_key));
            $meta_content_parts[] = $meta_label . ": " . $meta_value;
        }

        if (!empty($meta_content_parts)) {
            $content .= "\n\n" . implode("\n", $meta_content_parts);
        }
    }

    return array(
        'content'             => $content,
        'acf_fields_found'    => count($acf_fields) + $acf_blocks['count'],
        'pdf_extracted_count' => $pdf_extracted_count,
        'rendered_page'       => $rendered['report'],
        // M6: the same text with the saved body in place of the published page's text
        // (what this route wrote before 3.2.26), present only when the page's text was used.
        'content_without_page' => $rendered['used'] ? $head . $saved_body . substr($content, strlen($head) + strlen($body_text)) : null,
        // M6: whether the published page is (or, with 'read_page' => false, would be) read,
        // and whether the outcome of reading it is settled (see mxchat_rendered_page_body).
        'page_wanted'         => $rendered['wanted'],
        'page_settled'        => $rendered['settled'],
        // M6: words in the body and ACF Block text as indexed, the import list's count.
        'body_words'          => str_word_count($body_text) + ($acf_blocks['text'] !== '' ? str_word_count($acf_blocks['text']) : 0),
        // Plan 4e8976: the import list's excerpt, from the same text.
        'body_excerpt'        => $this->mxchat_indexed_excerpt($body_text, $acf_blocks['text']),
    );
}

/**
 * The import list's excerpt for a post whose text the import reads from its published page
 * (plan 4e8976): the first 20 words of the body and ACF Block text as indexed, the text the
 * row's word count is taken from, so the row never shows stale or run-together post_content.
 */
private function mxchat_indexed_excerpt($body, $blocks = '') {
    $text = trim((string) $body . ((string) $blocks !== '' ? "\n\n" . $blocks : ''));
    return wp_trim_words($text, 20, '...');
}

/**
 * A post's body text the way the post-fields assembler reads it (plans 735943, c26d40,
 * d99057), before the rendered-page fallback: text the page pulls in by reference (synced
 * patterns, WoodMart HTML Blocks) resolved by lookup, Divi 4 and WPBakery shortcode
 * attribute text read and WPBakery raw HTML dropped, shortcode tags removed with their
 * content kept, tags stripped (never the_content, which would run every shortcode),
 * entities decoded; plus the ACF Block field lines, which live in the block comments the
 * strip removes. A Bricks page's text comes from the builder's own data instead (3.2.31).
 * Shared by the assembler, the import list's word count and the count request (M6, 3.2.32).
 *
 * @param int    $post_id
 * @param string $raw_content post_content as the caller reads it.
 * @return array{body:string,acf_blocks:array,known:string,bricks:bool} 'known' is the body
 *         plus the ACF Block lines, the text the rendered-page fallback measures.
 */
private function mxchat_post_body_parts($post_id, $raw_content) {
    $parts  = $this->mxchat_post_body_text($raw_content);
    $bricks = $this->mxchat_bricks_page_text($post_id, $parts['body']);
    $parts['bricks'] = ($bricks !== '');
    if ($bricks !== '') {
        $parts['body']  = $bricks;
        $parts['known'] = $bricks . ($parts['acf_blocks']['text'] !== '' ? "\n\n" . $parts['acf_blocks']['text'] : '');
    }
    return $parts;
}

/**
 * Body text as the import reads it from post_content: inlined synced patterns, builder
 * shortcode text, then tags stripped and entities decoded, plus the ACF Block lines. The
 * Bricks-aware wrapper above is what the import and its word counts use.
 */
private function mxchat_post_body_text($raw_content) {
    $inlined_content = $this->mxchat_inline_referenced_content($raw_content);
    $clean_content   = $this->strip_shortcode_tags_preserve_content($this->mxchat_builder_shortcode_text($inlined_content));
    $body_text       = $this->mxchat_decode_entities_for_indexing(wp_strip_all_tags($clean_content));
    $acf_blocks      = $this->mxchat_acf_block_fields_text($inlined_content);
    return array(
        'body'       => $body_text,
        'acf_blocks' => $acf_blocks,
        'known'      => $body_text . ($acf_blocks['text'] !== '' ? "\n\n" . $acf_blocks['text'] : ''),
    );
}

/**
 * Text of a page built with Bricks, read from the builder's saved element tree
 * (_bricks_page_content_2) in page order (3.2.31). Text settings of each element
 * (headings, text, buttons, accordion and tab items, list items, icon boxes, pricing
 * tables...) are kept; style settings (keys starting with "_"), links, images, icons,
 * queries, forms and menus are not. A Post Content element brings in the post's own
 * body at its place, a Template element brings in that template's text (three levels
 * deep at most). Dynamic data tags such as {post_title} are dropped.
 *
 * Returns '' when the post has no Bricks data or is set back to the WordPress editor
 * (_bricks_editor_mode = wordpress), so every other page is read as before.
 *
 * Filter: mxchat_index_bricks_text( string $text, int $post_id ) to change or empty it.
 *
 * @param int    $post_id
 * @param string $post_body The post's body as read from post_content.
 * @param int    $depth     Template nesting level (internal).
 * @param array  $seen      Template ids already read (internal).
 * @return string
 */
private function mxchat_bricks_page_text($post_id, $post_body = '', $depth = 0, &$seen = null) {
    $post_id = (int) $post_id;
    if ($seen === null) {
        $seen = array();
    }
    if ($post_id <= 0 || $depth > 3 || isset($seen[$post_id])) {
        return '';
    }
    $seen[$post_id] = true;
    if ($depth === 0 && get_post_meta($post_id, '_bricks_editor_mode', true) === 'wordpress') {
        return '';
    }
    $elements = get_post_meta($post_id, '_bricks_page_content_2', true);
    if (is_string($elements) && $elements !== '') {
        $decoded  = json_decode($elements, true);
        $elements = is_array($decoded) ? $decoded : maybe_unserialize($elements);
    }
    if (!is_array($elements) || empty($elements)) {
        return '';
    }

    $by_id = array();
    $order = array();
    foreach ($elements as $el) {
        if (is_array($el) && isset($el['id']) && is_scalar($el['id'])) {
            $by_id[(string) $el['id']] = $el;
            $order[] = (string) $el['id'];
        }
    }
    $skip_elements = array('code', 'svg', 'icon', 'image', 'image-gallery', 'video', 'audio', 'map', 'map-leaflet',
        'divider', 'form', 'search', 'logo', 'nav-menu', 'nav-nested', 'offcanvas', 'toggle', 'breadcrumbs',
        'social-icons', 'facebook-page', 'instagram-feed', 'post-comments', 'post-navigation', 'post-meta',
        'post-sharing', 'related-posts', 'posts', 'pagination', 'sidebar', 'wordpress', 'back-to-top', 'filter-search',
        'filter-checkbox', 'filter-select', 'filter-radio', 'filter-range', 'filter-datepicker', 'filter-submit');
    $chunks  = array();
    $visited = array();
    $walk = function ($id) use (&$walk, &$by_id, &$visited, &$chunks, &$seen, $skip_elements, $post_body, $depth) {
        if (isset($visited[$id]) || !isset($by_id[$id])) {
            return;
        }
        $visited[$id] = true;
        $el       = $by_id[$id];
        $name     = isset($el['name']) && is_string($el['name']) ? $el['name'] : '';
        $settings = isset($el['settings']) && is_array($el['settings']) ? $el['settings'] : array();
        if ($name === 'post-content') {
            if (trim((string) $post_body) !== '') {
                $chunks[] = trim((string) $post_body);
            }
        } elseif ($name === 'template') {
            if (!empty($settings['template']) && is_numeric($settings['template'])) {
                $text = $this->mxchat_bricks_page_text((int) $settings['template'], $post_body, $depth + 1, $seen);
                if ($text !== '') {
                    $chunks[] = $text;
                }
            }
        } elseif ($name === 'shortcode') {
            if (!empty($settings['shortcode']) && is_string($settings['shortcode'])) {
                $text = $this->mxchat_bricks_clean_text($this->strip_shortcode_tags_preserve_content($settings['shortcode']));
                if ($text !== '') {
                    $chunks[] = $text;
                }
            }
        } elseif (!in_array($name, $skip_elements, true)) {
            $this->mxchat_bricks_collect_text($settings, $chunks);
        }
        if (!empty($el['children']) && is_array($el['children'])) {
            foreach ($el['children'] as $child) {
                if (is_scalar($child)) {
                    $walk((string) $child);
                }
            }
        }
    };
    foreach ($order as $id) {
        $parent = isset($by_id[$id]['parent']) ? $by_id[$id]['parent'] : 0;
        if (empty($parent) || !isset($by_id[(string) $parent])) {
            $walk($id);
        }
    }
    foreach ($order as $id) {
        $walk($id);
    }

    $out = array();
    foreach ($chunks as $chunk) {
        if ($chunk !== '' && (empty($out) || end($out) !== $chunk)) {
            $out[] = $chunk;
        }
    }
    $text = implode("\n\n", $out);
    if ($depth === 0) {
        /**
         * The text MxChat reads from a Bricks page's element data.
         *
         * @since 3.2.31
         * @param string $text    The page's text; '' leaves the page to the usual reading.
         * @param int    $post_id The post.
         */
        $text = (string) apply_filters('mxchat_index_bricks_text', $text, $post_id);
    }
    return trim($text);
}

/** Collect the text settings of one Bricks element, depth first (3.2.31). */
private function mxchat_bricks_collect_text($settings, array &$chunks) {
    static $text_keys = array('text', 'title', 'subtitle', 'content', 'description', 'meta', 'features',
        'caption', 'label', 'question', 'answer', 'heading', 'excerpt', 'prefix', 'suffix', 'price', 'countTo');
    static $skip_keys = array('link', 'image', 'icon', 'query', 'attributes', 'video', 'audio', 'map', 'css',
        'interactions', 'conditions', 'fields', 'items-query', 'hasLoop');
    foreach ($settings as $key => $value) {
        if (is_string($key) && ($key === '' || $key[0] === '_' || in_array($key, $skip_keys, true))) {
            continue;
        }
        if (is_array($value)) {
            $this->mxchat_bricks_collect_text($value, $chunks);
        } elseif (is_string($key) && in_array($key, $text_keys, true) && (is_string($value) || is_numeric($value))) {
            $text = $this->mxchat_bricks_clean_text((string) $value);
            if ($text !== '') {
                $chunks[] = $text;
            }
        }
    }
}

/** One Bricks text setting as plain text: dynamic tags dropped, block ends kept as line breaks (3.2.31). */
private function mxchat_bricks_clean_text($html) {
    $html = preg_replace('/\{[a-z][a-z0-9_]*(?::[^{}\n]*)?\}/i', '', (string) $html);
    $html = preg_replace('#(<br\s*/?>|</(?:p|div|li|h[1-6]|tr|blockquote)>)#i', "$1\n", (string) $html);
    $text = $this->mxchat_decode_entities_for_indexing(wp_strip_all_tags((string) $html, false));
    $text = preg_replace("/[ \t]+\n/", "\n", (string) $text);
    $text = preg_replace("/\n{3,}/", "\n\n", (string) $text);
    return trim((string) $text);
}

/**
 * The post meta that marks a post as made with a page builder whose text is not, or
 * not all, in post_content (plan c26d40). Returns the key found, or '' for none.
 *
 *   Breakdance            _breakdance_data         element tree (JSON)
 *   Oxygen 6              _oxygen_data             element tree (JSON)
 *   Oxygen classic 2-3    ct_builder_shortcodes    ct_* shortcodes
 *   Oxygen classic 4      ct_builder_json          element tree (JSON)
 *   Bricks                _bricks_page_content_2   element array; post_content keeps
 *                                                  whatever the page held before Bricks
 *   Divi 4 and Divi 5     _et_pb_use_builder = on  shortcodes / divi/* block comments
 *   WPBakery              _wpb_vc_js_status = true
 *   Beaver Builder        _fl_builder_enabled
 *   Elementor             _elementor_edit_mode = builder
 *
 * @param int $post_id
 * @return string
 */
private function mxchat_page_builder_marker($post_id) {
    $markers = array(
        '_breakdance_data'       => null,
        '_oxygen_data'           => null,
        'ct_builder_shortcodes'  => null,
        'ct_builder_json'        => null,
        '_bricks_page_content_2' => null,
        '_et_pb_use_builder'     => 'on',
        '_wpb_vc_js_status'      => 'true',
        '_fl_builder_enabled'    => null,
        '_elementor_edit_mode'   => 'builder',
    );
    foreach ($markers as $key => $want) {
        $value = get_post_meta($post_id, $key, true);
        if ($want === null ? !empty($value) : (is_string($value) && $value === $want)) {
            return $key;
        }
    }
    return '';
}

/**
 * Rendered-page fallback for the post-fields assembler (plan c26d40).
 *
 * The assembler reads post_content. Breakdance, Oxygen, Bricks and Divi 5 keep a page's
 * text in post meta or in block comments instead, so such a page used to be stored as
 * its title alone (or, for Bricks, the text it had before the builder). When the post is
 * marked by mxchat_page_builder_marker(), or when the text read so far (the body plus the
 * ACF Block lines of plan d99057, which always come first) is still under 200 characters,
 * the published page is fetched and read the way the URL importer reads a page
 * (mxchat_extract_main_content, then mxchat_sanitize_content_for_api). Its text replaces
 * the body only when it is clearly longer: by more than 20 characters and more than 10%,
 * so a page whose rendered text differs only in typography keeps today's entry. A short
 * product description is normal (the product lines carry the facts), so products are
 * fetched only when a builder marks them.
 *
 * Only a published, publicly viewable post with no password is fetched, and anonymously,
 * so the text read is what a visitor reads. Any failure (loopback blocked, a 4xx/5xx
 * answer, a redirect to another address, no readable text) keeps today's text, and the
 * report says why.
 *
 * Filter: mxchat_index_use_rendered_page( bool $use, int $post_id, WP_Post $post )
 *   Return true to read the published page for any post (it must still be published,
 *   public and without a password), false never to read it. The "clearly longer" rule
 *   still decides whether the page's text is used.
 *
 * @param WP_Post $post
 * @param string  $known The text read without the page: the body plus ACF Block lines.
 * @param bool    $fetch False (M6): only say whether the page would be read ('wanted').
 * @return array{used:bool,text:string,report:array|null,wanted:bool,settled:bool} 'settled' (M6):
 *         the page was read, or answered in a way a second read would repeat (a redirect, not
 *         HTML, no readable text, a 4xx other than 429); false after a connection failure,
 *         a 5xx or a 429, which can pass.
 */
private function mxchat_rendered_page_body($post, $known, $fetch = true) {
    $out = array('used' => false, 'text' => '', 'report' => null, 'wanted' => false, 'settled' => false);
    if (!($post instanceof WP_Post)) {
        return $out;
    }
    $post_id   = (int) $post->ID;
    $known_len = mb_strlen($this->mxchat_rendered_norm($known), 'UTF-8');
    if (!$this->mxchat_rendered_page_wanted($post, $known_len)) {
        return $out;
    }
    $out['wanted'] = true;
    if (!$fetch) {
        return $out;
    }

    if (is_array($this->rendered_page_memo) && isset($this->rendered_page_memo[$post_id])) {
        $fetched = $this->rendered_page_memo[$post_id];
    } else {
        $fetched = $this->mxchat_fetch_rendered_page($post);
        if (is_array($this->rendered_page_memo)) {
            $this->rendered_page_memo[$post_id] = $fetched;
        }
    }
    $out['settled'] = empty($fetched['passing']);
    if ($fetched['text'] === '') {
        $out['report'] = array('used' => false, 'note' => $fetched['note']);
        return $out;
    }

    $page_len = mb_strlen($this->mxchat_rendered_norm($fetched['text']), 'UTF-8');
    if ($page_len > $known_len + max(20, (int) ceil($known_len * 0.1))) {
        $out['used']   = true;
        $out['text']   = $fetched['text'];
        $out['report'] = array('used' => true, 'note' => __('text read from the published page', 'mxchat'));
    } else {
        $out['report'] = array('used' => false, 'note' => __('the published page has no more text than the saved content', 'mxchat'));
    }
    return $out;
}

/**
 * Whether the rendered-page fallback reads this post's published page (plan c26d40): a
 * page-builder page, or a body (with its ACF Block lines) under 200 characters that is not
 * a product, as the mxchat_index_use_rendered_page filter leaves it, and only for a
 * published, publicly viewable post without a password. Fetches nothing.
 *
 * @param WP_Post $post
 * @param int     $known_len Length of the text read without the page, whitespace collapsed.
 * @return bool
 */
private function mxchat_rendered_page_wanted($post, $known_len) {
    $post_id = (int) $post->ID;
    $want    = $this->mxchat_page_builder_marker($post_id) !== ''
        || ($known_len < 200 && $post->post_type !== 'product');

    /**
     * Whether the knowledge base reads this post's published page for its text.
     *
     * @since 3.2.26
     * @param bool    $use     Default: true for a page-builder page or a body under 200 characters.
     * @param int     $post_id The post.
     * @param WP_Post $post    The post being indexed.
     */
    $want = (bool) apply_filters('mxchat_index_use_rendered_page', $want, $post_id, $post);
    if (!$want) {
        return false;
    }
    return !($post->post_status !== 'publish' || (string) $post->post_password !== '' || $post->post_type === 'attachment'
        || (function_exists('is_post_publicly_viewable') && !is_post_publicly_viewable($post)));
}

/**
 * On the request the rendered-page fallback makes (mxchat_index_fetch argument plus the
 * X-MxChat-Index header, plan c26d40), tell page caches not to store the response.
 * DONOTCACHEPAGE is honoured by WP Super Cache, W3 Total Cache, WP Rocket and LiteSpeed
 * Cache. Changes nothing on any other request.
 */
public function mxchat_rendered_fetch_no_cache() {
    if (!isset($_GET['mxchat_index_fetch']) || empty($_SERVER['HTTP_X_MXCHAT_INDEX'])) {
        return;
    }
    if (!defined('DONOTCACHEPAGE')) {
        define('DONOTCACHEPAGE', true);
    }
    if (!headers_sent()) {
        nocache_headers();
    }
}

/** Whitespace collapsed to single spaces, for comparing lengths of text read two ways. */
private function mxchat_rendered_norm($text) {
    $text = (string) $text;
    $norm = preg_replace('/\s+/u', ' ', $text);
    if ($norm === null) {
        $norm = preg_replace('/\s+/', ' ', $text);
    }
    return trim((string) $norm);
}

/**
 * Fetch a post's published page as an anonymous visitor and return its main text (plan
 * c26d40). The request carries a cache-busting query argument (mxchat_index_fetch) so a
 * page cache serves the current page, and an X-MxChat-Index header a site can recognise.
 * Connecting is capped at 3 seconds (a blocked loopback fails fast) and the whole request
 * at 10, so a save or a one-post import request stays well inside PHP's time limit.
 *
 * @param WP_Post $post
 * @return array{text:string,note:string,passing?:bool} Text '' with a note saying why on any
 *         failure; 'passing' (M6) true for a failure a later read may not repeat (no answer,
 *         HTTP 5xx or 429).
 */
private function mxchat_fetch_rendered_page($post) {
    $permalink = get_permalink($post);
    if (!is_string($permalink) || !preg_match('#^https?://#i', $permalink)) {
        return array('text' => '', 'note' => __('the page has no address to read', 'mxchat'));
    }
    $url = add_query_arg('mxchat_index_fetch', (string) time(), $permalink);

    $connect = function ($handle, $request, $request_url) use ($url) {
        if ($request_url === $url && defined('CURLOPT_CONNECTTIMEOUT')) {
            curl_setopt($handle, CURLOPT_CONNECTTIMEOUT, 3);
        }
    };
    add_action('http_api_curl', $connect, 10, 3);
    $response = wp_remote_get($url, array(
        'timeout'     => 10,
        'redirection' => 3,
        'sslverify'   => apply_filters('https_local_ssl_verify', false),
        'user-agent'  => function_exists('mxchat_ingest_user_agent') ? mxchat_ingest_user_agent() : 'MxChat',
        'headers'     => array(
            'Accept'         => 'text/html,application/xhtml+xml',
            'Cache-Control'  => 'no-cache',
            'Pragma'         => 'no-cache',
            'X-MxChat-Index' => '1',
        ),
    ));
    remove_action('http_api_curl', $connect, 10);

    if (is_wp_error($response)) {
        /* translators: %s: the error the request returned */
        return array('text' => '', 'note' => sprintf(__('the published page could not be read (%s), so the saved content was used', 'mxchat'), $response->get_error_message()), 'passing' => true);
    }
    $code = (int) wp_remote_retrieve_response_code($response);
    if ($code !== 200) {
        /* translators: %d: HTTP status code */
        return array('text' => '', 'note' => sprintf(__('the published page answered HTTP %d, so the saved content was used', 'mxchat'), $code), 'passing' => ($code >= 500 || $code === 429));
    }
    // A page that sends an anonymous visitor somewhere else (a login page, a members-only
    // notice) is not this page's text.
    $final = '';
    if (isset($response['http_response']) && is_object($response['http_response']) && method_exists($response['http_response'], 'get_response_object')) {
        $raw = $response['http_response']->get_response_object();
        if (is_object($raw) && isset($raw->url)) {
            $final = (string) $raw->url;
        }
    }
    if ($final !== '' && untrailingslashit((string) wp_parse_url($final, PHP_URL_PATH)) !== untrailingslashit((string) wp_parse_url($permalink, PHP_URL_PATH))) {
        return array('text' => '', 'note' => __('the published page sends visitors to another address, so the saved content was used', 'mxchat'));
    }
    $type = (string) wp_remote_retrieve_header($response, 'content-type');
    if ($type !== '' && stripos($type, 'html') === false) {
        return array('text' => '', 'note' => __('the published page is not an HTML page, so the saved content was used', 'mxchat'));
    }

    $main = (string) $this->mxchat_extract_main_content(wp_remote_retrieve_body($response));
    // Builder markup rarely puts one element per line, and the tag strip would join the
    // words of neighbouring elements: end every block element with a line break first.
    $broken = preg_replace('#(</(?:p|div|h[1-6]|li|section|article|blockquote|figcaption|td|th|tr|dd|dt|pre|address|button)>|<br\s*/?>)#i', "$1\n", $main);
    $text   = $this->mxchat_sanitize_content_for_api(is_string($broken) ? $broken : $main);
    $text   = trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
    if ($text === '') {
        return array('text' => '', 'note' => __('the published page has no readable text, so the saved content was used', 'mxchat'));
    }
    return array('text' => $text, 'note' => '');
}

/**
 * Divi 4 and WPBakery text held in shortcode attributes (plan c26d40). Headings, blurb
 * titles, button labels and tab titles live in an attribute of the module's opening tag
 * (title, heading, text, button_text, content), and the shortcode strip removed them with
 * the tag. Each et_pb_* / vc_* opening tag is replaced by those attribute values, one per
 * line, in the order the tag lists them, with each builder's attribute encoding undone
 * (Divi: %22 %91 %93; WPBakery: `{` `}` ``). WPBakery raw HTML and raw JS blocks are
 * base64 payloads that read as noise, and are dropped. Content with no et_pb_ or vc_
 * shortcode is returned unchanged, byte for byte.
 *
 * @param string $content post_content with references inlined.
 * @return string
 */
private function mxchat_builder_shortcode_text($content) {
    if (!is_string($content) || (strpos($content, '[et_pb_') === false && strpos($content, '[vc_') === false)) {
        return $content;
    }
    $out = preg_replace('/\[(vc_raw_html|vc_raw_js)\b[^\]]*\].*?\[\/\1\]/s', '', $content);
    $out = is_string($out) ? $out : $content;

    $keys = array('title', 'heading', 'text', 'button_text', 'content');
    $read = preg_replace_callback('/\[((?:et_pb|vc)_[A-Za-z0-9_-]+)(\s[^\]]*)?\]/', function ($m) use ($keys) {
        $raw = isset($m[2]) ? trim(rtrim(trim($m[2]), '/')) : '';
        if ($raw === '') {
            return $m[0];
        }
        $atts = shortcode_parse_atts($raw);
        if (!is_array($atts)) {
            return $m[0];
        }
        $lines = array();
        foreach ($atts as $name => $value) {
            if (!is_string($name) || !in_array(strtolower($name), $keys, true) || !is_string($value)) {
                continue;
            }
            $value = str_replace(array('%22', '%91', '%93'), array('"', '[', ']'), $value);
            $value = str_replace(array('`{`', '`}`', '``'), array('[', ']', '"'), $value);
            $value = trim(wp_strip_all_tags($value));
            if ($value === '' || is_numeric($value) || preg_match('#^(?:https?:)?//#i', $value)
                || in_array(strtolower($value), array('on', 'off', 'yes', 'no', 'true', 'false'), true)) {
                continue;
            }
            $lines[] = $value;
        }
        return $lines ? "\n" . implode("\n", $lines) . "\n" : $m[0];
    }, $out);
    return is_string($read) ? $read : $out;
}

/**
 * Shared WC-object product assembler (plan a3d60c) — the ONE body behind the two
 * WooCommerce-object ingestion paths: the auto-sync product writer
 * (mxchat_store_product_embedding) and the URL/sitemap product import
 * (mxchat_extract_woocommerce_product_content). Assembles from the WC_Product,
 * the authoritative source for product rows (scope decision on the plan).
 */
private function mxchat_prepare_product_content_for_indexing($product) {
    $title = $product->get_name();
    $description = $product->get_description();
    $short_description = $product->get_short_description();

    // Format content consistently
    $content = $title . "\n\n";

    if (!empty($short_description)) {
        $content .= "Short Description: " . wp_strip_all_tags($short_description) . "\n\n";
    }

    if (!empty($description)) {
        $content .= wp_strip_all_tags($description) . "\n\n";
    }

    $content .= $this->mxchat_woo_product_summary_lines($product);
    $content .= $this->mxchat_woo_custom_tabs_text($product->get_id());

    return $content;
}

/**
 * Pricing + SKU + categories + tags lines for a product — shared by both assembler kinds
 * (the post-fields product enrichment and the WC-object assembler).
 */
private function mxchat_woo_product_summary_lines($product) {
    // Add pricing information (base-currency pinned — see mxchat_product_price_lines)
    $lines = $this->mxchat_product_price_lines($product);

    $sku = $product->get_sku();
    if (!empty($sku)) {
        $lines .= "SKU: " . $sku . "\n";
    }

    // Get product categories
    $categories = wp_get_post_terms($product->get_id(), 'product_cat', array('fields' => 'names'));
    if (!empty($categories) && !is_wp_error($categories)) {
        $lines .= "Categories: " . implode(', ', $categories) . "\n";
    }

    // Product tags (plan 799cc4). A store's tags often carry the words a
    // visitor asks with ("vegan", "gift") and none of them are in the
    // description. No line at all when the product has no tags.
    $tags = wp_get_post_terms($product->get_id(), 'product_tag', array('fields' => 'names'));
    if (!empty($tags) && !is_wp_error($tags)) {
        $lines .= "Tags: " . $this->mxchat_decode_entities_for_indexing(implode(', ', $tags)) . "\n";
    }

    return $lines;
}

/**
 * Custom Product Tabs text (supports "Custom Product Tabs for WooCommerce" by
 * Code Parrots) — direct tabs plus applied reusable/saved tabs. The ONE copy of
 * the yikes_woo logic; three sites carried byte-identical clones before a3d60c.
 */
private function mxchat_woo_custom_tabs_text($product_id) {
    $text = '';

    $custom_tabs = get_post_meta($product_id, 'yikes_woo_products_tabs', true);
    if (!empty($custom_tabs) && is_array($custom_tabs)) {
        foreach ($custom_tabs as $tab) {
            $tab_title = isset($tab['title']) ? $tab['title'] : (isset($tab['tab_title']) ? $tab['tab_title'] : '');
            $tab_content = isset($tab['content']) ? $tab['content'] : '';

            if (!empty($tab_title) && !empty($tab_content)) {
                $text .= "\n" . $tab_title . ": " . wp_strip_all_tags($tab_content) . "\n";
            }
        }
    }

    // Also check for reusable/saved tabs applied to this product
    $applied_saved_tabs = get_post_meta($product_id, 'yikes_woo_reusable_products_tabs_applied', true);
    if (!empty($applied_saved_tabs) && is_array($applied_saved_tabs)) {
        $saved_tabs = get_option('yikes_woo_reusable_products_tabs', array());
        if (!empty($saved_tabs) && is_array($saved_tabs)) {
            foreach ($applied_saved_tabs as $saved_tab_id) {
                if (isset($saved_tabs[$saved_tab_id])) {
                    $tab = $saved_tabs[$saved_tab_id];
                    $tab_title = isset($tab['title']) ? $tab['title'] : (isset($tab['tab_title']) ? $tab['tab_title'] : '');
                    $tab_content = isset($tab['content']) ? $tab['content'] : '';

                    if (!empty($tab_title) && !empty($tab_content)) {
                        $text .= "\n" . $tab_title . ": " . wp_strip_all_tags($tab_content) . "\n";
                    }
                }
            }
        }
    }

    return $text;
}

/**
 * Store the post status and URL before update to detect status transitions
 * This runs before the post is actually updated in the database
 */
public function mxchat_store_pre_update_status($post_id, $data) {
    // Core is inside wp_insert_post's update branch, so a post_updated WILL fire later
    // this request and can consume the arrival-edge guard (plan a664f3).
    $this->pending_post_update[$post_id] = true;

    // Get the current post from database (before update)
    $current_post = get_post($post_id);
    
    if ($current_post) {
        // Store the current status temporarily
        $status_key = 'mxchat_prev_status_' . $post_id;
        set_transient($status_key, $current_post->post_status, HOUR_IN_SECONDS);
        
        // If the post is currently published, also store its URL
        if ($current_post->post_status === 'publish') {
            $url_key = 'mxchat_prev_url_' . $post_id;
            $current_url = get_permalink($post_id);
            set_transient($url_key, $current_url, HOUR_IN_SECONDS);
        }
    }
}

/**
 * Whether auto-sync is enabled for a post type (mirrors the checks used by the
 * update/delete handlers; kept as one helper so new call sites cannot drift).
 */
private function mxchat_is_auto_sync_enabled($post_type) {
    if ($post_type === 'post') {
        return get_option('mxchat_auto_sync_posts') === '1';
    }
    if ($post_type === 'page') {
        return get_option('mxchat_auto_sync_pages') === '1';
    }
    return get_option('mxchat_auto_sync_' . $post_type) === '1';
}

/**
 * A synced pattern was saved: re-sync the pages that use it (plan 3f95de).
 *
 * Since 3.2.25 a page's entry carries the text of the synced patterns it references
 * (plan 735943), but Auto-Sync keys on the saved post and a pattern is its own wp_block
 * post with no Auto-Sync switch, so editing the pattern left every such entry on the old
 * text until each page was saved or imported again. Hooked to post_updated.
 *
 * Nothing happens unless the pattern is published and its post_content changed, or it
 * has just been published: the import reads no draft pattern, and a save that leaves the
 * text alone changes no page's entry. The pages (Auto-Sync on for their post type,
 * published, deduplicated, capped) are found and re-synced by a single-event cron
 * (mxchat_pattern_resync) in batches (M6, mxchat_run_pattern_resync_batch; since plan
 * 171aa2 it looks for them too), so the pattern editor's save stays fast and no cron
 * request runs long. Each goes through mxchat_index_published_post(), the routine a save
 * of the page runs, so each entry is what that save would write. On a small site a
 * pattern used by a handful of pages (mxchat_pattern_resync_inline_max, default 5) is
 * re-synced at shutdown of this request instead.
 *
 * @param int     $pattern_id
 * @param WP_Post $post_after
 * @param WP_Post $post_before
 */
public function mxchat_handle_pattern_update($pattern_id, $post_after, $post_before) {
    if (!($post_after instanceof WP_Post) || $post_after->post_type !== 'wp_block') {
        return;
    }
    if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || wp_is_post_revision($pattern_id)) {
        return;
    }
    if ($post_after->post_status !== 'publish') {
        return;
    }
    $was_published = ($post_before instanceof WP_Post) && $post_before->post_status === 'publish';
    if ($was_published && (string) $post_before->post_content === (string) $post_after->post_content) {
        return;
    }

    $this->mxchat_queue_pattern_resync((int) $pattern_id);
}

/**
 * A published synced pattern was unpublished, made private or trashed (plan 63a2e8): the
 * import reads only published patterns, so the pages that use it are re-synced without its
 * text, through the same routes an edit takes. Hooked to transition_post_status, which core
 * fires for wp_update_post, wp_trash_post and direct status changes alike.
 *
 * @param string  $new_status
 * @param string  $old_status
 * @param WP_Post $post
 */
public function mxchat_handle_pattern_unpublish($new_status, $old_status, $post) {
    if (!($post instanceof WP_Post) || $post->post_type !== 'wp_block' || $old_status !== 'publish' || $new_status === 'publish') {
        return;
    }
    if (wp_is_post_revision($post->ID)) {
        return;
    }
    $this->mxchat_queue_pattern_resync((int) $post->ID);
}

/**
 * A published synced pattern is about to be deleted outright (plan 63a2e8; a force delete
 * fires no post_updated and no status change). Hooked to before_delete_post: the pages are
 * looked up now, while the pattern still exists, and re-synced after the delete (at shutdown,
 * or by the cron job written here), when the import no longer finds the pattern.
 *
 * @param int          $post_id
 * @param WP_Post|null $post
 */
public function mxchat_handle_pattern_delete($post_id, $post = null) {
    $post = ($post instanceof WP_Post) ? $post : get_post($post_id);
    if (!($post instanceof WP_Post) || $post->post_type !== 'wp_block' || $post->post_status !== 'publish') {
        return;
    }
    $this->mxchat_queue_pattern_resync((int) $post->ID, true);
}

/**
 * Re-sync the pages that use a synced pattern (plan 3f95de; shared by the edit, unpublish and
 * delete hooks since plan 63a2e8): a handful inline at shutdown, more through the cron job.
 *
 * Since plan 171aa2 the save does not look for the pages. Finding them reads the content of every
 * published post, which on a large site took seconds and a lot of memory inside the save, so the
 * save writes a job with no pages in it yet plus one event, and the first cron batch looks. Two
 * cases are still settled right here:
 *   - a small site (PATTERN_RESYNC_INLINE_POSTS), where a COUNT on the same LIKE says whether
 *     only a handful of pages can be involved: those are re-synced at shutdown, as before;
 *   - a delete, which captures the pages while the pattern still exists.
 * On a larger site the job and its event are in place when the save ends, and shutdown gets half a
 * second to find out that only a handful of pages use the pattern (mxchat_pattern_resync_try): then
 * they are re-synced there and the event is not needed, so a site whose WP-Cron does not run keeps
 * them up to date too.
 *
 * @param int  $pattern_id
 * @param bool $deleting   True from before_delete_post.
 */
private function mxchat_queue_pattern_resync($pattern_id, $deleting = false) {
    $pattern_id = (int) $pattern_id;
    $types      = $this->mxchat_pattern_user_types();
    $cap        = max(0, (int) apply_filters('mxchat_pattern_resync_cap', 50, $pattern_id));
    if ($pattern_id <= 0 || $cap === 0 || empty($types)) {
        return;
    }
    $inline_max = max(0, (int) apply_filters('mxchat_pattern_resync_inline_max', 5, $pattern_id));

    $search = null;
    if ($deleting) {
        // Ids only. With a type that keeps imported entries up to date only, the knowledge base
        // is not asked here (that can be one request to the vector store per page): every user
        // is captured and the cron batch sorts them out.
        $search = $this->mxchat_pattern_search_new();
        $search['unchecked'] = in_array(true, $types, true);
        while (!$search['done']) {
            $this->mxchat_pattern_search_chunk($pattern_id, $search, $cap);
        }
        $users = count($search['ids']);
    } else {
        $users = $inline_max > 0 ? $this->mxchat_pattern_users_count($pattern_id, $types) : null;
    }
    if ($users === 0) {
        return;
    }

    // The cap counts pages that will be written: unchecked users are only counted whole.
    $unchecked = $search !== null && $search['unchecked'];
    $handful   = $users !== null && ($unchecked ? $users <= min($cap, $inline_max) : min($users, $cap) <= $inline_max);
    unset($this->pattern_resync_queue[$pattern_id], $this->pattern_resync_captured[$pattern_id], $this->pattern_resync_look[$pattern_id]);
    if (!$handful) {
        // A later edit replaces the job: every page is written again with the newest text.
        if ($search !== null && !$unchecked) {
            $this->mxchat_pattern_resync_job_start($pattern_id, $this->mxchat_pattern_search_found($search, $cap));
        } else {
            $job = $this->mxchat_pattern_resync_job_start($pattern_id, null, $search !== null ? $search['ids'] : null);
        }
        // Looked at again at shutdown: the event waits a little, so that both are not at it at once.
        $look = $users === null && $inline_max > 0;
        $this->mxchat_pattern_resync_schedule($pattern_id, $look ? 30 : 0);
        if (!$look) {
            return;
        }
        $this->pattern_resync_look[$pattern_id] = array($job['rev'], $this->index_seq);
    } else {
        // The latest change wins: a page written between two edits of the pattern in one
        // request holds the first edit's text, so it is written again.
        $this->pattern_resync_queue[$pattern_id] = $this->index_seq;
        if ($search !== null) {
            $this->pattern_resync_captured[$pattern_id] = array_slice($search['ids'], 0, $cap);
        }
    }
    if (!$this->pattern_resync_hooked) {
        $this->pattern_resync_hooked = true;
        add_action('shutdown', array($this, 'mxchat_run_pattern_resync_queue'));
    }
}

/**
 * Shutdown: re-sync the pages of every synced pattern queued this request (plan 3f95de).
 */
public function mxchat_run_pattern_resync_queue() {
    $queue    = $this->pattern_resync_queue;
    $captured = $this->pattern_resync_captured;
    $look     = $this->pattern_resync_look;
    $this->pattern_resync_queue    = array();
    $this->pattern_resync_captured = array();
    $this->pattern_resync_look     = array();
    foreach ($queue as $pattern_id => $since) {
        $this->mxchat_resync_pattern_users((int) $pattern_id, (int) $since, isset($captured[$pattern_id]) ? $captured[$pattern_id] : null);
    }
    $until = microtime(true) + self::PATTERN_LOOK_SECONDS;
    foreach ($look as $pattern_id => $change) {
        $this->mxchat_pattern_resync_try((int) $pattern_id, (string) $change[0], (int) $change[1], $until);
    }
}

/**
 * Shutdown, large site (plan 171aa2): re-sync the pattern's pages right here when a short look shows
 * there is only a handful of them, then take the job and its event away. In any other case, and when
 * a newer edit has written another job, everything is left to the event.
 */
private function mxchat_pattern_resync_try($pattern_id, $rev, $since, $until) {
    $ids = $this->mxchat_pattern_users_quick($pattern_id, $until);
    if ($ids === null) {
        return;
    }
    $job = $this->mxchat_pattern_resync_job_get($pattern_id);
    if ($job === null || $job['rev'] !== $rev) {
        return; // the event was quicker, or the pattern was changed again
    }
    if (!empty($ids)) {
        $this->mxchat_resync_pattern_users($pattern_id, $since, $ids);
        $job = $this->mxchat_pattern_resync_job_get($pattern_id);
        if ($job === null || $job['rev'] !== $rev) {
            return;
        }
    }
    delete_option(self::PATTERN_RESYNC_JOB . $pattern_id);
    wp_clear_scheduled_hook('mxchat_pattern_resync', array($pattern_id));
}

/**
 * The pages that use a synced pattern, when that can be told quickly and there is only a handful of
 * them (plan 171aa2); null otherwise. The LIKE is run by the database over PATTERN_LOOK_SLICE posts
 * at a time, taken off the type, status and date index, and the clock is read before every slice.
 * Candidates are confirmed as they come (the LIKE also finds longer ids), so the first page too many
 * ends it, which for a pattern many pages use is in the first slice; past PATTERN_LOOK_CANDIDATES of
 * them there is no quick answer either. No post is loaded: their content is read directly, about
 * PATTERN_SEARCH_BYTES at a time.
 *
 * @return int[]|null
 */
private function mxchat_pattern_users_quick($pattern_id, $until) {
    global $wpdb;
    $types = array_keys($this->mxchat_pattern_user_types());
    $cap   = max(0, (int) apply_filters('mxchat_pattern_resync_cap', 50, $pattern_id));
    $most  = max(0, (int) apply_filters('mxchat_pattern_resync_inline_max', 5, $pattern_id));
    if (empty($types) || $cap === 0 || $most === 0 || microtime(true) >= $until) {
        return null;
    }
    // The patterns themselves are few on almost every site; where they are not, no quick answer.
    $patterns = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM (SELECT ID FROM {$wpdb->posts} WHERE post_type = 'wp_block' AND post_status = 'publish' LIMIT %d) few",
        self::PATTERN_RESYNC_INLINE_POSTS + 1
    ));
    if ($patterns > self::PATTERN_RESYNC_INLINE_POSTS || $wpdb->last_error !== '') {
        return null;
    }
    $shapes  = $this->mxchat_reference_shapes();
    $targets = $this->mxchat_pattern_targets($pattern_id, $shapes);
    list($where, $params) = $this->mxchat_pattern_reference_where($targets, $shapes);
    $ids    = array();
    $looked = 0;
    foreach ($types as $type) {
        $date = null;
        $last = 0;
        do {
            if (microtime(true) >= $until) {
                return null;
            }
            $after = $date === null ? '' : $wpdb->prepare(' AND post_date >= %s AND (post_date > %s OR ID > %d)', $date, $date, $last);
            $slice = $wpdb->get_results($wpdb->prepare(
                "SELECT ID, post_date FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish'",
                $type
            ) . $after . ' ORDER BY post_date ASC, ID ASC LIMIT ' . self::PATTERN_LOOK_SLICE);
            // A query the database refused is not "no page": then the event looks.
            if (!is_array($slice) || $wpdb->last_error !== '') {
                return null;
            }
            if (empty($slice)) {
                break;
            }
            $end   = end($slice);
            $date  = $end->post_date;
            $last  = (int) $end->ID;
            $found = $wpdb->get_results($wpdb->prepare(
                "SELECT ID, LENGTH(post_content) AS content_bytes FROM {$wpdb->posts} WHERE ID IN (" . implode(',', array_map('intval', wp_list_pluck($slice, 'ID'))) . ") AND ({$where})",
                $params
            ));
            if (!is_array($found) || $wpdb->last_error !== '') {
                return null;
            }
            for ($i = 0; $i < count($found); $i += count($group)) {
                $group    = $this->mxchat_pattern_content_group($found, $i);
                $contents = $this->mxchat_pattern_contents($group);
                foreach ($group as $id) {
                    if (!isset($contents[$id])) {
                        return null;
                    }
                    if ($this->mxchat_content_uses($contents[$id], $id, $targets, $shapes)) {
                        $ids[] = $id;
                    }
                    if (count($ids) > $most || ++$looked > self::PATTERN_LOOK_CANDIDATES) {
                        return null;
                    }
                }
            }
        } while (count($slice) === self::PATTERN_LOOK_SLICE);
    }
    sort($ids);
    return array_slice($ids, 0, $cap);
}

/** Option prefix of a synced pattern's cron re-sync job (M6); the pattern id follows. */
const PATTERN_RESYNC_JOB = 'mxchat_pattern_resync_job_';

/** Seconds after which a request's pattern re-sync batches start no further page (M6). */
const PATTERN_RESYNC_SECONDS = 15;

/** Published posts of the synced types up to which a save may count a pattern's users (plan 171aa2). */
const PATTERN_RESYNC_INLINE_POSTS = 300;

/** Seconds shutdown may look for the pages of the patterns a request changed on a large site (plan 171aa2). */
const PATTERN_LOOK_SECONDS = 0.5;

/** Posts that look takes at a time (plan 171aa2). */
const PATTERN_LOOK_SLICE = 50;

/** Candidates that look reads the content of, over all slices (plan 171aa2). */
const PATTERN_LOOK_CANDIDATES = 30;

/** Candidates the search for a pattern's users takes at a time (plan 171aa2). */
const PATTERN_SEARCH_CHUNK = 100;

/** Bytes of post content that search holds in memory at a time, one post at least (plan 171aa2). */
const PATTERN_SEARCH_BYTES = 1048576;

/**
 * The cron route of the synced-pattern re-sync, one batch per event (M6).
 *
 * The save that changed the pattern wrote a job: a revision and, on a delete, the pages that use
 * it. An edit leaves the pages out and the first event looks for them (plan 171aa2,
 * mxchat_pattern_resync_search; at most mxchat_pattern_resync_cap, default 50). Each event re-syncs the next pages
 * of the job, at most mxchat_pattern_resync_batch (default 10) and only while the request has
 * spent under PATTERN_RESYNC_SECONDS on these batches, so a cron request stays well inside a
 * 30 second time limit (one tiny page costs about 0.7 s on InstaWP: a page read and an
 * embedding request). The next event is scheduled before the first page is written, and each
 * page leaves the job as soon as it is written, so a request stopped part-way (a host time
 * limit, a fatal error) leaves its unwritten pages in the job with an event to finish them.
 * The last batch deletes the job and that event. One event per pattern: the save, and each
 * batch, schedule only when none is waiting.
 *
 * An event with no job (written by a request that stopped before the job, or run by hand)
 * takes the pages as they are now.
 *
 * @param int $pattern_id
 * @return int Pages re-synced by this batch.
 */
public function mxchat_run_pattern_resync_batch($pattern_id) {
    $pattern_id = (int) $pattern_id;
    if ($pattern_id <= 0) {
        return 0;
    }
    $job = $this->mxchat_pattern_resync_job_get($pattern_id);
    if ($job === null) {
        $job = $this->mxchat_pattern_resync_job_start($pattern_id, null);
    }
    if ($this->pattern_resync_until === null) {
        $this->pattern_resync_until = microtime(true) + self::PATTERN_RESYNC_SECONDS;
    }
    $batch = max(1, (int) apply_filters('mxchat_pattern_resync_batch', 10, $pattern_id));

    // Before any page is written: the rest of the job already has its event.
    $this->mxchat_pattern_resync_schedule($pattern_id);

    if ($job['ids'] === null) {
        $job = $this->mxchat_pattern_resync_search($pattern_id, $job);
        // Null: no page uses the pattern, or a newer edit wrote a new job. No ids yet, or no time
        // left for a page: the event scheduled above carries on.
        if ($job === null || $job['ids'] === null || microtime(true) >= $this->pattern_resync_until) {
            return 0;
        }
    }

    $synced  = 0;
    $written = 0;
    $current = true;
    foreach (array_slice($job['ids'], 0, $batch) as $post_id) {
        if ($written > 0 && microtime(true) >= $this->pattern_resync_until) {
            break;
        }
        if ($this->mxchat_resync_pattern_user((int) $post_id)) {
            $synced++;
        }
        $written++;
        // The page leaves the job now. A newer edit wrote a new job (a new revision) with
        // every page in it: that job is left as it is and its event carries on.
        $now = $this->mxchat_pattern_resync_job_get($pattern_id);
        if ($now === null || $now['rev'] !== $job['rev']) {
            $current = false;
            break;
        }
        $now['ids'] = array_values(array_diff($now['ids'], array((int) $post_id)));
        update_option(self::PATTERN_RESYNC_JOB . $pattern_id, $now, false);
        $job = $now;
    }

    $left = $current ? count($job['ids']) : null;
    if ($left === 0) {
        delete_option(self::PATTERN_RESYNC_JOB . $pattern_id);
        wp_clear_scheduled_hook('mxchat_pattern_resync', array($pattern_id));
    }
    if (defined('WP_DEBUG') && WP_DEBUG) {
        if ($left === null) {
            $rest = '; the pattern was edited again, so its pages start over in the next batch';
        } elseif ($left > 0) {
            $rest = sprintf('; %d of %d still to do, in the next batch', $left, (int) $job['total']);
        } else {
            $rest = sprintf('; all %d done', (int) $job['total']);
        }
        error_log(sprintf(
            'MxChat Auto-Sync: synced pattern %d ("%s") changed; re-synced %d page(s) that use it in this batch%s%s.',
            $pattern_id,
            (string) get_post_field('post_title', $pattern_id, 'raw'),
            $synced,
            $rest,
            !empty($job['capped']) ? sprintf('; capped at %d (mxchat_pattern_resync_cap), the others update when they are next saved', (int) $job['cap']) : ''
        ));
    }
    return $synced;
}

/** One page of a synced-pattern re-sync: what a save of the page writes (plan 3f95de). */
private function mxchat_resync_pattern_user($post_id) {
    $post = get_post($post_id);
    if (!($post instanceof WP_Post) || $post->post_status !== 'publish' || !$this->mxchat_is_auto_sync_enabled($post->post_type)) {
        return false;
    }
    // False when a developer filter excludes the page or "Keep imported entries up to date
    // only" finds no entry for it (plan 9dd0da): not counted as re-synced.
    return $this->mxchat_index_published_post($post_id, $post);
}

/** A pattern's cron re-sync job (M6), read from the database, or null. */
private function mxchat_pattern_resync_job_get($pattern_id) {
    $name = self::PATTERN_RESYNC_JOB . (int) $pattern_id;
    // Another request (a newer edit of the pattern) may have written it since this one read it.
    wp_cache_delete($name, 'options');
    $job = get_option($name, null);
    return (is_array($job) && isset($job['rev']) && array_key_exists('ids', $job) && ($job['ids'] === null || is_array($job['ids']))) ? $job : null;
}

/**
 * Write a new job for a pattern (M6), a new revision: with every page found, or with no pages yet
 * (plan 171aa2), in which case the first batch looks for them, among the given posts only when a
 * delete captured them.
 *
 * @param int        $pattern_id
 * @param array|null $found      mxchat_find_pattern_users() result, or null for "not looked yet".
 * @param int[]|null $captured   Posts captured before a delete, not yet checked or capped.
 */
private function mxchat_pattern_resync_job_start($pattern_id, $found, $captured = null) {
    $job = array(
        'ids'     => null,
        'total'   => 0,
        'capped'  => false,
        'cap'     => 0,
        'rev'     => uniqid('', true),
        'started' => time(),
    );
    if (is_array($found)) {
        $job['ids']    = array_values(array_map('intval', $found['ids']));
        $job['total']  = count($found['ids']);
        $job['capped'] = !empty($found['capped']);
        $job['cap']    = (int) $found['cap'];
    } elseif (is_array($captured)) {
        $job['search'] = $this->mxchat_pattern_search_new($captured);
    }
    update_option(self::PATTERN_RESYNC_JOB . (int) $pattern_id, $job, false);
    return $job;
}

/**
 * Cron: find the pages of a job that has none yet (plan 171aa2). Resumable: the search is saved
 * after every chunk and stops when the request's time is up, and the next event goes on from
 * there (with "Keep imported entries up to date only" each candidate is a knowledge base lookup,
 * on Pinecone an HTTP request).
 *
 * @return array|null The job ('ids' null while the search is not finished); null when nothing
 *                    uses the pattern (the job and its event are removed) or a newer edit has
 *                    written another job, which is left alone.
 */
private function mxchat_pattern_resync_search($pattern_id, array $job) {
    // Other patterns' batches used this request's time up: the next event looks.
    if (microtime(true) >= $this->pattern_resync_until) {
        return $job;
    }
    $name   = self::PATTERN_RESYNC_JOB . (int) $pattern_id;
    $cap    = max(0, (int) apply_filters('mxchat_pattern_resync_cap', 50, $pattern_id));
    $search = (isset($job['search']) && is_array($job['search'])) ? $job['search'] : $this->mxchat_pattern_search_new();
    $search += $this->mxchat_pattern_search_new();

    do {
        $this->mxchat_pattern_search_chunk($pattern_id, $search, $cap, $this->pattern_resync_until);
        $now = $this->mxchat_pattern_resync_job_get($pattern_id);
        if ($now === null || $now['rev'] !== $job['rev']) {
            return null;
        }
        if ($search['done']) {
            break;
        }
        $job['search'] = $search;
        update_option($name, $job, false);
    } while (microtime(true) < $this->pattern_resync_until);

    if (!$search['done']) {
        return $job;
    }
    $found = $this->mxchat_pattern_search_found($search, $cap);
    if (empty($found['ids'])) {
        delete_option($name);
        wp_clear_scheduled_hook('mxchat_pattern_resync', array((int) $pattern_id));
        return null;
    }
    unset($job['search']);
    $job['ids']    = $found['ids'];
    $job['total']  = count($found['ids']);
    $job['capped'] = $found['capped'];
    $job['cap']    = $found['cap'];
    update_option($name, $job, false);
    return $job;
}

/** Schedule the pattern's re-sync event, in some seconds, unless one is already waiting (M6). */
private function mxchat_pattern_resync_schedule($pattern_id, $delay = 0) {
    $args = array((int) $pattern_id);
    if (!wp_next_scheduled('mxchat_pattern_resync', $args)) {
        wp_schedule_single_event(time() + (int) $delay, 'mxchat_pattern_resync', $args);
    }
}

/**
 * Re-sync the pages that use a synced pattern, one auto-sync write each (plan 3f95de): the
 * shutdown route, for a pattern used by a handful of pages. The cron route is
 * mxchat_run_pattern_resync_batch().
 *
 * @param int      $pattern_id
 * @param int|null $since      $index_seq when the pattern changed in this request: a page
 *                             auto-synced after that already carries the new text and is
 *                             not embedded again. Null: every page found.
 * @param int[]|null $captured Pages captured before the pattern was deleted (plan 171aa2);
 *                             null looks for them now.
 * @return int Pages re-synced.
 */
public function mxchat_resync_pattern_users($pattern_id, $since = null, $captured = null) {
    $pattern_id = (int) $pattern_id;
    $found      = is_array($captured)
        ? array('ids' => $captured, 'capped' => false, 'cap' => count($captured))
        : $this->mxchat_find_pattern_users($pattern_id);
    $synced     = 0;
    foreach ($found['ids'] as $post_id) {
        if ($since !== null && isset($this->indexed_in_request[$post_id]) && $this->indexed_in_request[$post_id] > $since) {
            continue;
        }
        if ($this->mxchat_resync_pattern_user($post_id)) {
            $synced++;
        }
    }
    if (defined('WP_DEBUG') && WP_DEBUG) {
        error_log(sprintf(
            'MxChat Auto-Sync: synced pattern %d ("%s") changed; re-synced %d page(s) that use it%s.',
            $pattern_id,
            (string) get_post_field('post_title', $pattern_id, 'raw'),
            $synced,
            $found['capped'] ? sprintf('; capped at %d (mxchat_pattern_resync_cap), the others update when they are next saved', $found['cap']) : ''
        ));
    }
    return $synced;
}

/**
 * The posts that reference a synced pattern in a shape the import inlines
 * (mxchat_reference_shapes): published, of a post type whose Auto-Sync switch is on, one
 * entry per post, oldest first, at most mxchat_pattern_resync_cap (default 50). Since plan
 * 18ac6d also the posts that use a published pattern holding this one, up to two levels of
 * holders (the depth the import inlines).
 *
 * Since plan 171aa2 a post whose type keeps imported entries up to date only, and which has no
 * knowledge base entry, is left out BEFORE the cap (the re-sync would leave it alone anyway), so
 * the cap counts pages that will be written. The search itself: mxchat_pattern_search_chunk().
 *
 * @param int $pattern_id
 * @return array 'ids' => int[], 'capped' => bool (more posts reference it than the cap
 *               lets through), 'cap' => int
 */
private function mxchat_find_pattern_users($pattern_id) {
    $cap    = max(0, (int) apply_filters('mxchat_pattern_resync_cap', 50, (int) $pattern_id));
    $search = $this->mxchat_pattern_search_new();
    while (!$search['done']) {
        $this->mxchat_pattern_search_chunk($pattern_id, $search, $cap);
    }
    return $this->mxchat_pattern_search_found($search, $cap);
}

/**
 * Post types a synced pattern's pages are looked for in (plan 3f95de): those whose Auto-Sync switch
 * is on (the check mxchat_handle_post_update makes), and for each whether it keeps imported entries
 * up to date only (plan 171aa2). Products are left out while the WooCommerce integration owns their
 * entries: the auto-sync routine stands down for them then (mxchat_index_published_post).
 *
 * @return bool[] Post type => keeps imported entries up to date only.
 */
private function mxchat_pattern_user_types() {
    $woo_owns_products = class_exists('WooCommerce')
        && isset($this->options['enable_woocommerce_integration'])
        && in_array($this->options['enable_woocommerce_integration'], array('1', 'on'), true);
    $types = array();
    foreach (get_post_types(array(), 'names') as $type) {
        if (in_array($type, array('wp_block', 'revision', 'attachment'), true) || ($type === 'product' && $woo_owns_products)) {
            continue;
        }
        if ($this->mxchat_is_auto_sync_enabled($type)) {
            $types[$type] = $this->mxchat_auto_sync_existing_only($type);
        }
    }
    return $types;
}

/**
 * A search for the pages of a synced pattern that has not looked yet (plan 171aa2). Plain data, so
 * the cron job can carry it from one event to the next.
 *
 * @param int[]|null $captured Look only among these posts (captured before a delete, confirmed).
 */
private function mxchat_pattern_search_new($captured = null) {
    return array(
        'targets'   => null,    // the pattern and the patterns holding it, once looked up
        'captured'  => is_array($captured) ? array_values(array_map('intval', $captured)) : null,
        'last'      => 0,       // last post id looked at
        'ids'       => array(), // users found, oldest first, one more than the cap at most
        'unchecked' => false,   // true: every user, no knowledge base check and no cap
        'done'      => false,
    );
}

/** A finished search as mxchat_find_pattern_users() returns it (plan 171aa2). */
private function mxchat_pattern_search_found(array $search, $cap) {
    return array(
        'ids'    => array_values(array_map('intval', array_slice($search['ids'], 0, max(0, (int) $cap)))),
        'capped' => count($search['ids']) > (int) $cap,
        'cap'    => (int) $cap,
    );
}

/**
 * One chunk of the search for the pages that use a synced pattern (plan 171aa2; the query is plan
 * 3f95de's, the holders plan 18ac6d's). Posts are walked in id order, PATTERN_SEARCH_CHUNK
 * candidates at a time; their content is read in groups of about PATTERN_SEARCH_BYTES and
 * let go, and no post is loaded into the object cache, so the search costs about the same memory
 * however many posts use the pattern. It ends at the first user past the cap.
 *
 * A prepared LIKE narrows the candidates ("ref":ID for the block comment; the shortcode
 * name plus attr="ID", attr='ID' or attr=ID for each reference shortcode), then each
 * candidate is confirmed with the regex and id reading the import itself uses, so a
 * reference to 1234 never counts as one to 123.
 *
 * @param int        $pattern_id
 * @param array      $search     mxchat_pattern_search_new(), updated in place; 'done' when finished.
 * @param int        $cap
 * @param float|null $until      Stop after the post in hand once microtime(true) passes this.
 */
private function mxchat_pattern_search_chunk($pattern_id, array &$search, $cap, $until = null) {
    global $wpdb;
    $pattern_id = (int) $pattern_id;
    $types      = $this->mxchat_pattern_user_types();
    $shapes     = $this->mxchat_reference_shapes();
    if ($pattern_id <= 0 || $cap <= 0 || empty($types) || empty($shapes)) {
        $search['done'] = true;
        return;
    }
    $check     = !$search['unchecked'] && in_array(true, $types, true);
    $type_list = array_keys($types);
    $type_in   = implode(',', array_fill(0, count($type_list), '%s'));
    // What a permalink is built from, for the knowledge base check; no content.
    $columns = $check
        ? 'ID, post_author, post_date, post_date_gmt, post_title, post_status, post_password, post_name, post_modified, post_modified_gmt, post_parent, guid, menu_order, post_type, post_mime_type'
        : 'ID, post_type';

    if (is_array($search['captured'])) {
        $chunk = array_slice($search['captured'], 0, self::PATTERN_SEARCH_CHUNK);
        $rows  = empty($chunk) ? array() : $wpdb->get_results($wpdb->prepare(
            "SELECT {$columns} FROM {$wpdb->posts} WHERE ID IN (" . implode(',', array_map('intval', $chunk)) . ") AND post_type IN ({$type_in}) AND post_status = 'publish' ORDER BY ID ASC",
            $type_list
        ));
        $known = $check ? $this->mxchat_pattern_remembered_entries($rows, $types) : array();
        $kept  = 0;
        foreach ((array) $rows as $row) {
            $kept++;
            if ((!$check || $this->mxchat_pattern_user_written($row, $types, $known)) && $this->mxchat_pattern_search_add($search, (int) $row->ID, $cap)) {
                return;
            }
            if ($until !== null && microtime(true) >= $until && $kept < count($rows)) {
                $search['captured'] = array_values(array_filter($search['captured'], function ($id) use ($row) { return $id > (int) $row->ID; }));
                return;
            }
        }
        $search['captured'] = array_slice($search['captured'], count($chunk));
        $search['done']     = empty($search['captured']);
        return;
    }

    if ($search['targets'] === null) {
        $search['targets'] = $this->mxchat_pattern_targets($pattern_id, $shapes);
    }
    list($where, $params) = $this->mxchat_pattern_reference_where($search['targets'], $shapes);
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT {$columns}, LENGTH(post_content) AS content_bytes FROM {$wpdb->posts} WHERE ID > %d AND post_type IN ({$type_in}) AND post_status = 'publish' AND ({$where}) ORDER BY ID ASC LIMIT %d",
        array_merge(array((int) $search['last']), $type_list, $params, array(self::PATTERN_SEARCH_CHUNK))
    ));
    $rows  = is_array($rows) ? $rows : array();
    $total = count($rows);
    $known = $check ? $this->mxchat_pattern_remembered_entries($rows, $types) : array();
    for ($i = 0; $i < $total; $i += count($group)) {
        $group    = $this->mxchat_pattern_content_group($rows, $i);
        $contents = $this->mxchat_pattern_contents($group);
        foreach ($group as $offset => $id) {
            $search['last'] = $id;
            $used = isset($contents[$id]) && $this->mxchat_content_uses($contents[$id], $id, $search['targets'], $shapes);
            unset($contents[$id]);
            if ($used && (!$check || $this->mxchat_pattern_user_written($rows[$i + $offset], $types, $known)) && $this->mxchat_pattern_search_add($search, $id, $cap)) {
                return;
            }
            if ($until !== null && microtime(true) >= $until) {
                return;
            }
        }
    }
    $search['done'] = $total < self::PATTERN_SEARCH_CHUNK;
}

/** Add a user to the search (plan 171aa2); true when that was the one past the cap, which ends it. */
private function mxchat_pattern_search_add(array &$search, $id, $cap) {
    $search['ids'][] = (int) $id;
    if (!$search['unchecked'] && count($search['ids']) > $cap) {
        $search['done'] = true;
        return true;
    }
    return false;
}

/**
 * Whether the re-sync would write this user (plan 171aa2): its type adds new posts, or the post
 * has a knowledge base entry, the check mxchat_index_published_post() makes. The permalink is
 * built from the row itself, so the post is not loaded.
 */
private function mxchat_pattern_user_written($row, array $types, array $known) {
    if (empty($types[$row->post_type])) {
        return true;
    }
    $id = (int) $row->ID;
    if (isset($known[$id]) || !empty($this->existing_only_known[$id])) {
        return true;
    }
    $fields = clone $row;
    unset($fields->content_bytes);
    return $this->mxchat_kb_has_entry(get_permalink(new WP_Post(sanitize_post($fields, 'raw'))));
}

/**
 * Of these rows, the posts remembered as having had an entry when they were unpublished
 * (KB_UNPUBLISHED_META), read in one query so no post's meta is loaded (plan 171aa2).
 *
 * @return bool[] Post id => true.
 */
private function mxchat_pattern_remembered_entries($rows, array $types) {
    global $wpdb;
    $ids = array();
    foreach ((array) $rows as $row) {
        if (!empty($types[$row->post_type])) {
            $ids[] = (int) $row->ID;
        }
    }
    if (empty($ids)) {
        return array();
    }
    $found = $wpdb->get_col($wpdb->prepare(
        "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value = '1' AND post_id IN (" . implode(',', $ids) . ')',
        self::KB_UNPUBLISHED_META
    ));
    return array_fill_keys(array_map('intval', (array) $found), true);
}

/**
 * The pattern and the published patterns holding it, the pattern first. Nested patterns (plan
 * 18ac6d): the import inlines a pattern held by a pattern, three references deep from the page
 * (mxchat_inline_referenced_content), so a page that uses a published pattern holding this one, or
 * one more level up, carries this pattern's text too. The holders are walked up two levels,
 * cycle-safe, and the users of each are taken.
 *
 * @return int[]
 */
private function mxchat_pattern_targets($pattern_id, array $shapes) {
    global $wpdb;
    $targets  = array((int) $pattern_id => true);
    $frontier = array((int) $pattern_id);
    for ($level = 1; $level <= 2 && !empty($frontier); $level++) {
        list($where, $params) = $this->mxchat_pattern_reference_where($frontier, $shapes);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, LENGTH(post_content) AS content_bytes FROM {$wpdb->posts} WHERE post_type = 'wp_block' AND post_status = 'publish' AND ({$where}) ORDER BY ID ASC",
            $params
        ));
        $rows = is_array($rows) ? $rows : array();
        $next = array();
        for ($i = 0; $i < count($rows); $i += count($group)) {
            $group    = $this->mxchat_pattern_content_group($rows, $i);
            $contents = $this->mxchat_pattern_contents($group);
            foreach ($group as $id) {
                if (!isset($targets[$id]) && isset($contents[$id]) && $this->mxchat_content_uses($contents[$id], $id, $frontier, $shapes)) {
                    $targets[$id] = true;
                    $next[]       = $id;
                }
            }
        }
        $frontier = $next;
    }
    return array_keys($targets);
}

/**
 * How many published posts may use a synced pattern, by the LIKE alone (plan 171aa2), or null when
 * the site is too large to ask inside a save: more than PATTERN_RESYNC_INLINE_POSTS published
 * posts in the types looked at and the patterns together (read off the type and status index, that
 * many entries at most). Zero is exact; another number can only be too high.
 *
 * @param int    $pattern_id
 * @param bool[] $types      mxchat_pattern_user_types()
 * @return int|null
 */
private function mxchat_pattern_users_count($pattern_id, array $types) {
    global $wpdb;
    $type_list = array_keys($types);
    $type_in   = implode(',', array_fill(0, count($type_list), '%s'));
    $posts     = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM (SELECT ID FROM {$wpdb->posts} WHERE post_type IN ({$type_in}, 'wp_block') AND post_status = 'publish' LIMIT %d) few",
        array_merge($type_list, array(self::PATTERN_RESYNC_INLINE_POSTS + 1))
    ));
    if ($posts > self::PATTERN_RESYNC_INLINE_POSTS) {
        return null;
    }
    $shapes = $this->mxchat_reference_shapes();
    list($where, $params) = $this->mxchat_pattern_reference_where($this->mxchat_pattern_targets($pattern_id, $shapes), $shapes);
    return (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ({$type_in}) AND post_status = 'publish' AND ({$where})",
        array_merge($type_list, $params)
    ));
}

/**
 * The LIKE conditions that narrow posts to those that may reference one of the given posts in one
 * of the reference shapes (plan 3f95de), as SQL with placeholders and its values.
 *
 * @return array array($sql, $params)
 */
private function mxchat_pattern_reference_where(array $targets, array $shapes) {
    global $wpdb;
    $where  = array();
    $params = array();
    foreach ($targets as $target) {
        $target = (int) $target;
        foreach ($shapes as $shape) {
            if ($shape['attr'] === null) {
                $where[]  = '(post_content LIKE %s OR post_content LIKE %s)';
                $params[] = '%' . $wpdb->esc_like('"ref":' . $target) . '%';
                $params[] = '%' . $wpdb->esc_like('"ref": ' . $target) . '%';
            } else {
                $attr     = $shape['attr'];
                $where[]  = '(post_content LIKE %s AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s))';
                $params[] = '%' . $wpdb->esc_like($shape['needle']) . '%';
                $params[] = '%' . $wpdb->esc_like($attr . '="' . $target . '"') . '%';
                $params[] = '%' . $wpdb->esc_like($attr . "='" . $target . "'") . '%';
                $params[] = '%' . $wpdb->esc_like($attr . '=' . $target) . '%';
            }
        }
    }
    return array(implode(' OR ', $where), $params);
}

/** The ids, from $from on, whose content is read together: about PATTERN_SEARCH_BYTES, one at least (plan 171aa2). */
private function mxchat_pattern_content_group(array $rows, $from) {
    $ids   = array();
    $bytes = 0;
    for ($i = (int) $from; $i < count($rows); $i++) {
        $bytes += (int) $rows[$i]->content_bytes;
        if (!empty($ids) && $bytes > self::PATTERN_SEARCH_BYTES) {
            break;
        }
        $ids[] = (int) $rows[$i]->ID;
    }
    return $ids;
}

/** Post contents as stored, by post id, read directly: no post enters the object cache (plan 171aa2). */
private function mxchat_pattern_contents(array $ids) {
    global $wpdb;
    $contents = array();
    if (!empty($ids)) {
        $rows = $wpdb->get_results("SELECT ID, post_content FROM {$wpdb->posts} WHERE ID IN (" . implode(',', array_map('intval', $ids)) . ')');
        foreach ((array) $rows as $row) {
            $contents[(int) $row->ID] = (string) $row->post_content;
        }
        $wpdb->flush();
    }
    return $contents;
}

/** Whether a post's content references one of the targets, other than the post itself (plan 171aa2). */
private function mxchat_content_uses($content, $post_id, array $targets, $shapes) {
    foreach ($targets as $target) {
        if ((int) $target !== (int) $post_id && $this->mxchat_content_references($content, $target, $shapes)) {
            return true;
        }
    }
    return false;
}

/**
 * Whether content references a post id in one of the given reference shapes (plan 3f95de).
 */
private function mxchat_content_references($content, $post_id, $shapes) {
    foreach ($shapes as $shape) {
        if (strpos($content, $shape['needle']) === false) {
            continue;
        }
        if (preg_match_all($shape['regex'], $content, $all, PREG_SET_ORDER)) {
            foreach ($all as $m) {
                if (self::mxchat_reference_match_id($shape, $m) === (int) $post_id) {
                    return true;
                }
            }
        }
    }
    return false;
}

/**
 * Remove a post's vectors the moment it leaves 'publish', using the authoritative
 * old status core passes to transition_post_status — no transient involved (plan 816fb1).
 *
 * Covers status changes that never route through wp_update_post (scheduled-expiry
 * plugins and others that flip post_status directly and call wp_transition_post_status),
 * where neither pre_post_update nor post_updated fires and the old detection missed.
 */
public function mxchat_handle_status_transition($new_status, $old_status, $post) {
    if (!($post instanceof WP_Post) || wp_is_post_revision($post->ID)) {
        return;
    }

    // Arrival edge (plan 3055e1): a post BECOMING published is indexed here, because
    // wp_publish_post() — the path scheduled posts take via check_and_publish_future_post —
    // and direct wp_insert_post(status=publish) creates never fire post_updated, so the
    // auto-sync ADD path alone misses them. Editor publishes also pass through here;
    // the transition_indexed_posts guard keeps mxchat_handle_post_update from embedding
    // a second time in the same request.
    if ($new_status === 'publish' && $old_status !== 'publish') {
        if ($this->mxchat_is_auto_sync_enabled($post->post_type)) {
            $this->mxchat_index_published_post($post->ID, $post);

            // Arm the double-fire guard ONLY when a post_updated is actually coming to
            // consume it (plan a664f3). Two publish paths never fire post_updated at all:
            // a direct wp_insert_post(status=publish) create, and wp_publish_post() — the
            // call check_and_publish_future_post() makes for scheduled posts. Arming the
            // guard unconditionally left it set with nothing to consume it, so the NEXT
            // update of that post was swallowed entirely: zero embed calls, no knowledge
            // -base row, silently. Consume-once on this side too, so a guard can never
            // outlive the single save it was armed for.
            if (!empty($this->pending_post_update[$post->ID])) {
                unset($this->pending_post_update[$post->ID]);
                $this->transition_indexed_posts[$post->ID] = true;
            }
        }
        return;
    }

    // Only the publish -> not-publish edge matters here.
    if ($old_status !== 'publish' || $new_status === 'publish') {
        return;
    }
    // Trash is handled by mxchat_handle_post_delete (wp_trash_post) with pre-trash URL
    // resolution; skip to avoid a second network round-trip per trash.
    if ($new_status === 'trash') {
        return;
    }
    if (!$this->mxchat_is_auto_sync_enabled($post->post_type)) {
        return;
    }

    $urls = array();

    // The DB may already hold the new status when this fires, so get_permalink() on the
    // live post could build a draft-style URL whose md5 misses the stored vector IDs.
    // Reconstruct the published permalink from a clone instead.
    $published_clone = clone $post;
    $published_clone->post_status = 'publish';
    $published_url = get_permalink($published_clone);
    if ($published_url) {
        $urls[] = $published_url;
    }

    // Honour the pre-update capture when present (covers a slug change in the same save).
    $previous_url = get_transient('mxchat_prev_url_' . $post->ID);
    if (!empty($previous_url)) {
        $urls[] = $previous_url;
    }

    $this->mxchat_remember_unpublished_entry($post, $urls);
    foreach (array_unique($urls) as $url) {
        MxChat_Utils::delete_chunks_for_url($url, 'default');
    }

    if (!empty($urls)) {
        $this->transition_deleted_posts[$post->ID] = true;
    }
}

/**
 * WP-CLI: remove knowledge-base entries left behind by posts that were unpublished,
 * trashed, or made private before the transition_post_status handler existed.
 *
 * Walks every auto-synced post type's non-published posts, reconstructs each one's
 * published-era permalink, and deletes its vectors (routes to Pinecone or the WP table).
 * Deletion is idempotent, so never-indexed posts are a cheap no-op.
 *
 * ## OPTIONS
 *
 * [--dry-run]
 * : Report what would be removed without deleting anything.
 *
 * ## EXAMPLES
 *
 *     wp mxchat prune-unpublished --dry-run
 *     wp mxchat prune-unpublished
 */
public function cli_prune_unpublished($args, $assoc_args) {
    global $wpdb;
    $dry_run = !empty($assoc_args['dry-run']);
    $table   = $wpdb->prefix . 'mxchat_system_prompt_content';

    $candidate_types = array_merge(array('post', 'page'), array_values(get_post_types(array('_builtin' => false), 'names')));
    $synced_types = array();
    foreach ($candidate_types as $type) {
        if ($this->mxchat_is_auto_sync_enabled($type)) {
            $synced_types[] = $type;
        }
    }
    if (empty($synced_types)) {
        WP_CLI::success('No post types have auto-sync enabled; nothing to prune.');
        return;
    }

    $scanned = 0;
    $pruned  = 0;
    $paged   = 1;
    do {
        $query = new WP_Query(array(
            'post_type'      => $synced_types,
            'post_status'    => array('draft', 'pending', 'private', 'future', 'trash'),
            'posts_per_page' => 100,
            'paged'          => $paged,
            'fields'         => 'ids',
        ));
        foreach ($query->posts as $post_id) {
            $post = get_post($post_id);
            if (!$post) {
                continue;
            }
            $scanned++;

            // Rebuild the permalink the post had while published: publish-status clone,
            // with wp_trash_post's __trashed slug suffix stripped for trashed posts.
            $clone = clone $post;
            $clone->post_status = 'publish';
            if (substr($clone->post_name, -9) === '__trashed') {
                $clone->post_name = substr($clone->post_name, 0, -9);
            }
            $url = get_permalink($clone);
            if (!$url) {
                continue;
            }

            // Local-table row count is exact in WordPress-DB mode; in Pinecone mode it
            // reads 0 but the delete below still routes to Pinecone and is idempotent.
            $local_rows = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE source_url = %s", $url
            ));

            if ($dry_run) {
                if ($local_rows > 0) {
                    WP_CLI::log(sprintf('Would remove %d row(s): %s (post %d, %s)', $local_rows, $url, $post_id, $post->post_status));
                    $pruned += $local_rows;
                }
                continue;
            }

            MxChat_Utils::delete_chunks_for_url($url, 'default');
            if ($local_rows > 0) {
                WP_CLI::log(sprintf('Removed %d row(s): %s (post %d, %s)', $local_rows, $url, $post_id, $post->post_status));
                $pruned += $local_rows;
            }
        }
        $more = $paged < $query->max_num_pages;
        $paged++;
    } while ($more);

    WP_CLI::success(sprintf(
        '%s %d local knowledge row(s) across %d non-published post(s) scanned.%s',
        $dry_run ? 'Would remove' : 'Removed',
        $pruned,
        $scanned,
        ' (Pinecone-mode deletions are not counted locally.)'
    ));
}

/**
 * WP-CLI: repair knowledge-base rows whose PDF text was imported in visual
 * (reversed) order before the RTL normalizer existed. 32bf9e fixed new
 * imports only; this fixes rows already in the table without the customer
 * having to re-source and re-upload the original PDFs (plan d1e6f7).
 *
 * Detection reuses MxChat_Utils::normalize_pdf_rtl() on the stored text: a
 * row is a candidate exactly when the normalizer would change it, so the
 * import-time heuristic and the repair heuristic can never disagree.
 * Repaired rows are RE-EMBEDDED — the stored vector was computed over
 * reversed text and is as broken as the text — so a wet run calls the
 * embedding provider once per repaired row on the site's API key. Runs
 * beyond 25 rows therefore require --yes.
 *
 * Scope notes:
 * - Scans the WordPress knowledge table. Pinecone-mode entries live in
 *   Pinecone, not this table, and are not scanned; if a scanned row's bot
 *   ALSO has Pinecone enabled (hybrid drift), the repaired entry is
 *   re-submitted through the normal import path so the md5-keyed Pinecone
 *   vector is replaced too.
 * - Knowledge rows do not carry a bot id; --bot only selects whose
 *   embedding configuration (model + key) is used for re-embedding.
 * - The mxchat_pdf_rtl_normalize filter is honoured: a site that disabled
 *   normalization gets detections of zero, not surprise rewrites.
 * - The metadata header the PDF importer stores before the text separator
 *   is preserved byte-identical; only the text segment is repaired.
 *
 * ## OPTIONS
 *
 * [--dry-run]
 * : List the rows that would be repaired without changing anything.
 *
 * [--bot=<id>]
 * : Embedding configuration to use for re-embedding. Default: default.
 *
 * [--all-content]
 * : Scan every row containing right-to-left text, not just rows with PDF
 * provenance (a page anchor in the source URL, or pdf content type).
 *
 * [--yes]
 * : Proceed even when more than 25 rows need re-embedding (API cost gate).
 *
 * ## EXAMPLES
 *
 *     wp mxchat rtl-repair --dry-run
 *     wp mxchat rtl-repair
 *     wp mxchat rtl-repair --all-content --yes
 */
public function cli_rtl_repair($args, $assoc_args) {
    global $wpdb;
    $dry_run = !empty($assoc_args['dry-run']);
    $all     = !empty($assoc_args['all-content']);
    $yes     = !empty($assoc_args['yes']);
    $bot_id  = isset($assoc_args['bot']) ? sanitize_key($assoc_args['bot']) : 'default';
    $table   = $wpdb->prefix . 'mxchat_system_prompt_content';

    // Detection pass — no API calls. Walk the table in id batches so a large
    // knowledge base never loads at once.
    $rtl_re     = '/[\x{0590}-\x{05FF}\x{0600}-\x{06FF}\x{0750}-\x{077F}\x{FB50}-\x{FDFF}\x{FE70}-\x{FEFF}]/u';
    $candidates = array();
    $scanned    = 0;
    $last_id    = 0;
    do {
        if ($all) {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT id, article_content, source_url, content_type FROM {$table}
                 WHERE id > %d ORDER BY id ASC LIMIT 200",
                $last_id
            ));
        } else {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT id, article_content, source_url, content_type FROM {$table}
                 WHERE id > %d AND (source_url LIKE %s OR content_type = 'pdf')
                 ORDER BY id ASC LIMIT 200",
                $last_id,
                '%' . $wpdb->esc_like('#page=') . '%'
            ));
        }
        foreach ($rows as $row) {
            $last_id = (int) $row->id;
            $scanned++;
            $content = (string) $row->article_content;
            if (!preg_match($rtl_re, $content)) {
                continue;
            }
            list($header, $text) = $this->mxchat_rtl_repair_split($content);
            $normalized = MxChat_Utils::normalize_pdf_rtl($text, 'rtl-repair row ' . $row->id);
            if (is_string($normalized) && $normalized !== $text) {
                $candidates[] = array(
                    'id'           => (int) $row->id,
                    'source_url'   => (string) $row->source_url,
                    'content_type' => (string) $row->content_type,
                    'new_content'  => $header . $normalized,
                );
            }
        }
    } while (count($rows) === 200);

    WP_CLI::log(sprintf('Scanned %d row(s); %d stored in reversed (visual) order.', $scanned, count($candidates)));
    if (empty($candidates)) {
        WP_CLI::success('No reversed RTL rows found — nothing to repair.');
        return;
    }

    foreach ($candidates as $c) {
        WP_CLI::log(sprintf('%s row %d  %s', $dry_run ? 'Would repair' : 'Will repair', $c['id'], $c['source_url']));
    }
    if ($dry_run) {
        WP_CLI::success(sprintf('Dry run: %d row(s) would be repaired and re-embedded. Run without --dry-run to apply.', count($candidates)));
        return;
    }

    // Cost gate: re-embedding spends the customer's API budget.
    WP_CLI::log(sprintf('Re-embedding will call the embedding provider once per row — %d call(s) on this site\'s API key.', count($candidates)));
    if (count($candidates) > 25 && !$yes) {
        WP_CLI::error(sprintf('%d rows need re-embedding (more than 25). Re-run with --yes to confirm the API cost. No rows were changed.', count($candidates)));
    }

    $bot_options = $this->get_bot_options($bot_id);
    $options     = !empty($bot_options) ? $bot_options : get_option('mxchat_options');
    $preflight   = MxChat_Utils::embedding_preflight($options);
    if (!$preflight['ok']) {
        WP_CLI::error('Embedding configuration problem: ' . $preflight['reason']);
    }
    $api_key = $preflight['api_key'];

    $pinecone_hybrid = $this->mxchat_rtl_repair_pinecone_enabled($bot_id);
    $repaired = 0;
    $failed   = 0;
    foreach ($candidates as $c) {
        $vector = MxChat_Utils::regenerate_embedding($c['new_content'], $api_key, $bot_id);
        if (!is_array($vector)) {
            $failed++;
            $reason = is_wp_error($vector) ? $vector->get_error_message() : 'embedding request failed';
            // Text and vector must stay consistent: never write repaired text
            // beside the stale reversed-text vector.
            WP_CLI::warning(sprintf('Row %d NOT repaired — %s. Row left unchanged.', $c['id'], $reason));
            continue;
        }
        $wpdb->update(
            $table,
            array(
                'article_content'  => $c['new_content'],
                'embedding_vector' => maybe_serialize($vector),
            ),
            array('id' => $c['id']),
            array('%s', '%s'),
            array('%d')
        );
        $repaired++;
        if (class_exists('MxChat_Admin')) {
            MxChat_Admin::mxchat_log_debug('pdf_rtl_repaired', 'Stored KB row restored to logical order and re-embedded', array(
                'row_id'     => $c['id'],
                'source_url' => $c['source_url'],
                'bot'        => $bot_id,
            ));
        }
        // Hybrid drift: the bot indexes into Pinecone but this row sat in the
        // WP table — push the repaired entry through the normal import path so
        // the md5(source_url)-keyed Pinecone vector is replaced as well.
        if ($pinecone_hybrid) {
            MxChat_Utils::submit_content_to_db(
                $c['new_content'],
                $c['source_url'],
                $api_key,
                null,
                $bot_id,
                $c['content_type'] !== '' ? $c['content_type'] : 'pdf'
            );
        }
    }

    WP_CLI::success(sprintf('Repaired + re-embedded %d row(s); %d failed; %d scanned.', $repaired, $failed, $scanned));
}

/**
 * Split a stored KB row into (metadata header incl. separator, text segment).
 * The PDF importer stores wp_json_encode($metadata) . "\n---\n" . $text —
 * repair must touch only the text and keep the header byte-identical.
 */
private function mxchat_rtl_repair_split($content) {
    $sep = "\n---\n";
    $pos = strpos($content, $sep);
    if ($pos !== false && $pos > 0 && $content[0] === '{') {
        $maybe_json = substr($content, 0, $pos);
        if (json_decode($maybe_json) !== null) {
            return array(substr($content, 0, $pos + strlen($sep)), substr($content, $pos + strlen($sep)));
        }
    }
    return array('', $content);
}

/**
 * Mirror of MxChat_Utils::is_pinecone_enabled_for_bot() (private there) for
 * the repair CLI's hybrid-drift check.
 */
private function mxchat_rtl_repair_pinecone_enabled($bot_id) {
    if ($bot_id !== 'default' && class_exists('MxChat_Multi_Bot_Manager')) {
        $cfg = apply_filters('mxchat_get_bot_pinecone_config', array(), $bot_id);
        if (!empty($cfg)) {
            return !empty($cfg['use_pinecone']) && !empty($cfg['api_key']) && !empty($cfg['host']);
        }
    }
    $po = get_option('mxchat_pinecone_addon_options');
    return !empty($po['mxchat_use_pinecone']) && $po['mxchat_use_pinecone'] !== '0'
        && !empty($po['mxchat_pinecone_api_key']) && !empty($po['mxchat_pinecone_host']);
}

/* =========================================================================
 * Re-import affected entries (plan 89739b)
 *
 * Several releases corrected how knowledge text is imported, each only for
 * entries added afterwards: HTML entities (d2c92e), currency signs (7403ec),
 * combining marks and symbols (a19914), joiner characters (209e57) and
 * right-to-left PDF order (32bf9e). This walks the knowledge base, rebuilds
 * each entry's text from its source with the CURRENT import chain, and
 * rewrites an entry only when (a) the rebuilt text differs from the stored
 * text in one of those ways and (b) the two are otherwise the same document.
 * An entry whose source simply changed since it was imported is reported and
 * left alone: that is a different question from "was it damaged at import".
 *
 * Plan e77da7 adds one shape that is not an import defect but has the same
 * cure: a product entry an auto-sync save wrote before 3.2.25 (plan f9573e)
 * lacks the product's Custom Product Tabs text. Reason "tabs_missing", tried
 * only when none of the fixes above explains the difference.
 *
 * One engine, two callers: wp mxchat kb-reimport and the Knowledge screen's
 * resumable action. A scan makes no embedding call and writes no entry.
 * ====================================================================== */

/** Release date of 3.2.25, the last of these fixes (Auto-Sync keeps product tabs). */
const REIMPORT_DEFAULT_BEFORE = '2026-10-10';
const REIMPORT_STATE_OPTION   = 'mxchat_kb_reimport_state';

/** Which store holds the entries for this bot: wordpress, pinecone or documents. */
private function mxchat_reimport_store($bot_id) {
    if (!$this->mxchat_rtl_repair_pinecone_enabled($bot_id)) {
        return 'wordpress';
    }
    if (class_exists('MxChat_Pinecone_Documents') && MxChat_Pinecone_Documents::is_document_index($bot_id)) {
        return 'documents';
    }
    return 'pinecone';
}

private function mxchat_reimport_pinecone_cfg($bot_id) {
    $po = class_exists('MxChat_Pinecone_Manager')
        ? MxChat_Pinecone_Manager::get_instance()->mxchat_get_bot_pinecone_options($bot_id)
        : get_option('mxchat_pinecone_addon_options', array());
    return array(
        'api_key'   => (string) ($po['mxchat_pinecone_api_key'] ?? ''),
        'host'      => (string) ($po['mxchat_pinecone_host'] ?? ''),
        'namespace' => (string) ($po['mxchat_pinecone_namespace'] ?? ''),
    );
}

private function mxchat_reimport_new_state($args) {
    $bot_id = isset($args['bot']) ? sanitize_key($args['bot']) : 'default';
    $before = isset($args['before']) ? (string) $args['before'] : self::REIMPORT_DEFAULT_BEFORE;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $before)) {
        $before = self::REIMPORT_DEFAULT_BEFORE;
    }
    global $wpdb;
    $store = $this->mxchat_reimport_store($bot_id);
    return array(
        'phase'      => 'scan',
        'bot'        => $bot_id,
        'store'      => $store,
        'source'     => isset($args['source']) && $args['source'] !== '' ? (string) $args['source'] : 'all',
        'before'     => $before,
        'cap'        => isset($args['cap']) ? (int) $args['cap'] : 100,
        // Plan a00ef8: also rewrite entries whose page was edited after import;
        // with the default date they are offered whatever their own date says.
        'with_edited' => !empty($args['edited']),
        'before_set'  => !empty($args['before_set']),
        'cursor'     => $store === 'wordpress' ? 0 : '',
        'max_id'     => $store === 'wordpress' ? (int) $wpdb->get_var("SELECT MAX(id) FROM {$wpdb->prefix}mxchat_system_prompt_content") : 0,
        'scan_done'  => false,
        'scanned'    => 0,
        'unchanged'  => 0,
        'changed'    => 0,
        'edited'     => 0,
        'skipped'    => 0,
        'candidates' => array(),
        'notes'      => array(),
        'pos'        => 0,
        'repaired'   => 0,
        'failed'     => 0,
        'error'      => '',
        'updated'    => time(),
    );
}

/** True when the entry passes --source and --before ($ignore_date: --source only). */
private function mxchat_reimport_selected(array $entry, array $state, $ignore_date = false) {
    $url    = (string) $entry['source_url'];
    $source = (string) $state['source'];
    if ($source === 'upload') {
        if (!MxChat_Utils::is_upload_source($url)) {
            return false;
        }
    } elseif ($source === 'manual') {
        if ($url !== '' && strpos($url, 'mxchat://') !== 0) {
            return false;
        }
    } elseif ($source !== 'all' && $source !== '') {
        if (strpos($url, $source) !== 0) {
            return false;
        }
    }
    if ($ignore_date) {
        return true;
    }
    $limit = strtotime($state['before'] . ' 00:00:00');
    $when  = $this->mxchat_reimport_entry_time($entry);
    // An entry with no date on record predates the date field: treat it as old.
    return ($when === 0) || ($limit === false) || ($when < $limit);
}

/** When the entry was last written, as a Unix time; 0 when nothing is on record. */
private function mxchat_reimport_entry_time(array $entry) {
    $when = $entry['updated'];
    if (is_string($when) && $when !== '' && !ctype_digit($when)) {
        $when = strtotime($when);
    }
    return (int) $when;
}

/**
 * True when the post, page, product or Media Library file behind an entry was
 * modified after the entry was written (plan a00ef8). With no date on the
 * entry there is nothing to compare, so false.
 */
private function mxchat_reimport_edited_after(array $entry, $post_id) {
    $when = $this->mxchat_reimport_entry_time($entry);
    if ($when <= 0 || !$post_id) {
        return false;
    }
    return ((int) get_post_modified_time('U', true, (int) $post_id)) > $when;
}

/**
 * One page of entries (not rows: a chunked entry is one entry).
 * @return array{entries:array,done:bool}|WP_Error
 */
private function mxchat_reimport_list_page(array &$state, $limit) {
    if ($state['store'] === 'wordpress') {
        global $wpdb;
        $table = $wpdb->prefix . 'mxchat_system_prompt_content';
        $rows  = $wpdb->get_results($wpdb->prepare(
            "SELECT MIN(id) AS first_id, MAX(source_url) AS source_url, MAX(content_type) AS content_type,
                    MAX(`timestamp`) AS updated, COUNT(*) AS n
             FROM {$table}
             GROUP BY CASE WHEN source_url IS NULL OR source_url = '' THEN CONCAT('#', id) ELSE source_url END
             HAVING first_id > %d AND first_id <= %d
             ORDER BY first_id ASC LIMIT %d",
            (int) $state['cursor'], (int) $state['max_id'], (int) $limit
        ));
        $entries = array();
        foreach ((array) $rows as $row) {
            $state['cursor'] = (int) $row->first_id;
            $entries[] = array(
                'store'        => 'wordpress',
                'id'           => (int) $row->first_id,
                'source_url'   => (string) $row->source_url,
                'content_type' => (string) $row->content_type,
                'updated'      => (string) $row->updated,
                'chunked'      => ((int) $row->n) > 1,
            );
        }
        return array('entries' => $entries, 'done' => count((array) $rows) < $limit);
    }

    $cfg = $this->mxchat_reimport_pinecone_cfg($state['bot']);
    if ($cfg['api_key'] === '' || $cfg['host'] === '') {
        return new WP_Error('pinecone_config', __('Pinecone is switched on but has no API key or host.', 'mxchat'));
    }
    $is_docs = ($state['store'] === 'documents');
    $page = $is_docs
        ? MxChat_Pinecone_Documents::list_page('', $limit, (string) $state['cursor'], $cfg)
        : MxChat_Pinecone_Documents::classic_list_page($cfg['host'], $cfg['api_key'], $cfg['namespace'], $limit, (string) $state['cursor']);
    if (is_wp_error($page)) {
        return $page;
    }
    // A chunked entry is taken once, at its first chunk; the other chunk ids are passed over.
    $anchors = array();
    foreach ($page['ids'] as $id) {
        if (preg_match('/_chunk_(\d+)$/', $id, $m) && (int) $m[1] !== 0) {
            continue;
        }
        $anchors[] = $id;
    }
    $records = array();
    if (!empty($anchors)) {
        $records = $is_docs
            ? MxChat_Pinecone_Documents::fetch($anchors, $cfg)
            : MxChat_Pinecone_Documents::classic_fetch($cfg['host'], $cfg['api_key'], $cfg['namespace'], $anchors);
        if (is_wp_error($records)) {
            return $records;
        }
    }
    $entries = array();
    foreach ($anchors as $id) {
        if (!isset($records[$id])) {
            continue;
        }
        $meta = isset($records[$id]['metadata']) && is_array($records[$id]['metadata']) ? $records[$id]['metadata'] : array();
        $entries[] = array(
            'store'        => $state['store'],
            'id'           => (string) $id,
            'source_url'   => (string) ($meta['source_url'] ?? ''),
            'content_type' => (string) ($meta['type'] ?? 'content'),
            'updated'      => (int) ($meta['last_updated'] ?? 0),
            'chunked'      => (bool) preg_match('/_chunk_0$/', $id),
            'text'         => (string) ($meta['text'] ?? ''),
        );
    }
    $state['cursor'] = (string) $page['next'];
    return array('entries' => $entries, 'done' => ((string) $page['next'] === ''));
}

/** The entry's stored text, chunks joined. @return string|WP_Error */
private function mxchat_reimport_stored_text(array $entry, $bot_id) {
    if ($entry['store'] === 'wordpress') {
        $got = $this->get_wordpress_entry_content($entry['source_url'], (int) $entry['id']);
    } elseif (empty($entry['chunked']) && isset($entry['text'])) {
        return (string) $entry['text'];
    } else {
        // A chunked entry, or one read back from a saved scan (which keeps no text).
        $got = $this->get_pinecone_entry_content($entry['source_url'], (string) $entry['id'], $bot_id);
    }
    return is_wp_error($got) ? $got : (string) $got['content'];
}

private function mxchat_reimport_is_pdf(array $entry) {
    $url = (string) $entry['source_url'];
    return $entry['content_type'] === 'pdf'
        || strpos($url, '#page=') !== false
        || (MxChat_Utils::is_upload_source($url) && (bool) preg_match('/\.pdf$/i', (string) MxChat_Utils::upload_source_base($url)));
}

/** Text that came out of the PDF reader, page entry or whole file: reading order can apply. */
private function mxchat_reimport_from_pdf(array $entry) {
    return $this->mxchat_reimport_is_pdf($entry) || (bool) preg_match('/\.pdf(?:[?#]|$)/i', (string) $entry['source_url']);
}

private function mxchat_reimport_squash($text) {
    $out = preg_replace('/[\s\p{Z}]+/u', '', (string) $text);
    return is_string($out) ? $out : (string) $text;
}

/**
 * Comparison form only, never stored. Both texts are reduced to what the
 * oldest import chain kept (letters, numbers, punctuation, math symbols:
 * the allowlist that shipped until 3.2.18), with entities decoded and
 * right-to-left PDF text put in reading order. Two texts with the same form
 * are the same document, differing only in what the fixes restored.
 */
private function mxchat_reimport_norm($text, $is_pdf) {
    $text = (string) $text;
    for ($i = 0; $i < 3; $i++) {
        $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($decoded === $text) {
            break;
        }
        $text = $decoded;
    }
    if ($is_pdf) {
        $logical = MxChat_Utils::normalize_pdf_rtl($text, 'kb-reimport compare');
        if (is_string($logical)) {
            $text = $logical;
        }
    }
    $kept = preg_replace('/[^\p{L}\p{N}\p{P}\p{Sm}]+/u', '', $text);
    return is_string($kept) ? $kept : $this->mxchat_reimport_squash($text);
}

private function mxchat_reimport_count($pattern, $text) {
    $n = preg_match_all($pattern, (string) $text);
    return $n ? (int) $n : 0;
}

private function mxchat_reimport_entity_count($text) {
    if (!preg_match_all('/&(?:#[0-9]{1,7}|#x[0-9a-f]{1,6}|[a-z][a-z0-9]{1,31});/i', (string) $text, $m)) {
        return 0;
    }
    $n = 0;
    foreach ($m[0] as $entity) {
        if (html_entity_decode($entity, ENT_QUOTES | ENT_HTML5, 'UTF-8') !== $entity) {
            $n++;
        }
    }
    return $n;
}

/**
 * Why the rebuilt text differs from the stored text, in the fixes' own terms.
 *
 * $tab_block (plan e77da7): the Custom Product Tabs text the sync route appends
 * for this product today. Given one, the question asked is "custom tabs
 * missing": the block is taken out of the rebuilt text where the sync route
 * put it, and the remainder is compared with the stored text in the same
 * comparison form every other reason uses. The same document: whatever reasons
 * the remainder carries, then tabs_missing. Anything else: no reason.
 */
private function mxchat_reimport_reasons($stored, $fresh, $is_pdf, $tab_block = '') {
    if ($tab_block !== '') {
        $at = strrpos((string) $fresh, $tab_block);
        if ($at === false) {
            return array();
        }
        $without = substr_replace((string) $fresh, '', $at, strlen($tab_block));
        if ($this->mxchat_reimport_norm($without, $is_pdf) !== $this->mxchat_reimport_norm($stored, $is_pdf)) {
            return array();
        }
        $reasons   = $this->mxchat_reimport_reasons($stored, $without, $is_pdf);
        $reasons[] = 'tabs_missing';
        return $reasons;
    }
    $reasons = array();
    if ($this->mxchat_reimport_entity_count($stored) > $this->mxchat_reimport_entity_count($fresh)) {
        $reasons[] = 'entities';
    }
    if ($this->mxchat_reimport_count('/\p{Sc}/u', $fresh) > $this->mxchat_reimport_count('/\p{Sc}/u', $stored)) {
        $reasons[] = 'currency';
    }
    if ($this->mxchat_reimport_count('/\p{M}/u', $fresh) > $this->mxchat_reimport_count('/\p{M}/u', $stored)) {
        $reasons[] = 'combining marks';
    }
    if ($this->mxchat_reimport_count('/\p{So}/u', $fresh) > $this->mxchat_reimport_count('/\p{So}/u', $stored)) {
        $reasons[] = 'symbols';
    }
    if ($this->mxchat_reimport_count('/[\x{200C}\x{200D}]/u', $fresh) > $this->mxchat_reimport_count('/[\x{200C}\x{200D}]/u', $stored)) {
        $reasons[] = 'joiners';
    }
    if ($is_pdf) {
        $logical = MxChat_Utils::normalize_pdf_rtl($stored, 'kb-reimport detect');
        if (is_string($logical) && $logical !== $stored) {
            $reasons[] = 'RTL';
        }
    }
    return $reasons;
}

/** A product price line written before 7403ec has no currency code; one written since has. */
private function mxchat_reimport_price_code_missing($stored, $fresh) {
    $coded = '/^(?:Price|Sale Price|Price Range): [A-Z]{3} /m';
    return (bool) preg_match('/^(?:Price|Sale Price|Price Range): /m', $stored)
        && !preg_match($coded, $stored)
        && (bool) preg_match($coded, $fresh);
}

/**
 * The tab block the sync route appends for a post today (plan e77da7): the
 * product's own tabs and its applied reusable tabs, read by the one tab reader
 * every route shares. Empty for anything that is not a product with tabs, and
 * whenever WooCommerce is off (the sync route appends tabs only with it on).
 */
private function mxchat_reimport_tab_block($post_id) {
    if (!$post_id || get_post_type($post_id) !== 'product' || !class_exists('WooCommerce')) {
        return '';
    }
    return $this->mxchat_reimport_storable($this->mxchat_woo_custom_tabs_text($post_id));
}

/** Reason keys as the command line prints them. */
private function mxchat_reimport_reason_words(array $reasons) {
    $words = array('tabs_missing' => 'custom tabs missing', 'page_text_missing' => 'page text missing');
    $out   = array();
    foreach ($reasons as $reason) {
        $out[] = isset($words[$reason]) ? $words[$reason] : $reason;
    }
    return implode(', ', $out);
}

/** What submit_content_to_db() does to text before it stores it. */
private function mxchat_reimport_storable($text) {
    $text = wp_check_invalid_utf8((string) $text);
    $out  = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
    return is_string($out) ? $out : $text;
}

/**
 * Rebuild an entry's text from its source with the current import chain.
 *
 * @return array{mode:string,texts?:array,title?:string,post_id?:int,note?:string}
 *   mode 'inplace' : no source to go back to (manual text, an uploaded file, a
 *                    PDF page) - only reading order can be repaired, in place.
 *   mode 'refetch' : 'texts' holds one rebuilt text per import route that could
 *                    have written this entry (label => text).
 *   mode 'skip'    : 'note' says why.
 */
private function mxchat_reimport_fresh(array $entry, $bot_id) {
    $url  = (string) $entry['source_url'];
    $type = (string) $entry['content_type'];

    if (!preg_match('#^https?://#i', $url) || $this->mxchat_reimport_is_pdf($entry)) {
        return array('mode' => 'inplace');
    }
    // The WordPress store files any mxchat.ai address as manual text and would
    // add a second row instead of updating this one, so treat it as manual here too.
    if ($entry['store'] === 'wordpress' && strpos($url, 'mxchat.ai') !== false) {
        return array('mode' => 'inplace');
    }
    if ($type === 'youtube') {
        return array('mode' => 'skip', 'note' => __('a video entry, not an imported page', 'mxchat'), 'quiet' => true);
    }

    // Imported by address (URL or sitemap import): fetch the page the way the importer does.
    if ($type === 'url' || $type === 'product') {
        $texts = array();
        if (class_exists('WooCommerce') && (strpos($url, '/product/') !== false || strpos($url, '/shop/') !== false)) {
            $product_text = $this->mxchat_extract_woocommerce_product_content($url);
            if (!empty($product_text)) {
                $texts['product'] = $product_text;
            }
        }
        if ($type === 'url' || empty($texts)) {
            $response = wp_remote_get($url, array(
                'timeout'     => 30,
                'redirection' => 5,
                'user-agent'  => function_exists('mxchat_ingest_user_agent') ? mxchat_ingest_user_agent() : 'MxChat',
            ));
            if (is_wp_error($response)) {
                if (empty($texts)) {
                    return array('mode' => 'skip', 'note' => sprintf(__('the page could not be fetched (%s)', 'mxchat'), $response->get_error_message()));
                }
            } else {
                $code = (int) wp_remote_retrieve_response_code($response);
                if ($code !== 200) {
                    if (empty($texts)) {
                        return array('mode' => 'skip', 'note' => sprintf(__('the page is gone (HTTP %d)', 'mxchat'), $code));
                    }
                } elseif ($this->mxchat_is_pdf_url($url, $response)) {
                    return array('mode' => 'inplace');
                } else {
                    $html = wp_remote_retrieve_body($response);
                    $page = $this->mxchat_sanitize_content_for_api($this->mxchat_extract_main_content($html));
                    if ($page !== '') {
                        $texts['page'] = $page;
                        $title = MxChat_Utils::extract_page_title($html);
                    }
                }
            }
        }
        if ($type === 'product' && !isset($texts['bulk'])) {
            $bulk = $this->mxchat_reimport_post_text($url, $bot_id, 'bulk');
            if (is_array($bulk) && !empty($bulk['excluded'])) {
                return array('mode' => 'skip', 'note' => __('excluded by a filter', 'mxchat'));
            }
            if (is_array($bulk)) {
                $texts['bulk'] = $bulk['text'];
                if ($bulk['plain'] !== null) {
                    $plain = array('bulk' => $bulk['plain']);
                }
            }
        }
        if (empty($texts)) {
            return array('mode' => 'skip', 'note' => __('the page has no readable text now', 'mxchat'));
        }
        return array('mode' => 'refetch', 'texts' => $texts, 'plain' => isset($plain) ? $plain : array(), 'title' => isset($title) ? (string) $title : '');
    }

    // Everything else was built from a post, a product or a media file on this site.
    $post_id = (int) $this->mxchat_url_to_post_id_improved($url);
    $post    = $post_id ? get_post($post_id) : null;
    if (!$post) {
        if ($type === 'content' || $type === '') {
            // Text an owner typed and gave an address to: there is no source to rebuild it from.
            return array('mode' => 'inplace');
        }
        return array('mode' => 'skip', 'note' => __('its source is gone (no post or file on this site has this address)', 'mxchat'));
    }
    // A developer filter leaves this post out of the knowledge base (plan 9dd0da): the
    // tool does not rewrite its entry. Removing it is Auto-Sync's job, on the next save.
    if (!$this->mxchat_post_index_allowed($post, 'reimport')) {
        return array('mode' => 'skip', 'note' => __('excluded by a filter', 'mxchat'));
    }
    if ($post->post_type === 'attachment') {
        $extracted = $this->mxchat_extract_attachment_text($post_id);
        if ($extracted['text'] === '') {
            return array('mode' => 'skip', 'note' => sprintf(__('the file could not be read (%s)', 'mxchat'), $extracted['reason']));
        }
        return array(
            'mode'    => 'refetch',
            'texts'   => array('file' => $this->mxchat_build_attachment_content($post, $extracted['text'])),
            'post_id' => $post_id,
            'is_file' => true,
        );
    }
    if ($post->post_status !== 'publish') {
        return array('mode' => 'skip', 'note' => __('its source is no longer published', 'mxchat'));
    }

    $texts = array();
    $plain = array();
    $routes = ($type === 'content' || $type === '') ? array('sync', 'bulk') : array('bulk', 'sync');
    // Both routes read the same published page when the rendered-page fallback applies
    // (plan c26d40): fetch it once for this entry.
    $this->rendered_page_memo = array();
    foreach ($routes as $route) {
        $built = $this->mxchat_reimport_post_text($url, $bot_id, $route, $post, true);
        if (is_array($built) && !empty($built['excluded'])) {
            $this->rendered_page_memo = null;
            return array('mode' => 'skip', 'note' => __('excluded by a filter', 'mxchat'));
        }
        if (is_array($built)) {
            $texts[$route] = $built['text'];
            if ($built['plain'] !== null) {
                $plain[$route] = $built['plain'];
            }
        }
    }
    $this->rendered_page_memo = null;
    if ($post->post_type === 'product' && class_exists('WooCommerce') && function_exists('wc_get_product')) {
        $product = wc_get_product($post_id);
        if ($product) {
            $from_product = array('product' => $this->mxchat_prepare_product_content_for_indexing($product));
            // With the WooCommerce integration on, the product writer owns auto-synced product entries.
            $owns = isset($this->options['enable_woocommerce_integration']) && in_array($this->options['enable_woocommerce_integration'], array('1', 'on'), true);
            $texts = $owns ? $from_product + $texts : $texts + $from_product;
        }
    }
    if (empty($texts)) {
        return array('mode' => 'skip', 'note' => __('its source has no text now', 'mxchat'));
    }
    return array('mode' => 'refetch', 'texts' => $texts, 'plain' => $plain, 'post_id' => $post_id);
}

/**
 * A post's text as the bulk import ('bulk') or auto-sync ('sync') builds it.
 *
 * @param bool $checked   True when the caller already asked mxchat_should_index_post.
 * @param bool $read_page False (M6): build the text without reading the published page, and
 *                        say in 'page_wanted' whether the route would have read it.
 * @return array|null array('text' => string, 'plain' => string|null, 'page_wanted' => bool),
 *                    array('excluded' => true) when a developer filter leaves the post out
 *                    (plan 9dd0da), or null. 'plain' (M6) is the route's text with the saved
 *                    body in place of the published page's text, set only when that text was used.
 */
private function mxchat_reimport_post_text($url, $bot_id, $route, $post = null, $checked = false, $read_page = true) {
    if (!$post) {
        $post_id = (int) $this->mxchat_url_to_post_id_improved($url);
        $post    = $post_id ? get_post($post_id) : null;
    }
    if (!$post || $post->post_status !== 'publish' || $post->post_type === 'attachment') {
        return null;
    }
    $post_id  = (int) $post->ID;
    $filtered = $this->mxchat_index_filters($post, 'reimport', $route === 'sync' ? 'default' : $bot_id, $checked);
    if ($filtered === null) {
        return array('excluded' => true, 'text' => '');
    }
    // Same argument sets as the two writers (auto-sync appends product tabs since plan f9573e).
    $args = ($route === 'sync')
        ? array('read_display' => true, 'extract_acf_pdfs' => get_option('mxchat_auto_sync_acf_pdfs', '0') === '1', 'include_product_tabs' => true)
        : array('read_display' => false, 'extract_acf_pdfs' => get_option('mxchat_acf_pdf_extraction', '0') === '1', 'include_product_tabs' => true);
    $args['read_page'] = $read_page;
    $prepared = $this->mxchat_prepare_post_content_for_indexing($post_id, $filtered, $args);
    return array(
        'text'        => (string) $prepared['content'],
        'plain'       => isset($prepared['content_without_page']) ? (string) $prepared['content_without_page'] : null,
        'page_wanted' => !empty($prepared['page_wanted']),
    );
}

/**
 * The non-empty trimmed lines of a text, as array keys (plan ae963e). Split on an escaped
 * newline after CRLF and lone CR are made LF, so the result never depends on the line
 * endings of this file or of the stored text.
 */
private function mxchat_reimport_line_set($text) {
    $text = str_replace(array("\r\n", "\r"), "\n", (string) $text);
    return array_flip(array_filter(array_map('trim', explode("\n", $text)), 'strlen'));
}

/**
 * Decide what to do with one entry. Makes no embedding call and writes nothing.
 *
 * @return array{outcome:string,reasons:array,note:string,mode:string,fresh:string,title:string,post_id:int,is_file:bool}
 *   outcome: repair | unchanged | changed | skipped
 */
private function mxchat_reimport_evaluate(array $entry, $bot_id) {
    $result = array('outcome' => 'unchanged', 'reasons' => array(), 'note' => '', 'mode' => 'refetch', 'fresh' => '', 'title' => '', 'post_id' => 0, 'is_file' => false, 'quiet' => false);
    $is_pdf = $this->mxchat_reimport_from_pdf($entry);

    $fresh = $this->mxchat_reimport_fresh($entry, $bot_id);
    $result['mode'] = $fresh['mode'];
    if ($fresh['mode'] === 'skip') {
        $result['outcome'] = 'skipped';
        $result['note']    = $fresh['note'];
        $result['quiet']   = !empty($fresh['quiet']);
        return $result;
    }

    if ($fresh['mode'] === 'inplace') {
        // Reading order is the one defect that can be repaired without the source.
        if (!$this->mxchat_reimport_is_pdf($entry) && !$this->mxchat_reimport_has_pdf_header($entry)) {
            return $result;
        }
        $rows = $this->mxchat_reimport_inplace_rows($entry, $bot_id);
        if (is_wp_error($rows)) {
            $result['outcome'] = 'skipped';
            $result['note']    = $rows->get_error_message();
            return $result;
        }
        foreach ($rows as $row) {
            if ($row['new'] !== $row['old']) {
                $result['outcome'] = 'repair';
                $result['reasons'] = array('RTL');
                return $result;
            }
        }
        return $result;
    }

    $stored = $this->mxchat_reimport_stored_text($entry, $bot_id);
    if (is_wp_error($stored)) {
        $result['outcome'] = 'skipped';
        $result['note']    = $stored->get_error_message();
        return $result;
    }
    $stored_squash = $this->mxchat_reimport_squash($stored);
    $stored_norm   = $this->mxchat_reimport_norm($stored, $is_pdf);
    $stored_title  = $this->mxchat_reimport_norm(strtok($stored, "\n"), false);

    // More than one import route can have written an entry (a product is built
    // one way by auto-sync and another by the bulk import). Take the route whose
    // text shares the most lines with what is stored.
    $stored_lines = $this->mxchat_reimport_line_set($stored);
    $repair = null;
    $best   = -1;
    foreach ($fresh['texts'] as $route => $text) {
        $text = $this->mxchat_reimport_storable($text);
        if ($this->mxchat_reimport_squash($text) === $stored_squash) {
            return $result; // identical to what one import route builds today
        }
        $reasons  = $this->mxchat_reimport_reasons($stored, $text, $is_pdf);
        $same_doc = ($this->mxchat_reimport_norm($text, $is_pdf) === $stored_norm);
        if (!$same_doc && $route !== 'page' && $this->mxchat_reimport_price_code_missing($stored, $text)
            && $this->mxchat_reimport_norm(strtok($text, "\n"), false) === $stored_title) {
            // A product indexed before prices carried their currency code.
            $same_doc = true;
            if (!in_array('currency', $reasons, true)) {
                $reasons[] = 'currency';
            }
        }
        if ($same_doc && !empty($reasons)) {
            $shared = count(array_intersect_key($stored_lines, $this->mxchat_reimport_line_set($text)));
            if ($shared > $best) {
                $best   = $shared;
                $repair = array('reasons' => $reasons, 'fresh' => $text);
            }
        }
    }

    // "Custom tabs missing" (plan e77da7): tried only when none of the fixes
    // above explains the difference, only for a product with custom tabs today,
    // and only against the sync route, the one writer that left the tabs out
    // (auto-sync before 3.2.25). The rewrite is the sync route's text, byte for
    // byte what a save of the product writes. Any other change to the source
    // still fails the comparison and the entry stays left alone.
    if ($repair === null && isset($fresh['texts']['sync']) && !empty($fresh['post_id'])) {
        $tab_block = $this->mxchat_reimport_tab_block((int) $fresh['post_id']);
        if ($tab_block !== '') {
            $text    = $this->mxchat_reimport_storable($fresh['texts']['sync']);
            $reasons = $this->mxchat_reimport_reasons($stored, $text, $is_pdf, $tab_block);
            if (!empty($reasons)) {
                $repair = array('reasons' => $reasons, 'fresh' => $text);
            }
        }
    }

    // "Page text missing" (M6): a page whose text the import now reads from its published
    // page (page builders, very short pages; plan c26d40) was stored before 3.2.26 without
    // that text: its title alone, or the text it had before the builder. The question is the
    // tabs_missing one: is the stored text exactly what this route builds with the saved body
    // in place of the page's text ('plain')? Then the entry lacks only the page's text, which
    // the fallback found clearly longer, and the rewrite is the route's text today, byte for
    // byte what an import (or, for an auto-synced entry, a save) writes. An entry that differs
    // in any other way still fails the comparison and is left alone.
    if ($repair === null && !empty($fresh['plain'])) {
        foreach ($fresh['plain'] as $route => $plain) {
            if (!isset($fresh['texts'][$route]) || $this->mxchat_reimport_norm($this->mxchat_reimport_storable($plain), $is_pdf) !== $stored_norm) {
                continue;
            }
            $reasons   = $this->mxchat_reimport_reasons($stored, $this->mxchat_reimport_storable($plain), $is_pdf);
            $reasons[] = 'page_text_missing';
            $repair    = array('reasons' => $reasons, 'fresh' => $this->mxchat_reimport_storable($fresh['texts'][$route]));
            break;
        }
    }

    if ($repair === null) {
        $result['outcome'] = 'changed';
        $result['note']    = __('its source reads differently now, and not because of these fixes', 'mxchat');
        $post_id = isset($fresh['post_id']) ? (int) $fresh['post_id'] : 0;
        $type    = (string) $entry['content_type'];
        if ($type === 'url') {
            // Imported by address: nothing on this site says when the page changed.
            $result['note'] .= ' ' . __('(imported by address: no edit date to compare)', 'mxchat');
        } elseif ($post_id && $type !== 'content' && $type !== '' && $this->mxchat_reimport_edited_after($entry, $post_id)) {
            // A post, page, product or Media Library file edited after this entry
            // was written (plan a00ef8): offered as "edited", rewritten only when
            // asked. Text an owner typed under a page's address (type content) is
            // never read as edited: there is no import to compare it with.
            $best = -1;
            foreach ($fresh['texts'] as $text) {
                $text   = $this->mxchat_reimport_storable($text);
                $shared = count(array_intersect_key($stored_lines, $this->mxchat_reimport_line_set($text)));
                if ($shared > $best) {
                    $best = $shared;
                    $result['fresh'] = $text;
                }
            }
            $result['outcome'] = 'edited';
            $result['reasons'] = array('edited');
            $result['note']    = __('edited since import', 'mxchat');
            $result['title']   = isset($fresh['title']) ? (string) $fresh['title'] : '';
            $result['post_id'] = $post_id;
            $result['is_file'] = !empty($fresh['is_file']);
        }
        return $result;
    }
    $result['outcome'] = 'repair';
    $result['reasons'] = $repair['reasons'];
    $result['fresh']   = $repair['fresh'];
    $result['title']   = isset($fresh['title']) ? (string) $fresh['title'] : '';
    $result['post_id'] = isset($fresh['post_id']) ? (int) $fresh['post_id'] : 0;
    $result['is_file'] = !empty($fresh['is_file']);
    return $result;
}

/**
 * First look for "page text missing" at an entry outside the date (M6). True only when the
 * post behind the entry is a page-builder page whose published page is read today, and the
 * entry holds, in the comparison form, exactly what the import or a save builds without that
 * page. Reads no page: the full check (mxchat_reimport_evaluate) does that for the entries
 * this lets through. A very short page with no builder is checked only inside the date, so a
 * site's short pages are not read on every check.
 */
private function mxchat_reimport_page_text_suspect(array $entry, $bot_id) {
    $url  = (string) $entry['source_url'];
    $type = (string) $entry['content_type'];
    if (!preg_match('#^https?://#i', $url) || in_array($type, array('url', 'product', 'youtube'), true) || $this->mxchat_reimport_is_pdf($entry)) {
        return false;
    }
    if ($entry['store'] === 'wordpress' && strpos($url, 'mxchat.ai') !== false) {
        return false;
    }
    $post_id = (int) $this->mxchat_url_to_post_id_improved($url);
    $post    = $post_id ? get_post($post_id) : null;
    if (!$post || $post->post_status !== 'publish' || $post->post_type === 'attachment' || $this->mxchat_page_builder_marker($post_id) === '') {
        return false;
    }
    $stored_norm = null;
    foreach (array('sync', 'bulk') as $route) {
        $built = $this->mxchat_reimport_post_text($url, $bot_id, $route, $post, false, false);
        if (!is_array($built) || !empty($built['excluded'])) {
            return false;
        }
        if (!$built['page_wanted']) {
            continue;
        }
        if ($stored_norm === null) {
            $stored = $this->mxchat_reimport_stored_text($entry, $bot_id);
            if (is_wp_error($stored)) {
                return false;
            }
            $stored_norm = $this->mxchat_reimport_norm($stored, false);
        }
        if ($this->mxchat_reimport_norm($this->mxchat_reimport_storable($built['text']), false) === $stored_norm) {
            return true;
        }
    }
    return false;
}

/** An uploaded PDF page stored before 3.2.24 has a manual identity; its header is what marks it as a PDF. */
private function mxchat_reimport_has_pdf_header(array $entry) {
    if ($entry['store'] !== 'wordpress') {
        return false;
    }
    global $wpdb;
    $head = (string) $wpdb->get_var($wpdb->prepare(
        "SELECT LEFT(article_content, 400) FROM {$wpdb->prefix}mxchat_system_prompt_content WHERE id = %d",
        (int) $entry['id']
    ));
    return $head !== '' && $head[0] === '{' && stripos($head, 'pdf') !== false && strpos($head, "\n---\n") !== false;
}

/**
 * The stored pieces of an entry with reading order restored, piece by piece.
 * WordPress rows keep their metadata header byte for byte (as rtl-repair does).
 * @return array[]|WP_Error  each: id, old, new
 */
private function mxchat_reimport_inplace_rows(array $entry, $bot_id) {
    $out = array();
    if ($entry['store'] === 'wordpress') {
        global $wpdb;
        $table = $wpdb->prefix . 'mxchat_system_prompt_content';
        $rows  = ($entry['source_url'] !== '')
            ? $wpdb->get_results($wpdb->prepare("SELECT id, article_content FROM {$table} WHERE source_url = %s ORDER BY id ASC", $entry['source_url']))
            : $wpdb->get_results($wpdb->prepare("SELECT id, article_content FROM {$table} WHERE id = %d", (int) $entry['id']));
        foreach ((array) $rows as $row) {
            list($header, $text) = $this->mxchat_rtl_repair_split((string) $row->article_content);
            $logical = MxChat_Utils::normalize_pdf_rtl($text, 'kb-reimport row ' . $row->id);
            $out[] = array(
                'id'  => (int) $row->id,
                'old' => (string) $row->article_content,
                'new' => $header . (is_string($logical) ? $logical : $text),
            );
        }
        return $out;
    }
    $stored = $this->mxchat_reimport_stored_text($entry, $bot_id);
    if (is_wp_error($stored)) {
        return $stored;
    }
    $logical = MxChat_Utils::normalize_pdf_rtl($stored, 'kb-reimport ' . $entry['id']);
    $out[] = array('id' => (string) $entry['id'], 'old' => $stored, 'new' => is_string($logical) ? $logical : $stored);
    return $out;
}

/** The role an entry is restricted to, read before a rewrite so it can be put back. */
private function mxchat_reimport_role(array $entry) {
    global $wpdb;
    if ($entry['store'] === 'wordpress') {
        $role = ($entry['source_url'] !== '')
            ? $wpdb->get_var($wpdb->prepare("SELECT role_restriction FROM {$wpdb->prefix}mxchat_system_prompt_content WHERE source_url = %s AND role_restriction IS NOT NULL AND role_restriction <> '' AND role_restriction <> 'public' LIMIT 1", $entry['source_url']))
            : $wpdb->get_var($wpdb->prepare("SELECT role_restriction FROM {$wpdb->prefix}mxchat_system_prompt_content WHERE id = %d", (int) $entry['id']));
        return ($role === null || $role === '') ? 'public' : (string) $role;
    }
    $base  = preg_replace('/_chunk_\d+$/', '', (string) $entry['id']);
    $table = $wpdb->prefix . 'mxchat_pinecone_roles';
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
        return 'public';
    }
    $role = $wpdb->get_var($wpdb->prepare(
        "SELECT role_restriction FROM {$table} WHERE (vector_id = %s OR vector_id LIKE %s) AND role_restriction <> 'public' LIMIT 1",
        $base, $wpdb->esc_like($base . '_chunk_') . '%'
    ));
    return ($role === null || $role === '') ? 'public' : (string) $role;
}

/** Put a restriction back on every piece of a rewritten entry. */
private function mxchat_reimport_restore_role(array $entry, $role, $bot_id) {
    if ($role === 'public' || $entry['source_url'] === '') {
        return;
    }
    global $wpdb;
    if ($entry['store'] === 'wordpress') {
        $wpdb->update($wpdb->prefix . 'mxchat_system_prompt_content', array('role_restriction' => $role), array('source_url' => $entry['source_url']), array('%s'), array('%s'));
        if (class_exists('MxChat_Vectorstore_Manager')) {
            MxChat_Vectorstore_Manager::handle_role_change($entry['source_url'], $bot_id, $role);
        }
        return;
    }
    $base = md5($entry['source_url']);
    $ids  = array($base);
    $n    = MxChat_Utils::count_chunks_for_url($entry['source_url'], $bot_id);
    for ($i = 0; $i < (int) $n; $i++) {
        $ids[] = MxChat_Chunker::generate_chunk_vector_id($entry['source_url'], $i);
    }
    foreach (array_unique($ids) as $vector_id) {
        $wpdb->replace($wpdb->prefix . 'mxchat_pinecone_roles', array(
            'vector_id'        => $vector_id,
            'role_restriction' => $role,
            'updated_at'       => current_time('mysql'),
        ), array('%s', '%s', '%s'));
    }
}

/**
 * Rewrite one entry. Re-evaluates first, so a second run (or a source that
 * changed between the scan and the confirm) cannot write something the scan
 * did not show.
 * @return array{outcome:string,reasons:array,note:string}
 */
private function mxchat_reimport_apply_entry(array $entry, $bot_id, $api_key, $rewrite_edited = false) {
    $eval = $this->mxchat_reimport_evaluate($entry, $bot_id);
    if ($eval['outcome'] !== 'repair' && !($rewrite_edited && $eval['outcome'] === 'edited')) {
        return array('outcome' => $eval['outcome'], 'reasons' => array(), 'note' => $eval['note']);
    }
    $role = $this->mxchat_reimport_role($entry);

    if ($eval['mode'] === 'inplace') {
        $rows = $this->mxchat_reimport_inplace_rows($entry, $bot_id);
        if (is_wp_error($rows)) {
            return array('outcome' => 'failed', 'reasons' => $eval['reasons'], 'note' => $rows->get_error_message());
        }
        if ($entry['store'] === 'wordpress') {
            global $wpdb;
            foreach ($rows as $row) {
                if ($row['new'] === $row['old']) {
                    continue;
                }
                $vector = $this->mxchat_reimport_with_backoff(function () use ($row, $api_key, $bot_id) {
                    return MxChat_Utils::regenerate_embedding($row['new'], $api_key, $bot_id);
                });
                if (!is_array($vector)) {
                    // Text and vector stay consistent: no repaired text beside a stale vector.
                    return array('outcome' => 'failed', 'reasons' => $eval['reasons'], 'note' => is_wp_error($vector) ? $vector->get_error_message() : __('the embedding request failed', 'mxchat'));
                }
                $wpdb->update(
                    $wpdb->prefix . 'mxchat_system_prompt_content',
                    array('article_content' => $row['new'], 'embedding_vector' => maybe_serialize($vector)),
                    array('id' => $row['id']),
                    array('%s', '%s'),
                    array('%d')
                );
            }
            return array('outcome' => 'repaired', 'reasons' => $eval['reasons'], 'note' => '');
        }
        if ($entry['source_url'] === '') {
            // A Pinecone record with no source has no stable id to write back to.
            return array('outcome' => 'skipped', 'reasons' => array(), 'note' => __('a manual Pinecone entry: open it on the Knowledge screen and save it to repair it', 'mxchat'));
        }
        $eval['fresh'] = $rows[0]['new'];
    }

    $source_url = $entry['source_url'];
    $type       = $entry['content_type'] !== '' ? $entry['content_type'] : 'content';
    $fresh      = $eval['fresh'];
    $title      = $eval['title'];
    $result     = $this->mxchat_reimport_with_backoff(function () use ($fresh, $source_url, $api_key, $bot_id, $type, $title) {
        return MxChat_Utils::submit_content_to_db($fresh, $source_url, $api_key, md5($source_url), $bot_id, $type, $title);
    });
    if ($result !== true) {
        return array('outcome' => 'failed', 'reasons' => $eval['reasons'], 'note' => is_wp_error($result) ? $result->get_error_message() : __('the entry could not be stored', 'mxchat'));
    }
    $this->mxchat_reimport_restore_role($entry, $role, $bot_id);
    if ($eval['is_file'] && $eval['post_id']) {
        $this->mxchat_remember_attachment_signature($eval['post_id'], $source_url, $fresh);
    }
    return array('outcome' => 'repaired', 'reasons' => $eval['reasons'], 'note' => '');
}

/** Run a write; on a rate-limit answer wait and try again, twice at most. */
private function mxchat_reimport_with_backoff(callable $call) {
    $result = null;
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $result = $call();
        if (!is_wp_error($result) || !preg_match('/\b429\b|rate.?limit|too many requests/i', $result->get_error_message())) {
            return $result;
        }
        if ($attempt < 2) {
            sleep($attempt === 0 ? 2 : 5);
        }
    }
    return $result;
}

private function mxchat_reimport_label(array $entry) {
    if ($entry['source_url'] !== '' && strpos($entry['source_url'], 'mxchat://') !== 0) {
        return $entry['source_url'];
    }
    return sprintf(__('Manual entry %s', 'mxchat'), $entry['id']);
}

private function mxchat_reimport_note(array &$state, $kind, array $entry, $note) {
    if ($state['cap'] > 0 && count($state['notes']) >= $state['cap']) {
        return;
    }
    $state['notes'][] = array('kind' => $kind, 'label' => $this->mxchat_reimport_label($entry), 'note' => $note);
}

/** Scan until the deadline: sort entries into repair / unchanged / changed / skipped. */
private function mxchat_reimport_scan_step(array &$state, $deadline) {
    while (!$state['scan_done'] && microtime(true) < $deadline) {
        $page = $this->mxchat_reimport_list_page($state, 10);
        if (is_wp_error($page)) {
            $state['error'] = $page->get_error_message();
            $state['scan_done'] = true;
            break;
        }
        foreach ($page['entries'] as $entry) {
            $in_window = $this->mxchat_reimport_selected($entry, $state);
            $any_date  = !$in_window && empty($state['before_set']) && $this->mxchat_reimport_selected($entry, $state, true);
            // "Also rewrite edited entries" with the default date (plan a00ef8): an
            // entry whose page was edited after import is stale whatever its own
            // date says, so it is looked at for that one outcome only.
            $for_edit_only = $any_date && !empty($state['with_edited']);
            // "Page text missing" (M6) with the default date: a page-builder page stored
            // without its text by any release before 3.2.26, which may be later than the
            // default date, so it is looked at for that one outcome too. A cheap first look
            // (no page read) passes over every entry that cannot have it.
            $for_page_only = $any_date && ($for_edit_only || $this->mxchat_reimport_page_text_suspect($entry, $state['bot']));
            if (!$in_window && !$for_edit_only && !$for_page_only) {
                continue;
            }
            $eval = $this->mxchat_reimport_evaluate($entry, $state['bot']);
            if (!$in_window
                && !($for_edit_only && $eval['outcome'] === 'edited')
                && !($for_page_only && $eval['outcome'] === 'repair' && in_array('page_text_missing', $eval['reasons'], true))) {
                continue;
            }
            $state['scanned']++;
            if ($eval['outcome'] === 'repair' || ($eval['outcome'] === 'edited' && !empty($state['with_edited']))) {
                unset($entry['text']);
                $entry['reasons'] = $eval['reasons'];
                $entry['label']   = $this->mxchat_reimport_label($entry);
                $state['candidates'][] = $entry;
            } elseif ($eval['outcome'] === 'edited') {
                $state['edited']++;
                $this->mxchat_reimport_note($state, 'edited', $entry, $eval['note']);
            } elseif ($eval['outcome'] === 'unchanged') {
                $state['unchanged']++;
            } elseif ($eval['outcome'] === 'changed') {
                $state['changed']++;
                $this->mxchat_reimport_note($state, 'changed', $entry, $eval['note']);
            } elseif (!empty($eval['quiet'])) {
                $state['unchanged']++;
            } else {
                $state['skipped']++;
                $this->mxchat_reimport_note($state, 'skipped', $entry, $eval['note']);
            }
        }
        if ($page['done']) {
            $state['scan_done'] = true;
        }
    }
    if ($state['scan_done'] && $state['phase'] === 'scan') {
        $state['phase'] = 'scanned';
    }
    $state['updated'] = time();
}

/** Rewrite scanned candidates until the deadline (or $limit repairs). */
private function mxchat_reimport_apply_step(array &$state, $deadline, $api_key, $sleep_ms = 0, $limit = 0) {
    $total = count($state['candidates']);
    while ($state['pos'] < $total && microtime(true) < $deadline) {
        if ($limit > 0 && $state['repaired'] >= $limit) {
            break;
        }
        $i     = $state['pos'];
        $entry = $state['candidates'][$i];
        $done  = $this->mxchat_reimport_apply_entry($entry, $state['bot'], $api_key, !empty($state['with_edited']));
        $state['candidates'][$i]['result'] = $done['outcome'];
        $state['candidates'][$i]['note']   = $done['note'];
        if ($done['outcome'] === 'repaired') {
            $state['repaired']++;
            if ($sleep_ms > 0) {
                usleep($sleep_ms * 1000);
            }
        } elseif ($done['outcome'] === 'failed') {
            $state['failed']++;
        }
        $state['pos']++;
    }
    if ($state['pos'] >= $total || ($limit > 0 && $state['repaired'] >= $limit)) {
        $state['phase'] = 'done';
    }
    $state['updated'] = time();
}

/** Embedding key for a bot, or WP_Error with the reason in plain words. */
private function mxchat_reimport_api_key($bot_id) {
    $bot_options = $this->get_bot_options($bot_id);
    $options     = !empty($bot_options) ? $bot_options : get_option('mxchat_options');
    $preflight   = MxChat_Utils::embedding_preflight($options);
    if (!$preflight['ok']) {
        return new WP_Error('embedding_config', $preflight['reason']);
    }
    return $preflight['api_key'];
}

/**
 * WP-CLI: re-import knowledge entries that were damaged by an import defect
 * fixed in a later release (HTML entities left in the text, currency signs,
 * accents and other marks removed, joiner characters turned into spaces,
 * right-to-left PDF text stored backwards), and product entries saved before
 * 3.2.25 without their custom product tabs.
 *
 * Each entry's text is rebuilt from its source with the current importer and
 * compared with what is stored. An entry is rewritten and re-embedded only
 * when the difference is one of those defects. An entry whose source has
 * simply changed since it was imported is listed and left alone, and so is
 * an entry whose source is gone. Nothing is ever deleted.
 *
 * ## OPTIONS
 *
 * [--dry-run]
 * : List what would be rewritten, with the reason, without changing anything.
 * No embedding request is made.
 *
 * [--source=<source>]
 * : Which entries to check: all (default), upload, manual, or the start of an
 * address (for example https://example.com/docs/).
 *
 * [--before=<date>]
 * : Only entries last written before this date (YYYY-MM-DD). Default
 * 2026-10-10, the release date of the last of these fixes.
 *
 * [--bot=<id>]
 * : The bot whose knowledge base and embedding settings to use. Default: default.
 *
 * [--limit=<n>]
 * : Rewrite at most this many entries, then stop.
 *
 * [--sleep=<ms>]
 * : Pause this many milliseconds after each rewritten entry.
 *
 * [--edited]
 * : Also rewrite entries whose post, page, product or Media Library file was
 * edited after the entry was written (for sites that keep auto-sync off).
 * Without it such entries are listed as "Edited since import, not rewritten".
 * With it the default --before date does not apply to them; a --before you
 * give still does. Entries imported by address have no edit date and are left alone.
 *
 * [--yes]
 * : Proceed when more than 25 entries need re-embedding (API cost gate).
 *
 * ## EXAMPLES
 *
 *     wp mxchat kb-reimport --dry-run
 *     wp mxchat kb-reimport --source=https://example.com/docs/ --limit=50
 *     wp mxchat kb-reimport --before=2026-10-01 --yes
 *     wp mxchat kb-reimport --edited --dry-run
 */
public function cli_kb_reimport($args, $assoc_args) {
    $dry_run = !empty($assoc_args['dry-run']);
    $yes     = !empty($assoc_args['yes']);
    $limit   = isset($assoc_args['limit']) ? max(0, (int) $assoc_args['limit']) : 0;
    $sleep   = isset($assoc_args['sleep']) ? max(0, (int) $assoc_args['sleep']) : 0;
    if (isset($assoc_args['before']) && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $assoc_args['before'])) {
        WP_CLI::error('--before takes a date as YYYY-MM-DD.');
    }

    $state = $this->mxchat_reimport_new_state(array(
        'bot'    => isset($assoc_args['bot']) ? $assoc_args['bot'] : 'default',
        'source' => isset($assoc_args['source']) ? $assoc_args['source'] : 'all',
        'before' => isset($assoc_args['before']) ? $assoc_args['before'] : self::REIMPORT_DEFAULT_BEFORE,
        'cap'    => 0,
        'edited'     => !empty($assoc_args['edited']),
        'before_set' => isset($assoc_args['before']),
    ));
    $stores = array('wordpress' => 'the WordPress database', 'pinecone' => 'Pinecone', 'documents' => 'a Pinecone document index');
    WP_CLI::log(sprintf('Checking entries in %s last written before %s (source: %s).', $stores[$state['store']], $state['before'], $state['source']));
    if ($state['with_edited']) {
        WP_CLI::log($state['before_set']
            ? 'Entries whose page was edited after import are rewritten too (within the --before date).'
            : 'Entries whose page was edited after import are rewritten too, whatever their own date.');
    }

    while (!$state['scan_done']) {
        $this->mxchat_reimport_scan_step($state, microtime(true) + 20);
    }
    if ($state['error'] !== '') {
        WP_CLI::error('The scan stopped: ' . $state['error'] . ' Nothing was changed.');
    }

    $kinds = array('changed' => 'Left alone', 'edited' => 'Edited since import, not rewritten', 'skipped' => 'Skipped');
    foreach ($state['notes'] as $note) {
        WP_CLI::log(sprintf('%s  %s (%s)', isset($kinds[$note['kind']]) ? $kinds[$note['kind']] : 'Skipped', $note['label'], $note['note']));
    }
    foreach ($state['candidates'] as $c) {
        WP_CLI::log(sprintf('%s  %s (%s)', $dry_run ? 'Would rewrite' : 'Will rewrite', $c['label'], $this->mxchat_reimport_reason_words($c['reasons'])));
    }
    $count   = count($state['candidates']);
    $summary = sprintf('%d checked: %d to rewrite, %d already correct, %d left alone (source changed), %d edited since import, %d skipped.', $state['scanned'], $count, $state['unchanged'], $state['changed'], $state['edited'], $state['skipped']);
    if ($dry_run) {
        WP_CLI::success('Dry run. ' . $summary . ' Nothing was changed.');
        return;
    }
    if ($count === 0) {
        WP_CLI::success($summary . ' Nothing to rewrite.');
        return;
    }
    $planned = ($limit > 0) ? min($limit, $count) : $count;
    if ($planned > 25 && !$yes) {
        WP_CLI::error(sprintf('%d entries need re-embedding (more than 25). Re-run with --yes to confirm the API cost, or with --limit. Nothing was changed.', $planned));
    }
    $api_key = $this->mxchat_reimport_api_key($state['bot']);
    if (is_wp_error($api_key)) {
        WP_CLI::error('Embedding configuration problem: ' . $api_key->get_error_message());
    }

    $state['phase'] = 'apply';
    $shown = 0;
    while ($state['phase'] === 'apply') {
        $this->mxchat_reimport_apply_step($state, microtime(true) + 20, $api_key, $sleep, $limit);
        for (; $shown < $state['pos']; $shown++) {
            $c = $state['candidates'][$shown];
            if ($c['result'] === 'repaired') {
                WP_CLI::log(sprintf('Rewritten  %s (%s)', $c['label'], $this->mxchat_reimport_reason_words($c['reasons'])));
            } elseif ($c['result'] === 'failed') {
                WP_CLI::warning(sprintf('Not rewritten  %s: %s. Entry left unchanged.', $c['label'], $c['note']));
            } else {
                WP_CLI::log(sprintf('No longer needed  %s', $c['label']));
            }
        }
    }
    $remaining = $count - $state['pos'];
    WP_CLI::success(sprintf('Rewrote and re-embedded %d entr%s; %d failed%s. %s', $state['repaired'], $state['repaired'] === 1 ? 'y' : 'ies', $state['failed'], $remaining > 0 ? sprintf('; %d left for the next run', $remaining) : '', $summary));
}

/** What the Knowledge screen is shown of a state: counts, a capped list, no entry text. */
private function mxchat_reimport_public_state(array $state) {
    $list = array();
    foreach (array_slice($state['candidates'], 0, 100) as $c) {
        $list[] = array(
            'label'   => $c['label'],
            'reasons' => $c['reasons'],
            'result'  => isset($c['result']) ? $c['result'] : '',
            'note'    => isset($c['note']) ? $c['note'] : '',
        );
    }
    return array(
        'phase'     => $state['phase'],
        'before'    => $state['before'],
        'store'     => $state['store'],
        'scanned'   => (int) $state['scanned'],
        'to_repair' => count($state['candidates']),
        'unchanged' => (int) $state['unchanged'],
        'changed'   => (int) $state['changed'],
        'edited'    => isset($state['edited']) ? (int) $state['edited'] : 0,
        'with_edited' => !empty($state['with_edited']),
        'skipped'   => (int) $state['skipped'],
        'pos'       => (int) $state['pos'],
        'repaired'  => (int) $state['repaired'],
        'failed'    => (int) $state['failed'],
        'error'     => (string) $state['error'],
        'list'      => $list,
        'notes'     => array_slice($state['notes'], 0, 100),
    );
}

/**
 * AJAX: the Knowledge screen's "Re-import affected entries" action, in
 * resumable steps. op = scan (restart=1 begins a new scan), apply, cancel,
 * status. A scan step and an apply step each run for a few seconds and save
 * where they stopped, so a closed tab or a timeout loses nothing.
 */
public function ajax_mxchat_kb_reimport() {
    check_ajax_referer('mxchat_kb_reimport', 'nonce');
    if (!current_user_can('manage_options')) {
        wp_send_json_error(array('message' => __('Permission denied.', 'mxchat')));
    }
    $op    = isset($_POST['op']) ? sanitize_key($_POST['op']) : 'status';
    $state = get_option(self::REIMPORT_STATE_OPTION, array());
    if (!is_array($state) || empty($state['phase'])) {
        $state = array();
    }

    if ($op === 'cancel') {
        delete_option(self::REIMPORT_STATE_OPTION);
        wp_send_json_success(array('state' => array('phase' => 'idle')));
    }
    if ($op === 'status') {
        wp_send_json_success(array('state' => empty($state) ? array('phase' => 'idle') : $this->mxchat_reimport_public_state($state)));
    }

    if ($op === 'scan') {
        if (!empty($_POST['restart']) || empty($state) || $state['phase'] !== 'scan') {
            $before = isset($_POST['before']) ? sanitize_text_field(wp_unslash($_POST['before'])) : self::REIMPORT_DEFAULT_BEFORE;
            $state = $this->mxchat_reimport_new_state(array(
                'bot'        => isset($_POST['bot_id']) ? sanitize_key($_POST['bot_id']) : 'default',
                'before'     => $before,
                'edited'     => !empty($_POST['edited']) && $_POST['edited'] !== '0',
                // The card always posts a date; one left at the default is the default.
                'before_set' => $before !== self::REIMPORT_DEFAULT_BEFORE,
            ));
        }
        $this->mxchat_reimport_scan_step($state, microtime(true) + 8);
        update_option(self::REIMPORT_STATE_OPTION, $state, false);
        wp_send_json_success(array('state' => $this->mxchat_reimport_public_state($state)));
    }

    if ($op === 'apply') {
        if (empty($state) || !in_array($state['phase'], array('scanned', 'apply'), true)) {
            wp_send_json_error(array('message' => __('Check the knowledge base first.', 'mxchat')));
        }
        $api_key = $this->mxchat_reimport_api_key($state['bot']);
        if (is_wp_error($api_key)) {
            wp_send_json_error(array('message' => $api_key->get_error_message()));
        }
        $state['phase'] = 'apply';
        $this->mxchat_reimport_apply_step($state, microtime(true) + 8, $api_key);
        update_option(self::REIMPORT_STATE_OPTION, $state, false);
        wp_send_json_success(array('state' => $this->mxchat_reimport_public_state($state)));
    }

    wp_send_json_error(array('message' => __('Unknown request.', 'mxchat')));
}

public function mxchat_handle_post_delete($post_id) {
    // Get post data before it's deleted
    $post = get_post($post_id);

    // Basic validation
    if (!$post || wp_is_post_revision($post_id)) {
        return;
    }

    $post_type = $post->post_type;
    
    // Check if sync is enabled for this post type
    $should_sync = false;
    
    // Check built-in post types first
    if ($post_type === 'post' && get_option('mxchat_auto_sync_posts') === '1') {
        $should_sync = true;
    } else if ($post_type === 'page' && get_option('mxchat_auto_sync_pages') === '1') {
        $should_sync = true;
    } else {
        // Check custom post types
        $option_name = 'mxchat_auto_sync_' . $post_type;
        if (get_option($option_name) === '1') {
            $should_sync = true;
        }
    }
    
    if (!$should_sync) {
        return;
    }

    // Resolve the pre-trash URL. wp_trash_post renames the slug with "__trashed" before firing
    // this hook, so get_permalink() here would return the trashed URL and md5() would miss the
    // real vector IDs stored under the original URL.
    $source_url = $this->mxchat_resolve_pre_trash_url($post_id);
    if (!$source_url) {
        //error_log('MXChat: Failed to resolve source URL for post ' . $post_id);
        return;
    }

    $this->mxchat_remember_trashed_entry($post, $source_url);

    // Use chunk-aware deletion (handles both chunked and non-chunked content)
    $delete_result = MxChat_Utils::delete_chunks_for_url($source_url, 'default');

    if (is_wp_error($delete_result)) {
        //error_log('MXChat: Chunk-aware deletion failed for URL: ' . $source_url . ' - ' . $delete_result->get_error_message());
    }

    delete_transient('mxchat_prev_url_' . $post_id);
    delete_transient('mxchat_prev_status_' . $post_id);
}

/**
 * Plan 2e5c8c: trashing a post whose type keeps imported entries up to date only
 * remembers that it had an entry (8e8c75's flag), so restoring and publishing it
 * adds it back. A permanent delete clears the flag. Runs before the entry is removed.
 *
 * @param WP_Post|null $post
 * @param string       $source_url The pre-trash address about to be removed.
 */
private function mxchat_remember_trashed_entry($post, $source_url) {
    if (!($post instanceof WP_Post)) {
        return;
    }
    if (current_filter() === 'wp_trash_post') {
        $this->mxchat_remember_unpublished_entry($post, array($source_url));
    } elseif (current_filter() === 'before_delete_post') {
        delete_post_meta($post->ID, self::KB_UNPUBLISHED_META);
    }
}

/**
 * Resolve the source URL for a post being trashed/deleted.
 *
 * Why: wp_trash_post appends "__trashed" to the slug before the wp_trash_post action fires, so
 * get_permalink() returns a URL whose md5() won't match the vector IDs stored in Pinecone or
 * the source_url rows in the WP DB. Prefer the URL captured by mxchat_store_pre_update_status
 * (runs on pre_post_update, before the rename); fall back to stripping the __trashed suffix.
 */
private function mxchat_resolve_pre_trash_url($post_id) {
    $previous_url = get_transient('mxchat_prev_url_' . $post_id);
    if (!empty($previous_url)) {
        return $previous_url;
    }

    $current = get_permalink($post_id);
    if (!$current) {
        return '';
    }
    return preg_replace('#__trashed(/?)$#', '$1', $current);
}



public function mxchat_handle_product_change($post_id, $post, $update) {
    if ($post->post_type !== 'product') {
        return;
    }

    if ($post->post_status === 'publish') {
        add_action('shutdown', function() use ($post_id) {
            $product = wc_get_product($post_id);
            if ($product) {
                $this->mxchat_store_product_embedding($product);
            }
        });
    }
}

/**
 * Store WooCommerce product embeddings
 */
private function mxchat_store_product_embedding($product) {
    if (!isset($this->options['enable_woocommerce_integration']) ||
        !in_array($this->options['enable_woocommerce_integration'], ['1', 'on'])) {
        return;
    }

    $source_url = get_permalink($product->get_id());
    $product_id = $product->get_id();

    // This writer is Auto-Sync for products whenever the integration is on, so it
    // honours the same developer filters and "Keep imported entries up to date only"
    // switch as mxchat_index_published_post() (plan 9dd0da). The filtered post itself
    // is not used: product text is built from the WooCommerce object.
    $product_post = get_post($product_id);
    if ($product_post instanceof WP_Post) {
        if ($this->mxchat_index_filters($product_post, 'auto_sync', 'default') === null) {
            $this->mxchat_remove_excluded_entry($source_url);
            delete_post_meta($product_id, self::KB_UNPUBLISHED_META);
            return;
        }
        if ($this->mxchat_auto_sync_existing_only('product') && !$this->mxchat_kb_has_entry($source_url, $product_id)) {
            return;
        }
    }

    // Build product content via the shared WC-object assembler (a3d60c) — this
    // writer owns product rows whenever the integration is on.
    $content = $this->mxchat_prepare_product_content_for_indexing($product);

    // Embedding decision — custom-provider-aware (plan cbd5fd); silent-return
    // shape preserved.
    $preflight = MxChat_Utils::embedding_preflight(get_option('mxchat_options'));
    if (!$preflight['ok']) {
        //error_log('MxChat Auto-sync: embedding pre-flight failed: ' . $preflight['reason']);
        return;
    }
    $api_key = $preflight['api_key'];

    if ($this->mxchat_kb_entry_is_current($source_url, $content)) {
        delete_post_meta($product_id, self::KB_UNPUBLISHED_META);
        $this->apply_role_restriction_to_post($product_id, $source_url);
        return;
    }

    // Use the centralized utility function for storage
    $result = MxChat_Utils::submit_content_to_db(
        $content,
        $source_url,
        $api_key,
        md5($source_url) // Vector ID for Pinecone
    );

    //   After successful storage, apply role restriction based on tags
    if (!is_wp_error($result)) {
        delete_post_meta($product_id, self::KB_UNPUBLISHED_META); // back in (plan 2e5c8c)
        $this->apply_role_restriction_to_post($product_id, $source_url);
    }

    if (is_wp_error($result)) {
        //error_log('MxChat WooCommerce sync failed for product ' . $product_id . ': ' . $result->get_error_message());
    }
}

public function mxchat_handle_product_delete($post_id) {
    if (get_post_type($post_id) !== 'product') {
        return;
    }

    $source_url = $this->mxchat_resolve_pre_trash_url($post_id);
    if (!$source_url) {
        return;
    }

    $this->mxchat_remember_trashed_entry(get_post($post_id), $source_url);

    // Chunk-aware deletion (routes to Pinecone or WP DB and removes base + all chunks)
    MxChat_Utils::delete_chunks_for_url($source_url, 'default');

    delete_transient('mxchat_prev_url_' . $post_id);
    delete_transient('mxchat_prev_status_' . $post_id);
}

/**
 * Handle individual Pinecone content deletion
 */
public function mxchat_handle_pinecone_prompt_delete() {
    // Check permissions
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You do not have sufficient permissions.', 'mxchat'));
    }
    
    // Verify nonce
    if (!isset($_GET['_wpnonce']) || !wp_verify_nonce($_GET['_wpnonce'], 'mxchat_delete_pinecone_prompt_nonce')) {
        wp_die(esc_html__('Security check failed.', 'mxchat'));
    }
    
    $vector_id = isset($_GET['vector_id']) ? sanitize_text_field($_GET['vector_id']) : '';
    
    if (empty($vector_id)) {
        set_transient('mxchat_admin_notice_error', 
            esc_html__('Invalid vector ID.', 'mxchat'), 
            30
        );
        wp_safe_redirect(admin_url('admin.php?page=mxchat-prompts'));
        exit;
    }
    
    // Get Pinecone settings
    $pinecone_options = get_option('mxchat_pinecone_addon_options', array());
    $use_pinecone = ($pinecone_options['mxchat_use_pinecone'] ?? '0') === '1';
    
    if (!$use_pinecone || empty($pinecone_options['mxchat_pinecone_api_key'])) {
        set_transient('mxchat_admin_notice_error', 
            esc_html__('Pinecone is not properly configured.', 'mxchat'), 
            30
        );
        wp_safe_redirect(admin_url('admin.php?page=mxchat-prompts'));
        exit;
    }
    
    // Delete from Pinecone
    $pinecone_manager = MxChat_Pinecone_Manager::get_instance();
    $result = $pinecone_manager->mxchat_delete_from_pinecone_by_vector_id(
        $vector_id,
        $pinecone_options['mxchat_pinecone_api_key'],
        $pinecone_options['mxchat_pinecone_host'],
        $pinecone_options['mxchat_pinecone_namespace'] ?? ''
    );
    
    if ($result['success']) {
        // Mirror the removal to the OpenAI Vector Store mapping (plan 15b5c6);
        // a chunk vector id reduces to its base entry there.
        if (class_exists('MxChat_Vectorstore_Manager')) {
            MxChat_Vectorstore_Manager::sync_delete_by_key($vector_id, 'default');
        }
        MxChat_Utils::forget_attachment_signature_by_key($vector_id, 'default');
        // No cache clearing needed since we removed caching
        set_transient('mxchat_admin_notice_success',
            esc_html__('Entry deleted successfully from Pinecone.', 'mxchat'),
            30
        );
    } else {
        set_transient('mxchat_admin_notice_error', 
            esc_html__('Failed to delete entry: ', 'mxchat') . $result['message'], 
            30
        );
    }
    
    wp_safe_redirect(admin_url('admin.php?page=mxchat-prompts'));
    exit;
}
/**
 * Handle individual Pinecone content deletion via AJAX
 */
public function ajax_mxchat_delete_pinecone_prompt() {
    // Verify nonce and permissions
    if (!check_ajax_referer('mxchat_delete_pinecone_prompt_nonce', 'nonce', false)) {
        wp_send_json_error('Invalid nonce');
        exit;
    }
    
    if (!current_user_can('manage_options')) {
        wp_send_json_error('Unauthorized access');
        exit;
    }
    
    $vector_id = isset($_POST['vector_id']) ? sanitize_text_field($_POST['vector_id']) : '';
    $bot_id = isset($_POST['bot_id']) ? sanitize_text_field($_POST['bot_id']) : 'default';
    
    if (empty($vector_id)) {
        wp_send_json_error('Missing vector ID');
        exit;
    }
    
    // Get bot-specific Pinecone settings
    $pinecone_manager = MxChat_Pinecone_Manager::get_instance();
    $pinecone_options = $pinecone_manager->mxchat_get_bot_pinecone_options($bot_id);
    
    $use_pinecone = ($pinecone_options['mxchat_use_pinecone'] ?? '0') === '1';
    
    if (!$use_pinecone || empty($pinecone_options['mxchat_pinecone_api_key'])) {
        wp_send_json_error('Pinecone is not properly configured for bot: ' . $bot_id);
        exit;
    }
    
    // Delete from the correct Pinecone index and namespace
    $result = $pinecone_manager->mxchat_delete_from_pinecone_by_vector_id(
        $vector_id,
        $pinecone_options['mxchat_pinecone_api_key'],
        $pinecone_options['mxchat_pinecone_host'],
        $pinecone_options['mxchat_pinecone_namespace'] ?? ''
    );
    
    if ($result['success']) {
        // Mirror the removal to the OpenAI Vector Store mapping (plan 15b5c6)
        if (class_exists('MxChat_Vectorstore_Manager')) {
            MxChat_Vectorstore_Manager::sync_delete_by_key($vector_id, $bot_id);
        }
        // A media entry removed here must lose its auto-sync signature too,
        // or the file is skipped as "unchanged" on every later save (b0ae54).
        MxChat_Utils::forget_attachment_signature_by_key($vector_id, $bot_id);
        // No cache clearing needed since we removed caching
        wp_send_json_success(array(
            'message' => 'Entry deleted successfully from Pinecone',
            'vector_id' => $vector_id,
            'bot_id' => $bot_id
        ));
    } else {
        MxChat_Admin::mxchat_log_debug('pinecone_error', 'Failed to delete from Pinecone: ' . $result['message'], array('vector_id' => $vector_id, 'bot_id' => $bot_id));
        wp_send_json_error('Failed to delete from Pinecone: ' . $result['message']);
    }
    
    exit;
}

/**
 * Handle deletion of all chunks for a given source URL via AJAX
 * Follows the same pattern as ajax_mxchat_delete_pinecone_prompt
 */
public function ajax_mxchat_delete_chunks_by_url() {
    // Verify nonce and permissions
    if (!check_ajax_referer('mxchat_delete_chunks_nonce', 'nonce', false)) {
        wp_send_json_error('Invalid nonce');
        exit;
    }

    if (!current_user_can('manage_options')) {
        wp_send_json_error('Unauthorized access');
        exit;
    }

    // Identity-preserving (plan dcc19d): esc_url_raw() empties upload:// and
    // mxchat:// identities, so a chunked uploaded file or manual entry could
    // not be deleted from its group row ("Missing source URL").
    $source_url = $this->sanitize_entry_source_url(isset($_POST['source_url']) ? wp_unslash($_POST['source_url']) : '');
    $data_source = isset($_POST['data_source']) ? sanitize_text_field($_POST['data_source']) : 'wordpress';
    $bot_id = isset($_POST['bot_id']) ? sanitize_text_field($_POST['bot_id']) : 'default';

    if (empty($source_url)) {
        wp_send_json_error('Missing source URL');
        exit;
    }

    // Generate the base vector ID from the source URL (same as how chunks are created)
    $base_vector_id = md5($source_url);

    if ($data_source === 'pinecone') {
        // Get bot-specific Pinecone settings (same as working delete function)
        $pinecone_manager = MxChat_Pinecone_Manager::get_instance();
        $pinecone_options = $pinecone_manager->mxchat_get_bot_pinecone_options($bot_id);

        $use_pinecone = ($pinecone_options['mxchat_use_pinecone'] ?? '0') === '1';

        if (!$use_pinecone || empty($pinecone_options['mxchat_pinecone_api_key'])) {
            wp_send_json_error('Pinecone is not properly configured for bot: ' . $bot_id);
            exit;
        }

        $api_key = $pinecone_options['mxchat_pinecone_api_key'];
        $host = $pinecone_options['mxchat_pinecone_host'];
        $namespace = $pinecone_options['mxchat_pinecone_namespace'] ?? '';

        // Document index (plan 362c31): base id + chunk ids through the documents API.
        if (class_exists('MxChat_Pinecone_Documents') && MxChat_Pinecone_Documents::is_document_options($pinecone_options)) {
            $docs_cfg = MxChat_Pinecone_Documents::cfg_from_options($pinecone_options);
            $doc_ids  = array_merge(array($base_vector_id), MxChat_Pinecone_Documents::list_ids($base_vector_id . '_chunk_', $docs_cfg));
            $doc_result = MxChat_Pinecone_Documents::delete_ids($doc_ids, $docs_cfg);
            if (is_wp_error($doc_result)) {
                MxChat_Admin::mxchat_log_debug('pinecone_error', 'Failed to delete documents from Pinecone: ' . $doc_result->get_error_message(), array('source_url' => $source_url));
                wp_send_json_error('Failed to delete from Pinecone: ' . $doc_result->get_error_message());
                exit;
            }
            if (class_exists('MxChat_Vectorstore_Manager')) {
                MxChat_Vectorstore_Manager::sync_delete_entry($source_url, $bot_id);
            }
            MxChat_Utils::forget_attachment_signature($source_url, $bot_id);
            wp_send_json_success(array(
                'message' => 'All chunks deleted successfully from Pinecone',
                'source_url' => $source_url,
                'deleted_count' => count($doc_ids)
            ));
            exit;
        }

        // Collect all vector IDs to delete
        $vectors_to_delete = array();

        // Add the original single-vector ID (for non-chunked content)
        $vectors_to_delete[] = $base_vector_id;

        // Use Pinecone list API to find all chunk vectors with this prefix
        // NOTE: Pinecone List API is a GET request with query parameters, not POST
        $prefix = $base_vector_id . '_chunk_';

        $query_params = array(
            'prefix' => $prefix,
            'limit' => 100
        );

        if (!empty($namespace)) {
            $query_params['namespace'] = $namespace;
        }

        $list_url = "https://{$host}/vectors/list?" . http_build_query($query_params);

        $list_response = wp_remote_get($list_url, array(
            'headers' => array(
                'Api-Key' => $api_key,
                'accept' => 'application/json'
            ),
            'timeout' => 30
        ));

        if (!is_wp_error($list_response)) {
            $list_body_response = wp_remote_retrieve_body($list_response);
            $list_data = json_decode($list_body_response, true);
            if (!empty($list_data['vectors'])) {
                foreach ($list_data['vectors'] as $vector) {
                    if (isset($vector['id'])) {
                        $vectors_to_delete[] = $vector['id'];
                    }
                }
            }
        }

        if (empty($vectors_to_delete)) {
            // Entry already gone from Pinecone — still clear any mirrored
            // Vector Store file so it can't outlive the entry (plan 15b5c6).
            if (class_exists('MxChat_Vectorstore_Manager')) {
                MxChat_Vectorstore_Manager::sync_delete_entry($source_url, $bot_id);
            }
            MxChat_Utils::forget_attachment_signature($source_url, $bot_id);
            wp_send_json_success(array(
                'message' => 'No vectors found to delete',
                'source_url' => $source_url
            ));
            exit;
        }

        // Delete all vectors using the same endpoint as the working function
        $delete_url = "https://{$host}/vectors/delete";

        $delete_body = array(
            'ids' => $vectors_to_delete
        );

        if (!empty($namespace)) {
            $delete_body['namespace'] = $namespace;
        }

        $delete_response = wp_remote_post($delete_url, array(
            'headers' => array(
                'Api-Key' => $api_key,
                'accept' => 'application/json',
                'content-type' => 'application/json'
            ),
            'body' => wp_json_encode($delete_body),
            'timeout' => 30
        ));

        if (is_wp_error($delete_response)) {
            MxChat_Admin::mxchat_log_debug('pinecone_error', 'Failed to delete chunks from Pinecone: ' . $delete_response->get_error_message(), array('source_url' => $source_url));
            wp_send_json_error('Failed to delete from Pinecone: ' . $delete_response->get_error_message());
            exit;
        }

        $response_code = wp_remote_retrieve_response_code($delete_response);

        if ($response_code !== 200) {
            MxChat_Admin::mxchat_log_debug('pinecone_error', 'Pinecone API error (HTTP ' . $response_code . ')', array('source_url' => $source_url));
            wp_send_json_error('Pinecone API error (HTTP ' . $response_code . ')');
            exit;
        }

        // Mirror the removal to the OpenAI Vector Store (plan 15b5c6)
        if (class_exists('MxChat_Vectorstore_Manager')) {
            MxChat_Vectorstore_Manager::sync_delete_entry($source_url, $bot_id);
        }
        MxChat_Utils::forget_attachment_signature($source_url, $bot_id);

        wp_send_json_success(array(
            'message' => 'All chunks deleted successfully from Pinecone',
            'source_url' => $source_url,
            'deleted_count' => count($vectors_to_delete)
        ));

    } else {
        // Multi-Bot (12-06): with another bot selected this table is the one
        // every bot shares; a delete here would remove the entry for all bots.
        if (MxChat_Pinecone_Manager::get_instance()->mxchat_bot_view_is_shared_table($bot_id)) {
            wp_send_json_error(MxChat_Pinecone_Manager::mxchat_shared_table_delete_message());
            exit;
        }

        // WordPress database deletion
        global $wpdb;
        $table_name = $wpdb->prefix . 'mxchat_system_prompt_content';

        $result = $wpdb->delete(
            $table_name,
            array('source_url' => $source_url),
            array('%s')
        );

        if ($result === false) {
            MxChat_Admin::mxchat_log_debug('database_error', 'Failed to delete from database: ' . $wpdb->last_error, array('source_url' => $source_url));
            wp_send_json_error('Failed to delete from database: ' . $wpdb->last_error);
            exit;
        }

        // Mirror the removal to the OpenAI Vector Store (plan 15b5c6)
        if (class_exists('MxChat_Vectorstore_Manager')) {
            MxChat_Vectorstore_Manager::sync_delete_entry($source_url, $bot_id);
        }
        // The delete above removed every bot's rows for this URL.
        MxChat_Utils::forget_attachment_signature($source_url, 'default');

        wp_send_json_success(array(
            'message' => 'All chunks deleted successfully from database',
            'source_url' => $source_url,
            'deleted_count' => $result
        ));
    }

    exit;
}

/**
 * Handle individual WordPress database content deletion via AJAX
 * Mirrors the Pinecone delete handler but for WordPress database entries
 */
public function ajax_mxchat_delete_wordpress_prompt() {
    // Verify nonce and permissions
    if (!check_ajax_referer('mxchat_delete_wordpress_prompt_nonce', 'nonce', false)) {
        wp_send_json_error('Invalid nonce');
        exit;
    }

    if (!current_user_can('manage_options')) {
        wp_send_json_error('Unauthorized access');
        exit;
    }

    $entry_id = isset($_POST['entry_id']) ? intval($_POST['entry_id']) : 0;
    $bot_id = isset($_POST['bot_id']) ? sanitize_text_field(wp_unslash($_POST['bot_id'])) : 'default';

    if (empty($entry_id)) {
        wp_send_json_error('Missing entry ID');
        exit;
    }

    // Multi-Bot (12-06): the shared table, seen from another bot (see
    // MxChat_Pinecone_Manager::mxchat_bot_view_is_shared_table()).
    if (MxChat_Pinecone_Manager::get_instance()->mxchat_bot_view_is_shared_table($bot_id)) {
        wp_send_json_error(MxChat_Pinecone_Manager::mxchat_shared_table_delete_message());
        exit;
    }

    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_system_prompt_content';

    // Capture the identity BEFORE the row disappears — needed to mirror the
    // change into the Vector Store (plan 15b5c6).
    $source_url = $wpdb->get_var($wpdb->prepare(
        "SELECT source_url FROM {$table_name} WHERE id = %d",
        $entry_id
    ));

    // Clear cache for this entry
    wp_cache_delete('prompt_' . $entry_id, 'mxchat_prompts');

    // Delete from database
    $result = $wpdb->delete(
        $table_name,
        array('id' => $entry_id),
        array('%d')
    );

    if ($result !== false) {
        // Mirror to the Vector Store: if sibling rows remain (this was one
        // chunk of a larger entry) the entry's file is REFRESHED from what's
        // left; if none remain, the file is removed.
        if (!empty($source_url)) {
            $remaining = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$table_name} WHERE source_url = %s",
                $source_url
            ));
            if (class_exists('MxChat_Vectorstore_Manager')) {
                if ($remaining > 0) {
                    MxChat_Vectorstore_Manager::sync_upsert_entry($source_url, '', 'default');
                } else {
                    MxChat_Vectorstore_Manager::sync_delete_entry($source_url, 'default');
                }
            }
            // Last row of a media entry gone: drop its auto-sync signature (b0ae54).
            if ($remaining === 0) {
                MxChat_Utils::forget_attachment_signature($source_url, 'default');
            }
        }

        wp_send_json_success(array(
            'message' => 'Entry deleted successfully',
            'entry_id' => $entry_id
        ));
    } else {
        wp_send_json_error('Failed to delete entry from database');
    }

    exit;
}

/**
 * Handle bulk deletion of knowledge entries via AJAX
 * Supports both Pinecone and WordPress database entries
 */
public function ajax_mxchat_bulk_delete_knowledge() {
    // Verify nonce and permissions
    if (!check_ajax_referer('mxchat_bulk_delete_knowledge_nonce', 'nonce', false)) {
        wp_send_json_error('Invalid nonce');
        exit;
    }

    if (!current_user_can('manage_options')) {
        wp_send_json_error('Unauthorized access');
        exit;
    }

    $entries = isset($_POST['entries']) ? $_POST['entries'] : array();
    $bot_id = isset($_POST['bot_id']) ? sanitize_text_field($_POST['bot_id']) : 'default';

    if (empty($entries) || !is_array($entries)) {
        wp_send_json_error('No entries provided');
        exit;
    }

    // Multi-Bot (12-06): every entry on a shared-table view is a row all bots
    // read; refuse the whole request before anything is deleted.
    if (MxChat_Pinecone_Manager::get_instance()->mxchat_bot_view_is_shared_table($bot_id)) {
        wp_send_json_error(MxChat_Pinecone_Manager::mxchat_shared_table_delete_message());
        exit;
    }

    // Extend execution time — bulk Pinecone operations can take a while
    if (function_exists('set_time_limit')) {
        set_time_limit(120);
    }

    $success_ids = array();
    $failed_ids = array();
    $errors = array();

    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_system_prompt_content';

    // Get Pinecone manager for Pinecone deletions
    $pinecone_manager = MxChat_Pinecone_Manager::get_instance();
    $pinecone_options = $pinecone_manager->mxchat_get_bot_pinecone_options($bot_id);
    $use_pinecone = ($pinecone_options['mxchat_use_pinecone'] ?? '0') === '1';

    $api_key = $pinecone_options['mxchat_pinecone_api_key'] ?? '';
    $host = $pinecone_options['mxchat_pinecone_host'] ?? '';
    $namespace = $pinecone_options['mxchat_pinecone_namespace'] ?? '';
    // Document index (plan 362c31): list + delete go through the documents API below.
    $bulk_docs = class_exists('MxChat_Pinecone_Documents') && MxChat_Pinecone_Documents::is_document_options($pinecone_options);
    $bulk_docs_cfg = $bulk_docs ? MxChat_Pinecone_Documents::cfg_from_options($pinecone_options) : array();

    // =============================================
    // PHASE 1: Collect all Pinecone vector IDs
    // and separate WordPress entries
    // =============================================
    $pinecone_entry_ids = array();  // entry IDs that are pinecone-sourced
    $wordpress_entries = array();   // entries for WordPress DB deletion
    $all_vector_ids = array();      // all pinecone vector IDs to delete in one batch
    $vs_mirror_urls = array();      // Vector Store mirror: URLs to delete (plan 15b5c6)
    $vs_mirror_keys = array();      // Vector Store mirror: bare vector ids to delete

    foreach ($entries as $entry) {
        $entry_id = sanitize_text_field($entry['id'] ?? '');
        $source = sanitize_text_field($entry['source'] ?? 'wordpress');
        $source_url = isset($entry['sourceUrl']) ? esc_url_raw($entry['sourceUrl']) : '';
        $is_group = isset($entry['isGroup']) && ($entry['isGroup'] === true || $entry['isGroup'] === 'true');

        if (empty($entry_id)) {
            continue;
        }

        if ($source === 'pinecone') {
            if (!$use_pinecone || empty($api_key)) {
                $failed_ids[] = $entry_id;
                $errors[] = "Pinecone not configured for entry: $entry_id";
                continue;
            }

            $pinecone_entry_ids[] = $entry_id;

            if ($is_group && !empty($source_url)) {
                // Grouped/chunked entry: collect base ID + chunk IDs via List API
                $base_vector_id = md5($source_url);
                $all_vector_ids[] = $base_vector_id;

                if ($bulk_docs) {
                    $all_vector_ids = array_merge($all_vector_ids, MxChat_Pinecone_Documents::list_ids($base_vector_id . '_chunk_', $bulk_docs_cfg));
                } else {
                $list_url = 'https://' . $host . '/vectors/list?prefix=' . urlencode($base_vector_id . '_chunk_') . '&limit=100';
                if (!empty($namespace)) {
                    $list_url .= '&namespace=' . rawurlencode($namespace);
                }
                $list_response = wp_remote_get($list_url, array(
                    'headers' => array(
                        'Api-Key' => $api_key,
                        'accept' => 'application/json'
                    ),
                    'timeout' => 30
                ));

                if (!is_wp_error($list_response)) {
                    $list_body = json_decode(wp_remote_retrieve_body($list_response), true);
                    if (!empty($list_body['vectors']) && is_array($list_body['vectors'])) {
                        foreach ($list_body['vectors'] as $vector) {
                            if (isset($vector['id'])) {
                                $all_vector_ids[] = $vector['id'];
                            }
                        }
                    }
                }
                } // end classic (vector index) list
            } else {
                // Single entry: the entry_id IS the vector ID
                $all_vector_ids[] = $entry_id;
            }

            if (!empty($source_url)) {
                $vs_mirror_urls[] = $source_url;
            } else {
                $vs_mirror_keys[] = $entry_id;
            }
        } else {
            $wordpress_entries[] = $entry;
        }
    }

    // =============================================
    // PHASE 2: Single batch delete to Pinecone
    // =============================================
    if (!empty($all_vector_ids)) {
        $all_vector_ids = array_values(array_unique($all_vector_ids));
        $pinecone_success = true;
        $batches = array_chunk($all_vector_ids, 100);

        // Document index (plan 362c31): one documents/delete call for every id.
        if ($bulk_docs) {
            $doc_result = MxChat_Pinecone_Documents::delete_ids($all_vector_ids, $bulk_docs_cfg);
            if (is_wp_error($doc_result)) {
                $pinecone_success = false;
                $errors[] = 'Pinecone batch deletion failed: ' . $doc_result->get_error_message();
                MxChat_Admin::mxchat_log_debug('pinecone_error', 'Bulk delete (document index) failed: ' . $doc_result->get_error_message());
            }
        } else
        foreach ($batches as $batch) {
            $delete_body = array('ids' => $batch);
            if (!empty($namespace)) {
                $delete_body['namespace'] = $namespace;
            }
            $delete_response = wp_remote_post("https://{$host}/vectors/delete", array(
                'headers' => array(
                    'Api-Key' => $api_key,
                    'accept' => 'application/json',
                    'content-type' => 'application/json'
                ),
                'body' => wp_json_encode($delete_body),
                'timeout' => 60
            ));

            if (is_wp_error($delete_response)) {
                $pinecone_success = false;
                $errors[] = 'Pinecone batch deletion failed: ' . $delete_response->get_error_message();
                MxChat_Admin::mxchat_log_debug('pinecone_error', 'Bulk delete batch failed: ' . $delete_response->get_error_message());
            } else {
                $response_code = wp_remote_retrieve_response_code($delete_response);
                if ($response_code !== 200) {
                    $pinecone_success = false;
                    $response_body = wp_remote_retrieve_body($delete_response);
                    $errors[] = "Pinecone API error (HTTP $response_code)";
                    MxChat_Admin::mxchat_log_debug('pinecone_error', 'Bulk delete batch failed (HTTP ' . $response_code . ')', array('response' => substr($response_body, 0, 200)));
                }
            }
        }

        // Mark all pinecone entries based on batch result
        foreach ($pinecone_entry_ids as $eid) {
            if ($pinecone_success) {
                $success_ids[] = $eid;
            } else {
                $failed_ids[] = $eid;
            }
        }

        // Mirror the removals to the OpenAI Vector Store (plan 15b5c6)
        if ($pinecone_success && class_exists('MxChat_Vectorstore_Manager')) {
            foreach (array_unique($vs_mirror_urls) as $vs_url) {
                MxChat_Vectorstore_Manager::sync_delete_entry($vs_url, $bot_id);
            }
            foreach (array_unique($vs_mirror_keys) as $vs_key) {
                MxChat_Vectorstore_Manager::sync_delete_by_key($vs_key, $bot_id);
            }
        }
        // Media entries removed here lose their auto-sync signature (b0ae54).
        if ($pinecone_success) {
            foreach (array_unique($vs_mirror_urls) as $vs_url) {
                MxChat_Utils::forget_attachment_signature($vs_url, $bot_id);
            }
            foreach (array_unique($vs_mirror_keys) as $vs_key) {
                MxChat_Utils::forget_attachment_signature_by_key($vs_key, $bot_id);
            }
        }
    }

    // =============================================
    // PHASE 3: WordPress database deletions
    // =============================================
    foreach ($wordpress_entries as $entry) {
        $entry_id = sanitize_text_field($entry['id'] ?? '');
        $source_url = isset($entry['sourceUrl']) ? esc_url_raw($entry['sourceUrl']) : '';
        $is_group = isset($entry['isGroup']) && ($entry['isGroup'] === true || $entry['isGroup'] === 'true');

        if (empty($entry_id)) {
            continue;
        }

        try {
            if ($is_group && !empty($source_url)) {
                $result = $wpdb->delete(
                    $table_name,
                    array('source_url' => $source_url),
                    array('%s')
                );
                $row_url = $source_url;
            } else {
                // Identity captured pre-delete for the Vector Store mirror
                $row_url = $wpdb->get_var($wpdb->prepare(
                    "SELECT source_url FROM {$table_name} WHERE id = %d",
                    intval($entry_id)
                ));
                wp_cache_delete('prompt_' . $entry_id, 'mxchat_prompts');
                $result = $wpdb->delete(
                    $table_name,
                    array('id' => intval($entry_id)),
                    array('%d')
                );
            }

            if ($result !== false) {
                $success_ids[] = $entry_id;
                // Mirror to the Vector Store: refresh the entry's file when
                // sibling chunk rows survive, remove it when none do.
                if (!empty($row_url)) {
                    $remaining = (int) $wpdb->get_var($wpdb->prepare(
                        "SELECT COUNT(*) FROM {$table_name} WHERE source_url = %s",
                        $row_url
                    ));
                    if (class_exists('MxChat_Vectorstore_Manager')) {
                        if ($remaining > 0) {
                            MxChat_Vectorstore_Manager::sync_upsert_entry($row_url, '', $bot_id);
                        } else {
                            MxChat_Vectorstore_Manager::sync_delete_entry($row_url, $bot_id);
                        }
                    }
                    if ($remaining === 0) {
                        MxChat_Utils::forget_attachment_signature($row_url, 'default');
                    }
                }
            } else {
                $failed_ids[] = $entry_id;
                $errors[] = "Database error for entry: $entry_id";
            }
        } catch (Exception $e) {
            $failed_ids[] = $entry_id;
            $errors[] = $e->getMessage();
        }
    }

    wp_send_json_success(array(
        'success_ids' => $success_ids,
        'failed_ids' => $failed_ids,
        'errors' => $errors,
        'total_processed' => count($success_ids) + count($failed_ids)
    ));

    exit;
}

/**
 *   Get the roles offered for a knowledge-entry restriction.
 *
 *   Built from the site's ACTUAL roles (wp_roles()->get_names()) rather than a
 *   hardcoded five, so roles added by User Role Editor / Members / a membership
 *   plugin can be restricted to. The two virtual levels stay first, and the
 *   built-in five keep their existing keys AND their existing labels, so
 *   restrictions already stored on entries continue to mean what they meant.
 */
public function mxchat_get_role_options() {
    return self::mxchat_role_options();
}

/**
 *   The same list, callable without an instance.
 *
 *   The constructor registers hooks, so anything outside this class that needs
 *   the role list (the post meta box) must not instantiate one just to read it.
 */
public static function mxchat_role_options() {
    // Existing labels, in the existing order. A built-in that a site has
    // removed is simply not offered.
    $builtin_labels = array(
        'subscriber'    => __('Subscribers & Above', 'mxchat'),
        'contributor'   => __('Contributors & Above', 'mxchat'),
        'author'        => __('Authors & Above', 'mxchat'),
        'editor'        => __('Editors & Above', 'mxchat'),
        'administrator' => __('Administrators Only', 'mxchat'),
    );

    $options = array(
        'public'    => __('Public (Everyone)', 'mxchat'),
        'logged_in' => __('Logged In Users', 'mxchat'),
    );

    $site_roles = function_exists('wp_roles') ? wp_roles()->get_names() : array();
    if (empty($site_roles) || !is_array($site_roles)) {
        // No roles readable (very early boot): fall back to the built-in set so
        // the dropdown is never empty.
        return array_merge($options, $builtin_labels);
    }

    foreach ($builtin_labels as $slug => $label) {
        if (isset($site_roles[$slug])) {
            $options[$slug] = $label;
        }
    }

    // Everything else the site defines, alphabetical by display name.
    $custom = array();
    foreach ($site_roles as $slug => $name) {
        if (!isset($builtin_labels[$slug])) {
            $custom[$slug] = translate_user_role($name);
        }
    }
    asort($custom);

    return array_merge($options, $custom);
}

/**
 *   Check if the current user may see content carrying a role restriction.
 *
 *   Access is granted when the user holds the required role outright, or holds
 *   a role whose capabilities are a superset of the required role's. That keeps
 *   the built-in "& Above" ladder exactly as it was — administrator's caps
 *   cover editor's, editor's cover author's, and so on down to subscriber —
 *   while working for any custom role, which a hardcoded five-name hierarchy
 *   could not.
 *
 *   The old hierarchy scored an unknown role 0, so restricting an entry TO a
 *   custom role silently granted it to every logged-in user. Fails closed now.
 */
public function mxchat_user_has_content_access($role_restriction) {
    // Public content is always accessible
    if ($role_restriction === 'public' || empty($role_restriction)) {
        return true;
    }

    // Check if user is logged in for logged_in restriction
    if ($role_restriction === 'logged_in') {
        return is_user_logged_in();
    }

    // If not logged in, no access to role-restricted content
    if (!is_user_logged_in()) {
        return false;
    }

    $user = wp_get_current_user();
    $user_roles = (array) $user->roles;

    if (empty($user_roles)) {
        return false;
    }

    // Holding the required role is always enough.
    if (in_array($role_restriction, $user_roles, true)) {
        return true;
    }

    // Site administrators keep the blanket access the old level-5 ladder gave
    // them. This also stops a restriction naming a since-deleted role from
    // locking the owner out of their own content.
    if (current_user_can('manage_options')) {
        return true;
    }

    foreach ($user_roles as $user_role) {
        if (self::mxchat_role_covers($user_role, $role_restriction)) {
            return true;
        }
    }

    return false;
}

/**
 *   Does $candidate_role grant everything $required_role grants?
 *
 *   Compared on capabilities, not names. Memoised per request because this runs
 *   once per retrieved knowledge row.
 *
 *   A required role that does not exist, or that grants nothing at all, is NOT
 *   treated as covered by anything — an empty capability set is a superset of
 *   itself for every role on the site, which would quietly make the restriction
 *   meaningless. Those cases fall back to the exact-role check in the caller.
 *
 *   @param  string $candidate_role Role slug the user holds.
 *   @param  string $required_role  Role slug the entry is restricted to.
 *   @return bool
 */
private static function mxchat_role_covers($candidate_role, $required_role) {
    static $cache = array();

    $key = $candidate_role . '|' . $required_role;
    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $cache[$key] = false;

    if (!function_exists('wp_roles')) {
        return false;
    }

    $roles     = wp_roles();
    $candidate = $roles->get_role($candidate_role);
    $required  = $roles->get_role($required_role);

    if (!$candidate || !$required) {
        return false;
    }

    $required_caps  = self::mxchat_real_caps($required);
    $candidate_caps = self::mxchat_real_caps($candidate);

    if (empty($required_caps)) {
        return false;
    }

    foreach (array_keys($required_caps) as $cap) {
        if (empty($candidate_caps[$cap])) {
            return false;
        }
    }

    $cache[$key] = true;
    return true;
}

/**
 *   A role's granted capabilities, minus the vestigial user-level ones.
 *
 *   WordPress still stamps level_0 ... level_10 onto its built-in roles for
 *   back-compat with user levels, deprecated since 3.0. They carry no meaning
 *   and a hand-built custom role usually has none of them — so comparing them
 *   makes a role that genuinely does more than a subscriber fail to cover
 *   subscriber, purely because it lacks level_0. Measured on this box: a
 *   Teacher role with read/edit_posts/delete_posts/upload_files was denied
 *   subscriber-restricted content for exactly that reason.
 *
 *   @param  WP_Role $role
 *   @return array Capability name => true, for granted non-level capabilities.
 */
/**
 *   Of two role restrictions, the one that admits FEWER people.
 *
 *   'public' loses to everything; 'logged_in' loses to any real role. Between
 *   two real roles the comparison is the same capability-superset test the
 *   access check uses: if A's capabilities cover B's, then everyone who
 *   satisfies A also satisfies B, so A is the stricter requirement.
 *
 *   Two unrelated custom roles are genuinely incomparable — neither covers the
 *   other. In that case $b wins, because callers pass the per-entry choice as
 *   $b: an owner who set the dropdown on the page itself meant it.
 *
 *   @param  string $a Current winner (may be 'public').
 *   @param  string $b Challenger.
 *   @return string
 */
private static function mxchat_stricter_role($a, $b) {
    $rank = array('public' => 0, 'logged_in' => 1);

    if ($b === '' || $b === null) { return $a; }
    if ($a === '' || $a === null) { return $b; }
    if ($a === $b) { return $a; }

    $a_virtual = isset($rank[$a]);
    $b_virtual = isset($rank[$b]);

    if ($a_virtual && $b_virtual) {
        return $rank[$b] > $rank[$a] ? $b : $a;
    }
    // A real role always outranks 'public' and 'logged_in'.
    if ($a_virtual) { return $b; }
    if ($b_virtual) { return $a; }

    // Both are real roles: whichever covers the other is the stricter one.
    if (self::mxchat_role_covers($a, $b)) { return $a; }
    if (self::mxchat_role_covers($b, $a)) { return $b; }

    // Incomparable — the explicit per-entry choice wins.
    return $b;
}

private static function mxchat_real_caps($role) {
    $caps = array();
    foreach ((array) $role->capabilities as $cap => $granted) {
        if (!$granted) {
            continue;
        }
        if (preg_match('/^level_\d+$/', $cap)) {
            continue;
        }
        $caps[$cap] = true;
    }
    return $caps;
}

/**
 * Handle role restriction updates via AJAX
 *  Removed cache clearing call since we removed caching
 */
public function ajax_mxchat_update_role_restriction() {
    // Verify nonce and permissions
    if (!check_ajax_referer('mxchat_update_role_nonce', 'nonce', false)) {
        wp_send_json_error('Invalid nonce');
        exit;
    }
    
    if (!current_user_can('manage_options')) {
        wp_send_json_error('Unauthorized access');
        exit;
    }
    
    $entry_id = isset($_POST['entry_id']) ? sanitize_text_field($_POST['entry_id']) : '';
    $role_restriction = isset($_POST['role_restriction']) ? sanitize_text_field($_POST['role_restriction']) : 'public';
    $data_source = isset($_POST['data_source']) ? sanitize_text_field($_POST['data_source']) : 'wordpress';
    
    if (empty($entry_id)) {
        wp_send_json_error('Invalid entry ID');
        exit;
    }
    
    // Get knowledge manager instance to validate role restriction
    $knowledge_manager = MxChat_Knowledge_Manager::get_instance();
    $valid_roles = array_keys($knowledge_manager->mxchat_get_role_options());
    if (!in_array($role_restriction, $valid_roles)) {
        wp_send_json_error('Invalid role restriction');
        exit;
    }
    
    global $wpdb;
    
    if ($data_source === 'pinecone') {
        // Handle Pinecone role restriction (stored separately in WordPress table)
        $roles_table = $wpdb->prefix . 'mxchat_pinecone_roles';
        
        // Use REPLACE to insert or update the role restriction
        $result = $wpdb->replace(
            $roles_table,
            array(
                'vector_id' => $entry_id,
                'role_restriction' => $role_restriction,
                'updated_at' => current_time('mysql')
            ),
            array('%s', '%s', '%s')
        );
        
        // No cache clearing needed since we removed caching
        
    } else {
        // Handle WordPress database role restriction (existing functionality)
        $table_name = $wpdb->prefix . 'mxchat_system_prompt_content';
        
        $result = $wpdb->update(
            $table_name,
            array('role_restriction' => $role_restriction),
            array('id' => absint($entry_id)),
            array('%s'),
            array('%d')
        );
    }
    
    if ($result === false) {
        wp_send_json_error('Database update failed: ' . $wpdb->last_error);
        exit;
    }

    // Keep the OpenAI Vector Store mirror consistent with the new restriction
    // (plan 15b5c6): non-public pulls the mirrored file, public re-mirrors.
    if (class_exists('MxChat_Vectorstore_Manager')) {
        if ($data_source === 'pinecone') {
            if ($role_restriction !== 'public') {
                MxChat_Vectorstore_Manager::sync_delete_by_key($entry_id, 'default');
            }
            // Public again: Pinecone-mode content isn't held locally, so the
            // entry re-mirrors on its next save/import rather than here.
        } else {
            $row_url = $wpdb->get_var($wpdb->prepare(
                "SELECT source_url FROM {$wpdb->prefix}mxchat_system_prompt_content WHERE id = %d",
                absint($entry_id)
            ));
            if (!empty($row_url)) {
                MxChat_Vectorstore_Manager::handle_role_change($row_url, 'default', $role_restriction);
            }
        }
    }

    wp_send_json_success(array(
        'message' => 'Role restriction updated successfully',
        'role_restriction' => $role_restriction,
        'data_source' => $data_source,
        'entry_id' => $entry_id
    ));
    exit;
}

// ========================================
// ROLE-BASED CONTENT RESTRICTIONS - NEW FUNCTIONS
// Add these to your MxChat_Knowledge_Manager class
// ========================================

/**
 *   Initialize role-based content hooks
 * Add this call to your __construct() or mxchat_init_hooks() method
 */
private function mxchat_init_role_hooks() {
    // AJAX handlers for tag-role mappings
    add_action('wp_ajax_mxchat_add_tag_role_mapping', array($this, 'ajax_add_tag_role_mapping'));
    add_action('wp_ajax_mxchat_delete_tag_role_mapping', array($this, 'ajax_delete_tag_role_mapping'));
    add_action('wp_ajax_mxchat_get_tag_role_mappings', array($this, 'ajax_get_tag_role_mappings'));
    add_action('wp_ajax_mxchat_bulk_update_tag_roles', array($this, 'ajax_bulk_update_tag_roles'));
    
    // Hook to automatically update role restrictions when tags are added/removed
    add_action('set_object_terms', array($this, 'handle_tag_change'), 10, 6);
    
    // Hook to apply role restrictions on auto-sync
    add_action('mxchat_content_stored', array($this, 'apply_role_restriction_after_storage'), 10, 2);
}

/**
 *   Add tag-role mapping via AJAX
 */
public function ajax_add_tag_role_mapping() {
    // Verify nonce and permissions
    check_ajax_referer('mxchat_prompts_setting_nonce', 'nonce');
    
    if (!current_user_can('manage_options')) {
        wp_send_json_error('Unauthorized access');
        exit;
    }
    
    $tag_input = isset($_POST['tag_slug']) ? sanitize_text_field($_POST['tag_slug']) : '';
    $role_restriction = isset($_POST['role_restriction']) ? sanitize_text_field($_POST['role_restriction']) : 'public';

    if (empty($tag_input)) {
        wp_send_json_error('Please enter a tag name or slug');
        exit;
    }

    // Validate role restriction
    $valid_roles = array_keys($this->mxchat_get_role_options());
    if (!in_array($role_restriction, $valid_roles)) {
        wp_send_json_error('Invalid role restriction');
        exit;
    }

    // Resolve the tag by slug first, then fall back to its display name, so users can
    // enter either "premium-content" or "Premium Content". (plan b8bcf5 — the field is
    // labeled by name but previously validated by slug only, producing the confusing
    // "Tag does not exist in WordPress" error when a real tag's name was typed.)
    $term = get_term_by('slug', $tag_input, 'post_tag');
    if (!$term) {
        $term = get_term_by('name', $tag_input, 'post_tag');
    }
    if (!$term) {
        wp_send_json_error('No tag with that name or slug exists yet. Create it under Posts → Tags first, then enter its name or slug.');
        exit;
    }

    // Always key the mapping by the RESOLVED slug — apply_role_restriction_to_post()
    // compares against each post's tag slugs, so the stored key must be a slug,
    // never the raw (possibly display-name) input.
    $tag_slug = $term->slug;

    // Get existing mappings
    $mappings = get_option('mxchat_tag_role_mappings', array());
    
    // Check if mapping already exists
    if (isset($mappings[$tag_slug])) {
        wp_send_json_error('Mapping for this tag already exists');
        exit;
    }
    
    // Add new mapping
    $mappings[$tag_slug] = $role_restriction;
    update_option('mxchat_tag_role_mappings', $mappings);
    
    wp_send_json_success(array(
        'message' => 'Tag-role mapping added successfully',
        'tag_slug' => $tag_slug,
        'role_restriction' => $role_restriction
    ));
    exit;
}

/**
 *   Delete tag-role mapping via AJAX
 */
public function ajax_delete_tag_role_mapping() {
    // Verify nonce and permissions
    check_ajax_referer('mxchat_prompts_setting_nonce', 'nonce');
    
    if (!current_user_can('manage_options')) {
        wp_send_json_error('Unauthorized access');
        exit;
    }
    
    $tag_slug = isset($_POST['tag_slug']) ? sanitize_text_field($_POST['tag_slug']) : '';
    
    if (empty($tag_slug)) {
        wp_send_json_error('Tag slug is required');
        exit;
    }
    
    // Get existing mappings
    $mappings = get_option('mxchat_tag_role_mappings', array());
    
    // Check if mapping exists
    if (!isset($mappings[$tag_slug])) {
        wp_send_json_error('Mapping does not exist');
        exit;
    }
    
    // Remove mapping
    unset($mappings[$tag_slug]);
    update_option('mxchat_tag_role_mappings', $mappings);
    
    wp_send_json_success(array(
        'message' => 'Tag-role mapping deleted successfully',
        'tag_slug' => $tag_slug
    ));
    exit;
}

/**
 *   Get all tag-role mappings via AJAX
 */
public function ajax_get_tag_role_mappings() {
    // Verify nonce and permissions
    check_ajax_referer('mxchat_prompts_setting_nonce', 'nonce');
    
    if (!current_user_can('manage_options')) {
        wp_send_json_error('Unauthorized access');
        exit;
    }
    
    // Get mappings
    $mappings = get_option('mxchat_tag_role_mappings', array());
    $role_options = $this->mxchat_get_role_options();
    
    $formatted_mappings = array();
    
    foreach ($mappings as $tag_slug => $role_restriction) {
        // Get tag object
        $term = get_term_by('slug', $tag_slug, 'post_tag');
        
        // Count posts with this tag
        $post_count = 0;
        if ($term) {
            $post_count = $term->count;
        }
        
        $formatted_mappings[] = array(
            'tag_slug' => $tag_slug,
            'role_restriction' => $role_restriction,
            'role_label' => $role_options[$role_restriction] ?? $role_restriction,
            'post_count' => $post_count
        );
    }
    
    wp_send_json_success(array(
        'mappings' => $formatted_mappings
    ));
    exit;
}

/**
 *   Bulk update role restrictions for all existing content with mapped tags
 */
public function ajax_bulk_update_tag_roles() {
    // Verify nonce and permissions
    check_ajax_referer('mxchat_prompts_setting_nonce', 'nonce');
    
    if (!current_user_can('manage_options')) {
        wp_send_json_error('Unauthorized access');
        exit;
    }
    
    // Get mappings
    $mappings = get_option('mxchat_tag_role_mappings', array());
    
    if (empty($mappings)) {
        wp_send_json_error('No tag-role mappings found');
        exit;
    }
    
    global $wpdb;
    
    // Check if using Pinecone
    $pinecone_options = get_option('mxchat_pinecone_addon_options', array());
    $use_pinecone = ($pinecone_options['mxchat_use_pinecone'] ?? '0') === '1';
    
    $updated_count = 0;
    $details = array();
    
    foreach ($mappings as $tag_slug => $role_restriction) {
        // Get all posts with this tag
        $posts = get_posts(array(
            'tag' => $tag_slug,
            'post_type' => 'any',
            'posts_per_page' => -1,
            'fields' => 'ids',
            'post_status' => 'publish'
        ));
        
        if (empty($posts)) {
            continue;
        }
        
        $tag_updated = 0;
        
        foreach ($posts as $post_id) {
            $source_url = get_permalink($post_id);
            if (!$source_url) {
                continue;
            }
            
            if ($use_pinecone && !empty($pinecone_options['mxchat_pinecone_api_key'])) {
                // Update Pinecone role restriction
                $roles_table = $wpdb->prefix . 'mxchat_pinecone_roles';
                $vector_id = md5($source_url);
                
                $result = $wpdb->replace(
                    $roles_table,
                    array(
                        'vector_id' => $vector_id,
                        'role_restriction' => $role_restriction,
                        'updated_at' => current_time('mysql')
                    ),
                    array('%s', '%s', '%s')
                );
            } else {
                // Update WordPress DB
                $table_name = $wpdb->prefix . 'mxchat_system_prompt_content';
                
                $result = $wpdb->update(
                    $table_name,
                    array('role_restriction' => $role_restriction),
                    array('source_url' => $source_url),
                    array('%s'),
                    array('%s')
                );
            }
            
            if ($result !== false) {
                $tag_updated++;
                $updated_count++;
            }
        }
        
        if ($tag_updated > 0) {
            $details[] = sprintf(
                'Tag "%s" (%s): %d posts updated',
                $tag_slug,
                $role_restriction,
                $tag_updated
            );
        }
    }
    
    wp_send_json_success(array(
        'message' => 'Bulk update completed',
        'updated_count' => $updated_count,
        'tags_processed' => count($mappings),
        'details' => $details
    ));
    exit;
}

/**
 *   Handle tag changes on posts (when tags are added or removed)
 */
public function handle_tag_change($object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids) {
    // Only process post tags
    if ($taxonomy !== 'post_tag') {
        return;
    }
    
    // Get tag-role mappings
    $mappings = get_option('mxchat_tag_role_mappings', array());
    
    if (empty($mappings)) {
        return;
    }
    
    // Get the post's URL
    $source_url = get_permalink($object_id);
    if (!$source_url) {
        return;
    }
    
    // Determine the highest role restriction based on tags
    $highest_role = 'public';
    $role_hierarchy = array(
        'public' => 0,
        'logged_in' => 1,
        'subscriber' => 2,
        'contributor' => 3,
        'author' => 4,
        'editor' => 5,
        'administrator' => 6
    );
    
    // Get all current tags for the post
    $current_tags = wp_get_post_tags($object_id, array('fields' => 'slugs'));
    
    // Find the highest role restriction among the tags
    foreach ($current_tags as $tag_slug) {
        if (isset($mappings[$tag_slug])) {
            $role = $mappings[$tag_slug];
            if (isset($role_hierarchy[$role]) && $role_hierarchy[$role] > $role_hierarchy[$highest_role]) {
                $highest_role = $role;
            }
        }
    }
    
    // Update the role restriction in the database
    global $wpdb;
    
    // Check if using Pinecone
    $pinecone_options = get_option('mxchat_pinecone_addon_options', array());
    $use_pinecone = ($pinecone_options['mxchat_use_pinecone'] ?? '0') === '1';
    
    if ($use_pinecone && !empty($pinecone_options['mxchat_pinecone_api_key'])) {
        // Update Pinecone role restriction
        $roles_table = $wpdb->prefix . 'mxchat_pinecone_roles';
        $vector_id = md5($source_url);
        
        $wpdb->replace(
            $roles_table,
            array(
                'vector_id' => $vector_id,
                'role_restriction' => $highest_role,
                'updated_at' => current_time('mysql')
            ),
            array('%s', '%s', '%s')
        );
    } else {
        // Update WordPress DB
        $table_name = $wpdb->prefix . 'mxchat_system_prompt_content';

        $wpdb->update(
            $table_name,
            array('role_restriction' => $highest_role),
            array('source_url' => $source_url),
            array('%s'),
            array('%s')
        );
    }

    // The entry's restriction just changed — keep the OpenAI Vector Store
    // mirror consistent: non-public pulls the file (file_search has no
    // per-role filtering), public re-mirrors it (plan 15b5c6).
    if (class_exists('MxChat_Vectorstore_Manager')) {
        MxChat_Vectorstore_Manager::handle_role_change($source_url, 'default', $highest_role);
    }
}

/**
 *   Apply role restriction after content is stored (for auto-sync)
 */
public function apply_role_restriction_after_storage($post_id, $source_url) {
    // Get tag-role mappings
    $mappings = get_option('mxchat_tag_role_mappings', array());
    
    if (empty($mappings)) {
        return;
    }
    
    // Get all tags for the post
    $post_tags = wp_get_post_tags($post_id, array('fields' => 'slugs'));
    
    if (empty($post_tags)) {
        return;
    }
    
    // Determine the highest role restriction based on tags
    $highest_role = 'public';
    $role_hierarchy = array(
        'public' => 0,
        'logged_in' => 1,
        'subscriber' => 2,
        'contributor' => 3,
        'author' => 4,
        'editor' => 5,
        'administrator' => 6
    );
    
    foreach ($post_tags as $tag_slug) {
        if (isset($mappings[$tag_slug])) {
            $role = $mappings[$tag_slug];
            if (isset($role_hierarchy[$role]) && $role_hierarchy[$role] > $role_hierarchy[$highest_role]) {
                $highest_role = $role;
            }
        }
    }
    
    // If no restricted tags found, return (leave as public)
    if ($highest_role === 'public') {
        return;
    }
    
    // Update the role restriction
    global $wpdb;
    
    // Check if using Pinecone
    $pinecone_options = get_option('mxchat_pinecone_addon_options', array());
    $use_pinecone = ($pinecone_options['mxchat_use_pinecone'] ?? '0') === '1';
    
    if ($use_pinecone && !empty($pinecone_options['mxchat_pinecone_api_key'])) {
        // Update Pinecone role restriction
        $roles_table = $wpdb->prefix . 'mxchat_pinecone_roles';
        $vector_id = md5($source_url);
        
        $wpdb->replace(
            $roles_table,
            array(
                'vector_id' => $vector_id,
                'role_restriction' => $highest_role,
                'updated_at' => current_time('mysql')
            ),
            array('%s', '%s', '%s')
        );
    } else {
        // Update WordPress DB
        $table_name = $wpdb->prefix . 'mxchat_system_prompt_content';

        $wpdb->update(
            $table_name,
            array('role_restriction' => $highest_role),
            array('source_url' => $source_url),
            array('%s'),
            array('%s')
        );
    }

    // The entry's restriction just changed — keep the OpenAI Vector Store
    // mirror consistent: non-public pulls the file (file_search has no
    // per-role filtering), public re-mirrors it (plan 15b5c6).
    if (class_exists('MxChat_Vectorstore_Manager')) {
        MxChat_Vectorstore_Manager::handle_role_change($source_url, 'default', $highest_role);
    }
}


 // ========================================
    // HELPER METHODS
    // ========================================
    
    /**
     * Check if user has required permissions for content processing
     */
    private function mxchat_check_user_permissions() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have sufficient permissions.', 'mxchat'));
        }
    }
    
    /**
     * Validate nonce for security
     */
    private function mxchat_validate_nonce($nonce_name, $nonce_action) {
        if (!isset($_POST[$nonce_name]) || !wp_verify_nonce($_POST[$nonce_name], $nonce_action)) {
            wp_die(esc_html__('Security check failed.', 'mxchat'));
        }
    }
    
    /**
     * Get embedding API credentials
     */
    private function mxchat_get_embedding_credentials() {
        $embedding_model = $this->options['embedding_model'] ?? 'text-embedding-ada-002';
        
        if (strpos($embedding_model, 'text-embedding-') !== false) {
            return array(
                'type' => 'openai',
                'api_key' => $this->options['api_key'] ?? ''
            );
        } elseif (strpos($embedding_model, 'voyage-') !== false) {
            return array(
                'type' => 'voyage',
                'api_key' => $this->options['voyage_api_key'] ?? ''
            );
        } elseif (strpos($embedding_model, 'gemini-embedding-') !== false) {
            return array(
                'type' => 'gemini',
                'api_key' => $this->options['gemini_api_key'] ?? ''
            );
        }
        
        return array('type' => 'unknown', 'api_key' => '');
    }
    
    /**
     * Log processing errors
     */
    private function mxchat_log_processing_error($operation, $error_message) {
        //error_log("MxChat Knowledge Processing {$operation} Error: " . $error_message);
    }
    
    /**
     * Set admin notice transient
     */
    private function mxchat_set_admin_notice($type, $message) {
        set_transient("mxchat_admin_notice_{$type}", $message, 30);
    }
    
    /**
     * Get Pinecone manager instance for vector operations
     */
    private function mxchat_get_pinecone_manager() {
        return MxChat_Pinecone_Manager::get_instance();
    }
    
    
    // ========================================
// DATABASE QUEUE TABLE MANAGEMENT
// ========================================

/**
 * Create queue table on plugin activation
 * Call this from your plugin activation hook
 */
public function mxchat_create_queue_table() {
    global $wpdb;
    
    $table_name = $wpdb->prefix . 'mxchat_processing_queue';
    $charset_collate = $wpdb->get_charset_collate();
    
    $sql = "CREATE TABLE IF NOT EXISTS $table_name (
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
    
    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    dbDelta($sql);
    
    // Also create a meta table for queue metadata
    $meta_table = $wpdb->prefix . 'mxchat_queue_meta';
    
    $meta_sql = "CREATE TABLE IF NOT EXISTS $meta_table (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        queue_id varchar(64) NOT NULL,
        meta_key varchar(255) NOT NULL,
        meta_value longtext,
        PRIMARY KEY  (id),
        KEY queue_id (queue_id),
        KEY meta_key (meta_key(191))
    ) $charset_collate;";
    
    dbDelta($meta_sql);
}

/**
 * Add items to the processing queue
 * 
 * @param string $queue_id Unique identifier for this queue batch
 * @param string $item_type Type of item (url, pdf_page, document_chunk)
 * @param array $items Array of items to queue
 * @param string $bot_id Bot ID for processing
 * @return int Number of items queued
 */
private function mxchat_add_to_queue($queue_id, $item_type, $items, $bot_id = 'default') {
    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_processing_queue';
    
    $queued_count = 0;
    $priority = 0;
    
    foreach ($items as $item) {
        $result = $wpdb->insert(
            $table_name,
            array(
                'queue_id' => $queue_id,
                'item_type' => $item_type,
                'item_data' => wp_json_encode($item),
                'status' => 'pending',
                'bot_id' => $bot_id,
                'priority' => $priority,
                'attempts' => 0,
                'max_attempts' => 3,
                'created_at' => current_time('mysql')
            ),
            array('%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s')
        );
        
        if ($result) {
            $queued_count++;
        }
        
        $priority++; // Process in order
    }
    
    return $queued_count;
}

/**
 * Store queue metadata (total counts, source URL, etc.)
 */
private function mxchat_set_queue_meta($queue_id, $meta_key, $meta_value) {
    global $wpdb;
    $meta_table = $wpdb->prefix . 'mxchat_queue_meta';
    
    // Check if meta exists
    $existing = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM $meta_table WHERE queue_id = %s AND meta_key = %s",
        $queue_id,
        $meta_key
    ));
    
    if ($existing) {
        // Update
        $wpdb->update(
            $meta_table,
            array('meta_value' => maybe_serialize($meta_value)),
            array('queue_id' => $queue_id, 'meta_key' => $meta_key),
            array('%s'),
            array('%s', '%s')
        );
    } else {
        // Insert
        $wpdb->insert(
            $meta_table,
            array(
                'queue_id' => $queue_id,
                'meta_key' => $meta_key,
                'meta_value' => maybe_serialize($meta_value)
            ),
            array('%s', '%s', '%s')
        );
    }
}

/**
 * Get queue metadata
 */
private function mxchat_get_queue_meta($queue_id, $meta_key) {
    global $wpdb;
    $meta_table = $wpdb->prefix . 'mxchat_queue_meta';
    
    $value = $wpdb->get_var($wpdb->prepare(
        "SELECT meta_value FROM $meta_table WHERE queue_id = %s AND meta_key = %s",
        $queue_id,
        $meta_key
    ));
    
    return maybe_unserialize($value);
}

/**
 * Stalled-queue recovery (plan 495b92). The queue runs from the admin's browser: a row is
 * marked 'processing' when a tab takes it, and a request that dies with the tab (closed
 * mid-batch, timed out) never writes a result back. A row left in 'processing' for longer
 * than this is treated as dead. started_at is written with current_time('mysql'), the site
 * clock, so the cutoff is computed in that same clock.
 */
private function mxchat_queue_stale_cutoff() {
    return wp_date('Y-m-d H:i:s', time() - 5 * MINUTE_IN_SECONDS);
}

/**
 * Rows of a queue stuck in 'processing' past the stale cutoff (plan 495b92).
 */
private function mxchat_count_stale_processing($queue_id) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_processing_queue';

    return absint($wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM $table_name
        WHERE queue_id = %s
        AND status = 'processing'
        AND started_at < %s",
        $queue_id,
        $this->mxchat_queue_stale_cutoff()
    )));
}

/**
 * The active queue of a type ('pdf' or 'sitemap'). Its id lives in a transient for a day;
 * when the transient is gone, the newest queue of that type that still has pending or stale
 * rows is the active one, and the transient is set again (plan 495b92). Only a queue with
 * activity in the last 7 days qualifies (last activity = its newest completed_at, started_at
 * or created_at, all written in the site clock): an older unfinished queue is left alone, not
 * resumed and not deleted, so an update never restarts (and bills) an import abandoned long
 * ago. A queue the transient still points at is used whatever its age. Returns what
 * get_transient() returned when there is none.
 */
private function mxchat_get_active_queue_id($type) {
    $transient = 'mxchat_active_queue_' . $type;
    $queue_id = get_transient($transient);
    if ($queue_id) {
        return $queue_id;
    }

    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_processing_queue';

    // Candidate queues (those with an open row) newest first; each is then checked for
    // recent activity across all of its rows.
    $found = $wpdb->get_var($wpdb->prepare(
        "SELECT open_q.queue_id FROM (
            SELECT queue_id, MAX(id) AS newest_id FROM $table_name
            WHERE queue_id LIKE %s
            AND status IN ('pending', 'processing')
            AND (status = 'pending' OR started_at < %s)
            GROUP BY queue_id
        ) open_q
        WHERE (
            SELECT MAX(COALESCE(all_q.completed_at, all_q.started_at, all_q.created_at))
            FROM $table_name all_q
            WHERE all_q.queue_id = open_q.queue_id
        ) >= %s
        ORDER BY open_q.newest_id DESC
        LIMIT 1",
        $wpdb->esc_like($type . '_') . '%',
        $this->mxchat_queue_stale_cutoff(),
        wp_date('Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS)
    ));

    if (empty($found)) {
        return $queue_id;
    }

    set_transient($transient, $found, DAY_IN_SECONDS);
    return $found;
}

/**
 * Keep the active-queue transient alive while its queue makes progress: re-set it, with a
 * fresh day, when it still points at this queue (plan 495b92).
 */
private function mxchat_refresh_active_queue($queue_id) {
    if (!is_string($queue_id) || $queue_id === '') {
        return;
    }

    if (strpos($queue_id, 'sitemap_') === 0) {
        $transient = 'mxchat_active_queue_sitemap';
    } elseif (strpos($queue_id, 'pdf_') === 0) {
        $transient = 'mxchat_active_queue_pdf';
    } elseif (strpos($queue_id, 'document_') === 0) {
        $transient = 'mxchat_active_queue_document'; // plan 15eaa6
    } else {
        return;
    }

    if (get_transient($transient) === $queue_id) {
        set_transient($transient, $queue_id, DAY_IN_SECONDS);
    }
}

// ========================================
// AJAX QUEUE PROCESSING HANDLERS
// ========================================

/**
 * AJAX: Get next item from queue to process
 */
public function ajax_mxchat_get_next_queue_item() {
    // Verify nonce and permissions
    check_ajax_referer('mxchat_queue_nonce', 'nonce');
    
    if (!current_user_can('manage_options')) {
        wp_send_json_error('Unauthorized access');
    }
    
    $queue_id = isset($_POST['queue_id']) ? sanitize_text_field($_POST['queue_id']) : '';
    
    if (empty($queue_id)) {
        wp_send_json_error('Missing queue ID');
    }
    
    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_processing_queue';

    // Requests the page saw fail since its last call (plan 2704af).
    $this->mxchat_queue_take_reports($queue_id);

    // Reclaim this queue's dead rows (plan 495b92): a row left in 'processing' past the
    // stale cutoff goes back to 'pending' while it has attempts left, else it becomes
    // 'failed' as "Timed out" (or with the reason the page reported for it, plan 2704af)
    // and is counted and listed with the other failures.
    $wpdb->query($wpdb->prepare(
        "UPDATE $table_name
        SET error_message = CASE WHEN attempts < max_attempts THEN error_message ELSE COALESCE(NULLIF(error_message, ''), %s) END,
        status = CASE WHEN attempts < max_attempts THEN 'pending' ELSE 'failed' END
        WHERE queue_id = %s
        AND status = 'processing'
        AND started_at < %s",
        'Timed out',
        $queue_id,
        $this->mxchat_queue_stale_cutoff()
    ));
    
    // Hand out one row, claimed atomically (plan 15eaa6). The page asks for five rows at once,
    // and a SELECT followed by an UPDATE let two of those requests take the same row (it was then
    // processed, and embedded, twice). A candidate is claimed with an UPDATE that only succeeds
    // while the row is still free; a request that loses the race moves on to the next candidate.
    $candidates = $wpdb->get_col($wpdb->prepare(
        "SELECT id FROM $table_name
        WHERE queue_id = %s
        AND status IN ('pending', 'failed')
        AND attempts < max_attempts
        ORDER BY priority ASC, id ASC
        LIMIT 10",
        $queue_id
    ));

    $next_item = null;
    foreach ($candidates as $candidate_id) {
        $claimed = $wpdb->query($wpdb->prepare(
            "UPDATE $table_name
            SET status = 'processing', started_at = %s, attempts = attempts + 1, error_message = NULL
            WHERE id = %d
            AND status IN ('pending', 'failed')
            AND attempts < max_attempts",
            current_time('mysql'),
            $candidate_id
        ));
        if ($claimed === 1) {
            $next_item = $wpdb->get_row($wpdb->prepare("SELECT * FROM $table_name WHERE id = %d", $candidate_id));
            break;
        }
    }

    if (!$next_item) {
        // Nothing to hand out right now. While rows of this queue are still in flight (taken by a
        // request in the last 5 minutes; older ones were reclaimed above), the queue is not done:
        // answer "wait", so the page asks again later instead of reporting complete with rows
        // outstanding (plan 15eaa6). Only a queue with nothing left in flight is complete.
        $in_flight = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM $table_name WHERE queue_id = %s AND status = 'processing'",
            $queue_id
        ));
        if ($in_flight > 0) {
            wp_send_json_success(array(
                'complete' => false,
                'wait' => true,
                'in_progress' => $in_flight,
                'message' => 'Items still in progress'
            ));
        }

        wp_send_json_success(array(
            'complete' => true,
            'message' => 'Queue processing complete'
        ));
    }

    wp_send_json_success(array(
        'complete' => false,
        'item' => array(
            'id' => $next_item->id,
            'type' => $next_item->item_type,
            'data' => json_decode($next_item->item_data, true),
            'bot_id' => $next_item->bot_id,
            'attempt' => (int) $next_item->attempts
        )
    ));
}

/**
 * AJAX: Process a single queue item
 */
public function ajax_mxchat_process_queue_item() {
    // Verify nonce and permissions
    check_ajax_referer('mxchat_queue_nonce', 'nonce');
    
    if (!current_user_can('manage_options')) {
        wp_send_json_error('Unauthorized access');
    }
    
    $item_id = isset($_POST['item_id']) ? absint($_POST['item_id']) : 0;
    $item_type = isset($_POST['item_type']) ? sanitize_text_field($_POST['item_type']) : '';
    $item_data = isset($_POST['item_data']) ? $_POST['item_data'] : array();
    $bot_id = isset($_POST['bot_id']) ? sanitize_key($_POST['bot_id']) : 'default';
    // The attempt get-next handed this item out as (plan 2704af); 0 from a page loaded before 3.2.30.
    $attempt = isset($_POST['attempt']) ? absint($_POST['attempt']) : 0;
    
    if (empty($item_id) || empty($item_type)) {
        wp_send_json_error('Missing item data');
    }
    
    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_processing_queue';
    
    // Process based on item type
    try {
        // Give processing 60 seconds. Hosts turn this function off, and PHP 8 then has no such
        // function: calling it would end every item here (plan 2704af).
        if (function_exists('set_time_limit')) {
            set_time_limit(60);
        }
        
        $result = false;
        $error_message = '';
        
        // Read item directly from DB to get queue_id and preserve special chars in item_data
        // (POST round-trip through JS mangles characters like apostrophes in URLs)
        $db_item = $wpdb->get_row($wpdb->prepare(
            "SELECT queue_id, item_data, status, attempts FROM $table_name WHERE id = %d",
            $item_id
        ));
        $item_queue_id = $db_item ? $db_item->queue_id : '';
        if ($db_item && !empty($db_item->item_data)) {
            $db_data = json_decode($db_item->item_data, true);
            if (is_array($db_data)) {
                $item_data = $db_data;
            }
        }

        // A request that only gets here after its row was reclaimed, done, handed out again or stopped
        // does nothing: another request has the item, or will (plan 2704af).
        if ($attempt > 0 && (!$db_item || $db_item->status !== 'processing' || (int) $db_item->attempts !== $attempt)) {
            wp_send_json_error(array(
                'message' => 'This item is no longer held by this request',
                'stale' => true,
                'item_id' => $item_id
            ));
        }
        if ($db_item) {
            $attempt = (int) $db_item->attempts;

            // From here to mxchat_queue_item_end(), a request that dies says why on the row (plan 2704af).
            $this->mxchat_queue_item_begin($item_id, $item_queue_id, $attempt, $item_type, $item_data);
        }

        switch ($item_type) {
            case 'url':
                $result = $this->mxchat_process_queue_url($item_data, $bot_id, $item_queue_id);
                break;

            case 'pdf_page':
                $result = $this->mxchat_process_queue_pdf_page($item_data, $bot_id, $item_queue_id);
                break;

            case 'document_chunk':
                $result = $this->mxchat_process_queue_document_chunk($item_data, $bot_id);
                break;
                
            default:
                throw new Exception('Unknown item type: ' . $item_type);
        }
        
        if (is_wp_error($result)) {
            $error_code = $result->get_error_code();
            // Content errors (empty page, sanitization) are permanent — retrying won't help
            $permanent_codes = array('empty_page', 'empty_after_sanitization', 'no_api_key', 'page_not_found', 'invalid_chunk');
            if (in_array($error_code, $permanent_codes)) {
                // Mark as permanently failed — set attempts = max_attempts so it won't be retried
                $current_item = $wpdb->get_row($wpdb->prepare(
                    "SELECT max_attempts FROM $table_name WHERE id = %d", $item_id
                ));
                $this->mxchat_queue_item_settle($item_id, $attempt, 'failed', $result->get_error_message(), $current_item ? (int) $current_item->max_attempts : 3);
                $this->mxchat_queue_item_end();
                $this->mxchat_finish_document_queue($item_queue_id); // plan 15eaa6: may have been its last item
                $this->mxchat_pdf_text_finish($item_queue_id);
                wp_send_json_error(array(
                    'message' => $result->get_error_message(),
                    'permanent_failure' => true,
                    'item_id' => $item_id
                ));
                return;
            }
            throw new Exception($result->get_error_message());
        }

        if ($result === false) {
            throw new Exception('Processing returned false - item may be empty or invalid');
        }
        
        // Mark as completed
        $this->mxchat_queue_item_settle($item_id, $attempt, 'completed');
        $this->mxchat_queue_item_end();

        // The queue is making progress: give its active-queue transient a fresh day (plan 495b92).
        $this->mxchat_refresh_active_queue($item_queue_id);

        // A document queue whose last chunk this was is finished off (plan 15eaa6).
        $this->mxchat_finish_document_queue($item_queue_id);
        
        // The text read from a PDF goes with the last page of its queue (plan 2704af).
        $this->mxchat_pdf_text_finish($item_queue_id);

        wp_send_json_success(array(
            'processed' => true,
            'item_id' => $item_id,
            'message' => 'Item processed successfully'
        ));
        
    } catch (Exception $e) {
        $error_message = $e->getMessage();
        
        // Get current attempt count
        $item = $wpdb->get_row($wpdb->prepare(
            "SELECT attempts, max_attempts FROM $table_name WHERE id = %d",
            $item_id
        ));
        
        // Check if we've exhausted retries: with the attempt this request holds, not one that has
        // claimed the row since (plan 2704af)
        if ($item && $attempt >= $item->max_attempts) {
            // Permanently failed
            $this->mxchat_queue_item_settle($item_id, $attempt, 'failed', $error_message);
            $this->mxchat_queue_item_end();
            $this->mxchat_finish_document_queue(isset($item_queue_id) ? $item_queue_id : ''); // plan 15eaa6
            $this->mxchat_pdf_text_finish(isset($item_queue_id) ? $item_queue_id : '');
            wp_send_json_error(array(
                'message' => 'Item failed after maximum attempts: ' . $error_message,
                'permanent_failure' => true,
                'item_id' => $item_id
            ));
        } else {
            // Mark for retry
            $this->mxchat_queue_item_settle($item_id, $attempt, 'failed', $error_message);
            $this->mxchat_queue_item_end();
            
            wp_send_json_error(array(
                'message' => 'Item processing failed, will retry: ' . $error_message,
                'can_retry' => true,
                'item_id' => $item_id,
                'attempts' => $item ? $item->attempts : 0
            ));
        }
    }
}

/**
 * Process a URL from the queue
 */
private function mxchat_process_queue_url($item_data, $bot_id = 'default', $queue_id = '') {
    $url = isset($item_data['url']) ? $item_data['url'] : '';

    if (empty($url)) {
        return new WP_Error('invalid_url', 'URL is empty');
    }

    // Get bot-specific embedding decision early (needed for both paths) —
    // custom-provider-aware (plan cbd5fd). Error code preserved.
    $bot_options = $this->get_bot_options($bot_id);
    $options = !empty($bot_options) ? $bot_options : get_option('mxchat_options');

    $preflight = MxChat_Utils::embedding_preflight($options);
    if (!$preflight['ok']) {
        return new WP_Error('no_api_key', $preflight['reason'] . ' (bot: ' . $bot_id . ')');
    }
    $api_key = $preflight['api_key'];

    // Check if this is a WooCommerce product URL and WooCommerce is active
    $is_product_url = (strpos($url, '/product/') !== false || strpos($url, '/shop/') !== false);
    $content_type = $is_product_url ? 'product' : 'url';

    // Try to get WooCommerce product data if it's a product URL
    if ($is_product_url && class_exists('WooCommerce')) {
        $product_content = $this->mxchat_extract_woocommerce_product_content($url);

        if (!empty($product_content)) {
            // Successfully extracted WooCommerce product data with pricing
            $result = MxChat_Utils::submit_content_to_db(
                $product_content,
                $url,
                $api_key,
                null,
                $bot_id,
                'product'
            );
            return $result;
        }
        // If WooCommerce extraction failed, fall through to HTML extraction
    }

    // Fetch URL content (fallback for non-products or when WooCommerce extraction fails)
    $is_likely_pdf = (strtolower(pathinfo(parse_url($url, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION)) === 'pdf');
    $response = wp_remote_get($url, array(
        'timeout' => $is_likely_pdf ? 120 : 30,
        'redirection' => 5,
        'user-agent' => mxchat_ingest_user_agent(),
    ));

    if (is_wp_error($response)) {
        return $response;
    }

    $response_code = wp_remote_retrieve_response_code($response);
    if ($response_code !== 200) {
        return new WP_Error('http_error', 'HTTP ' . $response_code . ' error for: ' . $url);
    }

    // Check if URL is a PDF — expand into per-page queue items using the standard PDF pipeline
    if ($this->mxchat_is_pdf_url($url, $response)) {
        return $this->mxchat_expand_pdf_to_queue($url, $response, $bot_id, $queue_id);
    }

    $html = wp_remote_retrieve_body($response);

    if (empty($html)) {
        return new WP_Error('empty_response', 'Empty response body');
    }

    // Extract and sanitize content
    $content = $this->mxchat_extract_main_content($html);
    $sanitized = $this->mxchat_sanitize_content_for_api($content);

    if (empty($sanitized)) {
        // Not an error - just no content found (maybe a redirect or empty page)
        return false;
    }

    // Submit to database with content_type (+ the page's own title, plan d9ee66)
    $result = MxChat_Utils::submit_content_to_db(
        $sanitized,
        $url,
        $api_key,
        null,
        $bot_id,
        $content_type,
        MxChat_Utils::extract_page_title($html)
    );

    return $result;
}

/**
 * Expand a PDF URL into per-page queue items using the standard PDF pipeline.
 * Called when a sitemap URL turns out to be a PDF — downloads, parses page count,
 * and adds pdf_page items to the same queue so they process with full progress tracking.
 */
private function mxchat_expand_pdf_to_queue($pdf_url, $response, $bot_id = 'default', $queue_id = '') {
    if (function_exists('set_time_limit')) {
        set_time_limit(120); // PDFs need extra time for download + parsing
    }

    $upload_dir = wp_upload_dir();
    $pdf_filename = sanitize_file_name('mxchat_kb_' . md5($pdf_url) . '.pdf');
    $pdf_path = trailingslashit($upload_dir['path']) . $pdf_filename;

    $response_body = wp_remote_retrieve_body($response);
    if (empty($response_body)) {
        return new WP_Error('empty_pdf', 'Empty PDF response for: ' . $pdf_url);
    }

    if (!wp_mkdir_p(dirname($pdf_path))) {
        return new WP_Error('dir_error', 'Failed to create upload directory');
    }

    file_put_contents($pdf_path, $response_body);

    if (!file_exists($pdf_path)) {
        return new WP_Error('save_error', 'Failed to save PDF file');
    }

    try {
        $total_pages = $this->mxchat_validate_and_count_pdf_pages($pdf_path);

        if ($total_pages === false || $total_pages < 1) {
            wp_delete_file($pdf_path);
            return new WP_Error('no_pages', 'PDF has no pages: ' . $pdf_url);
        }

        // Build per-page items identical to mxchat_handle_pdf_for_knowledge_base
        $pages = array();
        for ($i = 1; $i <= $total_pages; $i++) {
            $pages[] = array(
                'pdf_path' => $pdf_path,
                'pdf_url'  => $pdf_url,
                'page_number' => $i,
                'total_pages' => $total_pages
            );
        }

        // Add pdf_page items to the SAME queue so the JS picks them up automatically
        if (!empty($queue_id)) {
            $queued_count = $this->mxchat_add_to_queue($queue_id, 'pdf_page', $pages, $bot_id);
        } else {
            // Fallback: create a new PDF queue (shouldn't happen in sitemap flow)
            $new_queue_id = 'pdf_' . md5($pdf_url . time());
            $queued_count = $this->mxchat_add_to_queue($new_queue_id, 'pdf_page', $pages, $bot_id);
            $this->mxchat_set_queue_meta($new_queue_id, 'source_url', $pdf_url);
            $this->mxchat_set_queue_meta($new_queue_id, 'queue_type', 'pdf');
            $this->mxchat_set_queue_meta($new_queue_id, 'total_items', $total_pages);
            $this->mxchat_set_queue_meta($new_queue_id, 'bot_id', $bot_id);
            $this->mxchat_set_queue_meta($new_queue_id, 'pdf_path', $pdf_path);
            $this->mxchat_set_queue_meta($new_queue_id, 'created_at', current_time('mysql'));
        }

        if ($queued_count === 0) {
            wp_delete_file($pdf_path);
            return new WP_Error('queue_error', 'Failed to add PDF pages to queue');
        }

        // Return true so the original URL item is marked complete
        // The new pdf_page items will be processed in subsequent batches
        return true;

    } catch (Exception $e) {
        if (file_exists($pdf_path)) {
            wp_delete_file($pdf_path);
        }
        return new WP_Error('pdf_parse_error', 'Error parsing PDF: ' . $e->getMessage());
    }
}

/**
 * Legacy: Process a PDF URL inline during sitemap queue processing.
 * @deprecated Use mxchat_expand_pdf_to_queue instead — kept for reference only.
 */
private function mxchat_process_pdf_url_inline($pdf_url, $response, $api_key, $bot_id = 'default') {
    set_time_limit(120); // PDFs need more time — downloading + parsing all pages

    $upload_dir = wp_upload_dir();
    $pdf_filename = sanitize_file_name('mxchat_kb_' . md5($pdf_url) . '.pdf');
    $pdf_path = trailingslashit($upload_dir['path']) . $pdf_filename;

    $response_body = wp_remote_retrieve_body($response);
    if (empty($response_body)) {
        return new WP_Error('empty_pdf', 'Empty PDF response');
    }

    if (!wp_mkdir_p(dirname($pdf_path))) {
        return new WP_Error('dir_error', 'Failed to create upload directory');
    }

    file_put_contents($pdf_path, $response_body);

    if (!file_exists($pdf_path)) {
        return new WP_Error('save_error', 'Failed to save PDF file');
    }

    try {
        mxchat_load_pdf_parser();
        $parser = new \Smalot\PdfParser\Parser();
        $pdf = $parser->parseFile($pdf_path);
        $pages = $pdf->getPages();
        $total_pages = count($pages);

        if ($total_pages < 1) {
            wp_delete_file($pdf_path);
            return new WP_Error('no_pages', 'PDF has no pages');
        }

        $processed = 0;
        $skipped_pages = array();

        for ($i = 0; $i < $total_pages; $i++) {
            $page_num = $i + 1;
            $text = $pages[$i]->getText();
            $text = MxChat_Utils::normalize_pdf_rtl($text, 'kb_pdf_import page ' . $page_num);
            if (empty($text)) {
                $skipped_pages[] = 'Page ' . $page_num . ': No text could be extracted — page may contain only images, links, or non-standard encoding';
                continue;
            }

            $sanitized = $this->mxchat_sanitize_content_for_api($text);
            if (empty($sanitized)) {
                $skipped_pages[] = 'Page ' . $page_num . ': Text was extracted but contained only special characters, control codes, or unsupported content';
                continue;
            }

            $metadata = array(
                'document_type' => 'pdf',
                'total_pages'   => $total_pages,
                'current_page'  => $page_num,
                'source_url'    => $pdf_url,
            );

            $content_with_metadata = wp_json_encode($metadata) . "\n---\n" . $sanitized;
            $page_url = MxChat_Utils::pdf_page_identity($pdf_url, $page_num);

            MxChat_Utils::submit_content_to_db(
                $content_with_metadata,
                $page_url,
                $api_key,
                null,
                $bot_id,
                'pdf'
            );

            $processed++;
        }

        // Clean up the temp PDF file
        wp_delete_file($pdf_path);

        if (!empty($skipped_pages)) {
            error_log('MxChat PDF: Skipped ' . count($skipped_pages) . ' of ' . $total_pages . ' pages: ' . implode('; ', $skipped_pages));
        }

        return $processed > 0 ? true : false;

    } catch (Exception $e) {
        if (file_exists($pdf_path)) {
            wp_delete_file($pdf_path);
        }
        return new WP_Error('pdf_parse_error', 'Error parsing PDF: ' . $e->getMessage());
    }
}

/**
 * Extract WooCommerce product content including pricing
 *
 * @param string $url The product URL
 * @return string|false Product content with pricing, or false if not found
 */
private function mxchat_extract_woocommerce_product_content($url) {
    // Try to get product ID from URL
    $product_id = url_to_postid($url);

    // If url_to_postid fails, try to extract from URL pattern
    if (!$product_id) {
        $product_slug = '';

        // Handle pretty permalinks: /product/product-name/
        if (preg_match('/\/product\/([^\/\?]+)/', $url, $matches)) {
            $product_slug = $matches[1];
        }

        if (!empty($product_slug)) {
            $product_post = get_page_by_path($product_slug, OBJECT, 'product');
            if ($product_post) {
                $product_id = $product_post->ID;
            }
        }
    }

    if (!$product_id) {
        return false;
    }

    // Get WooCommerce product object
    $product = wc_get_product($product_id);

    if (!$product) {
        return false;
    }

    // Build product content via the shared WC-object assembler (a3d60c) — same
    // body as the auto-sync product writer, so the two paths can never drift.
    $content = $this->mxchat_prepare_product_content_for_indexing($product);

    return $this->mxchat_sanitize_content_for_api($content);
}

/**
 * Process a PDF page from the queue
 *
 * @param string $queue_id The page's queue: its text is then read once for all pages (plan 2704af).
 */
private function mxchat_process_queue_pdf_page($item_data, $bot_id = 'default', $queue_id = '') {
    $pdf_path = isset($item_data['pdf_path']) ? $item_data['pdf_path'] : '';
    $pdf_url = isset($item_data['pdf_url']) ? $item_data['pdf_url'] : '';
    $page_number = isset($item_data['page_number']) ? absint($item_data['page_number']) : 0;
    $total_pages = isset($item_data['total_pages']) ? absint($item_data['total_pages']) : 0;
    
    if (empty($pdf_path) || !file_exists($pdf_path)) {
        return new WP_Error('pdf_not_found', __('The PDF file is no longer on the server. Upload it again.', 'mxchat'));
    }
    
    if ($page_number < 1) {
        return new WP_Error('invalid_page', 'Invalid page number');
    }
    
    try {
        $text = $this->mxchat_pdf_page_text($pdf_path, $page_number, $total_pages, $queue_id);
        if (is_wp_error($text)) {
            return $text;
        }
        $text = MxChat_Utils::normalize_pdf_rtl($text, 'kb_pdf_page page ' . $page_number);

        if (empty($text)) {
            return new WP_Error('empty_page', 'Page ' . $page_number . ': No text could be extracted — page may contain only images, links, or non-standard encoding');
        }

        $sanitized = $this->mxchat_sanitize_content_for_api($text);

        if (empty($sanitized)) {
            return new WP_Error('empty_after_sanitization', 'Page ' . $page_number . ': Text was extracted but contained only special characters, control codes, or unsupported content that was removed during cleanup');
        }
        
        // Create metadata
        $metadata = array(
            'document_type' => 'pdf',
            'total_pages' => $total_pages,
            'current_page' => $page_number,
            'source_url' => $pdf_url
        );
        
        $content_with_metadata = wp_json_encode($metadata) . "\n---\n" . $sanitized;
        $page_url = MxChat_Utils::pdf_page_identity($pdf_url, $page_number);
        
        // Get bot-specific embedding decision — custom-provider-aware
        // (plan cbd5fd). Error code preserved.
        $bot_options = $this->get_bot_options($bot_id);
        $options = !empty($bot_options) ? $bot_options : get_option('mxchat_options');

        $preflight = MxChat_Utils::embedding_preflight($options);
        if (!$preflight['ok']) {
            return new WP_Error('no_api_key', $preflight['reason'] . ' (bot: ' . $bot_id . ')');
        }
        $api_key = $preflight['api_key'];

        // Submit to database - UPDATED 2.5.6: Added content_type 'pdf'
        $result = MxChat_Utils::submit_content_to_db(
            $content_with_metadata,
            $page_url,
            $api_key,
            null,
            $bot_id,
            'pdf'
        );

        return $result;
        
    } catch (Exception $e) {
        return new WP_Error('pdf_parse_error', 'Error parsing PDF: ' . $e->getMessage());
    }
}

// ========================================
// READING A PDF ONCE (plan 2704af)
// ========================================
// Every page item used to parse the whole PDF for its one page, five requests at a time. The first
// item of a queue now reads the other pages too and keeps their text in a file next to the PDF; the
// others take their page from it. Only getText()'s own result is kept, byte for byte: everything
// after it (RTL order, clean-up, identity, metadata, storage) is done per item as before, so the
// stored rows are the ones 3.2.29 stored. Wherever the file cannot be used (no OpenSSL or sodium, no
// file locks, a folder that cannot be written, a page missing from it) the item parses the PDF for
// its own page, as before.
//
// The file holds a document's text, so:
//   - it lies where the uploaded PDF lies, under the PDF's name plus a 40 digit keyed hash, and the
//     text in it is encrypted with a key derived from the site's salts: fetched over the web, it
//     says nothing. Only the page numbers and their lengths are in the clear;
//   - it is written whole to a file of its own and renamed into place, by the holder of an exclusive
//     lock, so it is never seen half written and two requests cannot mix theirs. Each page carries
//     its own authentication tag: a damaged or foreign one is read as missing;
//   - it belongs to one queue and to one state of the PDF (size and time), and goes with the queue:
//     last page done, Stop, Retry, Dismiss, deactivation, or the daily sweep for a queue that was
//     abandoned (mxchat_pdf_text_delete).

/** Seconds one request may spend reading pages for the others (plan 2704af). */
const PDF_TEXT_SECONDS = 20;

/** Seconds a request waits while another one is reading the PDF (plan 2704af). */
const PDF_TEXT_WAIT = 20;

/** Queue meta key naming a file of PDF text (plan 2704af). */
const PDF_TEXT_META = 'pdf_text';

/**
 * The text of one page of a PDF, straight from the parser (plan 2704af).
 *
 * @return string|WP_Error
 */
private function mxchat_pdf_page_text($pdf_path, $page_number, $total_pages, $queue_id) {
    $store = ($total_pages > 1) ? $this->mxchat_pdf_text_store($pdf_path, $queue_id) : null;
    $lock  = null;
    if ($store !== null) {
        $text = $this->mxchat_pdf_text_get($store, $page_number);
        if ($text === null) {
            $lock = $this->mxchat_pdf_text_lock($store, $page_number, $text);
        }
        if ($text !== null) {
            return $text;
        }
        // The wait may have been long enough for the import to be stopped.
        if (!file_exists($pdf_path)) {
            $this->mxchat_pdf_text_unlock($store, $lock);
            return new WP_Error('pdf_not_found', __('The PDF file is no longer on the server. Upload it again.', 'mxchat'));
        }
    }

    try {
        mxchat_load_pdf_parser();
        $started = microtime(true);
        $parser = new \Smalot\PdfParser\Parser();
        $pdf = $parser->parseFile($pdf_path);
        $pages = $pdf->getPages();

        if (!isset($pages[$page_number - 1])) {
            return new WP_Error('page_not_found', 'Page ' . $page_number . ' not found in PDF');
        }

        $this->mxchat_pdf_text_journal($lock, $page_number);
        $text = $pages[$page_number - 1]->getText();
        $this->mxchat_pdf_text_journal($lock, 0);

        if ($lock !== null) {
            try {
                $this->mxchat_pdf_text_fill($store, $lock, $pages, $page_number, $text, $started);
            } catch (Throwable $e) {
                unset($e); // reading ahead for others never costs the page in hand
            }
            unset($pages, $pdf, $parser);
            gc_collect_cycles();
        }
        return $text;
    } catch (Exception $e) {
        return new WP_Error('pdf_parse_error', 'Error parsing PDF: ' . $e->getMessage());
    } catch (Throwable $e) {
        return new WP_Error('pdf_parse_error', 'Error parsing PDF: ' . self::mxchat_queue_clean_error($e->getMessage()));
    } finally {
        $this->mxchat_pdf_text_unlock($store, $lock);
    }
}

/**
 * Let go of the lock (plan 2704af). If the import went away while it was held, so does everything
 * this request may have put there since.
 */
private function mxchat_pdf_text_unlock($store, $lock) {
    if (!is_array($lock) || !is_resource($lock['handle'])) {
        return;
    }
    flock($lock['handle'], LOCK_UN);
    fclose($lock['handle']);
    if (!$this->mxchat_queue_has_open_rows($store['queue_id'])) {
        $this->mxchat_pdf_text_drop($store);
    }
}

/** Take this queue's file away, also when the queue's own record of it is gone already (plan 2704af). */
private function mxchat_pdf_text_drop(array $store) {
    self::mxchat_pdf_text_unlink($store['path']);
    $this->mxchat_pdf_text_delete($store['queue_id']);
}

/**
 * Where a queue keeps the text of a PDF and how it is sealed (plan 2704af), or null when it cannot
 * be kept safely here.
 *
 * @return array|null
 */
private function mxchat_pdf_text_store($pdf_path, $queue_id) {
    if (!is_string($queue_id) || $queue_id === '') {
        return null;
    }
    /**
     * Whether a PDF import reads the file once for all its pages. False parses it for every page.
     *
     * @since 3.2.30
     * @param bool   $read_once Default true.
     * @param string $queue_id  The import's queue.
     */
    if (!apply_filters('mxchat_pdf_read_once', true, $queue_id) || self::mxchat_pdf_text_cipher() === '') {
        return null;
    }
    clearstatcache(true, $pdf_path);
    $size = @filesize($pdf_path);
    $time = @filemtime($pdf_path);
    if (!$size || !$time) {
        return null;
    }
    $tag = substr(hash_hmac('sha256', $queue_id . '|' . $pdf_path, wp_salt('secure_auth')), 0, 40);
    return array(
        'path'     => preg_replace('/\.pdf$/i', '', $pdf_path) . '-' . $tag . '.mxtext',
        'pdf_path' => $pdf_path,
        'queue_id' => $queue_id,
        'print'    => $size . '-' . $time,
        'key'      => hash_hmac('sha256', 'mxchat pdf text|' . $queue_id, wp_salt('auth'), true),
    );
}

/** The authenticated cipher to seal page text with: 'gcm' (OpenSSL), 'sodium', or '' for none (plan 2704af). */
private static function mxchat_pdf_text_cipher() {
    static $cipher = null;
    if ($cipher === null) {
        $cipher = '';
        if (function_exists('openssl_encrypt') && in_array('aes-256-gcm', array_map('strtolower', openssl_get_cipher_methods()), true)) {
            $cipher = 'gcm';
        } elseif (extension_loaded('sodium') && function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')) {
            $cipher = 'sodium';
        }
    }
    return $cipher;
}

/** Seal one page's text; null when that fails (plan 2704af). */
private static function mxchat_pdf_text_seal(array $store, $page_number, $text) {
    $about = $store['print'] . '|' . (int) $page_number;
    try {
        if (self::mxchat_pdf_text_cipher() === 'gcm') {
            $nonce = random_bytes(12);
            $tag   = '';
            $body  = openssl_encrypt($text, 'aes-256-gcm', $store['key'], OPENSSL_RAW_DATA, $nonce, $tag, $about, 16);
            return $body === false ? null : 'g' . $nonce . $tag . $body;
        }
        $nonce = random_bytes(24);
        return 's' . $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($text, $about, $nonce, $store['key']);
    } catch (Throwable $e) {
        return null;
    }
}

/** Open one page's sealed text; null when it is not this page, this PDF, this queue, or damaged (plan 2704af). */
private static function mxchat_pdf_text_open(array $store, $page_number, $sealed) {
    $about = $store['print'] . '|' . (int) $page_number;
    $kind  = substr($sealed, 0, 1);
    try {
        if ($kind === 'g' && strlen($sealed) >= 29 && function_exists('openssl_decrypt')) {
            $text = openssl_decrypt((string) substr($sealed, 29), 'aes-256-gcm', $store['key'], OPENSSL_RAW_DATA, substr($sealed, 1, 12), substr($sealed, 13, 16), $about);
        } elseif ($kind === 's' && strlen($sealed) >= 41 && function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_decrypt')) {
            $text = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt((string) substr($sealed, 25), $about, substr($sealed, 1, 24), $store['key']);
        } else {
            return null;
        }
    } catch (Throwable $e) {
        return null;
    }
    return is_string($text) ? $text : null;
}

/** The first line of a file of PDF text: page => array(offset, length); null when it is not for this PDF (plan 2704af). */
private static function mxchat_pdf_text_index(array $store, $handle, &$head_length) {
    $line = fgets($handle);
    if (!is_string($line) || substr($line, -1) !== "\n") {
        return null;
    }
    $head_length = strlen($line);
    $head = json_decode($line, true);
    if (!is_array($head) || !isset($head['v'], $head['f'], $head['i']) || $head['v'] !== 1 || $head['f'] !== $store['print'] || !is_array($head['i'])) {
        return null;
    }
    return $head['i'];
}

/** One page's text from the file, or null when it is not there (plan 2704af). */
private function mxchat_pdf_text_get(array $store, $page_number) {
    // Not written yet is the usual case for the first items: no failed fopen for it.
    $handle = is_file($store['path']) ? @fopen($store['path'], 'rb') : false;
    if (!$handle) {
        return null;
    }
    $text  = null;
    $head  = 0;
    $index = self::mxchat_pdf_text_index($store, $handle, $head);
    if (isset($index[$page_number][0], $index[$page_number][1]) && fseek($handle, $head + (int) $index[$page_number][0]) === 0) {
        $length = (int) $index[$page_number][1];
        $sealed = $length > 0 ? (string) stream_get_contents($handle, $length) : '';
        if ($length > 0 && strlen($sealed) === $length) {
            $text = self::mxchat_pdf_text_open($store, $page_number, $sealed);
        }
    }
    fclose($handle);
    return $text;
}

/** Every page in the file, still sealed (plan 2704af). */
private function mxchat_pdf_text_load(array $store) {
    $have   = array();
    $handle = is_file($store['path']) ? @fopen($store['path'], 'rb') : false;
    if (!$handle) {
        return $have;
    }
    $head  = 0;
    $index = self::mxchat_pdf_text_index($store, $handle, $head);
    if (is_array($index)) {
        $body = (string) stream_get_contents($handle);
        foreach ($index as $number => $at) {
            if (is_array($at) && isset($at[0], $at[1]) && $at[1] > 0 && strlen($body) >= $at[0] + $at[1]) {
                $have[(int) $number] = substr($body, (int) $at[0], (int) $at[1]);
            }
        }
    }
    fclose($handle);
    return $have;
}

/**
 * Put the file in place, whole (plan 2704af): written to a file of its own, then renamed over the
 * old one. Afterwards, if the import is gone meanwhile (Stop or Dismiss in another request), the
 * text is taken away again.
 */
private function mxchat_pdf_text_write(array $store, array $have) {
    $index = array();
    $at    = 0;
    foreach ($have as $number => $sealed) {
        $index[$number] = array($at, strlen($sealed));
        $at += strlen($sealed);
    }
    $head = wp_json_encode(array('v' => 1, 'f' => $store['print'], 'i' => (object) $index)) . "\n";
    $temp = $store['path'] . '.' . bin2hex(random_bytes(8)) . '.tmp';
    $handle = @fopen($temp, 'xb');
    if (!$handle) {
        return false;
    }
    @chmod($temp, 0600);
    $ok = fwrite($handle, $head) === strlen($head);
    foreach ($have as $sealed) {
        $ok = $ok && fwrite($handle, $sealed) === strlen($sealed);
    }
    $ok = fflush($handle) && $ok;
    $ok = fclose($handle) && $ok;
    // Where a file open for reading cannot be replaced (Windows), a moment later it can.
    for ($try = 0; $ok && $try < 5; $try++) {
        if (@rename($temp, $store['path'])) {
            if (!file_exists($store['pdf_path']) || !$this->mxchat_queue_has_open_rows($store['queue_id'])) {
                $this->mxchat_pdf_text_drop($store);
                return false;
            }
            return true;
        }
        usleep(50000);
    }
    @unlink($temp);
    return false;
}

/**
 * Become the request that reads the PDF, or get this page's text from the one that is (plan 2704af).
 * The lock is the operating system's, so it ends with the request however that ends. Its file says
 * which page was being read: a request that finds one there knows the last one died on that page,
 * and leaves it to its own item.
 *
 * @param string|null $text Set when another request wrote this page meanwhile.
 * @return array|null The lock; null when this request only reads its own page.
 */
private function mxchat_pdf_text_lock(array $store, $page_number, &$text) {
    // Written down before anything is created, so that nothing can be left behind unknown.
    $this->mxchat_pdf_text_register($store);
    $handle = @fopen($store['path'] . '.lock', 'c+b');
    if (!$handle) {
        return null;
    }
    @chmod($store['path'] . '.lock', 0600);
    $until = microtime(true) + self::PDF_TEXT_WAIT;
    $busy  = 0;
    while (!@flock($handle, LOCK_EX | LOCK_NB, $busy)) {
        if (!$busy || microtime(true) >= $until) {
            fclose($handle); // no locks on this file system, or the wait is over
            return null;
        }
        usleep(200000);
        $text = $this->mxchat_pdf_text_get($store, $page_number);
        if ($text !== null) {
            fclose($handle);
            return null;
        }
    }
    $lock = array('handle' => $handle, 'skip' => array());
    // Another request may have finished between the look and the lock.
    $text = $this->mxchat_pdf_text_get($store, $page_number);
    if ($text !== null) {
        $this->mxchat_pdf_text_unlock($store, $lock);
        return null;
    }
    $note = json_decode((string) stream_get_contents($handle), true);
    if (is_array($note)) {
        foreach (isset($note['skip']) && is_array($note['skip']) ? $note['skip'] : array() as $number) {
            $lock['skip'][(int) $number] = true;
        }
        if (!empty($note['at'])) {
            $lock['skip'][(int) $note['at']] = true;
        }
    }
    return $lock;
}

/** Write down which page is being read (0: none); whether that worked (plan 2704af). */
private function mxchat_pdf_text_journal($lock, $page_number) {
    if (!is_array($lock)) {
        return false;
    }
    $note = wp_json_encode(array('at' => (int) $page_number, 'skip' => array_keys($lock['skip'])));
    return rewind($lock['handle']) && ftruncate($lock['handle'], 0)
        && fwrite($lock['handle'], $note) === strlen($note) && fflush($lock['handle']);
}

/**
 * Read the pages nobody has read yet, for the other items (plan 2704af). Stops when its time or most
 * of the memory is used; the item that next needs a missing page goes on from there. What is read is
 * put in place after a second and then every few, so the items waiting for this one can go on and a
 * request cut off loses little.
 */
private function mxchat_pdf_text_fill(array $store, array $lock, array $pages, $own, $own_text, $started) {
    $until = max($started + self::PDF_TEXT_SECONDS, microtime(true) + self::PDF_TEXT_SECONDS / 2);
    $limit = (int) ini_get('max_execution_time');
    if ($limit > 0) {
        $until = min($until, $started + $limit * 0.6);
    }
    $memory  = wp_convert_hr_to_bytes((string) ini_get('memory_limit'));
    $ceiling = $memory > 0 ? (int) ($memory * 0.9) : 0;

    $sealed = self::mxchat_pdf_text_seal($store, $own, $own_text);
    if ($sealed === null) {
        return;
    }
    $have       = $this->mxchat_pdf_text_load($store);
    $have[$own] = $sealed;
    $save_at    = microtime(true) + 1;
    $count      = count($pages);
    for ($number = 1; $number <= $count; $number++) {
        if (isset($have[$number]) || isset($lock['skip'][$number]) || !isset($pages[$number - 1])) {
            continue;
        }
        if (microtime(true) >= $until || ($ceiling > 0 && memory_get_usage(true) >= $ceiling)) {
            break;
        }
        // A request that dies in here died on another item's page: see mxchat_queue_item_shutdown().
        // Without the note in the lock file nobody would know, and every item would die on it.
        if (!$this->mxchat_pdf_text_journal($lock, $number)) {
            break;
        }
        if (is_array($this->queue_item_run)) {
            $this->queue_item_run['other_page'] = $number;
        }
        try {
            $text = $pages[$number - 1]->getText();
        } catch (Throwable $e) {
            // Left to its own item, which meets the same error. The parser's recursion guard is
            // only emptied by a page that ends well.
            $text = null;
            $lock['skip'][$number] = true;
            \Smalot\PdfParser\PDFObject::$recursionStack = array();
        }
        if (is_array($this->queue_item_run)) {
            $this->queue_item_run['other_page'] = 0;
        }
        $sealed = is_string($text) ? self::mxchat_pdf_text_seal($store, $number, $text) : null;
        if ($sealed !== null) {
            $have[$number] = $sealed;
        }
        if (microtime(true) >= $save_at) {
            if (!$this->mxchat_pdf_text_write($store, $have)) {
                break;
            }
            $save_at = microtime(true) + 5;
        }
    }
    $this->mxchat_pdf_text_journal($lock, 0);
    // The PDF was replaced while it was read: none of this is its text.
    clearstatcache(true, $store['pdf_path']);
    if (@filesize($store['pdf_path']) . '-' . @filemtime($store['pdf_path']) === $store['print']) {
        ksort($have);
        $this->mxchat_pdf_text_write($store, $have);
    }
}

/** Remember a queue's file of PDF text before it exists, and that it must be looked after (plan 2704af). */
private function mxchat_pdf_text_register(array $store) {
    global $wpdb;
    $meta_table = $wpdb->prefix . 'mxchat_queue_meta';
    $known = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM $meta_table WHERE queue_id = %s AND meta_key = %s AND meta_value = %s LIMIT 1",
        $store['queue_id'],
        self::PDF_TEXT_META,
        $store['path']
    ));
    if (!$known) {
        $wpdb->insert(
            $meta_table,
            array('queue_id' => $store['queue_id'], 'meta_key' => self::PDF_TEXT_META, 'meta_value' => $store['path']),
            array('%s', '%s', '%s')
        );
    }
    if (!wp_next_scheduled('mxchat_pdf_text_sweep')) {
        wp_schedule_single_event(time() + DAY_IN_SECONDS, 'mxchat_pdf_text_sweep');
    }
}

/** Whether a queue still has rows to work on: pending, in flight, or failed with attempts left (plan 2704af). */
private function mxchat_queue_has_open_rows($queue_id) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_processing_queue';
    return (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM $table_name
        WHERE queue_id = %s
        AND (status IN ('pending', 'processing') OR (status = 'failed' AND attempts < max_attempts))",
        $queue_id
    )) > 0;
}

/** Take a queue's PDF text away once nothing is left to do in it (plan 2704af). */
private function mxchat_pdf_text_finish($queue_id) {
    if (!is_string($queue_id) || $queue_id === '') {
        return;
    }
    global $wpdb;
    $meta_table = $wpdb->prefix . 'mxchat_queue_meta';
    $kept = $wpdb->get_var($wpdb->prepare(
        "SELECT id FROM $meta_table WHERE queue_id = %s AND meta_key = %s LIMIT 1",
        $queue_id,
        self::PDF_TEXT_META
    ));
    if ($kept && !$this->mxchat_queue_has_open_rows($queue_id)) {
        $this->mxchat_pdf_text_delete($queue_id);
    }
}

/**
 * Delete a queue's PDF text: the file, its lock and any copy a dying request left half written
 * (plan 2704af). A file that cannot be removed right now keeps its meta row for the daily sweep.
 */
private function mxchat_pdf_text_delete($queue_id) {
    if (!is_string($queue_id) || $queue_id === '') {
        return;
    }
    global $wpdb;
    $meta_table = $wpdb->prefix . 'mxchat_queue_meta';
    $paths = $wpdb->get_col($wpdb->prepare(
        "SELECT meta_value FROM $meta_table WHERE queue_id = %s AND meta_key = %s",
        $queue_id,
        self::PDF_TEXT_META
    ));
    foreach (array_unique((array) $paths) as $path) {
        if (self::mxchat_pdf_text_unlink((string) $path)) {
            $wpdb->delete(
                $meta_table,
                array('queue_id' => $queue_id, 'meta_key' => self::PDF_TEXT_META, 'meta_value' => $path),
                array('%s', '%s', '%s')
            );
        }
    }
}

/** Remove one file of PDF text and what belongs to it; true when nothing of it is left (plan 2704af). */
private static function mxchat_pdf_text_unlink($path) {
    $name = basename($path);
    if (!preg_match('/-[0-9a-f]{40}\.mxtext$/', $name)) {
        return true; // not one of these files: never deleted from here
    }
    $left = false;
    $folder = dirname($path);
    foreach (is_dir($folder) ? (array) @scandir($folder) : array() as $file) {
        if (is_string($file) && strpos($file, $name) === 0) {
            wp_delete_file($folder . '/' . $file);
            clearstatcache(true, $folder . '/' . $file);
            $left = file_exists($folder . '/' . $file) || $left;
        }
    }
    return !$left;
}

/**
 * Daily, while any PDF text is kept (plan 2704af): remove what belongs to a queue with nothing left to
 * do, or to one nobody has worked on for 7 days (the age after which an unfinished queue is no longer
 * resumed). If such an import is picked up after all, its PDF is simply read again.
 */
public function mxchat_pdf_text_sweep() {
    global $wpdb;
    $meta_table = $wpdb->prefix . 'mxchat_queue_meta';
    $table_name = $wpdb->prefix . 'mxchat_processing_queue';
    $queues = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT queue_id FROM $meta_table WHERE meta_key = %s", self::PDF_TEXT_META));
    $cutoff = gmdate('Y-m-d H:i:s', current_time('timestamp') - 7 * DAY_IN_SECONDS); // the site clock the rows are written in
    foreach ((array) $queues as $queue_id) {
        $last = $wpdb->get_var($wpdb->prepare(
            "SELECT MAX(COALESCE(completed_at, started_at, created_at)) FROM $table_name WHERE queue_id = %s",
            $queue_id
        ));
        if (!$this->mxchat_queue_has_open_rows($queue_id) || (string) $last < $cutoff) {
            $this->mxchat_pdf_text_delete($queue_id);
        }
    }
    $kept = $wpdb->get_var($wpdb->prepare("SELECT id FROM $meta_table WHERE meta_key = %s LIMIT 1", self::PDF_TEXT_META));
    if ($kept && !wp_next_scheduled('mxchat_pdf_text_sweep')) {
        wp_schedule_single_event(time() + DAY_IN_SECONDS, 'mxchat_pdf_text_sweep');
    }
}

/** Deactivation: no PDF text stays behind (plan 2704af). An unfinished import reads its PDF again. */
public function mxchat_pdf_text_remove_all($network_wide = false) {
    if ($network_wide && is_multisite()) {
        foreach (get_sites(array('fields' => 'ids', 'number' => 0)) as $site_id) {
            switch_to_blog($site_id);
            $this->mxchat_pdf_text_remove_all(false);
            restore_current_blog();
        }
        return;
    }
    global $wpdb;
    $quiet = $wpdb->suppress_errors(true); // a site of the network may have no queue tables
    $meta_table = $wpdb->prefix . 'mxchat_queue_meta';
    $queues = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT queue_id FROM $meta_table WHERE meta_key = %s", self::PDF_TEXT_META));
    foreach ((array) $queues as $queue_id) {
        $this->mxchat_pdf_text_delete($queue_id);
    }
    $wpdb->suppress_errors($quiet);
    wp_clear_scheduled_hook('mxchat_pdf_text_sweep');
}

// ========================================
// WHY A QUEUE REQUEST DIED (plan 2704af)
// ========================================
// A request that ends without an answer used to leave its row 'processing' for five minutes and, at
// the last attempt, only "Timed out". Two sides now say what they know. PHP: a shutdown handler that
// sees a fatal error writes the row as failed, with the reason, at once. The browser: a request it
// sees fail (an HTTP status, a lost connection) is reported with its next call. Each death is one
// queue meta row (DEAD_REQUEST_META), so requests dying together do not overwrite each other, and the
// card shows them grouped. The queue's own rules stay: the attempt is spent, a row that may still be
// worked on stays 'processing' until it finishes or is five minutes old.

/** Queue meta key of one request that did not finish (plan 2704af). */
const DEAD_REQUEST_META = 'dead_request';

/**
 * Seconds within which an error answer means the request is over (plan 2704af): it was refused, or it
 * failed at once. A later one can be a proxy's own timeout, whatever its status (503 and 502 among
 * them), with PHP still working on the item behind it.
 */
const DEAD_REQUEST_QUICK = 10;

private function mxchat_queue_item_begin($item_id, $queue_id, $attempt, $item_type, $item_data) {
    $this->queue_item_run = array(
        'id'         => (int) $item_id,
        'queue_id'   => (string) $queue_id,
        'attempt'    => (int) $attempt,
        'type'       => (string) $item_type,
        'number'     => self::mxchat_queue_item_number($item_type, $item_data),
        'other_page' => 0, // the page being read ahead for another item, see mxchat_pdf_text_fill()
        'started'    => microtime(true),
    );
    $this->queue_item_reserve = str_repeat('x', 524288);
    if (!$this->queue_item_hooked) {
        $this->queue_item_hooked = true;
        register_shutdown_function(array($this, 'mxchat_queue_item_shutdown'));
    }
}

private function mxchat_queue_item_end() {
    $this->queue_item_run = null;
    $this->queue_item_reserve = null;
}

/**
 * How an item ended, written only while the row is this attempt's (plan 2704af): still 'processing',
 * still the attempt that claimed it. A request that outlived the five minutes finds its row reclaimed,
 * claimed again or done, and a late failure then changes nothing: it used to turn a completed row
 * into a failed one. A late success stored the item all the same, so a row nobody holds (waiting, or
 * failed) becomes completed instead of being embedded again or listed as failed; one another request
 * holds is left to that request.
 *
 * @return bool Whether the row was changed.
 */
private function mxchat_queue_item_settle($item_id, $attempt, $status, $error_message = null, $attempts = null) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_processing_queue';
    $fields  = array('status' => $status, 'error_message' => $error_message);
    $formats = array('%s', '%s');
    if ($status === 'completed') {
        $fields['completed_at'] = current_time('mysql');
        $formats[] = '%s';
    }
    if ($attempts !== null) {
        $fields['attempts'] = (int) $attempts;
        $formats[] = '%d';
    }
    $mine = $wpdb->update(
        $table_name,
        $fields,
        array('id' => (int) $item_id, 'status' => 'processing', 'attempts' => (int) $attempt),
        $formats,
        array('%d', '%s', '%d')
    );
    if (!$mine && $status === 'completed') {
        $mine = $wpdb->query($wpdb->prepare(
            "UPDATE $table_name SET status = 'completed', completed_at = %s, error_message = NULL WHERE id = %d AND status IN ('pending', 'failed')",
            current_time('mysql'),
            $item_id
        ));
    }
    return (bool) $mine;
}

/** The number the card calls an item by: its page or chunk, 0 for an address (plan 2704af). */
private static function mxchat_queue_item_number($item_type, $item_data) {
    if ($item_type === 'pdf_page') {
        return isset($item_data['page_number']) ? absint($item_data['page_number']) : 0;
    }
    if ($item_type === 'document_chunk') {
        return isset($item_data['chunk_index']) ? absint($item_data['chunk_index']) + 1 : 0;
    }
    return 0;
}

/**
 * The end of a request that still had a queue item in its hands (plan 2704af): write the row as failed
 * with the reason now, instead of leaving it 'processing' for five minutes. The attempt stays spent.
 * The one exception is a request that died reading ANOTHER page of the PDF for the items to come
 * (mxchat_pdf_text_fill): its own row goes back as it was, and that page, written down in the lock
 * file, is left to its own item from then on, so this cannot repeat.
 */
public function mxchat_queue_item_shutdown() {
    $this->queue_item_reserve = null;
    $run = $this->queue_item_run;
    if (!is_array($run)) {
        return;
    }
    $this->queue_item_run = null;

    $death = self::mxchat_queue_death(error_get_last());
    if ($death['code'] === 'memory' && function_exists('ini_set')) {
        // Room to write that down. A host may fix memory_limit (php_admin_value: this does nothing, the freed
        // reserve is the room) or disable ini_set (PHP 8 has no such function then: calling it would be fatal here).
        @ini_set('memory_limit', (string) (memory_get_usage(true) + 33554432));
    }
    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_processing_queue';
    if ($run['other_page'] > 0) {
        $mine = $wpdb->query($wpdb->prepare(
            "UPDATE $table_name SET status = 'pending', attempts = attempts - 1 WHERE id = %d AND status = 'processing' AND attempts = %d AND attempts > 0",
            $run['id'],
            $run['attempt']
        ));
        $run['number'] = $run['other_page'];
    } else {
        $mine = $wpdb->query($wpdb->prepare(
            "UPDATE $table_name SET status = 'failed', error_message = %s WHERE id = %d AND status = 'processing' AND attempts = %d",
            self::mxchat_queue_sentence(self::mxchat_queue_reason($death['code'], $death['detail'])),
            $run['id'],
            $run['attempt']
        ));
    }
    if ($mine) {
        $this->mxchat_queue_note_death($run['queue_id'], $run['id'], $run['attempt'], $run['type'], $run['number'], $death['code'], $death['detail'], (int) round(microtime(true) - $run['started']));
    }
}

/** What killed a request, from PHP's last error (plan 2704af). */
private static function mxchat_queue_death($error) {
    $fatal = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
    if (!is_array($error) || !isset($error['type'], $error['message']) || !($error['type'] & $fatal)) {
        return array('code' => 'ended', 'detail' => '');
    }
    $message = (string) $error['message'];
    if (preg_match('/Allowed memory size of (\d+) bytes/', $message, $m)) {
        $bytes = (float) $m[1];
        return array('code' => 'memory', 'detail' => fmod($bytes, 1048576) == 0 ? ($bytes / 1048576) . 'M' : round($bytes / 1048576, 1) . 'M');
    }
    if (stripos($message, 'Out of memory') === 0) {
        return array('code' => 'memory', 'detail' => '');
    }
    if (preg_match('/Maximum execution time of (\d+) second/', $message, $m)) {
        return array('code' => 'time', 'detail' => $m[1]);
    }
    return array('code' => 'fatal', 'detail' => self::mxchat_queue_clean_error($message));
}

/** A PHP error message fit for the screen: one line, no file paths, not long (plan 2704af). */
private static function mxchat_queue_clean_error($message) {
    $message = (string) strtok((string) $message, "\r\n");
    $message = preg_replace('/^Uncaught\s+/', '', $message);
    // ", called in /path/file.php on line 12", " in /path/file.php:12", and any path left over.
    $message = preg_replace('#,?\s+(?:called\s+)?in\s+(?:[A-Za-z]:)?[\\\\/][^\s]*(?:\s+on\s+line\s+\d+)?(?:\s+and\s+defined)?#', '', $message);
    $message = preg_replace('#(?:(?<![A-Za-z])[A-Za-z]:[\\\\/]|(?<![\w.:/])/(?=[\w.@-]+/))[^\s,;)\'"]*#', '', $message);
    $message = trim(sanitize_text_field($message));
    return function_exists('mb_substr') ? mb_substr($message, 0, 160) : substr($message, 0, 160);
}

/** What became of a request the browser saw fail: the reason code, and whether it has surely ended (plan 2704af). */
private static function mxchat_queue_http_death($status, $kind, $seconds) {
    $quick = (int) $seconds < self::DEAD_REQUEST_QUICK;
    if ($kind === 'timeout') {
        return array('code' => 'silent', 'ended' => false);
    }
    if ($status === 0) {
        return array('code' => 'lost', 'ended' => false);
    }
    if (in_array($status, array(408, 504, 522, 524, 598, 599), true)) {
        return array('code' => 'cut', 'ended' => false);
    }
    if (in_array($status, array(429, 503, 508, 509, 529), true)) {
        return array('code' => $quick ? 'busy' : 'cut', 'ended' => $quick);
    }
    if ($status >= 200 && $status < 300) {
        return array('code' => 'unreadable', 'ended' => $quick);
    }
    if ($status >= 400 && $status < 500) {
        return array('code' => 'refused', 'ended' => $quick);
    }
    if ($status === 500 || $status === 502) {
        return array('code' => $status === 502 ? 'dropped' : 'error', 'ended' => $quick);
    }
    return array('code' => 'dropped', 'ended' => false);
}

/** Why a request did not finish, for the card (plan 2704af): a clause, as it follows "Page 7:". */
private static function mxchat_queue_reason($code, $detail = '', $seconds = 0) {
    $detail  = (string) $detail;
    $seconds = (int) $seconds;
    switch ($code) {
        case 'memory':
            /* translators: %s: PHP memory limit, such as 128M */
            return $detail !== '' ? sprintf(__('the server ran out of memory (limit %s)', 'mxchat'), $detail) : __('the server ran out of memory', 'mxchat');
        case 'time':
            /* translators: %s: PHP time limit in seconds */
            return sprintf(__('the server stopped the request at its time limit (%s s)', 'mxchat'), $detail);
        case 'fatal':
            /* translators: %s: error message */
            return $detail !== '' ? sprintf(__('the server stopped with an error: %s', 'mxchat'), $detail) : __('the server stopped with an error', 'mxchat');
        case 'cut':
            /* translators: %s: number of seconds */
            return sprintf(__('the server cut the request off after %s s', 'mxchat'), $seconds);
        case 'dropped':
            /* translators: 1: number of seconds, 2: HTTP status code */
            return sprintf(__('the server dropped the request after %1$s s (HTTP %2$s)', 'mxchat'), $seconds, $detail);
        case 'busy':
            /* translators: %s: HTTP status code */
            return sprintf(__('the server was too busy to take the request (HTTP %s)', 'mxchat'), $detail);
        case 'refused':
            /* translators: %s: HTTP status code */
            return sprintf(__('the server refused the request (HTTP %s)', 'mxchat'), $detail);
        case 'error':
            /* translators: %s: HTTP status code */
            return sprintf(__('the server stopped with an error (HTTP %s)', 'mxchat'), $detail);
        case 'lost':
            /* translators: %s: number of seconds */
            return sprintf(__('the connection was lost after %s s', 'mxchat'), $seconds);
        case 'silent':
            /* translators: %s: number of seconds */
            return sprintf(__('no answer from the server for %s s', 'mxchat'), $seconds);
        case 'unreadable':
            return __('the answer from the server could not be read', 'mxchat');
        default:
            return __('the request ended before it was finished', 'mxchat');
    }
}

/** The same reason standing alone, as the failed list shows it (plan 2704af). */
private static function mxchat_queue_sentence($reason) {
    if (function_exists('mb_strtoupper')) {
        return mb_strtoupper(mb_substr($reason, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($reason, 1, null, 'UTF-8');
    }
    return ucfirst($reason);
}

/** Keep one request that did not finish (plan 2704af): a row of its own, so none overwrites another. */
private function mxchat_queue_note_death($queue_id, $item_id, $attempt, $item_type, $number, $code, $detail, $seconds) {
    global $wpdb;
    // i and a first: mxchat_queue_take_reports() looks a death up by them.
    $wpdb->insert(
        $wpdb->prefix . 'mxchat_queue_meta',
        array(
            'queue_id'   => $queue_id,
            'meta_key'   => self::DEAD_REQUEST_META,
            'meta_value' => wp_json_encode(array('i' => (int) $item_id, 'a' => (int) $attempt, 't' => (string) $item_type, 'n' => (int) $number, 'c' => (string) $code, 'd' => (string) $detail, 's' => (int) $seconds)),
        ),
        array('%s', '%s', '%s')
    );
}

/**
 * Requests the page saw fail, sent along with its next call (plan 2704af): a JSON list of item id,
 * attempt, HTTP status (0: none), seconds and kind. Each is kept once, and only for an attempt this
 * queue really handed out; one the shutdown handler already explained is left at that. A row still
 * 'processing' that attempt gets the reason: as failed when the request has surely ended (an error
 * or a refusal that came at once), and as a note when it may still be running (cut off on the way),
 * so that the five-minute rule stands.
 */
private function mxchat_queue_take_reports($queue_id) {
    if (empty($_POST['failed_requests']) || !is_string($_POST['failed_requests']) || strlen($_POST['failed_requests']) > 20000) {
        return;
    }
    $reports = json_decode(wp_unslash($_POST['failed_requests']), true);
    if (!is_array($reports)) {
        return;
    }
    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_processing_queue';
    $meta_table = $wpdb->prefix . 'mxchat_queue_meta';
    foreach (array_slice($reports, 0, 25) as $report) {
        if (!is_array($report)) {
            continue;
        }
        $item_id = isset($report['id']) ? absint($report['id']) : 0;
        $attempt = isset($report['attempt']) ? absint($report['attempt']) : 0;
        $status  = isset($report['status']) ? min(599, absint($report['status'])) : 0;
        $seconds = isset($report['seconds']) ? min(86400, absint($report['seconds'])) : 0;
        $kind    = isset($report['kind']) && is_string($report['kind']) ? sanitize_key($report['kind']) : '';
        if ($item_id === 0 || $attempt === 0) {
            continue;
        }
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT item_type, item_data, status, attempts FROM $table_name WHERE id = %d AND queue_id = %s",
            $item_id,
            $queue_id
        ));
        if (!$row || $attempt > (int) $row->attempts) {
            continue;
        }
        $death = self::mxchat_queue_http_death($status, $kind, $seconds);
        // The work was done and only the answer was spoiled (a notice printed before it, say).
        if ($death['code'] === 'unreadable' && $row->status !== 'processing') {
            continue;
        }
        $known = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $meta_table WHERE queue_id = %s AND meta_key = %s AND meta_value LIKE %s LIMIT 1",
            $queue_id,
            self::DEAD_REQUEST_META,
            $wpdb->esc_like('{"i":' . $item_id . ',"a":' . $attempt . ',') . '%'
        ));
        if ($known) {
            continue;
        }
        $data = json_decode((string) $row->item_data, true);
        $this->mxchat_queue_note_death($queue_id, $item_id, $attempt, $row->item_type, self::mxchat_queue_item_number($row->item_type, is_array($data) ? $data : array()), $death['code'], (string) $status, $seconds);
        if ($row->status === 'processing' && $attempt === (int) $row->attempts) {
            $wpdb->query($wpdb->prepare(
                "UPDATE $table_name SET status = %s, error_message = %s WHERE id = %d AND status = 'processing' AND attempts = %d",
                $death['ended'] ? 'failed' : 'processing',
                self::mxchat_queue_sentence(self::mxchat_queue_reason($death['code'], (string) $status, $seconds)),
                $item_id,
                $attempt
            ));
        }
    }
}

/**
 * The requests of a queue that did not finish, as the card shows them (plan 2704af), or null when
 * every one did. Plain text, to be escaped where it is printed.
 *
 * @return array|null 'title', 'lines' (one per reason, most recent first) and 'advice' ('' until a
 *                    server limit has ended several requests).
 */
private function mxchat_queue_problems($queue_id) {
    global $wpdb;
    $meta_table = $wpdb->prefix . 'mxchat_queue_meta';
    $rows = $wpdb->get_col($wpdb->prepare(
        "SELECT meta_value FROM $meta_table WHERE queue_id = %s AND meta_key = %s ORDER BY id DESC LIMIT 500",
        $queue_id,
        self::DEAD_REQUEST_META
    ));
    if (empty($rows)) {
        return null;
    }
    $groups  = array();
    $total   = 0;
    $limited = 0;
    foreach ($rows as $json) {
        $death = json_decode((string) $json, true);
        if (!is_array($death) || !isset($death['c'], $death['t'])) {
            continue;
        }
        $death += array('d' => '', 'n' => 0, 's' => 0);
        $total++;
        if (!in_array($death['c'], array('refused', 'unreadable', 'fatal', 'ended'), true)) {
            $limited++;
        }
        // The detail parts a group only where its line shows it.
        $key = $death['t'] . '|' . $death['c'] . '|' . (in_array($death['c'], array('cut', 'lost', 'silent', 'unreadable', 'ended'), true) ? '' : $death['d']);
        if (!isset($groups[$key])) {
            $groups[$key] = array('death' => $death, 'count' => 0, 'numbers' => array(), 'seconds' => 0);
        }
        $groups[$key]['count']++;
        $groups[$key]['seconds'] = max($groups[$key]['seconds'], (int) $death['s']);
        $groups[$key]['numbers'][(int) $death['n']] = true;
    }
    if ($total === 0) {
        return null;
    }
    $lines = array();
    foreach (array_slice($groups, 0, 6) as $group) {
        $what = self::mxchat_queue_items_label($group['death']['t'], array_keys($group['numbers']), $group['count']);
        $why  = self::mxchat_queue_reason($group['death']['c'], $group['death']['d'], $group['seconds']);
        // "2 URLs: ..." says how many already.
        $lines[] = ($group['count'] > 1 && in_array($group['death']['t'], array('pdf_page', 'document_chunk'), true))
            /* translators: 1: page or pages, 2: why the request did not finish, 3: how many requests */
            ? sprintf(_n('%1$s: %2$s, %3$d request', '%1$s: %2$s, %3$d requests', $group['count'], 'mxchat'), $what, $why, $group['count'])
            /* translators: 1: page, pages or URLs, 2: why the request did not finish */
            : sprintf(__('%1$s: %2$s', 'mxchat'), $what, $why);
    }
    return array(
        'count'  => $total,
        /* translators: %d: number of requests */
        'title'  => sprintf(_n('%d request did not finish', '%d requests did not finish', $total, 'mxchat'), $total),
        'lines'  => $lines,
        'advice' => $limited >= 3 ? self::mxchat_queue_limits_advice() : '',
    );
}

/** "Page 7", "Pages 7, 8 and 9 more", "Chunk 3", "2 URLs" (plan 2704af). */
private static function mxchat_queue_items_label($item_type, array $numbers, $count) {
    if ($item_type !== 'pdf_page' && $item_type !== 'document_chunk') {
        /* translators: %d: number of URLs */
        return sprintf(_n('%d URL', '%d URLs', $count, 'mxchat'), $count);
    }
    $pages = $item_type === 'pdf_page';
    sort($numbers);
    $many  = count($numbers);
    $shown = implode(', ', array_slice($numbers, 0, 6));
    if ($many === 1) {
        /* translators: %s: page number */
        return $pages ? sprintf(__('Page %s', 'mxchat'), $shown) : sprintf(/* translators: %s: chunk number */ __('Chunk %s', 'mxchat'), $shown);
    }
    if ($many > 6) {
        /* translators: 1: list of page numbers, 2: how many more */
        return $pages ? sprintf(__('Pages %1$s and %2$d more', 'mxchat'), $shown, $many - 6) : sprintf(/* translators: 1: list of chunk numbers, 2: how many more */ __('Chunks %1$s and %2$d more', 'mxchat'), $shown, $many - 6);
    }
    /* translators: %s: list of page numbers */
    return $pages ? sprintf(__('Pages %s', 'mxchat'), $shown) : sprintf(/* translators: %s: list of chunk numbers */ __('Chunks %s', 'mxchat'), $shown);
}

/** The two PHP settings an owner can ask a host to raise, with their values now (plan 2704af); '' when neither is limited. */
private static function mxchat_queue_limits_advice() {
    $memory = trim((string) ini_get('memory_limit'));
    $time   = (int) ini_get('max_execution_time');
    $memory = ($memory === '' || $memory === '-1') ? '' : $memory;
    if ($memory !== '' && $time > 0) {
        /* translators: 1: current memory_limit, 2: current max_execution_time in seconds */
        return sprintf(__('If this keeps happening, ask your host to raise two PHP settings: memory_limit (now %1$s) and max_execution_time (now %2$d).', 'mxchat'), $memory, $time);
    }
    if ($memory !== '') {
        /* translators: %s: current memory_limit */
        return sprintf(__('If this keeps happening, ask your host to raise the PHP setting memory_limit (now %s).', 'mxchat'), $memory);
    }
    if ($time > 0) {
        /* translators: %d: current max_execution_time in seconds */
        return sprintf(__('If this keeps happening, ask your host to raise the PHP setting max_execution_time (now %d).', 'mxchat'), $time);
    }
    return '';
}

/** Text the import page says itself, when the server does not answer at all (plan 2704af). */
public function mxchat_localize_queue_text() {
    if (!wp_script_is('mxchat-knowledge-processing', 'enqueued')) {
        return;
    }
    wp_localize_script('mxchat-knowledge-processing', 'mxchatQueueText', array(
        /* translators: %s: HTTP status, such as "HTTP 503" */
        'unreachable' => __('The server is not answering (%s). Trying again shortly.', 'mxchat'),
        /* translators: %s: HTTP status, such as "HTTP 503" */
        'paused'      => __('The server is not answering (%s). The import is paused: reload this page to go on with it.', 'mxchat'),
        'unreadable'  => __('The answer from the server could not be read. Trying again shortly.', 'mxchat'),
        'unreadablePaused' => __('The answers from the server could not be read. The import is paused: reload this page to go on with it.', 'mxchat'),
        'noConnection' => __('no connection', 'mxchat'),
    ));
}

/**
 * Queue a long document a chunk at a time (plan 15eaa6). Called by Document Upload above the
 * synchronous threshold. The entry gets the identity, chunk boundaries, chunk ids and chunk metadata
 * MxChat_Utils::submit_content_to_db() gives a document imported whole: the text is prepared and
 * split here exactly as there, each queued item is one of those chunks, and
 * mxchat_process_queue_document_chunk() stores it under the same index and total. As in the
 * synchronous path, the entry already stored under this identity is removed, after the queue is in
 * place; so are the rows still waiting in an earlier queue of the same document, which would
 * otherwise write their older chunks into the new entry.
 *
 * @return int|WP_Error Number of chunks queued.
 */
private function mxchat_queue_document($text, $source_url, $bot_id, $content_type) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_processing_queue';
    $meta_table = $wpdb->prefix . 'mxchat_queue_meta';

    // Refused before anything is queued or removed when the embedding provider cannot be called:
    // the check every queued item makes.
    $bot_options = $this->get_bot_options($bot_id);
    $preflight = MxChat_Utils::embedding_preflight(!empty($bot_options) ? $bot_options : get_option('mxchat_options'));
    if (!$preflight['ok']) {
        return new WP_Error('no_api_key', $preflight['reason']);
    }

    // The identity and the text exactly as submit_content_to_db() prepares them.
    $source_url = preg_match('#^(mxchat|upload)://#i', $source_url) ? sanitize_text_field($source_url) : esc_url_raw($source_url);
    $content_type = sanitize_key($content_type);
    if ($content_type === '') {
        $content_type = 'content';
    }
    $safe_content = wp_check_invalid_utf8($text);
    $safe_content = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $safe_content);

    $chunks = MxChat_Chunker::from_settings()->chunk_text($safe_content);
    $total_chunks = count($chunks);
    if ($total_chunks === 0) {
        return new WP_Error('chunking_failed', __('The document could not be split into chunks.', 'mxchat'));
    }

    $items = array();
    foreach (array_values($chunks) as $index => $chunk_text) {
        $items[] = array(
            'source_url'   => $source_url,
            'content_type' => $content_type,
            'chunk_index'  => $index,
            'total_chunks' => $total_chunks,
            'text'         => $chunk_text,
        );
    }

    $queue_id = 'document_' . md5($source_url . microtime());
    if ($this->mxchat_add_to_queue($queue_id, 'document_chunk', $items, $bot_id) !== $total_chunks) {
        $wpdb->delete($table_name, array('queue_id' => $queue_id), array('%s'));
        return new WP_Error('queue_error', __('Failed to add the document to the processing queue.', 'mxchat'));
    }

    // An earlier, unfinished queue of this document for this bot: its waiting rows go.
    $earlier = $wpdb->get_col($wpdb->prepare(
        "SELECT s.queue_id FROM $meta_table s
        INNER JOIN $meta_table b ON b.queue_id = s.queue_id AND b.meta_key = 'bot_id'
        WHERE s.meta_key = 'source_url' AND s.meta_value = %s AND b.meta_value = %s
        AND s.queue_id LIKE %s AND s.queue_id <> %s",
        maybe_serialize($source_url),
        maybe_serialize($bot_id),
        $wpdb->esc_like('document_') . '%',
        $queue_id
    ));
    foreach ($earlier as $earlier_id) {
        $wpdb->query($wpdb->prepare("DELETE FROM $table_name WHERE queue_id = %s AND status IN ('pending', 'processing')", $earlier_id));
        $wpdb->delete($meta_table, array('queue_id' => $earlier_id, 'meta_key' => 'document_text'), array('%s', '%s'));
    }

    // Clean slate, as the synchronous path: the entry stored under this identity goes.
    MxChat_Utils::delete_chunks_for_url($source_url, $bot_id);

    $this->mxchat_set_queue_meta($queue_id, 'source_url', $source_url);
    $this->mxchat_set_queue_meta($queue_id, 'queue_type', 'document');
    $this->mxchat_set_queue_meta($queue_id, 'total_items', $total_chunks);
    $this->mxchat_set_queue_meta($queue_id, 'bot_id', $bot_id);
    $this->mxchat_set_queue_meta($queue_id, 'content_type', $content_type);
    $this->mxchat_set_queue_meta($queue_id, 'created_at', current_time('mysql'));
    // Vector Store sync mirrors an entry whole once it is stored, as submit_content_to_db() does
    // after a whole import's last chunk: keep the text for that, only while sync is on.
    if (class_exists('MxChat_Vectorstore_Manager')) {
        $sync_config = MxChat_Vectorstore_Manager::get_sync_config($bot_id);
        if (!empty($sync_config['enabled'])) {
            $this->mxchat_set_queue_meta($queue_id, 'document_text', $safe_content);
        }
    }

    set_transient('mxchat_active_queue_document', $queue_id, DAY_IN_SECONDS);
    return $total_chunks;
}

/**
 * Store one queued chunk of a long document (plan 15eaa6): the body of
 * MxChat_Utils::submit_chunked_content()'s loop for that chunk. Same metadata (through the same
 * mxchat_embedding_chunk_metadata filter), same chunk id, same embedding routing and the same
 * writers, so the entry reads as if the document had been imported whole.
 *
 * @return true|WP_Error
 */
private function mxchat_process_queue_document_chunk($item_data, $bot_id = 'default') {
    $chunk_text   = isset($item_data['text']) ? (string) $item_data['text'] : '';
    $source_url   = isset($item_data['source_url']) ? (string) $item_data['source_url'] : '';
    $content_type = isset($item_data['content_type']) ? sanitize_key($item_data['content_type']) : '';
    $index        = isset($item_data['chunk_index']) ? (int) $item_data['chunk_index'] : -1;
    $total        = isset($item_data['total_chunks']) ? (int) $item_data['total_chunks'] : 0;

    if ($chunk_text === '' || $source_url === '' || $content_type === '' || $index < 0 || $index >= $total) {
        return new WP_Error('invalid_chunk', 'Invalid document chunk');
    }

    $bot_options = $this->get_bot_options($bot_id);
    $options = !empty($bot_options) ? $bot_options : get_option('mxchat_options');
    $preflight = MxChat_Utils::embedding_preflight($options);
    if (!$preflight['ok']) {
        return new WP_Error('no_api_key', $preflight['reason'] . ' (bot: ' . $bot_id . ')');
    }

    $chunk_metadata = MxChat_Chunker::create_chunk_metadata($index, $total, $source_url);
    $chunk_metadata['source']     = $source_url;
    $chunk_metadata['part_index'] = $index;
    $chunk_metadata['part_total'] = $total;
    /** This filter is documented in includes/class-mxchat-utils.php (submit_chunked_content). */
    $chunk_metadata = apply_filters(
        'mxchat_embedding_chunk_metadata',
        $chunk_metadata,
        $chunk_text,
        array(
            'bot_id'       => $bot_id,
            'content_type' => $content_type,
            'source_url'   => $source_url,
            'part_index'   => $index,
            'part_total'   => $total,
        )
    );

    $embedding = MxChat_Utils::regenerate_embedding($chunk_text, $preflight['api_key'], $bot_id);
    if (!is_array($embedding)) {
        $reason = is_wp_error($embedding) ? $embedding->get_error_message() : '';
        // Numbered from 1, as the status card and the Knowledge list number chunks ("Chunk 6 of 53").
        return new WP_Error('embedding_failed', 'Failed to generate embedding for chunk ' . ($index + 1) . ' of ' . $total . ($reason !== '' ? ' — ' . $reason : ''));
    }

    return $this->mxchat_store_document_chunk(
        $embedding,
        $chunk_text,
        $source_url,
        MxChat_Chunker::generate_chunk_vector_id($source_url, $index),
        $bot_id,
        $content_type,
        $chunk_metadata
    );
}

/**
 * Write one chunk of a long document with the writer a whole import uses (plan 15eaa6):
 * MxChat_Utils::store_document_chunk(), the store branch of submit_chunked_content()'s loop, so the
 * row or vector stored is the one a whole import stores, in whichever store the bot uses. A chunk is
 * written once even if it is processed twice (a reclaimed row can still be finished by the request
 * that was thought dead): Pinecone upserts by chunk id, and a second WordPress-database copy of the
 * same chunk is removed right after the insert (in Pinecone mode the lookup finds nothing).
 *
 * @return true|WP_Error
 */
private function mxchat_store_document_chunk($embedding, $chunk_text, $source_url, $vector_id, $bot_id, $content_type, $chunk_metadata) {
    if (!method_exists('MxChat_Utils', 'store_document_chunk')) {
        return new WP_Error('storage_unavailable', 'Knowledge base storage is not available (MxChat_Utils::store_document_chunk)');
    }

    try {
        $result = MxChat_Utils::store_document_chunk($embedding, $chunk_text, $source_url, $vector_id, $bot_id, $content_type, $chunk_metadata);
    } catch (Throwable $e) {
        return new WP_Error('storage_failed', 'Failed to store chunk: ' . $e->getMessage());
    }

    if ($result === true) {
        global $wpdb;
        $table_name = $wpdb->prefix . 'mxchat_system_prompt_content';
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM $table_name WHERE source_url = %s AND article_content = %s ORDER BY id ASC",
            $source_url,
            MxChat_Chunker::format_chunk_for_storage($chunk_text, $chunk_metadata)
        ));
        if (count($ids) > 1) {
            array_shift($ids);
            $wpdb->query("DELETE FROM $table_name WHERE id IN (" . implode(',', array_map('absint', $ids)) . ")");
        }
    }

    return $result;
}

/**
 * Finish a document queue once nothing is left to do in it (plan 15eaa6): no row pending, in flight,
 * or failed with attempts left. When every chunk was stored, the entry is mirrored to the Vector
 * Store whole, as submit_content_to_db() does after a whole import's last chunk; with a chunk
 * missing it is not, as a partly failed whole import is not. The copy of the text kept for that
 * goes either way, and removing it is the claim: only the request that removes it mirrors, so two
 * last chunks finishing together mirror once. Other queues are left alone.
 */
private function mxchat_finish_document_queue($queue_id) {
    if (!is_string($queue_id) || strpos($queue_id, 'document_') !== 0) {
        return;
    }

    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_processing_queue';
    $meta_table = $wpdb->prefix . 'mxchat_queue_meta';

    $open = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM $table_name
        WHERE queue_id = %s
        AND (status IN ('pending', 'processing') OR (status = 'failed' AND attempts < max_attempts))",
        $queue_id
    ));
    if ($open > 0) {
        return;
    }

    $text = $this->mxchat_get_queue_meta($queue_id, 'document_text');
    if (!is_string($text) || $text === '') {
        return;
    }
    if (!$wpdb->delete($meta_table, array('queue_id' => $queue_id, 'meta_key' => 'document_text'), array('%s', '%s'))) {
        return;
    }

    $missing = (int) $wpdb->get_var($wpdb->prepare(
        "SELECT COUNT(*) FROM $table_name WHERE queue_id = %s AND status <> 'completed'",
        $queue_id
    ));
    if ($missing === 0 && class_exists('MxChat_Vectorstore_Manager')) {
        $bot_id = $this->mxchat_get_queue_meta($queue_id, 'bot_id');
        MxChat_Vectorstore_Manager::sync_upsert_entry(
            (string) $this->mxchat_get_queue_meta($queue_id, 'source_url'),
            $text,
            (is_string($bot_id) && $bot_id !== '') ? $bot_id : 'default',
            (string) $this->mxchat_get_queue_meta($queue_id, 'content_type')
        );
    }
}

/**
 * AJAX: Get queue processing status
 */
public function ajax_mxchat_get_queue_status() {
    // Verify nonce and permissions
    check_ajax_referer('mxchat_queue_nonce', 'nonce');
    
    if (!current_user_can('manage_options')) {
        wp_send_json_error('Unauthorized access');
    }
    
    $queue_id = isset($_POST['queue_id']) ? sanitize_text_field($_POST['queue_id']) : '';
    
    if (empty($queue_id)) {
        wp_send_json_error('Missing queue ID');
    }
    
    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_processing_queue';

    // Requests the page saw fail since its last call (plan 2704af).
    $this->mxchat_queue_take_reports($queue_id);
    
    // Get counts by status
    $counts = $wpdb->get_results($wpdb->prepare(
        "SELECT status, COUNT(*) as count 
        FROM $table_name 
        WHERE queue_id = %s 
        GROUP BY status",
        $queue_id
    ), OBJECT_K);
    
    $total = 0;
    $completed = 0;
    $failed = 0;
    $processing = 0;
    $pending = 0;
    
    foreach ($counts as $status => $data) {
        $count = absint($data->count);
        $total += $count;
        
        switch ($status) {
            case 'completed':
                $completed = $count;
                break;
            case 'failed':
                $failed = $count;
                break;
            case 'processing':
                $processing = $count;
                break;
            case 'pending':
                $pending = $count;
                break;
        }
    }

    // A row stuck in 'processing' past the stale cutoff is a dead request: it counts as
    // pending, and the next get-next call reclaims it (plan 495b92).
    if ($processing > 0) {
        $stale = min($processing, $this->mxchat_count_stale_processing($queue_id));
        $processing -= $stale;
        $pending += $stale;
    }
    
    // Calculate percentage
    $percentage = $total > 0 ? round((($completed + $failed) / $total) * 100) : 0;
    
    // Get failed items details (include all failed items, not just those that exhausted retries)
    $failed_items = array();
    if ($failed > 0) {
        $failed_items = $wpdb->get_results($wpdb->prepare(
            "SELECT item_type, item_data, error_message, attempts
            FROM $table_name
            WHERE queue_id = %s
            AND status = 'failed'
            ORDER BY id DESC
            LIMIT 50",
            $queue_id
        ));
        // A document chunk's item data carries the chunk's text; the card needs only its number (plan 15eaa6).
        foreach ($failed_items as $failed_item) {
            if ($failed_item->item_type === 'document_chunk') {
                $failed_data = json_decode($failed_item->item_data, true);
                if (is_array($failed_data)) {
                    unset($failed_data['text']);
                    $failed_item->item_data = wp_json_encode($failed_data);
                }
            }
        }
    }
    
    // Get queue metadata
    $source_url = $this->mxchat_get_queue_meta($queue_id, 'source_url');
    $queue_type = $this->mxchat_get_queue_meta($queue_id, 'queue_type');
    
    // Determine if queue is complete
    $is_complete = ($pending === 0 && $processing === 0);
    
    // Requests of this queue that did not finish, only when there are any (plan 2704af).
    $problems = $this->mxchat_queue_problems($queue_id);

    wp_send_json_success(array(
        'queue_id' => $queue_id,
        'queue_type' => $queue_type,
        'source_url' => $source_url,
        'total' => $total,
        'completed' => $completed,
        'failed' => $failed,
        'processing' => $processing,
        'pending' => $pending,
        'percentage' => $percentage,
        'is_complete' => $is_complete,
        'failed_items' => $failed_items,
        'status' => $is_complete ? 'complete' : 'processing'
    ) + ($problems === null ? array() : array('problems' => $problems)));
}

/**
 * AJAX: Clear completed queue
 */
public function ajax_mxchat_clear_queue() {
    // Verify nonce and permissions
    check_ajax_referer('mxchat_queue_nonce', 'nonce');
    
    if (!current_user_can('manage_options')) {
        wp_send_json_error('Unauthorized access');
    }
    
    $queue_id = isset($_POST['queue_id']) ? sanitize_text_field($_POST['queue_id']) : '';
    
    if (empty($queue_id)) {
        wp_send_json_error('Missing queue ID');
    }
    
    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_processing_queue';
    $meta_table = $wpdb->prefix . 'mxchat_queue_meta';
    
    // Delete queue items
    $wpdb->delete(
        $table_name,
        array('queue_id' => $queue_id),
        array('%s')
    );
    
    // The text read from its PDFs goes too (plan 2704af). Its own meta rows are left to it: one
    // stays while a file could not be removed yet, for the daily sweep.
    $this->mxchat_pdf_text_delete($queue_id);

    // Delete queue metadata
    $wpdb->query($wpdb->prepare(
        "DELETE FROM $meta_table WHERE queue_id = %s AND meta_key <> %s",
        $queue_id,
        self::PDF_TEXT_META
    ));
    
    wp_send_json_success(array(
        'message' => 'Queue cleared successfully'
    ));
}

/**
 * AJAX: Retry failed items in queue
 */
public function ajax_mxchat_retry_failed() {
    // Verify nonce and permissions
    check_ajax_referer('mxchat_queue_nonce', 'nonce');
    
    if (!current_user_can('manage_options')) {
        wp_send_json_error('Unauthorized access');
    }
    
    $queue_id = isset($_POST['queue_id']) ? sanitize_text_field($_POST['queue_id']) : '';
    
    if (empty($queue_id)) {
        wp_send_json_error('Missing queue ID');
    }
    
    global $wpdb;
    $table_name = $wpdb->prefix . 'mxchat_processing_queue';
    
    // A fresh start reads its PDFs again (plan 2704af).
    $this->mxchat_pdf_text_delete($queue_id);

    // Reset failed items to pending and reset attempt count
    $updated = $wpdb->update(
        $table_name,
        array(
            'status' => 'pending',
            'attempts' => 0,
            'error_message' => null
        ),
        array(
            'queue_id' => $queue_id,
            'status' => 'failed'
        ),
        array('%s', '%d', '%s'),
        array('%s', '%s')
    );
    
    wp_send_json_success(array(
        'message' => 'Reset ' . $updated . ' failed items for retry',
        'reset_count' => $updated
    ));
}


public function ajax_mxchat_mark_queue_complete() {
    check_ajax_referer('mxchat_queue_nonce', 'nonce');
    
    if (!current_user_can('manage_options')) {
        wp_send_json_error('Unauthorized access');
    }
    
    $queue_id = isset($_POST['queue_id']) ? sanitize_text_field($_POST['queue_id']) : '';
    
    if (empty($queue_id)) {
        wp_send_json_error('Missing queue ID');
    }
    
    // A queue that ends on pages marked "Timed out" had no last page to take its text away (plan 2704af).
    $this->mxchat_pdf_text_finish($queue_id);

    // Clear active queue transients
    if (strpos($queue_id, 'sitemap_') === 0) {
        delete_transient('mxchat_active_queue_sitemap');
    } else if (strpos($queue_id, 'pdf_') === 0) {
        delete_transient('mxchat_active_queue_pdf');
    } else if (strpos($queue_id, 'document_') === 0) {
        // A queue that ends on chunks marked "Timed out" had no last item to finish it off (plan 15eaa6).
        $this->mxchat_finish_document_queue($queue_id);
        delete_transient('mxchat_active_queue_document');
    }
    
    wp_send_json_success(array('message' => 'Queue marked as complete'));
}

    
    // ========================================
    // STATIC ACCESS METHODS
    // ========================================
    
    /**
     * Get singleton instance. Always use this: the constructor registers every save
     * hook, so a second instance would index each save twice.
     */
    public static function get_instance() {
        static $instance = null;
        if ($instance === null) {
            $instance = new self();
        }
        return $instance;
    }
}

// Initialize the Knowledge manager
$mxchat_knowledge_manager = MxChat_Knowledge_Manager::get_instance();
