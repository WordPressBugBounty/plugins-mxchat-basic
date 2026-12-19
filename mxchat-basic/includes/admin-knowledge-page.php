<?php
/**
 * MxChat Knowledge Base Page - Redesigned with Sidebar Navigation
 *
 * @package MxChat
 * @since 2.7.0
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Render the new sidebar-based Knowledge Base page
 */
function mxchat_render_knowledge_page($admin_instance, $knowledge_manager, $page_data) {
    $is_activated = $admin_instance->is_activated();
    $plugin_url = plugin_dir_url(dirname(__FILE__));

    // Check if integrations are active
    $pinecone_options = get_option('mxchat_pinecone_addon_options', array());
    $is_pinecone_active = ($pinecone_options['mxchat_use_pinecone'] ?? '0') === '1';

    $vectorstore_options = get_option('mxchat_openai_vectorstore_options', array());
    $is_vectorstore_active = ($vectorstore_options['mxchat_use_openai_vectorstore'] ?? '0') === '1';

    // Extract page data
    extract($page_data);
    ?>
    <div class="mxch-admin-wrapper">
        <!-- Mobile Header -->
        <header class="mxch-mobile-header">
            <a href="#" class="mxch-mobile-logo">
                <div class="mxch-mobile-logo-icon">
                    <img src="<?php echo esc_url($plugin_url . 'images/icon-128x128.png'); ?>" alt="MxChat">
                </div>
                <span class="mxch-mobile-logo-text">MxChat</span>
            </a>
            <button type="button" class="mxch-mobile-menu-btn" aria-label="<?php esc_attr_e('Open menu', 'mxchat'); ?>">
                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="1"/><circle cx="12" cy="5" r="1"/><circle cx="12" cy="19" r="1"/></svg>
            </button>
        </header>

        <!-- Mobile Menu Overlay -->
        <div class="mxch-mobile-overlay"></div>

        <!-- Mobile Menu Modal -->
        <div class="mxch-mobile-menu">
            <div class="mxch-mobile-menu-header">
                <span class="mxch-mobile-menu-title"><?php esc_html_e('Knowledge Base', 'mxchat'); ?></span>
                <button type="button" class="mxch-mobile-menu-close" aria-label="<?php esc_attr_e('Close menu', 'mxchat'); ?>">
                    <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>
                </button>
            </div>
            <nav class="mxch-mobile-menu-nav">
                <!-- Import Section -->
                <div class="mxch-mobile-nav-section">
                    <div class="mxch-mobile-nav-section-title"><?php esc_html_e('Import', 'mxchat'); ?></div>
                    <button class="mxch-mobile-nav-link active" data-target="import-options">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                        <span><?php esc_html_e('Import Options', 'mxchat'); ?></span>
                    </button>
                    <button class="mxch-mobile-nav-link" data-target="knowledge-base">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/></svg>
                        <span><?php esc_html_e('Knowledge Base', 'mxchat'); ?></span>
                    </button>
                </div>
                <!-- Settings Section -->
                <div class="mxch-mobile-nav-section">
                    <div class="mxch-mobile-nav-section-title"><?php esc_html_e('Settings', 'mxchat'); ?></div>
                    <button class="mxch-mobile-nav-link" data-target="auto-sync">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16"/><path d="M16 16h5v5"/></svg>
                        <span><?php esc_html_e('Auto-Sync', 'mxchat'); ?></span>
                    </button>
                    <button class="mxch-mobile-nav-link" data-target="chunking">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
                        <span><?php esc_html_e('Chunking & Retrieval', 'mxchat'); ?></span>
                    </button>
                    <button class="mxch-mobile-nav-link" data-target="role-restrictions">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                        <span><?php esc_html_e('Role Restrictions', 'mxchat'); ?></span>
                    </button>
                    <button class="mxch-mobile-nav-link" data-target="acf-fields">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><line x1="10" y1="9" x2="8" y2="9"/></svg>
                        <span><?php esc_html_e('ACF Fields', 'mxchat'); ?></span>
                    </button>
                    <button class="mxch-mobile-nav-link" data-target="custom-meta">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7V4h16v3"/><path d="M9 20h6"/><path d="M12 4v16"/></svg>
                        <span><?php esc_html_e('Custom Meta', 'mxchat'); ?></span>
                    </button>
                </div>
                <!-- Integrations Section -->
                <div class="mxch-mobile-nav-section">
                    <div class="mxch-mobile-nav-section-title"><?php esc_html_e('Integrations', 'mxchat'); ?></div>
                    <button class="mxch-mobile-nav-link" data-target="pinecone">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"/></svg>
                        <span><?php esc_html_e('Pinecone', 'mxchat'); ?></span>
                        <?php if ($is_pinecone_active): ?>
                        <span class="mxch-nav-link-badge mxch-active-badge"><?php esc_html_e('Active', 'mxchat'); ?></span>
                        <?php endif; ?>
                    </button>
                    <button class="mxch-mobile-nav-link" data-target="openai-vectorstore">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/><path d="M11 8v6"/><path d="M8 11h6"/></svg>
                        <span><?php esc_html_e('OpenAI Vector Store', 'mxchat'); ?></span>
                        <?php if ($is_vectorstore_active): ?>
                        <span class="mxch-nav-link-badge mxch-active-badge"><?php esc_html_e('Active', 'mxchat'); ?></span>
                        <?php endif; ?>
                    </button>
                </div>
                <?php if (!$is_activated): ?>
                <div class="mxch-mobile-menu-footer">
                    <a href="<?php echo esc_url(MxChat_Utils::pro_url('knowledge-mobile-menu')); ?>" target="_blank" rel="noopener" class="mxch-mobile-upgrade-btn">
                        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9H4.5a2.5 2.5 0 0 1 0-5H6"/><path d="M18 9h1.5a2.5 2.5 0 0 0 0-5H18"/><path d="M4 22h16"/><path d="M10 14.66V17c0 .55-.47.98-.97 1.21C7.85 18.75 7 20.24 7 22"/><path d="M14 14.66V17c0 .55.47.98.97 1.21C16.15 18.75 17 20.24 17 22"/><path d="M18 2H6v7a6 6 0 0 0 12 0V2Z"/></svg>
                        <?php esc_html_e('Upgrade to Pro', 'mxchat'); ?>
                    </a>
                </div>
                <?php endif; ?>
            </nav>
        </div>

        <!-- Sidebar Navigation -->
        <aside class="mxch-sidebar">
            <div class="mxch-sidebar-header">
                <a href="#" class="mxch-sidebar-logo">
                    <div class="mxch-sidebar-logo-icon">
                        <img src="<?php echo esc_url($plugin_url . 'images/icon-128x128.png'); ?>" alt="MxChat">
                    </div>
                    <span class="mxch-sidebar-logo-text">MxChat</span>
                    <span class="mxch-sidebar-version">v<?php echo esc_html(MXCHAT_VERSION ?? '2.7.0'); ?></span>
                </a>
            </div>

            <nav class="mxch-sidebar-nav">
                <!-- Import Section -->
                <div class="mxch-nav-section">
                    <div class="mxch-nav-section-title"><?php esc_html_e('Import', 'mxchat'); ?></div>

                    <div class="mxch-nav-item" data-section="import-options">
                        <button class="mxch-nav-link active" data-target="import-options">
                            <span class="mxch-nav-link-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                            </span>
                            <span class="mxch-nav-link-text"><?php esc_html_e('Import Options', 'mxchat'); ?></span>
                        </button>
                    </div>

                    <div class="mxch-nav-item" data-section="knowledge-base">
                        <button class="mxch-nav-link" data-target="knowledge-base">
                            <span class="mxch-nav-link-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><ellipse cx="12" cy="5" rx="9" ry="3"/><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3"/><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5"/></svg>
                            </span>
                            <span class="mxch-nav-link-text"><?php esc_html_e('Knowledge Base', 'mxchat'); ?></span>
                            <span id="mxchat-sidebar-count" class="mxch-nav-link-badge"><?php echo esc_html($total_records); ?></span>
                        </button>
                    </div>
                </div>

                <!-- Settings Section -->
                <div class="mxch-nav-section">
                    <div class="mxch-nav-section-title"><?php esc_html_e('Settings', 'mxchat'); ?></div>

                    <div class="mxch-nav-item" data-section="auto-sync">
                        <button class="mxch-nav-link" data-target="auto-sync">
                            <span class="mxch-nav-link-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/><path d="M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16"/><path d="M16 16h5v5"/></svg>
                            </span>
                            <span class="mxch-nav-link-text"><?php esc_html_e('Auto-Sync', 'mxchat'); ?></span>
                        </button>
                    </div>

                    <div class="mxch-nav-item" data-section="chunking">
                        <button class="mxch-nav-link" data-target="chunking">
                            <span class="mxch-nav-link-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="14" y="14" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/></svg>
                            </span>
                            <span class="mxch-nav-link-text"><?php esc_html_e('Chunking & Retrieval', 'mxchat'); ?></span>
                        </button>
                    </div>

                    <div class="mxch-nav-item" data-section="role-restrictions">
                        <button class="mxch-nav-link" data-target="role-restrictions">
                            <span class="mxch-nav-link-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                            </span>
                            <span class="mxch-nav-link-text"><?php esc_html_e('Role Restrictions', 'mxchat'); ?></span>
                        </button>
                    </div>

                    <div class="mxch-nav-item" data-section="acf-fields">
                        <button class="mxch-nav-link" data-target="acf-fields">
                            <span class="mxch-nav-link-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><line x1="10" y1="9" x2="8" y2="9"/></svg>
                            </span>
                            <span class="mxch-nav-link-text"><?php esc_html_e('ACF Fields', 'mxchat'); ?></span>
                        </button>
                    </div>

                    <div class="mxch-nav-item" data-section="custom-meta">
                        <button class="mxch-nav-link" data-target="custom-meta">
                            <span class="mxch-nav-link-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7V4h16v3"/><path d="M9 20h6"/><path d="M12 4v16"/></svg>
                            </span>
                            <span class="mxch-nav-link-text"><?php esc_html_e('Custom Meta', 'mxchat'); ?></span>
                        </button>
                    </div>
                </div>

                <!-- Integrations Section -->
                <div class="mxch-nav-section">
                    <div class="mxch-nav-section-title"><?php esc_html_e('Integrations', 'mxchat'); ?></div>

                    <div class="mxch-nav-item" data-section="pinecone">
                        <button class="mxch-nav-link" data-target="pinecone">
                            <span class="mxch-nav-link-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"/></svg>
                            </span>
                            <span class="mxch-nav-link-text"><?php esc_html_e('Pinecone', 'mxchat'); ?></span>
                            <?php if ($is_pinecone_active): ?>
                            <span class="mxch-nav-link-badge mxch-active-badge"><?php esc_html_e('Active', 'mxchat'); ?></span>
                            <?php endif; ?>
                        </button>
                    </div>

                    <div class="mxch-nav-item" data-section="openai-vectorstore">
                        <button class="mxch-nav-link" data-target="openai-vectorstore">
                            <span class="mxch-nav-link-icon">
                                <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/><path d="M11 8v6"/><path d="M8 11h6"/></svg>
                            </span>
                            <span class="mxch-nav-link-text"><?php esc_html_e('OpenAI Vector Store', 'mxchat'); ?></span>
                            <?php if ($is_vectorstore_active): ?>
                            <span class="mxch-nav-link-badge mxch-active-badge"><?php esc_html_e('Active', 'mxchat'); ?></span>
                            <?php endif; ?>
                        </button>
                    </div>
                </div>
            </nav>

            <?php if (!$is_activated): ?>
            <div class="mxch-sidebar-footer">
                <a href="<?php echo esc_url(MxChat_Utils::pro_url('knowledge-sidebar')); ?>" target="_blank" rel="noopener" class="mxch-sidebar-upgrade-v2">
                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
                    <?php esc_html_e('Pro Upgrade', 'mxchat'); ?>
                </a>
            </div>
            <?php endif; ?>
        </aside>

        <!-- Main Content Area -->
        <main class="mxch-content">
            <?php
            // Multi-Bot Selector
            mxchat_render_knowledge_bot_selector($multibot_active, $current_bot_id);

            // Global Processing Status - Always visible when processing
            mxchat_render_global_processing_status($page_data, $knowledge_manager);

            // Render content sections
            mxchat_render_import_options_section($admin_instance, $knowledge_manager, $page_data);
            mxchat_render_knowledge_base_section($admin_instance, $knowledge_manager, $page_data);
            mxchat_render_auto_sync_section($knowledge_manager);
            mxchat_render_chunking_section();
            mxchat_render_role_restrictions_section($knowledge_manager);
            mxchat_render_acf_fields_section($knowledge_manager);
            mxchat_render_custom_meta_section();
            mxchat_render_pinecone_section();
            mxchat_render_openai_vectorstore_section();
            ?>

        </main>
    </div>

    <?php
    // Render the Content Selector Modal
    mxchat_render_content_selector_modal();

    // Render the Edit Entry Modal
    mxchat_render_edit_entry_modal();

    // Render the read-only Knowledge Inspector modal (plan-d8cb4b)
    mxchat_render_inspect_entry_modal();

    // Render the navigation JavaScript
    mxchat_render_knowledge_page_scripts();
}

/**
 * Whether the selected bot answers from the WordPress database (plan 1f39d9).
 * That store is one table every bot reads. A bot has knowledge of its own only
 * on Pinecone (its own host or namespace) or an OpenAI Vector Store, so the
 * selector must not promise a per-bot knowledge base here.
 */
function mxchat_knowledge_bot_uses_shared_database($bot_id) {
    $pinecone = class_exists('MxChat_Pinecone_Documents') ? MxChat_Pinecone_Documents::config($bot_id) : array();
    if (!empty($pinecone['use_pinecone'])) {
        return false;
    }
    $vectorstore_options = get_option('mxchat_openai_vectorstore_options', array());
    $vectorstore = apply_filters('mxchat_get_bot_vectorstore_config', array(
        'use_vectorstore' => (is_array($vectorstore_options) ? ($vectorstore_options['mxchat_use_openai_vectorstore'] ?? '0') : '0') === '1',
        'vectorstore_ids' => is_array($vectorstore_options) ? ($vectorstore_options['mxchat_vectorstore_ids'] ?? '') : '',
    ), $bot_id);
    return empty($vectorstore['use_vectorstore']);
}

/**
 * Whether the bot searches the shared WordPress knowledge database at all (Multi-Bot,
 * 12-06): the integrator asks the same filter before its WordPress-database search. The
 * Default bot always does; another bot answers through mxchat_bot_uses_shared_knowledge.
 */
function mxchat_knowledge_bot_reads_shared_knowledge($bot_id) {
    if ($bot_id === 'default' || $bot_id === '' || $bot_id === null) {
        return true;
    }
    return (bool) apply_filters('mxchat_bot_uses_shared_knowledge', true, $bot_id);
}

/**
 * Where the default bot's knowledge is searched, for the Knowledge screen's Vector Store
 * notices (plan 2d5e55).
 *
 * Makes the integrator's retrieval decision for the default bot. Its rule lives in
 * private methods there (mxchat_vectorstore_serves_turn() and is_openai_chat_model()):
 * the Vector Store answers a turn only when it is turned on AND the chat model is an
 * OpenAI one, meaning an id that starts with gpt-, o1- or o3- (an unset model counts as
 * gpt-5.6-sol, the integrator's default). Otherwise Pinecone answers when it is on, and
 * the WordPress database when it is not (mxchat_knowledge_uses_pinecone()). The sync
 * target is the store the sync code writes to: MxChat_Vectorstore_Manager::
 * get_sync_config() uses the first Vector Store ID when the sync ID is blank.
 *
 * @return string '' (Vector Store off), 'not_openai' (Vector Store on, but Pinecone or the
 *                WordPress database answers), 'unsynced' (the Vector Store answers, and
 *                content saved here is not sent to it) or 'synced' (the Vector Store
 *                answers, and sync sends content saved here to it).
 */
function mxchat_knowledge_vectorstore_notice_state() {
    $vs_options = get_option('mxchat_openai_vectorstore_options', array());
    if (!is_array($vs_options) || ($vs_options['mxchat_use_openai_vectorstore'] ?? '0') !== '1') {
        return '';
    }

    $mxchat_options = get_option('mxchat_options', array());
    $model = (is_array($mxchat_options) && isset($mxchat_options['model'])) ? (string) $mxchat_options['model'] : 'gpt-5.6-sol';
    $is_openai_model = false;
    foreach (array('gpt-', 'o1-', 'o3-') as $prefix) {
        if (strpos($model, $prefix) === 0) {
            $is_openai_model = true;
            break;
        }
    }
    if (!$is_openai_model) {
        return 'not_openai';
    }

    if (class_exists('MxChat_Vectorstore_Manager')) {
        $sync_config = MxChat_Vectorstore_Manager::get_sync_config('default');
        $store_id = (string) ($sync_config['store_id'] ?? '');
    } else {
        // Same fallback as get_sync_config(): a blank sync ID means the first Vector Store ID.
        $store_id = trim((string) ($vs_options['mxchat_vectorstore_sync_store_id'] ?? ''));
        if ($store_id === '') {
            $ids = array_filter(array_map('trim', explode(',', (string) ($vs_options['mxchat_vectorstore_ids'] ?? ''))));
            $store_id = $ids ? (string) reset($ids) : '';
        }
    }
    $sync_on = ($vs_options['mxchat_vectorstore_sync_enabled'] ?? '0') === '1';

    return ($sync_on && $store_id !== '') ? 'synced' : 'unsynced';
}

/**
 * Whether the default bot keeps its knowledge base in Pinecone (plan 2d5e55): the option
 * the page reads for $is_pinecone_active. Imports and Auto-sync then save to Pinecone, and
 * Pinecone answers whenever the Vector Store does not.
 */
function mxchat_knowledge_uses_pinecone() {
    $pinecone_options = get_option('mxchat_pinecone_addon_options', array());
    return is_array($pinecone_options) && ($pinecone_options['mxchat_use_pinecone'] ?? '0') === '1';
}

/**
 * Print the default bot's Vector Store notice (plan 2d5e55): the full copy at the top of
 * Import Options, the short copy under the Auto-Sync settings card, naming Pinecone or the
 * WordPress knowledge base as the store content is saved to. Prints nothing unless
 * mxchat_knowledge_vectorstore_notice_state() is 'unsynced' or 'not_openai'. The warning's
 * button is a plain #openai-vectorstore link: the shared shell script (js/admin-sidebar.js)
 * opens the section a hash names. A [data-target] button would also switch tabs, but that
 * script leaves its "active" class on every [data-target] it matches, so it would stay on.
 *
 * @param string $variant 'full' or 'short'.
 */
function mxchat_render_knowledge_vectorstore_notice($variant = 'full') {
    $state = mxchat_knowledge_vectorstore_notice_state();
    if ($state !== 'unsynced' && $state !== 'not_openai') {
        return;
    }
    $short    = ($variant === 'short');
    $pinecone = mxchat_knowledge_uses_pinecone();
    $store    = $pinecone ? 'pinecone' : 'wordpress';

    if ($state === 'unsynced') {
        if ($pinecone) {
            $message = $short
                ? __('Auto-sync saves to your Pinecone index, which the chatbot does not search while Vector Store is on. Turn on Vector Store sync to send it there too.', 'mxchat')
                : __('Your chatbot searches your OpenAI Vector Store. Content you import or auto-sync here is saved to your Pinecone index, which the chatbot does not search while Vector Store is on. Turn on Vector Store sync to send it there too.', 'mxchat');
        } else {
            $message = $short
                ? __('Auto-sync saves to the WordPress knowledge base, which the chatbot does not search while Vector Store is on. Turn on Vector Store sync to send it there too.', 'mxchat')
                : __('Your chatbot searches your OpenAI Vector Store. Content you import or auto-sync here is saved to the WordPress knowledge base, which the chatbot does not search while Vector Store is on. Turn on Vector Store sync to send it there too.', 'mxchat');
        }
        ?>
        <div class="mxch-notice mxch-notice-warning mxch-notice-block" data-vs-notice="unsynced" data-vs-store="<?php echo esc_attr($store); ?>" data-vs-variant="<?php echo $short ? 'short' : 'full'; ?>">
            <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
            <div class="mxch-notice-body">
                <?php echo esc_html($message); ?>
                <div class="mxch-notice-actions">
                    <a class="mxch-btn mxch-btn-secondary mxch-btn-sm" href="#openai-vectorstore"><?php esc_html_e('Open Vector Store settings', 'mxchat'); ?></a>
                </div>
            </div>
        </div>
        <?php
        return;
    }

    if ($pinecone) {
        $message = $short
            ? __('Your chat model is not an OpenAI model, so the chatbot searches your Pinecone index that Auto-sync updates.', 'mxchat')
            : __('Vector Store is on, but your chat model is not an OpenAI model, so the chatbot searches your Pinecone index.', 'mxchat');
    } else {
        $message = $short
            ? __('Your chat model is not an OpenAI model, so the chatbot searches the WordPress knowledge base that Auto-sync updates.', 'mxchat')
            : __('Vector Store is on, but your chat model is not an OpenAI model, so the chatbot searches the WordPress knowledge base.', 'mxchat');
    }
    ?>
    <div class="mxch-notice mxch-notice-info mxch-notice-block" data-vs-notice="not_openai" data-vs-store="<?php echo esc_attr($store); ?>" data-vs-variant="<?php echo $short ? 'short' : 'full'; ?>">
        <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
        <div class="mxch-notice-body"><?php echo esc_html($message); ?></div>
    </div>
    <?php
}

/**
 * Render Multi-Bot Selector
 */
function mxchat_render_knowledge_bot_selector($multibot_active, $current_bot_id) {
    if (!$multibot_active || !class_exists('MxChat_Multi_Bot_Manager')) {
        return;
    }

    $multi_bot_manager = MxChat_Multi_Bot_Core_Manager::get_instance();
    $available_bots = $multi_bot_manager->get_available_bots();
    ?>
    <div class="mxch-card" style="margin-bottom: 24px;">
        <div class="mxch-card-body">
            <div style="display: flex; align-items: center; gap: 15px; flex-wrap: wrap;">
                <label for="mxchat-bot-selector" style="font-weight: 600; white-space: nowrap;">
                    <?php esc_html_e('Select Bot Database:', 'mxchat'); ?>
                </label>
                <select id="mxchat-bot-selector" class="mxch-select" style="min-width: 200px; max-width: 300px;">
                    <?php foreach ($available_bots as $bot_id => $bot_name) : ?>
                        <option value="<?php echo esc_attr($bot_id); ?>" <?php selected($current_bot_id, $bot_id); ?>>
                            <?php echo esc_html($bot_name); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <span style="color: var(--mxch-text-secondary); font-size: 13px;">
                    <?php
                    if (mxchat_knowledge_bot_uses_shared_database($current_bot_id) && !mxchat_knowledge_bot_reads_shared_knowledge($current_bot_id)) {
                        esc_html_e('This bot is set not to use the shared knowledge base, so it does not search the WordPress database. Content added here goes to that database, which the other bots share.', 'mxchat');
                    } elseif (mxchat_knowledge_bot_uses_shared_database($current_bot_id)) {
                        esc_html_e('This bot answers from the WordPress database, which is shared with all bots: content added here is available to every bot that uses it. A bot gets a knowledge base of its own on Pinecone (its own host or namespace) or an OpenAI Vector Store.', 'mxchat');
                    } else {
                        esc_html_e('Content will be added to the selected bot\'s knowledge base', 'mxchat');
                    }
                    ?>
                </span>
                <span id="mxchat-bot-save-status" style="display: none; color: var(--mxch-success); font-size: 13px;">
                    ✓ <?php esc_html_e('Saved', 'mxchat'); ?>
                </span>
            </div>
        </div>
    </div>
    <?php
}

/**
 * Requests of an import that did not finish, and why (plan 2704af): the notice inside its status
 * card, as js/knowledge-processing.js draws it once the import runs on in the browser.
 *
 * @param array $status A queue's status; 'problems' is only there when a request was lost.
 */
function mxchat_render_queue_problems($status) {
    $problems = isset($status['problems']) && is_array($status['problems']) ? $status['problems'] : array();
    if (empty($problems['lines'])) {
        return;
    }
    ?>
    <div class="mxch-notice mxch-notice-warning mxch-notice-block mxchat-queue-problems">
        <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
        <div class="mxch-notice-body">
            <strong><?php echo esc_html($problems['title']); ?></strong>
            <?php foreach ($problems['lines'] as $line) : ?>
                <p><?php echo esc_html($line); ?></p>
            <?php endforeach; ?>
            <?php if (!empty($problems['advice'])) : ?>
                <p><?php echo esc_html($problems['advice']); ?></p>
            <?php endif; ?>
        </div>
    </div>
    <?php
}

/**
 * Render Global Processing Status - Always visible when processing is active
 */
function mxchat_render_global_processing_status($page_data, $knowledge_manager) {
    extract($page_data);

    // Only show if there's active processing
    if (!$is_processing) {
        return;
    }
    ?>
    <div class="mxch-processing-status-global mxchat-import-section" style="margin-bottom: 24px;">
        <?php
        // PDF Processing Status - Using mxchat-status-card class for JavaScript compatibility
        if ($pdf_status && $pdf_status['status'] === 'processing') : ?>
            <div class="mxchat-status-card mxch-card" data-card-type="pdf" data-queue-id="<?php echo esc_attr(get_transient('mxchat_active_queue_pdf')); ?>" style="border-left: 4px solid var(--mxch-primary); margin-bottom: 16px;">
                <div class="mxchat-status-header mxch-card-header" style="background: var(--mxch-primary-light);">
                    <h4 style="margin: 0; display: flex; align-items: center; gap: 8px; font-size: 15px; font-weight: 600;">
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"/><polyline points="14 2 14 8 20 8"/></svg>
                        <?php esc_html_e('PDF Processing Status', 'mxchat'); ?>
                    </h4>
                    <div class="mxchat-status-warning" style="background: #fff3cd; color: #856404; padding: 8px 12px; border-radius: 4px; font-size: 13px; margin: 10px 0;">
                        <?php esc_html_e('Keep this tab open - Processing runs in your browser', 'mxchat'); ?>
                    </div>
                    <form method="post" class="mxchat-stop-form" action="<?php echo esc_url(admin_url('admin-post.php?action=mxchat_stop_processing')); ?>">
                        <?php wp_nonce_field('mxchat_stop_processing_action', 'mxchat_stop_processing_nonce'); ?>
                        <button type="submit" name="stop_processing" class="mxchat-button-secondary mxch-btn mxch-btn-secondary mxch-btn-sm">
                            <?php esc_html_e('Stop Processing', 'mxchat'); ?>
                        </button>
                    </form>
                </div>
                <div class="mxchat-progress-bar" style="height: 8px; background: #e2e8f0; border-radius: 4px; overflow: hidden; margin: 0;">
                    <div class="mxchat-progress-fill" style="height: 100%; background: var(--mxch-primary); width: <?php echo esc_attr($pdf_status['percentage']); ?>%; transition: width 0.3s;"></div>
                </div>
                <div class="mxchat-status-details mxch-card-body">
                    <p><?php printf(esc_html__('Progress: %1$d of %2$d pages (%3$d%%)', 'mxchat'), absint($pdf_status['processed_pages']), absint($pdf_status['total_pages']), absint($pdf_status['percentage'])); ?></p>
                    <?php if (!empty($pdf_status['failed_pages']) && $pdf_status['failed_pages'] > 0) : ?>
                        <p class="error-count" style="color: var(--mxch-error);"><strong><?php esc_html_e('Failed pages:', 'mxchat'); ?></strong> <?php echo esc_html($pdf_status['failed_pages']); ?></p>
                    <?php endif; ?>
                    <p><strong><?php esc_html_e('Status:', 'mxchat'); ?></strong> <?php esc_html_e('Processing', 'mxchat'); ?></p>
                    <?php mxchat_render_queue_problems($pdf_status); ?>
                </div>
            </div>
        <?php endif;

        // Sitemap Processing Status - Using mxchat-status-card class for JavaScript compatibility
        if ($sitemap_status && $sitemap_status['status'] === 'processing') : ?>
            <div class="mxchat-status-card mxch-card" data-card-type="sitemap" data-queue-id="<?php echo esc_attr(get_transient('mxchat_active_queue_sitemap')); ?>" style="border-left: 4px solid var(--mxch-primary); margin-bottom: 16px;">
                <div class="mxchat-status-header mxch-card-header" style="background: var(--mxch-primary-light);">
                    <h4 style="margin: 0; display: flex; align-items: center; gap: 8px; font-size: 15px; font-weight: 600;">
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="2" y1="12" x2="22" y2="12"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
                        <?php esc_html_e('Sitemap Processing Status', 'mxchat'); ?>
                    </h4>
                    <div class="mxchat-status-warning" style="background: #fff3cd; color: #856404; padding: 8px 12px; border-radius: 4px; font-size: 13px; margin: 10px 0;">
                        <?php esc_html_e('Keep this tab open - Processing runs in your browser', 'mxchat'); ?>
                    </div>
                    <form method="post" class="mxchat-stop-form" action="<?php echo esc_url(admin_url('admin-post.php?action=mxchat_stop_processing')); ?>">
                        <?php wp_nonce_field('mxchat_stop_processing_action', 'mxchat_stop_processing_nonce'); ?>
                        <button type="submit" name="stop_processing" class="mxchat-button-secondary mxch-btn mxch-btn-secondary mxch-btn-sm">
                            <?php esc_html_e('Stop Processing', 'mxchat'); ?>
                        </button>
                    </form>
                </div>
                <div class="mxchat-progress-bar" style="height: 8px; background: #e2e8f0; border-radius: 4px; overflow: hidden; margin: 0;">
                    <div class="mxchat-progress-fill" style="height: 100%; background: var(--mxch-primary); width: <?php echo esc_attr($sitemap_status['percentage']); ?>%; transition: width 0.3s;"></div>
                </div>
                <div class="mxchat-status-details mxch-card-body">
                    <p><?php printf(esc_html__('Progress: %1$d of %2$d URLs (%3$d%%)', 'mxchat'), absint($sitemap_status['processed_urls']), absint($sitemap_status['total_urls']), absint($sitemap_status['percentage'])); ?></p>
                    <?php if (!empty($sitemap_status['failed_urls']) && $sitemap_status['failed_urls'] > 0) : ?>
                        <p class="error-count" style="color: var(--mxch-error);"><strong><?php esc_html_e('Failed URLs:', 'mxchat'); ?></strong> <?php echo esc_html($sitemap_status['failed_urls']); ?></p>
                    <?php endif; ?>
                    <p><strong><?php esc_html_e('Status:', 'mxchat'); ?></strong> <?php esc_html_e('Processing', 'mxchat'); ?></p>
                    <?php mxchat_render_queue_problems($sitemap_status); ?>
                </div>
            </div>
        <?php endif;

        // Document Processing Status (plan 15eaa6): a long document imported a chunk at a time.
        // The PDF card's pattern and classes, so knowledge-processing.js drives it the same way;
        // counted in chunks, the unit the Knowledge list shows for these entries.
        $document_status = $knowledge_manager->mxchat_get_document_processing_status();
        if ($document_status && $document_status['status'] === 'processing') : ?>
            <div class="mxchat-status-card mxch-card" data-card-type="document" data-queue-id="<?php echo esc_attr($document_status['queue_id']); ?>" style="border-left: 4px solid var(--mxch-primary); margin-bottom: 16px;">
                <div class="mxchat-status-header mxch-card-header" style="background: var(--mxch-primary-light);">
                    <h4 style="margin: 0; display: flex; align-items: center; gap: 8px; font-size: 15px; font-weight: 600;">
                        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.5 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7.5L14.5 2z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/><line x1="10" y1="9" x2="8" y2="9"/></svg>
                        <?php esc_html_e('Document Processing Status', 'mxchat'); ?>
                    </h4>
                    <div class="mxchat-status-warning" style="background: #fff3cd; color: #856404; padding: 8px 12px; border-radius: 4px; font-size: 13px; margin: 10px 0;">
                        <?php esc_html_e('Keep this tab open - Processing runs in your browser', 'mxchat'); ?>
                    </div>
                    <form method="post" class="mxchat-stop-form" action="<?php echo esc_url(admin_url('admin-post.php?action=mxchat_stop_processing')); ?>">
                        <?php wp_nonce_field('mxchat_stop_processing_action', 'mxchat_stop_processing_nonce'); ?>
                        <button type="submit" name="stop_processing" class="mxchat-button-secondary mxch-btn mxch-btn-secondary mxch-btn-sm">
                            <?php esc_html_e('Stop Processing', 'mxchat'); ?>
                        </button>
                    </form>
                </div>
                <div class="mxchat-progress-bar" style="height: 8px; background: #e2e8f0; border-radius: 4px; overflow: hidden; margin: 0;">
                    <div class="mxchat-progress-fill" style="height: 100%; background: var(--mxch-primary); width: <?php echo esc_attr($document_status['percentage']); ?>%; transition: width 0.3s;"></div>
                </div>
                <div class="mxchat-status-details mxch-card-body">
                    <p><?php printf(esc_html__('Progress: %1$d of %2$d chunks (%3$d%%)', 'mxchat'), absint($document_status['processed_chunks']), absint($document_status['total_chunks']), absint($document_status['percentage'])); ?></p>
                    <?php if (!empty($document_status['failed_chunks']) && $document_status['failed_chunks'] > 0) : ?>
                        <p class="error-count" style="color: var(--mxch-error);"><strong><?php esc_html_e('Failed chunks:', 'mxchat'); ?></strong> <?php echo esc_html($document_status['failed_chunks']); ?></p>
                    <?php endif; ?>
                    <p><strong><?php esc_html_e('Status:', 'mxchat'); ?></strong> <?php esc_html_e('Processing', 'mxchat'); ?></p>
                    <?php mxchat_render_queue_problems($document_status); ?>
                </div>
            </div>
        <?php endif;

        // Completed status cards
        echo $knowledge_manager->mxchat_render_completed_status_cards();
        ?>
    </div>
    <?php
}

/**
 * Render Import Options Section
 */
function mxchat_render_import_options_section($admin_instance, $knowledge_manager, $page_data) {
    extract($page_data);
    $options = $admin_instance->options ?? get_option('mxchat_options', array());

    // Check if user is using WordPress database (not Pinecone or OpenAI Vector Store)
    $pinecone_options = get_option('mxchat_pinecone_addon_options', array());
    $is_pinecone_active = ($pinecone_options['mxchat_use_pinecone'] ?? '0') === '1';
    $vectorstore_options = get_option('mxchat_openai_vectorstore_options', array());
    $is_vectorstore_active = ($vectorstore_options['mxchat_use_openai_vectorstore'] ?? '0') === '1';
    $is_using_wordpress_db = !$is_pinecone_active && !$is_vectorstore_active;

    // Check embedding API key
    $embedding_model = isset($options['embedding_model']) ? esc_attr($options['embedding_model']) : 'text-embedding-ada-002';
    $has_openai_key = !empty($options['api_key']);
    $has_voyage_key = !empty($options['voyage_api_key']);
    $has_gemini_key = !empty($options['gemini_api_key']);

    $has_required_key = false;
    $required_key_type = '';

    if (strpos($embedding_model, 'text-embedding-') !== false && $has_openai_key) {
        $has_required_key = true;
        $required_key_type = 'OpenAI';
    } elseif (strpos($embedding_model, 'voyage-') !== false && $has_voyage_key) {
        $has_required_key = true;
        $required_key_type = 'Voyage AI';
    } elseif (strpos($embedding_model, 'gemini-embedding-') !== false && $has_gemini_key) {
        $has_required_key = true;
        $required_key_type = 'Google Gemini';
    } elseif (strpos($embedding_model, 'text-embedding-') !== false) {
        $required_key_type = 'OpenAI';
    } elseif (strpos($embedding_model, 'voyage-') !== false) {
        $required_key_type = 'Voyage AI';
    } elseif (strpos($embedding_model, 'gemini-embedding-') !== false) {
        $required_key_type = 'Google Gemini';
    }

    // Custom Provider embeddings (plan 418afd): the dropdown above is disabled
    // on such a site and no OpenAI, Voyage or Gemini key is needed. Ask the
    // same pre-flight the importers ask, so this notice cannot disagree with them.
    $embeds_with_custom_provider = is_array($options) && isset($options['custom_provider_for_embeddings']) && $options['custom_provider_for_embeddings'] === 'on';
    $custom_embedding_blocker = '';
    if ($embeds_with_custom_provider) {
        $custom_preflight         = MxChat_Utils::embedding_preflight($options);
        $has_required_key         = !empty($custom_preflight['ok']);
        $required_key_type        = 'Custom Provider';
        $custom_embedding_blocker = (string) ($custom_preflight['reason'] ?? '');
    }
    ?>
    <div id="import-options" class="mxch-section active">
        <div class="mxch-content-header">
            <h1 class="mxch-content-title"><?php esc_html_e('Import Options', 'mxchat'); ?></h1>
            <p class="mxch-content-subtitle"><?php esc_html_e('Import content to your knowledge base from various sources.', 'mxchat'); ?></p>
        </div>

        <?php
        // Plan 2d5e55: say so when the OpenAI Vector Store hides what is imported here. Those
        // settings are the default bot's, so an import into another bot gets no notice.
        if (!isset($current_bot_id) || $current_bot_id === 'default') {
            mxchat_render_knowledge_vectorstore_notice('full');
        }
        ?>

        <!-- API Key Status -->
        <div class="mxch-notice <?php echo $has_required_key ? 'mxch-notice-success' : 'mxch-notice-warning'; ?>" style="margin-bottom: 24px;">
            <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <?php if ($has_required_key): ?>
                    <path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/>
                <?php else: ?>
                    <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>
                <?php endif; ?>
            </svg>
            <div>
                <?php if ($embeds_with_custom_provider && $has_required_key): ?>
                    <?php
                    /* translators: %s: the embedding model name configured on the Custom Provider */
                    printf(esc_html__('Knowledge is embedded through your Custom Provider (model: %s). No OpenAI, Voyage AI or Google Gemini key is needed for imports.', 'mxchat'), esc_html(MxChat_Utils::resolve_custom_embedding_model($options)));
                    ?>
                <?php elseif ($embeds_with_custom_provider): ?>
                    <strong><?php esc_html_e('Important:', 'mxchat'); ?></strong>
                    <?php echo esc_html($custom_embedding_blocker); ?>
                    <a href="<?php echo admin_url('admin.php?page=mxchat-max#api-keys'); ?>"><?php esc_html_e('Go to API Key Settings', 'mxchat'); ?></a>
                <?php elseif ($has_required_key): ?>
                    <?php echo wp_kses_post(sprintf(__('We detected your %s API key. <strong>Remember to add credits to your %s account</strong> before using the knowledgebase.', 'mxchat'), $required_key_type, $required_key_type)); ?>
                <?php else: ?>
                    <strong><?php esc_html_e('Important:', 'mxchat'); ?></strong>
                    <?php echo sprintf(esc_html__('Before importing knowledge, you must add a %s API key with sufficient credits in the Chatbot settings.', 'mxchat'), $required_key_type); ?>
                    <a href="<?php echo admin_url('admin.php?page=mxchat-max#api-keys'); ?>"><?php esc_html_e('Go to API Key Settings', 'mxchat'); ?></a>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($is_using_wordpress_db): ?>
        <!-- WordPress Database Caution Notice -->
        <div class="mxch-notice mxch-notice-warning" style="margin-bottom: 24px;">
            <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>
            </svg>
            <div>
                <strong><?php esc_html_e('Using WordPress Database:', 'mxchat'); ?></strong>
                <?php esc_html_e('The WordPress database is not optimized for vector search with large datasets. If you plan to have more than 500 knowledge entries, we highly recommend using Pinecone for better performance and scalability.', 'mxchat'); ?>
            </div>
        </div>
        <?php endif; ?>

        <div class="mxch-card">
            <div class="mxch-card-header">
                <h3 class="mxch-card-title">
                    <svg class="mxch-card-title-icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
                    <?php esc_html_e('Choose Import Method', 'mxchat'); ?>
                </h3>
            </div>
            <div class="mxch-card-body">
                <!-- Import Options Grid -->
                <div class="mxchat-import-options">
                    <!-- WordPress Import Option -->
                    <button type="button" id="mxchat-open-content-selector" class="mxchat-import-box mxchat-import-wordpress" data-option="wordpress">
                        <div class="mxchat-import-icon">
                            <span class="dashicons dashicons-wordpress"></span>
                        </div>
                        <div class="mxchat-import-content">
                            <h4><?php esc_html_e('WordPress Content', 'mxchat'); ?></h4>
                            <p><?php esc_html_e('Import specific posts and pages to your knowledge base.', 'mxchat'); ?></p>
                        </div>
                        <div class="mxchat-recommended-tag"><?php esc_html_e('Recommended', 'mxchat'); ?></div>
                    </button>

                    <!-- Sitemap Import Option -->
                    <button type="button" class="mxchat-import-box" data-option="sitemap" data-placeholder="<?php esc_attr_e('Enter sitemap URL here', 'mxchat'); ?>" data-type="sitemap">
                        <div class="mxchat-import-icon">
                            <span class="dashicons dashicons-admin-site-alt"></span>
                        </div>
                        <div class="mxchat-import-content">
                            <h4><?php esc_html_e('Sitemap Import', 'mxchat'); ?></h4>
                            <p><?php esc_html_e('Use a content-specific sub-sitemap, not the sitemap index.', 'mxchat'); ?></p>
                        </div>
                    </button>

                    <!-- Direct URL Import Option -->
                    <button type="button" class="mxchat-import-box" data-option="url" data-placeholder="<?php esc_attr_e('Enter webpage URL here', 'mxchat'); ?>" data-type="url">
                        <div class="mxchat-import-icon">
                            <span class="dashicons dashicons-admin-links"></span>
                        </div>
                        <div class="mxchat-import-content">
                            <h4><?php esc_html_e('Direct URL', 'mxchat'); ?></h4>
                            <p><?php esc_html_e('Import content from any webpage.', 'mxchat'); ?></p>
                        </div>
                    </button>

                    <!-- Direct Content Import Option -->
                    <button type="button" class="mxchat-import-box" data-option="content" data-type="content">
                        <div class="mxchat-import-icon">
                            <span class="dashicons dashicons-editor-paste-text"></span>
                        </div>
                        <div class="mxchat-import-content">
                            <h4><?php esc_html_e('Direct Content', 'mxchat'); ?></h4>
                            <p><?php esc_html_e('Submit content to be vectorized.', 'mxchat'); ?></p>
                        </div>
                    </button>

                    <!-- PDF Import Option (URL) -->
                    <button type="button" class="mxchat-import-box" data-option="pdf-url" data-placeholder="<?php esc_attr_e('Enter PDF URL here', 'mxchat'); ?>" data-type="pdf">
                        <div class="mxchat-import-icon">
                            <span class="dashicons dashicons-media-document"></span>
                        </div>
                        <div class="mxchat-import-content">
                            <h4><?php esc_html_e('PDF Import', 'mxchat'); ?></h4>
                            <p><?php esc_html_e('Import knowledge from PDF URL.', 'mxchat'); ?></p>
                        </div>
                    </button>

                    <!-- PDF File Upload Option -->
                    <button type="button" class="mxchat-import-box" data-option="pdf-upload" data-type="pdf-upload">
                        <div class="mxchat-import-icon">
                            <span class="dashicons dashicons-upload"></span>
                        </div>
                        <div class="mxchat-import-content">
                            <h4><?php esc_html_e('PDF Upload', 'mxchat'); ?></h4>
                            <p><?php esc_html_e('Upload a PDF file from your computer.', 'mxchat'); ?></p>
                        </div>
                    </button>

                    <!-- Document File Upload Option (plan 0485e5) -->
                    <button type="button" class="mxchat-import-box" data-option="document-upload" data-type="document-upload">
                        <div class="mxchat-import-icon">
                            <span class="dashicons dashicons-media-text"></span>
                        </div>
                        <div class="mxchat-import-content">
                            <h4><?php esc_html_e('Document Upload', 'mxchat'); ?></h4>
                            <p><?php esc_html_e('Upload a Word document, text, or Markdown file (.docx, .txt, .md).', 'mxchat'); ?></p>
                        </div>
                    </button>

                    <!-- YouTube Video Import Option -->
                    <button type="button" class="mxchat-import-box" data-option="youtube" data-type="youtube">
                        <div class="mxchat-import-icon">
                            <span class="dashicons dashicons-youtube"></span>
                        </div>
                        <div class="mxchat-import-content">
                            <h4><?php esc_html_e('YouTube', 'mxchat'); ?></h4>
                            <p><?php esc_html_e('Index a video so the chat can surface it as a playable embed.', 'mxchat'); ?></p>
                        </div>
                    </button>
                </div>

                <!-- Detected Sitemaps Section (hidden by default, shown when Sitemap Import is clicked) -->
                <div id="mxchat-detected-sitemaps" class="mxchat-detected-sitemaps" style="display: none;">
                    <div class="mxchat-sitemaps-header">
                        <h4>
                            <span class="dashicons dashicons-admin-site-alt"></span>
                            <?php esc_html_e('Detected Sitemaps', 'mxchat'); ?>
                        </h4>
                        <button type="button" id="mxchat-refresh-sitemaps" class="mxch-btn mxch-btn-ghost mxch-btn-sm" title="<?php esc_attr_e('Refresh', 'mxchat'); ?>">
                            <span class="dashicons dashicons-update"></span>
                        </button>
                    </div>
                    <div id="mxchat-sitemaps-list" class="mxchat-sitemaps-list">
                        <!-- Sitemaps will be loaded here via AJAX -->
                    </div>
                    <input type="hidden" id="mxchat-detect-sitemaps-nonce" value="<?php echo wp_create_nonce('mxchat_detect_sitemaps_nonce'); ?>">
                    <?php if ($multibot_active && $current_bot_id !== 'default') : ?>
                        <input type="hidden" id="mxchat-sitemap-bot-id" value="<?php echo esc_attr($current_bot_id); ?>">
                    <?php endif; ?>
                </div>

                <!-- No Sitemaps Found Message (hidden by default) -->
                <div id="mxchat-no-sitemaps" class="mxchat-no-sitemaps" style="display: none;">
                    <span class="dashicons dashicons-info"></span>
                    <p>
                        <?php esc_html_e('No sitemaps detected. You can manually enter a sitemap URL using the input field above.', 'mxchat'); ?>
                    </p>
                </div>

                <!-- Sitemaps Loading State (hidden by default) -->
                <div id="mxchat-sitemaps-loading" class="mxchat-sitemaps-loading" style="display: none;">
                    <span class="dashicons dashicons-update spin"></span>
                    <p><?php esc_html_e('Detecting sitemaps...', 'mxchat'); ?></p>
                </div>

                <!-- Input Areas for URL and Content -->
                <?php if (!$is_processing) : ?>
                <div class="mxchat-import-input-area" id="mxchat-url-input-area" style="display: none; margin-top: 20px;">
                    <form id="mxchat-url-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php?action=mxchat_submit_sitemap')); ?>">
                        <?php wp_nonce_field('mxchat_submit_sitemap_action', 'mxchat_submit_sitemap_nonce'); ?>
                        <input type="hidden" name="import_type" id="import_type" value="url">
                        <?php if ($multibot_active && $current_bot_id !== 'default') : ?>
                            <input type="hidden" name="bot_id" value="<?php echo esc_attr($current_bot_id); ?>">
                        <?php endif; ?>
                        <div style="display: flex; gap: 10px;">
                            <input type="url" name="sitemap_url" id="sitemap_url" class="mxch-input" placeholder="<?php esc_attr_e('Enter URL here', 'mxchat'); ?>" required style="flex: 1;" />
                            <button type="submit" name="submit_sitemap" class="mxch-btn mxch-btn-primary">
                                <?php esc_html_e('Import', 'mxchat'); ?>
                            </button>
                        </div>
                        <p class="mxch-field-description" id="url-description-text"></p>
                    </form>
                </div>

                <div class="mxchat-import-input-area" id="mxchat-content-input-area" style="display: none; margin-top: 20px;">
                    <form id="mxchat-content-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php?action=mxchat_submit_content')); ?>">
                        <?php wp_nonce_field('mxchat_submit_content_action', 'mxchat_submit_content_nonce'); ?>
                        <?php if ($multibot_active && $current_bot_id !== 'default') : ?>
                            <input type="hidden" name="bot_id" value="<?php echo esc_attr($current_bot_id); ?>">
                        <?php endif; ?>
                        <div class="mxch-field">
                            <textarea name="article_content" id="article_content" class="mxch-textarea" placeholder="<?php esc_attr_e('Enter your content here...', 'mxchat'); ?>" required rows="6"></textarea>
                        </div>
                        <div class="mxch-field">
                            <input type="url" name="article_url" id="article_url" class="mxch-input" placeholder="<?php esc_attr_e('Enter source URL (Optional)', 'mxchat'); ?>">
                            <div style="margin-top: 8px; display: flex; align-items: center; gap: 8px;">
                                <label style="display: flex; align-items: center; gap: 6px; font-size: 13px; color: var(--mxch-text-secondary); cursor: pointer;">
                                    <input type="checkbox" id="mxchat-unique-url-toggle" style="margin: 0;">
                                    <?php esc_html_e('Generate unique URL for duplicate content', 'mxchat'); ?>
                                </label>
                                <button type="button" id="mxchat-generate-unique-url" class="mxch-btn mxch-btn-secondary mxch-btn-sm" style="display: none;">
                                    <span class="dashicons dashicons-randomize" style="font-size: 14px; margin-top: 2px;"></span>
                                    <?php esc_html_e('Generate Unique', 'mxchat'); ?>
                                </button>
                            </div>
                            <p class="mxch-field-description">
                                <?php esc_html_e('Enable this option to submit multiple entries with the same base URL. A unique reference will be appended.', 'mxchat'); ?>
                            </p>
                        </div>
                        <button type="submit" name="submit_content" class="mxch-btn mxch-btn-primary">
                            <?php esc_html_e('Import Content', 'mxchat'); ?>
                        </button>
                    </form>
                </div>

                <div class="mxchat-import-input-area" id="mxchat-pdf-upload-area" style="display: none; margin-top: 20px;">
                    <form id="mxchat-pdf-upload-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php?action=mxchat_submit_pdf_file')); ?>" enctype="multipart/form-data">
                        <?php wp_nonce_field('mxchat_submit_pdf_file_action', 'mxchat_submit_pdf_file_nonce'); ?>
                        <?php if ($multibot_active && $current_bot_id !== 'default') : ?>
                            <input type="hidden" name="bot_id" value="<?php echo esc_attr($current_bot_id); ?>">
                        <?php endif; ?>
                        <div class="mxch-field">
                            <input type="file" name="pdf_file" id="mxchat-pdf-file-input" accept=".pdf" required>
                        </div>
                        <p class="mxch-field-description">
                            <?php esc_html_e('Select a PDF file from your computer to import into the knowledge base. Maximum file size depends on your server settings.', 'mxchat'); ?>
                        </p>
                        <div class="mxch-field">
                            <input type="url" name="source_page_url" id="mxchat-pdf-source-url" class="mxch-input" placeholder="<?php esc_attr_e('Enter source URL (Optional)', 'mxchat'); ?>">
                            <p class="mxch-field-description">
                                <?php esc_html_e('The page this PDF lives on. Answers drawn from it link to that page. Leave empty and answers name the file and page without a link.', 'mxchat'); ?>
                            </p>
                        </div>
                        <button type="submit" name="submit_pdf_file" class="mxch-btn mxch-btn-primary">
                            <?php esc_html_e('Import PDF', 'mxchat'); ?>
                        </button>
                    </form>
                </div>

                <div class="mxchat-import-input-area" id="mxchat-document-upload-area" style="display: none; margin-top: 20px;">
                    <form id="mxchat-document-upload-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php?action=mxchat_submit_document_file')); ?>" enctype="multipart/form-data">
                        <?php wp_nonce_field('mxchat_submit_document_file_action', 'mxchat_submit_document_file_nonce'); ?>
                        <?php if ($multibot_active && $current_bot_id !== 'default') : ?>
                            <input type="hidden" name="bot_id" value="<?php echo esc_attr($current_bot_id); ?>">
                        <?php endif; ?>
                        <div class="mxch-field">
                            <input type="file" name="document_file" id="mxchat-document-file-input" accept=".docx,.txt,.md" required>
                        </div>
                        <p class="mxch-field-description">
                            <?php esc_html_e('Select a .docx, .txt, or .md file to import into the knowledge base. The text is extracted and indexed; the file itself is not stored. Re-uploading a file with the same name replaces its previous content.', 'mxchat'); ?>
                        </p>
                        <div class="mxch-field">
                            <input type="url" name="source_page_url" id="mxchat-document-source-url" class="mxch-input" placeholder="<?php esc_attr_e('Enter source URL (Optional)', 'mxchat'); ?>">
                            <p class="mxch-field-description">
                                <?php esc_html_e('The page this document lives on. Answers drawn from it link to that page. Leave empty and answers name the file without a link.', 'mxchat'); ?>
                            </p>
                        </div>
                        <button type="submit" name="submit_document_file" class="mxch-btn mxch-btn-primary">
                            <?php esc_html_e('Import Document', 'mxchat'); ?>
                        </button>
                    </form>
                </div>

                <?php
                // Prefill state: set when an auto-import found no transcript — the
                // handler bounced back here so the admin can augment the entry with
                // a manual description (re-importing the same URL updates the row).
                $yt_prefill        = isset($_GET['mxchat_yt_prefill']) && $_GET['mxchat_yt_prefill'] === '1';
                $yt_prefill_url    = $yt_prefill && isset($_GET['yt_url']) ? esc_url_raw(rawurldecode(wp_unslash($_GET['yt_url']))) : '';
                $yt_prefill_title  = $yt_prefill && isset($_GET['yt_title']) ? sanitize_text_field(rawurldecode(wp_unslash($_GET['yt_title']))) : '';
                ?>
                <div class="mxchat-import-input-area" id="mxchat-youtube-input-area" style="display: none; margin-top: 20px;">
                    <form id="mxchat-youtube-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php?action=mxchat_submit_youtube')); ?>"<?php echo $yt_prefill ? ' data-yt-prefill="1"' : ''; ?>>
                        <?php wp_nonce_field('mxchat_submit_youtube_action', 'mxchat_submit_youtube_nonce'); ?>
                        <?php if ($multibot_active && $current_bot_id !== 'default') : ?>
                            <input type="hidden" name="bot_id" value="<?php echo esc_attr($current_bot_id); ?>">
                        <?php endif; ?>
                        <div class="mxch-field">
                            <input type="url" name="youtube_url" id="mxchat-youtube-url" class="mxch-input" placeholder="<?php esc_attr_e('Paste a YouTube video URL (watch, youtu.be, or Shorts link)', 'mxchat'); ?>" required value="<?php echo esc_attr($yt_prefill_url); ?>">
                        </div>
                        <div class="mxch-field">
                            <span class="mxch-field-label"><?php esc_html_e('How should this video be described for matching?', 'mxchat'); ?></span>
                            <div style="display: flex; flex-direction: column; gap: 6px; margin-top: 8px;">
                                <label style="display: flex; align-items: baseline; gap: 8px; cursor: pointer;">
                                    <input type="radio" name="youtube_description_mode" value="auto" <?php checked(!$yt_prefill); ?>>
                                    <span>
                                        <strong><?php esc_html_e('Auto-fetch', 'mxchat'); ?></strong>
                                        <span class="mxch-field-description" style="display: block; margin: 2px 0 0;"><?php esc_html_e('We pull the video\'s title, channel, and captions (when available) to describe it.', 'mxchat'); ?></span>
                                    </span>
                                </label>
                                <label style="display: flex; align-items: baseline; gap: 8px; cursor: pointer;">
                                    <input type="radio" name="youtube_description_mode" value="manual" <?php checked($yt_prefill); ?>>
                                    <span>
                                        <strong><?php esc_html_e('Write my own', 'mxchat'); ?></strong>
                                        <span class="mxch-field-description" style="display: block; margin: 2px 0 0;"><?php esc_html_e('You write the description the chatbot matches against — best for curated guides.', 'mxchat'); ?></span>
                                    </span>
                                </label>
                            </div>
                        </div>
                        <div class="mxch-field" id="mxchat-youtube-description-field" style="<?php echo $yt_prefill ? '' : 'display: none;'; ?>">
                            <textarea name="youtube_description" id="mxchat-youtube-description" class="mxch-textarea" rows="5" placeholder="<?php esc_attr_e('Describe what this video covers and the questions it answers...', 'mxchat'); ?>"><?php echo esc_textarea($yt_prefill_title !== '' ? $yt_prefill_title . "\n\n" : ''); ?></textarea>
                            <p class="mxch-field-description"><?php esc_html_e('This text is what gets matched against visitor questions. Importing the same video URL again updates its existing entry.', 'mxchat'); ?></p>
                        </div>
                        <button type="submit" name="submit_youtube" value="1" class="mxch-btn mxch-btn-primary">
                            <?php esc_html_e('Import Video', 'mxchat'); ?>
                        </button>
                    </form>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php
}

/**
 * Render Processing Status Cards (legacy - kept for reference)
 * Note: Processing status is now rendered globally via mxchat_render_global_processing_status()
 */
function mxchat_render_processing_status($page_data, $knowledge_manager) {
    extract($page_data);

    // PDF Processing Status
    if ($pdf_status && $pdf_status['status'] === 'processing') : ?>
        <div class="mxch-card" style="margin-top: 20px;">
            <div class="mxch-card-header" style="background: var(--mxch-primary-light);">
                <h3 class="mxch-card-title"><?php esc_html_e('PDF Processing Status', 'mxchat'); ?></h3>
                <div style="display: flex; gap: 10px;">
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php?action=mxchat_stop_processing')); ?>">
                        <?php wp_nonce_field('mxchat_stop_processing_action', 'mxchat_stop_processing_nonce'); ?>
                        <button type="submit" name="stop_processing" class="mxch-btn mxch-btn-secondary mxch-btn-sm">
                            <?php esc_html_e('Stop Processing', 'mxchat'); ?>
                        </button>
                    </form>
                    <button type="button" class="mxch-btn mxch-btn-primary mxch-btn-sm mxchat-manual-batch-btn" data-process-type="pdf" data-url="<?php echo esc_attr(get_transient('mxchat_last_pdf_url')); ?>">
                        <?php esc_html_e('Process Batch', 'mxchat'); ?>
                    </button>
                </div>
            </div>
            <div class="mxch-card-body">
                <div class="mxchat-progress-bar" style="height: 8px; background: #e2e8f0; border-radius: 4px; overflow: hidden; margin-bottom: 15px;">
                    <div class="mxchat-progress-fill" style="height: 100%; background: var(--mxch-primary); width: <?php echo esc_attr($pdf_status['percentage']); ?>%; transition: width 0.3s;"></div>
                </div>
                <p><?php printf(esc_html__('Progress: %1$d of %2$d pages (%3$d%%)', 'mxchat'), absint($pdf_status['processed_pages']), absint($pdf_status['total_pages']), absint($pdf_status['percentage'])); ?></p>
                <?php if (!empty($pdf_status['failed_pages']) && $pdf_status['failed_pages'] > 0) : ?>
                    <p><strong><?php esc_html_e('Failed pages:', 'mxchat'); ?></strong> <?php echo esc_html($pdf_status['failed_pages']); ?></p>
                <?php endif; ?>
                <p><strong><?php esc_html_e('Last update:', 'mxchat'); ?></strong> <?php echo esc_html($pdf_status['last_update']); ?></p>
            </div>
        </div>
    <?php endif;

    // Sitemap Processing Status
    if ($sitemap_status && $sitemap_status['status'] === 'processing') : ?>
        <div class="mxch-card" style="margin-top: 20px;">
            <div class="mxch-card-header" style="background: var(--mxch-primary-light);">
                <h3 class="mxch-card-title"><?php esc_html_e('Sitemap Processing Status', 'mxchat'); ?></h3>
                <div style="display: flex; gap: 10px;">
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php?action=mxchat_stop_processing')); ?>">
                        <?php wp_nonce_field('mxchat_stop_processing_action', 'mxchat_stop_processing_nonce'); ?>
                        <button type="submit" name="stop_processing" class="mxch-btn mxch-btn-secondary mxch-btn-sm">
                            <?php esc_html_e('Stop Processing', 'mxchat'); ?>
                        </button>
                    </form>
                    <button type="button" class="mxch-btn mxch-btn-primary mxch-btn-sm mxchat-manual-batch-btn" data-process-type="sitemap" data-url="<?php echo esc_attr(get_transient('mxchat_last_sitemap_url')); ?>">
                        <?php esc_html_e('Process Batch', 'mxchat'); ?>
                    </button>
                </div>
            </div>
            <div class="mxch-card-body">
                <div class="mxchat-progress-bar" style="height: 8px; background: #e2e8f0; border-radius: 4px; overflow: hidden; margin-bottom: 15px;">
                    <div class="mxchat-progress-fill" style="height: 100%; background: var(--mxch-primary); width: <?php echo esc_attr($sitemap_status['percentage']); ?>%; transition: width 0.3s;"></div>
                </div>
                <p><?php printf(esc_html__('Progress: %1$d of %2$d URLs (%3$d%%)', 'mxchat'), absint($sitemap_status['processed_urls']), absint($sitemap_status['total_urls']), absint($sitemap_status['percentage'])); ?></p>
                <?php if (!empty($sitemap_status['failed_urls']) && $sitemap_status['failed_urls'] > 0) : ?>
                    <p><strong><?php esc_html_e('Failed URLs:', 'mxchat'); ?></strong> <?php echo esc_html($sitemap_status['failed_urls']); ?></p>
                <?php endif; ?>
                <p><strong><?php esc_html_e('Last update:', 'mxchat'); ?></strong> <?php echo esc_html($sitemap_status['last_update']); ?></p>
            </div>
        </div>
    <?php endif;

    // Completed status cards
    echo $knowledge_manager->mxchat_render_completed_status_cards();
}

/**
 * Render Knowledge Base Section (table)
 */
function mxchat_render_knowledge_base_section($admin_instance, $knowledge_manager, $page_data) {
    extract($page_data);

    // Multi-Bot (12-06): another bot's view of the WordPress table every bot
    // shares. Deletes are refused there (the handlers say why), so the delete
    // controls are left out and a notice names the Default bot instead.
    $shared_table_view = !empty($multibot_active)
        && MxChat_Pinecone_Manager::get_instance()->mxchat_bot_view_is_shared_table(isset($current_bot_id) ? $current_bot_id : 'default');

    // Group prompts by source_url for chunked content display
    $grouped_prompts = array();

    if ($prompts) {
        foreach ($prompts as $prompt) {
            $source_url = $prompt->source_url ?? '';

            // Check if chunk metadata exists on the record itself (Pinecone)
            if (isset($prompt->chunk_index) && $prompt->chunk_index !== null) {
                // Pinecone: metadata is already on the record object
                $prompt->chunk_metadata = array(
                    'chunk_index' => intval($prompt->chunk_index),
                    'total_chunks' => isset($prompt->total_chunks) ? intval($prompt->total_chunks) : null,
                    'is_chunked' => isset($prompt->is_chunked) ? (bool) $prompt->is_chunked : true
                );
                $prompt->display_content = $prompt->article_content; // Pinecone content is already clean
            } else {
                // WordPress: Parse chunk metadata from JSON prefix in article_content
                if (class_exists('MxChat_Chunker')) {
                    $chunk_meta = MxChat_Chunker::parse_stored_chunk($prompt->article_content);
                    $prompt->chunk_metadata = $chunk_meta['metadata'];
                    $prompt->display_content = $chunk_meta['text']; // Store clean content without JSON prefix
                } else {
                    $prompt->chunk_metadata = array();
                    $prompt->display_content = $prompt->article_content;
                }
            }

            if (!empty($source_url)) {
                if (!isset($grouped_prompts[$source_url])) {
                    $grouped_prompts[$source_url] = array();
                }
                $grouped_prompts[$source_url][] = $prompt;
            } else {
                // Use a unique key for ungrouped prompts
                $grouped_prompts['_ungrouped_' . $prompt->id] = array($prompt);
            }
        }

        // Sort each group by chunk_index from metadata
        foreach ($grouped_prompts as $source_url => &$group) {
            usort($group, function($a, $b) {
                $index_a = isset($a->chunk_metadata['chunk_index']) ? intval($a->chunk_metadata['chunk_index']) : 0;
                $index_b = isset($b->chunk_metadata['chunk_index']) ? intval($b->chunk_metadata['chunk_index']) : 0;
                return $index_a - $index_b;
            });
        }
        unset($group); // Break reference
    }
    $display_index = 0;
    ?>
    <div id="knowledge-base" class="mxch-section">
        <div class="mxch-content-header">
            <h1 class="mxch-content-title"><?php esc_html_e('Knowledge Base', 'mxchat'); ?></h1>
            <p class="mxch-content-subtitle"><?php esc_html_e('View and manage your imported knowledge entries.', 'mxchat'); ?></p>
        </div>

        <?php
        // Plan 2d5e55: the Vector Store hides the entries below only when it answers the turn
        // (turned on, with an OpenAI chat model); with another model they ARE searched. The
        // entries come from Pinecone when $use_pinecone, so the copy names that store then.
        $vectorstore_claims_turn = in_array(mxchat_knowledge_vectorstore_notice_state(), array('unsynced', 'synced'), true);
        ?>
        <?php if ($vectorstore_claims_turn) : ?>
        <div class="mxch-notice mxch-notice-info" style="margin-bottom: 20px;" data-vs-kb-notice="<?php echo $use_pinecone ? 'pinecone' : 'wordpress'; ?>">
            <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
            <span><strong><?php esc_html_e('OpenAI Vector Store is Active', 'mxchat'); ?></strong> - <?php if ($use_pinecone) : ?><?php esc_html_e('Your chatbot is using OpenAI\'s hosted Vector Store for knowledge retrieval. The entries below are stored in your Pinecone index and are not being searched. To use your Pinecone index, disable Vector Store in the Integrations settings.', 'mxchat'); ?><?php else : ?><?php esc_html_e('Your chatbot is using OpenAI\'s hosted Vector Store for knowledge retrieval. The entries below are stored locally and are not being searched. To use this local database, disable Vector Store in the Integrations settings.', 'mxchat'); ?><?php endif; ?></span>
        </div>
        <?php endif; ?>

        <?php if ($shared_table_view) : ?>
        <div class="mxch-notice mxch-notice-info mxch-notice-block" data-kb-shared-view="1">
            <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
            <div class="mxch-notice-body"><?php esc_html_e('These entries are in the knowledge base that every bot shares, so they cannot be deleted while this bot is selected: a delete here would remove them for all bots. Select the Default bot at the top of this screen to delete shared entries.', 'mxchat'); ?></div>
        </div>
        <?php endif; ?>

        <div class="mxch-card">
            <div class="mxch-card-header">
                <h3 class="mxch-card-title">
                    <?php esc_html_e('Knowledge Entries', 'mxchat'); ?>
                    <?php $count_unit = $count_unit ?? ''; ?>
                    <span id="mxchat-entry-count" style="font-weight: normal; color: var(--mxch-text-secondary);" data-count="<?php echo esc_attr($total_records); ?>" data-unit="<?php echo esc_attr($count_unit); ?>"<?php if ($count_unit === 'vectors') : ?> title="<?php esc_attr_e('Pinecone reports vectors, not documents; a long entry is stored as several vectors.', 'mxchat'); ?>"<?php endif; ?>>(<?php echo esc_html(number_format_i18n($total_records)); ?><?php if ($count_unit === 'vectors') : ?> <?php esc_html_e('vectors', 'mxchat'); ?><?php endif; ?>)</span>
                    <?php if ($vectorstore_claims_turn) : ?>
                        <span style="display: inline-flex; align-items: center; gap: 4px; padding: 4px 8px; border-radius: 12px; font-size: 12px; font-weight: 500; margin-left: 8px; background: #fff3e0; color: #e65100;">
                            <span class="dashicons dashicons-database" style="font-size: 14px;"></span>
                            <?php esc_html_e('Not in use', 'mxchat'); ?>
                        </span>
                    <?php elseif ($use_pinecone) : ?>
                        <span style="display: inline-flex; align-items: center; gap: 4px; padding: 4px 8px; border-radius: 12px; font-size: 12px; font-weight: 500; margin-left: 8px; background: #e3f2fd; color: #1976d2;">
                            <span class="dashicons dashicons-cloud" style="font-size: 14px;"></span>
                            <?php esc_html_e('Pinecone', 'mxchat'); ?>
                        </span>
                    <?php else : ?>
                        <span style="display: inline-flex; align-items: center; gap: 4px; padding: 4px 8px; border-radius: 12px; font-size: 12px; font-weight: 500; margin-left: 8px; background: #f3e5f5; color: #7b1fa2;">
                            <span class="dashicons dashicons-database-view" style="font-size: 14px;"></span>
                            <?php esc_html_e('WordPress DB', 'mxchat'); ?>
                        </span>
                    <?php endif; ?>
                </h3>
                <div class="mxch-kb-header-controls">
                    <form method="get" id="knowledge-search" class="mxch-kb-search-form">
                        <?php wp_nonce_field('mxchat_prompts_search_nonce'); ?>
                        <input type="hidden" name="page" value="mxchat-prompts" />
                        <?php if ($multibot_active && !empty($current_bot_id) && $current_bot_id !== 'default') : ?>
                            <input type="hidden" name="bot_id" value="<?php echo esc_attr($current_bot_id); ?>" />
                        <?php endif; ?>
                        <input type="text" name="search" class="mxch-input mxch-input-sm mxch-kb-search-input" placeholder="<?php esc_attr_e('Search...', 'mxchat'); ?>" value="<?php echo esc_attr($search_query); ?>" />
                        <select name="content_type" class="mxch-select mxch-kb-type-filter" onchange="this.form.submit()">
                            <option value=""><?php esc_html_e('All Types', 'mxchat'); ?></option>
                            <?php
                            $post_types = get_post_types(array('public' => true), 'objects');
                            foreach ($post_types as $post_type) {
                                echo '<option value="' . esc_attr($post_type->name) . '" ' . selected($content_type_filter, $post_type->name, false) . '>' . esc_html($post_type->label) . '</option>';
                            }
                            ?>
                            <option value="pdf" <?php selected($content_type_filter, 'pdf'); ?>><?php esc_html_e('PDFs', 'mxchat'); ?></option>
                            <option value="url" <?php selected($content_type_filter, 'url'); ?>><?php esc_html_e('URLs', 'mxchat'); ?></option>
                        </select>
                    </form>
                    <!-- Delete Button Container - transforms between Delete All and Delete Selected -->
                    <?php if (!$shared_table_view) : ?>
                    <div class="mxchat-delete-container" id="mxchat-delete-container">
                        <!-- Delete All Form (shown when nothing selected) -->
                        <?php
                        // Build confirm message and button text based on active filter
                        $delete_all_label = __('Delete All', 'mxchat');
                        $delete_all_confirm = __('Are you sure you want to delete all knowledge?', 'mxchat');
                        if (!empty($content_type_filter)) {
                            $filter_display = $content_type_filter;
                            // Try to get a human-readable label
                            $pt_obj = get_post_type_object($content_type_filter);
                            if ($pt_obj) {
                                $filter_display = $pt_obj->label;
                            } elseif ($content_type_filter === 'pdf') {
                                $filter_display = 'PDFs';
                            } elseif ($content_type_filter === 'url') {
                                $filter_display = 'URLs';
                            }
                            /* translators: %s: content type label (e.g. "Pages", "PDFs") */
                            $delete_all_label = sprintf(__('Delete All %s', 'mxchat'), $filter_display);
                            /* translators: %s: content type label */
                            $delete_all_confirm = sprintf(__('Are you sure you want to delete all %s from the knowledge base?', 'mxchat'), $filter_display);
                        }
                        ?>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php?action=mxchat_delete_all_prompts')); ?>" id="mxchat-delete-all-form" onsubmit="return confirm('<?php echo esc_attr($delete_all_confirm); ?>');">
                            <?php wp_nonce_field('mxchat_delete_all_prompts_action', 'mxchat_delete_all_prompts_nonce'); ?>
                            <input type="hidden" name="data_source" value="<?php echo esc_attr($data_source); ?>" />
                            <input type="hidden" name="bot_id" value="<?php echo esc_attr($current_bot_id); ?>" />
                            <?php if (!empty($content_type_filter)) : ?>
                                <input type="hidden" name="content_type_filter" value="<?php echo esc_attr($content_type_filter); ?>" />
                            <?php endif; ?>
                            <button type="submit" class="mxch-btn mxch-btn-secondary mxch-btn-sm" style="color: var(--mxch-error);">
                                <span class="dashicons dashicons-trash" style="font-size: 14px;"></span>
                                <?php echo esc_html($delete_all_label); ?>
                            </button>
                        </form>
                        <!-- Delete Selected Button (shown when items selected) -->
                        <button type="button"
                                class="mxch-btn mxch-btn-secondary mxch-btn-sm mxchat-bulk-delete"
                                id="mxchat-delete-selected-entries"
                                style="display: none; color: var(--mxch-error);"
                                data-nonce="<?php echo wp_create_nonce('mxchat_bulk_delete_knowledge_nonce'); ?>"
                                data-bot-id="<?php echo esc_attr($current_bot_id); ?>"
                                data-data-source="<?php echo esc_attr($data_source); ?>">
                            <span class="dashicons dashicons-trash" style="font-size: 14px;"></span>
                            <span class="mxchat-bulk-delete-text"><?php esc_html_e('Delete Selected', 'mxchat'); ?></span>
                            <span class="mxchat-selected-count" id="mxchat-selected-entry-count"></span>
                        </button>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="mxch-card-body" style="padding: 0;">
                <?php if ($use_pinecone) : ?>
                    <div class="mxch-notice mxch-notice-info mxch-pinecone-notice" style="margin: 16px; border-radius: var(--mxch-radius-md); display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px;">
                        <div style="display: flex; align-items: center; gap: 8px;">
                            <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                            <span><?php esc_html_e('Changes may take up to 60 seconds to process in Pinecone. Click "Refresh Entries" to see updates.', 'mxchat'); ?></span>
                        </div>
                        <button type="button" id="mxchat-refresh-pinecone-entries" class="mxch-btn mxch-btn-secondary mxch-btn-sm">
                            <span class="dashicons dashicons-update"></span>
                            <?php esc_html_e('Refresh Entries', 'mxchat'); ?>
                        </button>
                    </div>
                <?php endif; ?>

                <div class="mxchat-table-wrapper" style="overflow-x: auto;">
                    <table class="mxchat-records-table" id="mxchat-records-table" style="width: 100%; border-collapse: collapse;">
                        <thead>
                            <tr style="background: #f8fafc; border-bottom: 1px solid var(--mxch-card-border);">
                                <th style="padding: 12px 16px; width: 40px; text-align: center;">
                                    <input type="checkbox" id="mxchat-select-all-entries" class="mxchat-entry-checkbox-all" title="<?php esc_attr_e('Select All', 'mxchat'); ?>">
                                </th>
                                <th style="padding: 12px 16px; text-align: left; font-weight: 600; color: var(--mxch-text-secondary); font-size: 12px; text-transform: uppercase;"><?php esc_html_e('ID', 'mxchat'); ?></th>
                                <th style="padding: 12px 16px; text-align: left; font-weight: 600; color: var(--mxch-text-secondary); font-size: 12px; text-transform: uppercase;"><?php esc_html_e('Content', 'mxchat'); ?></th>
                                <th style="padding: 12px 16px; text-align: left; font-weight: 600; color: var(--mxch-text-secondary); font-size: 12px; text-transform: uppercase;"><?php esc_html_e('Source', 'mxchat'); ?></th>
                                <th style="padding: 12px 16px; text-align: left; font-weight: 600; color: var(--mxch-text-secondary); font-size: 12px; text-transform: uppercase;"><?php esc_html_e('Actions', 'mxchat'); ?></th>
                            </tr>
                        </thead>
                        <tbody id="mxchat-entries-tbody">
                            <?php if (empty($grouped_prompts)) : ?>
                                <tr>
                                    <td colspan="5" style="padding: 40px; text-align: center; color: var(--mxch-text-muted);">
                                        <?php esc_html_e('No knowledge entries found. Use the Import Options to add content.', 'mxchat'); ?>
                                    </td>
                                </tr>
                            <?php else : ?>
                                <?php
                                // Display grouped prompts
                                foreach ($grouped_prompts as $source_url => $group) :
                                    $chunk_count = count($group);
                                    $first_prompt = $group[0];
                                    $display_index++;

                                    if ($chunk_count > 1) :
                                        // Multiple chunks - show grouped row with expand button
                                        $group_id = 'group-' . md5($source_url);
                                ?>
                                        <tr id="prompt-<?php echo esc_attr($first_prompt->id); ?>"
                                            class="mxchat-chunk-group-header"
                                            data-source="<?php echo esc_attr($data_source); ?>"
                                            data-group-id="<?php echo esc_attr($group_id); ?>"
                                            style="border-bottom: 1px solid var(--mxch-card-border); <?php if ($data_source === 'pinecone') echo 'background: rgba(33, 150, 243, 0.02);'; ?>">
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
                                                <?php if ($data_source === 'pinecone') : ?>
                                                    <?php echo esc_html($display_index + (($current_page - 1) * $per_page)); ?>
                                                <?php else : ?>
                                                    <?php echo esc_html($first_prompt->id); ?>
                                                <?php endif; ?>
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
                                                <?php echo MxChat_Knowledge_Manager::mxchat_source_cell_html($source_url, $current_bot_id, true); ?>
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
                                        foreach ($group as $chunk_index => $prompt) :
                                            $meta_chunk_index = isset($prompt->chunk_metadata['chunk_index']) ? intval($prompt->chunk_metadata['chunk_index']) : $chunk_index;
                                            $meta_total_chunks = isset($prompt->chunk_metadata['total_chunks']) ? intval($prompt->chunk_metadata['total_chunks']) : $chunk_count;
                                            $content = isset($prompt->display_content) ? $prompt->display_content : $prompt->article_content;
                                            $preview_length = 150;
                                            $content_preview = mb_strlen($content) > $preview_length
                                                ? mb_substr($content, 0, $preview_length) . '...'
                                                : $content;
                                        ?>
                                        <tr id="prompt-<?php echo esc_attr($prompt->id); ?>"
                                            class="mxchat-chunk-row <?php echo esc_attr($group_id); ?>"
                                            data-source="<?php echo esc_attr($data_source); ?>"
                                            style="display: none; background: #f8f9fa; border-bottom: 1px solid var(--mxch-card-border);">
                                            <td style="padding: 12px 16px; text-align: center;">
                                                <!-- Checkbox placeholder for chunk rows -->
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
                                        <?php endforeach; ?>
                                    <?php else :
                                        // Single entry - display normally with accordion
                                        $prompt = $first_prompt;
                                        $content = isset($prompt->display_content) ? $prompt->display_content : $prompt->article_content;
                                        $preview_length = 150;
                                        $content_preview = mb_strlen($content) > $preview_length
                                            ? mb_substr($content, 0, $preview_length) . '...'
                                            : $content;
                                    ?>
                                    <tr id="prompt-<?php echo esc_attr($prompt->id); ?>"
                                        data-source="<?php echo esc_attr($data_source); ?>"
                                        style="border-bottom: 1px solid var(--mxch-card-border); <?php if ($data_source === 'pinecone') echo 'background: rgba(33, 150, 243, 0.02);'; ?>">
                                        <td style="padding: 12px 16px; text-align: center;">
                                            <input type="checkbox"
                                                   class="mxchat-entry-checkbox"
                                                   data-entry-id="<?php echo esc_attr($prompt->id); ?>"
                                                   data-source="<?php echo esc_attr($data_source); ?>"
                                                   data-source-url="<?php echo esc_attr($source_url); ?>"
                                                   data-is-group="false">
                                        </td>
                                        <td style="padding: 12px 16px; font-size: 13px;">
                                            <?php if ($data_source === 'pinecone') : ?>
                                                <?php echo esc_html($display_index + (($current_page - 1) * $per_page)); ?>
                                            <?php else : ?>
                                                <?php echo esc_html($prompt->id); ?>
                                            <?php endif; ?>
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
                                            echo MxChat_Knowledge_Manager::mxchat_source_cell_html($actual_source, $current_bot_id, false);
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
                                            <?php if ($data_source === 'pinecone') : ?>
                                                <button type="button" class="mxch-btn mxch-btn-ghost mxch-btn-sm delete-button-ajax" data-vector-id="<?php echo esc_attr($prompt->id); ?>" data-bot-id="<?php echo esc_attr($current_bot_id); ?>" data-nonce="<?php echo wp_create_nonce('mxchat_delete_pinecone_prompt_nonce'); ?>" style="color: var(--mxch-error);">
                                                    <span class="dashicons dashicons-trash" style="font-size: 14px;"></span>
                                                </button>
                                            <?php else : ?>
                                                <button type="button" class="mxch-btn mxch-btn-ghost mxch-btn-sm delete-button-wordpress" data-entry-id="<?php echo esc_attr($prompt->id); ?>" data-bot-id="<?php echo esc_attr($current_bot_id); ?>" data-nonce="<?php echo wp_create_nonce('mxchat_delete_wordpress_prompt_nonce'); ?>" style="color: var(--mxch-error);">
                                                    <span class="dashicons dashicons-trash" style="font-size: 14px;"></span>
                                                </button>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <!-- Pagination wrapper - always present so JS can populate it after processing -->
                <?php
                // Plan dd6e10: Pinecone's list endpoint is a cursor — there is no
                // random access to page N, so over 500 vectors the screen offers
                // Previous / Next only. The same markup is built for AJAX page
                // loads by MxChat_Knowledge_Manager::mxchat_cursor_pagination_html().
                $cursor_pagination = !empty($cursor_pagination);
                $has_next = !empty($has_next);
                $show_pagination = $cursor_pagination ? ($current_page > 1 || $has_next) : ($total_pages > 1);
                ?>
                <div id="mxchat-kb-pagination" class="mxchat-kb-pagination-wrapper" style="<?php echo $show_pagination ? 'padding: 16px; border-top: 1px solid var(--mxch-card-border); text-align: center;' : ''; ?>" data-current-page="<?php echo esc_attr($current_page); ?>" data-total-pages="<?php echo esc_attr($total_pages); ?>" data-search="<?php echo esc_attr($search_query); ?>" data-content-type="<?php echo esc_attr($content_type_filter); ?>">
                    <?php if ($cursor_pagination) : ?>
                        <?php echo MxChat_Knowledge_Manager::mxchat_cursor_pagination_html($current_page, $has_next, $search_query, $content_type_filter); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped inside ?>
                    <?php elseif ($total_pages > 1) : ?>
                    <div class="mxchat-ajax-pagination" data-current-page="<?php echo esc_attr($current_page); ?>" data-total-pages="<?php echo esc_attr($total_pages); ?>">
                        <?php if ($current_page > 1) : ?>
                            <a href="#" class="mxchat-page-link" data-page="<?php echo ($current_page - 1); ?>"><?php esc_html_e('&laquo; Previous', 'mxchat'); ?></a>
                        <?php endif; ?>

                        <?php
                        $start_page = max(1, $current_page - 2);
                        $end_page = min($total_pages, $current_page + 2);

                        if ($start_page > 1) {
                            echo '<a href="#" class="mxchat-page-link" data-page="1">1</a> ';
                            if ($start_page > 2) {
                                echo '<span class="mxchat-page-dots">...</span> ';
                            }
                        }

                        for ($i = $start_page; $i <= $end_page; $i++) {
                            if ($i == $current_page) {
                                echo '<span class="mxchat-page-current">' . $i . '</span> ';
                            } else {
                                echo '<a href="#" class="mxchat-page-link" data-page="' . $i . '">' . $i . '</a> ';
                            }
                        }

                        if ($end_page < $total_pages) {
                            if ($end_page < $total_pages - 1) {
                                echo '<span class="mxchat-page-dots">...</span> ';
                            }
                            echo '<a href="#" class="mxchat-page-link" data-page="' . $total_pages . '">' . $total_pages . '</a> ';
                        }
                        ?>

                        <?php if ($current_page < $total_pages) : ?>
                            <a href="#" class="mxchat-page-link" data-page="<?php echo ($current_page + 1); ?>"><?php esc_html_e('Next &raquo;', 'mxchat'); ?></a>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php mxchat_render_kb_reimport_card(!empty($current_bot_id) ? $current_bot_id : 'default'); ?>
    </div>
    <?php
}

/**
 * "Re-import affected entries" card (plan 89739b).
 *
 * The owner-facing side of wp mxchat kb-reimport: check first (no embedding
 * request, nothing written), read the list, then confirm. Both halves run in
 * resumable steps through the mxchat_kb_reimport AJAX action; the script is
 * js/knowledge-reimport.js. Everything dynamic is drawn there; this is the
 * resting markup.
 */
function mxchat_render_kb_reimport_card($current_bot_id = 'default') {
    if (!class_exists('MxChat_Knowledge_Manager')) {
        return;
    }
    ?>
    <div class="mxch-card mxch-kb-reimport" id="mxchat-kb-reimport"
         data-nonce="<?php echo esc_attr(wp_create_nonce('mxchat_kb_reimport')); ?>"
         data-bot="<?php echo esc_attr($current_bot_id); ?>">
        <div class="mxch-card-header">
            <h3 class="mxch-card-title">
                <svg class="mxch-card-title-icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/></svg>
                <?php esc_html_e('Re-import affected entries', 'mxchat'); ?>
            </h3>
        </div>
        <div class="mxch-card-body">
            <p class="mxch-field-description"><?php esc_html_e('Earlier versions stored some text incorrectly: currency signs and accents were dropped, HTML character codes were left in, right-to-left PDF text was saved backwards, and products lost their custom tab text. This finds the entries that still hold that text and rebuilds them from their source. Checking changes nothing.', 'mxchat'); ?></p>

            <div class="mxch-kb-reimport-controls">
                <div class="mxch-field">
                    <label class="mxch-field-label" for="mxchat-kb-reimport-before"><?php esc_html_e('Entries last written before', 'mxchat'); ?></label>
                    <input type="date" id="mxchat-kb-reimport-before" class="mxch-input mxch-input-sm" value="<?php echo esc_attr(MxChat_Knowledge_Manager::REIMPORT_DEFAULT_BEFORE); ?>" max="<?php echo esc_attr(gmdate('Y-m-d', time() + DAY_IN_SECONDS)); ?>" />
                </div>
                <button type="button" class="mxch-btn mxch-btn-secondary" id="mxchat-kb-reimport-check"><?php esc_html_e('Check knowledge base', 'mxchat'); ?></button>
            </div>
            <p class="mxch-field-hint"><?php esc_html_e('The date is the release that carried the last of these fixes. Choose a later one if this site was updated after that.', 'mxchat'); ?></p>

            <!-- Also offer entries whose page was edited after they were imported (plan a00ef8); off by default -->
            <div class="mxch-field mxch-kb-reimport-edited">
                <label class="toggle-switch">
                    <input type="checkbox" id="mxchat-kb-reimport-edited" name="mxchat_kb_reimport_edited" value="1" />
                    <span class="slider"></span>
                </label>
                <div class="mxch-kb-reimport-edited-text">
                    <label class="mxch-field-label" for="mxchat-kb-reimport-edited"><?php esc_html_e('Also rewrite entries whose page was edited after they were imported', 'mxchat'); ?></label>
                    <p class="mxch-field-description"><?php esc_html_e('An entry older than its post, page, product or media file is rebuilt from it as it reads today. A site with auto-sync on does not need this.', 'mxchat'); ?></p>
                </div>
            </div>

            <div class="mxch-kb-reimport-progress" hidden>
                <div class="mxch-progress-bar" hidden><div class="mxch-progress-bar-fill"></div></div>
                <p class="mxch-progress-label" aria-live="polite"></p>
            </div>

            <div class="mxch-notice mxch-notice-error mxch-kb-reimport-error" role="alert" hidden>
                <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/></svg>
                <span></span>
            </div>

            <div class="mxch-kb-reimport-results" hidden>
                <div class="mxch-notice mxch-notice-success mxch-kb-reimport-done" hidden>
                    <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                    <span></span>
                </div>
                <div class="mxch-kb-reimport-counts"></div>
                <ul class="mxch-kb-reimport-list mxch-kb-reimport-entries" hidden></ul>
                <p class="mxch-field-hint mxch-kb-reimport-more" hidden></p>
                <details class="mxch-disclosure mxch-kb-reimport-others" hidden>
                    <summary class="mxch-disclosure-summary"><span class="mxch-disclosure-summary-text"></span><span class="mxch-disclosure-summary-hint"><?php esc_html_e('Never changed or removed by this tool', 'mxchat'); ?></span></summary>
                    <div class="mxch-disclosure-body">
                        <ul class="mxch-kb-reimport-list mxch-kb-reimport-notes"></ul>
                    </div>
                </details>
            </div>
        </div>
        <div class="mxch-card-footer mxch-kb-reimport-footer" hidden>
            <button type="button" class="mxch-btn mxch-btn-primary" id="mxchat-kb-reimport-apply"></button>
            <button type="button" class="mxch-btn mxch-btn-ghost" id="mxchat-kb-reimport-clear"><?php esc_html_e('Clear', 'mxchat'); ?></button>
            <span class="mxch-field-hint mxch-kb-reimport-cost"><?php esc_html_e('Each rewritten entry is embedded again with your embedding provider.', 'mxchat'); ?></span>
        </div>
    </div>
    <?php
}

/**
 * One post type's Auto-Sync switch with its "Keep imported entries up to date only"
 * sub-switch beneath it (plan 9dd0da). Both autosave like every switch on this screen:
 * the mxchat_auto_sync_ prefix routes them to mxchat_save_prompts_setting.
 *
 * @param string $post_type Post type name.
 * @param string $label     Visible label of the main switch.
 * @param bool   $strong    Bold label (Posts and Pages).
 */
function mxchat_render_auto_sync_type($post_type, $label, $strong = false) {
    $key         = ($post_type === 'post') ? 'posts' : (($post_type === 'page') ? 'pages' : $post_type);
    $sync_option = 'mxchat_auto_sync_' . $key;
    $only_option = MxChat_Knowledge_Manager::mxchat_existing_only_option($post_type);
    $nonce       = wp_create_nonce('mxchat_prompts_setting_nonce');
    ?>
    <div class="mxch-autosync-type">
        <div class="mxch-autosync-row mxch-autosync-main">
            <label class="mxchat-toggle-switch">
                <input type="checkbox" name="<?php echo esc_attr($sync_option); ?>" class="mxchat-autosave-field" value="1" data-nonce="<?php echo esc_attr($nonce); ?>" aria-label="<?php echo esc_attr($label); ?>" <?php checked(get_option($sync_option, '0'), '1'); ?>>
                <span class="mxchat-toggle-slider"></span>
            </label>
            <span class="mxch-autosync-label<?php echo $strong ? ' mxch-autosync-label-strong' : ''; ?>"><?php echo esc_html($label); ?></span>
        </div>
        <div class="mxch-autosync-row mxch-autosync-sub">
            <label class="mxchat-toggle-switch">
                <?php /* translators: %s: the Auto-Sync switch this option belongs to, e.g. "Auto-sync Posts" */ ?>
                <input type="checkbox" name="<?php echo esc_attr($only_option); ?>" class="mxchat-autosave-field" value="1" data-nonce="<?php echo esc_attr($nonce); ?>" aria-label="<?php echo esc_attr(sprintf(__('%s: keep imported entries up to date only', 'mxchat'), $label)); ?>" <?php checked(get_option($only_option, '0'), '1'); ?>>
                <span class="mxchat-toggle-slider"></span>
            </label>
            <span class="mxch-autosync-sub-label"><?php esc_html_e('Keep imported entries up to date only', 'mxchat'); ?></span>
        </div>
    </div>
    <?php
}

/**
 * Render Auto-Sync Section
 */
function mxchat_render_auto_sync_section($knowledge_manager) {
    ?>
    <div id="auto-sync" class="mxch-section">
        <div class="mxch-content-header">
            <h1 class="mxch-content-title"><?php esc_html_e('Auto-Sync Settings', 'mxchat'); ?></h1>
            <p class="mxch-content-subtitle"><?php esc_html_e('Automatically sync WordPress content to your knowledge base when published or updated.', 'mxchat'); ?></p>
        </div>

        <div class="mxch-card">
            <div class="mxch-card-body mxchat-autosave-section">
                <div class="mxch-field mxch-autosync-types">
                    <?php
                    mxchat_render_auto_sync_type('post', __('Auto-sync Posts', 'mxchat'), true);
                    mxchat_render_auto_sync_type('page', __('Auto-sync Pages', 'mxchat'), true);
                    ?>
                    <p class="mxch-field-description mxch-autosync-help"><?php esc_html_e('With "Keep imported entries up to date only" on, Auto-sync updates or removes entries already in your knowledge base but never adds new ones, so only the posts you import with the WordPress importer stay in sync.', 'mxchat'); ?></p>
                </div>

                <div class="mxch-field" style="margin-top: 24px; padding-top: 20px; border-top: 1px solid var(--mxch-card-border);">
                    <div style="display: flex; align-items: center; gap: 12px;">
                        <label class="mxchat-toggle-switch">
                            <input type="checkbox" name="mxchat_auto_sync_acf_pdfs" class="mxchat-autosave-field" value="1" data-nonce="<?php echo wp_create_nonce('mxchat_prompts_setting_nonce'); ?>" <?php checked(get_option('mxchat_auto_sync_acf_pdfs', '0'), '1'); ?>>
                            <span class="mxchat-toggle-slider"></span>
                        </label>
                        <span style="font-weight: 500;"><?php esc_html_e('Extract text from PDFs in ACF fields on save', 'mxchat'); ?></span>
                    </div>
                    <p class="mxch-field-description" style="margin-top: 8px;"><?php esc_html_e('When ON, editor saves re-extract every PDF referenced in ACF fields. Default OFF — saves stay fast and don\'t re-parse the same PDFs on every edit. The manual content selector has its own per-batch checkbox; this setting only controls the auto-sync path.', 'mxchat'); ?></p>
                </div>

                <div style="margin-top: 24px;">
                    <button id="mxchat-custom-post-types-toggle" class="mxch-btn mxch-btn-secondary">
                        <?php esc_html_e('Advanced Custom Post Sync Settings', 'mxchat'); ?>
                        <span style="margin-left: 5px;">▼</span>
                    </button>
                    <div id="mxchat-custom-post-types-container" style="display: none; margin-top: 16px; padding: 16px; background: #f8fafc; border-radius: var(--mxch-radius-md);">
                        <h4 style="margin: 0 0 12px 0;"><?php esc_html_e('Sync Custom Post Types', 'mxchat'); ?></h4>
                        <?php
                        $post_types = $knowledge_manager->mxchat_get_public_post_types();
                        unset($post_types['post'], $post_types['page']);

                        if (!empty($post_types)) {
                            echo '<div class="mxch-autosync-types">';
                            foreach ($post_types as $post_type => $label) {
                                mxchat_render_auto_sync_type($post_type, $label . ' (' . $post_type . ')');
                            }
                            echo '</div>';
                        } else {
                            echo '<p style="color: var(--mxch-text-muted);">' . esc_html__('No custom post types found.', 'mxchat') . '</p>';
                        }
                        ?>
                    </div>
                </div>
            </div>
        </div>

        <?php mxchat_render_knowledge_vectorstore_notice('short'); // plan 2d5e55; Auto-sync writes to the default bot ?>
    </div>
    <?php
}

/**
 * Render Chunking Section
 */
function mxchat_render_chunking_section() {
    $chunking_settings = MxChat_Chunker::get_settings();
    $chunking_enabled = $chunking_settings['chunking_enabled'];
    $chunk_size = $chunking_settings['chunk_size'];
    ?>
    <div id="chunking" class="mxch-section">
        <div class="mxch-content-header">
            <h1 class="mxch-content-title"><?php esc_html_e('Chunking & Retrieval', 'mxchat'); ?></h1>
            <p class="mxch-content-subtitle"><?php esc_html_e('Control how content is split for indexing and how the knowledge base is searched.', 'mxchat'); ?></p>
        </div>

        <div class="mxch-card">
            <div class="mxch-card-header">
                <h2 class="mxch-card-title"><?php esc_html_e('Chunking', 'mxchat'); ?></h2>
            </div>
            <div class="mxch-card-body mxchat-autosave-section">
                <div class="mxch-notice mxch-notice-info" style="margin-bottom: 20px;">
                    <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                    <span><?php esc_html_e('Chunking improves retrieval quality for long documents. All chunks are reassembled before sending to the AI. Only applies to new submissions.', 'mxchat'); ?></span>
                </div>

                <div class="mxch-field">
                    <div style="display: flex; align-items: center; gap: 12px; margin-bottom: 20px;">
                        <label class="mxchat-toggle-switch">
                            <input type="checkbox" name="mxchat_chunking_enabled" id="mxchat_chunking_enabled" class="mxchat-autosave-field" value="1" data-option-name="mxchat_chunking_enabled" data-nonce="<?php echo wp_create_nonce('mxchat_prompts_setting_nonce'); ?>" <?php checked($chunking_enabled, true); ?>>
                            <span class="mxchat-toggle-slider"></span>
                        </label>
                        <span style="font-weight: 500;"><?php esc_html_e('Enable Content Chunking', 'mxchat'); ?></span>
                    </div>
                </div>

                <div class="mxch-field">
                    <label class="mxch-field-label" for="mxchat_chunk_size"><?php esc_html_e('Chunk Size (characters)', 'mxchat'); ?></label>
                    <input type="number" name="mxchat_chunk_size" id="mxchat_chunk_size" class="mxch-input mxchat-autosave-field" value="<?php echo esc_attr($chunk_size); ?>" min="1000" max="10000" step="500" data-option-name="mxchat_chunk_size" data-nonce="<?php echo wp_create_nonce('mxchat_prompts_setting_nonce'); ?>" style="max-width: 200px;">
                    <p class="mxch-field-description"><?php esc_html_e('Recommended: 4000 characters (~1000 tokens). Range: 1000-10000. Larger chunks preserve more context.', 'mxchat'); ?></p>
                </div>
            </div>
        </div>

        <?php
        // Retrieval tuning (plan 11720c) — the hybrid keyword boost moved here
        // from Settings → Behavior: it is KB retrieval tuning, so it lives with
        // its natural siblings. SAME option key and save transport as before —
        // the name routes to the mxchat_save_setting handler, whose
        // mxchat_hybrid_keyword_toggle case still runs capability detection.
        ?>
        <div class="mxch-card">
            <div class="mxch-card-header">
                <h2 class="mxch-card-title"><?php esc_html_e('Retrieval', 'mxchat'); ?></h2>
            </div>
            <div class="mxch-card-body mxchat-autosave-section">
                <div class="mxch-field">
                    <div style="display: flex; align-items: center; gap: 12px;">
                        <label class="mxchat-toggle-switch">
                            <input type="checkbox" name="mxchat_hybrid_keyword_toggle" id="mxchat_hybrid_keyword_toggle" class="mxchat-autosave-field" value="on" <?php checked(get_option('mxchat_hybrid_keyword_toggle', 'off'), 'on'); ?>>
                            <span class="mxchat-toggle-slider"></span>
                        </label>
                        <span style="font-weight: 500;"><?php esc_html_e('Hybrid keyword boost (WordPress database and Pinecone document indexes)', 'mxchat'); ?></span>
                    </div>
                    <p class="mxch-field-description" style="margin-top: 8px;"><?php esc_html_e('Matches the wording of a question as well as its meaning. What it matches depends on where your knowledge is kept.', 'mxchat'); ?></p>
                    <p class="mxch-field-hint"><?php esc_html_e('WordPress database: the words of every question are matched, and words and meaning together decide which sources are used.', 'mxchat'); ?></p>
                    <p class="mxch-field-hint"><?php
                    // Say what this site really does: the word search of a document index (plan e758fd) is off until its numbers are measured.
                    if (class_exists('MxChat_Pinecone_Documents') && MxChat_Pinecone_Documents::word_leg_on()) {
                        esc_html_e('Pinecone document index: a product code or part number leads to the records that hold it. In other questions, uncommon words, names and text in quotation marks can add a page the meaning search missed. The pages found by meaning stay; when the RAG Sources Limit is already full, one more page can be added. Chinese and Japanese words are matched only where spaces or punctuation set them apart.', 'mxchat');
                    } else {
                        esc_html_e('Pinecone document index: a product code or part number leads to the records that hold it. Questions without one are answered by their meaning alone.', 'mxchat');
                    }
                    ?></p>
                    <p class="mxch-field-hint"><?php esc_html_e('Pinecone vector index and OpenAI Vector Store: no effect. Turning this on changes which sources are used, so test after enabling. The Testing tab and the Transcripts sources panel show how each match was found.', 'mxchat'); ?></p>
                </div>
            </div>
        </div>

        <?php
        // Video cards (plan f52492). Lives on the Knowledge screen because that
        // is where the owner imported the video in the first place, and beside
        // Retrieval because it is a retrieval-confidence question. Standalone
        // options — see the mxchat_video_embed_* cases in class-ajax-handler.php.
        $video_embed_enabled   = MxChat_Utils::video_embed_enabled();
        $video_embed_threshold = (int) round(MxChat_Utils::video_embed_threshold() * 100);
        $mxchat_core_options   = get_option('mxchat_options', array());
        $site_threshold        = isset($mxchat_core_options['similarity_threshold'])
            ? (int) $mxchat_core_options['similarity_threshold']
            : 35;
        ?>
        <div class="mxch-card">
            <div class="mxch-card-header">
                <h2 class="mxch-card-title"><?php esc_html_e('Video Cards', 'mxchat'); ?></h2>
            </div>
            <div class="mxch-card-body mxchat-autosave-section">
                <div class="mxch-field" style="margin-bottom: 20px; padding-bottom: 20px; border-bottom: 1px solid var(--mxch-card-border);">
                    <div style="display: flex; align-items: center; gap: 12px;">
                        <label class="mxchat-toggle-switch">
                            <input type="checkbox" name="mxchat_video_embed_enabled" id="mxchat_video_embed_enabled" class="mxchat-autosave-field" value="on" <?php checked($video_embed_enabled, true); ?>>
                            <span class="mxchat-toggle-slider"></span>
                        </label>
                        <span style="font-weight: 500;"><?php esc_html_e('Show a video card when a YouTube source answers the question', 'mxchat'); ?></span>
                    </div>
                    <p class="mxch-field-description" style="margin-top: 8px;"><?php esc_html_e('Adds a click-to-play card beneath the reply when the answer came from a YouTube video you imported. Turn this off to stop video cards entirely without removing the videos from your knowledge base.', 'mxchat'); ?></p>
                </div>

                <div class="mxch-field" id="mxchat-video-embed-threshold-field" style="<?php echo $video_embed_enabled ? '' : 'display: none;'; ?>">
                    <label class="mxch-field-label" for="mxchat_video_embed_threshold"><?php esc_html_e('Video Card Match Threshold (%)', 'mxchat'); ?></label>
                    <?php // Slider matching the site-wide Similarity Threshold exactly
                          // (plan 7afd54): same .slider-container / .range-slider /
                          // .range-value markup; the shared admin JS live-updates the
                          // <id>_value span on input and autosaves on change (once per
                          // drag release, so no request storm). Range/default/clamp
                          // unchanged — presentation only. ?>
                    <div class="slider-container">
                        <input type="range" name="mxchat_video_embed_threshold" id="mxchat_video_embed_threshold" class="range-slider mxchat-autosave-field" value="<?php echo esc_attr($video_embed_threshold); ?>" min="20" max="95" step="1">
                        <span id="mxchat_video_embed_threshold_value" class="range-value"><?php echo esc_html((int) $video_embed_threshold); ?></span>
                    </div>
                    <p class="mxch-field-description"><?php
                        /* translators: %d is the site-wide Similarity Threshold percentage. */
                        printf(esc_html__('How closely the video must match the question before its card is shown. Higher means fewer, more relevant cards. This is separate from the site-wide Similarity Threshold (currently %d%%), which decides what the AI reads — a video is worth reading from at a lower score than it is worth putting on screen.', 'mxchat'), (int) $site_threshold);
                    ?></p>
                    <p class="mxch-field-hint"><?php esc_html_e('Range 20-95. Raise this if visitors are shown videos unrelated to what they asked; lower it if a video that clearly answers the question is not appearing. The right number depends on your embedding model: older models such as text-embedding-ada-002 score even unrelated content around 70%, so those sites usually need 80 or higher before this has any effect. The Transcripts sources panel shows the match percentage of each source, which is the number to compare against.', 'mxchat'); ?></p>
                </div>
            </div>
        </div>
    </div>
    <?php
}

/**
 * Render Role Restrictions Section
 */
function mxchat_render_role_restrictions_section($knowledge_manager) {
    // Same source as the per-entry dropdown, so the two selectors cannot drift
    // and both offer the site's custom roles (plan 6ab002). This screen used to
    // hold its own hardcoded copy of the five built-ins.
    $role_options = (is_object($knowledge_manager) && method_exists($knowledge_manager, 'mxchat_get_role_options'))
        ? $knowledge_manager->mxchat_get_role_options()
        : array(
            'public'    => __('Public (Everyone)', 'mxchat'),
            'logged_in' => __('Logged In Users', 'mxchat'),
        );
    ?>
    <div id="role-restrictions" class="mxch-section">
        <div class="mxch-content-header">
            <h1 class="mxch-content-title"><?php esc_html_e('Role-Based Content Restrictions', 'mxchat'); ?></h1>
            <p class="mxch-content-subtitle"><?php esc_html_e('Automatically restrict tagged posts by role. Pages and untagged content are restricted per entry in the Knowledge list.', 'mxchat'); ?></p>
        </div>

        <div class="mxch-card">
            <div class="mxch-card-body">
                <div class="mxch-notice mxch-notice-info" style="margin-bottom: 20px;">
                    <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                    <span><strong><?php esc_html_e('How it works:', 'mxchat'); ?></strong> <?php esc_html_e('Add a tag below and select which role should have access. Content with that tag will be restricted to that role level. Tags apply to posts — pages and other content have no tags, so restrict those from the role dropdown on the entry itself in the Knowledge list. Any role on this site can be chosen, including custom ones.', 'mxchat'); ?></span>
                </div>

                <h4 style="margin: 0 0 16px 0;"><?php esc_html_e('Add Tag-Role Mapping', 'mxchat'); ?></h4>
                <div style="display: flex; gap: 15px; align-items: flex-end; flex-wrap: wrap; margin-bottom: 24px;">
                    <div class="mxch-field" style="flex: 1; min-width: 200px; margin-bottom: 0;">
                        <label class="mxch-field-label" for="mxchat-tag-input"><?php esc_html_e('Tag (name or slug)', 'mxchat'); ?></label>
                        <input type="text" id="mxchat-tag-input" class="mxch-input" placeholder="<?php esc_attr_e('e.g., Premium Content or premium-content', 'mxchat'); ?>">
                        <span class="mxch-field-hint"><?php esc_html_e('Enter an existing post tag by its display name or its slug.', 'mxchat'); ?></span>
                    </div>
                    <div class="mxch-field" style="flex: 1; min-width: 200px; margin-bottom: 0;">
                        <label class="mxch-field-label" for="mxchat-role-select"><?php esc_html_e('Required Role', 'mxchat'); ?></label>
                        <select id="mxchat-role-select" class="mxch-select">
                            <?php foreach ($role_options as $role_key => $role_label) : ?>
                                <option value="<?php echo esc_attr($role_key); ?>"><?php echo esc_html($role_label); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="button" id="mxchat-add-tag-role" class="mxch-btn mxch-btn-primary">
                        <span class="dashicons dashicons-plus-alt" style="font-size: 16px;"></span>
                        <?php esc_html_e('Add Mapping', 'mxchat'); ?>
                    </button>
                </div>

                <h4 style="margin: 24px 0 16px 0;"><?php esc_html_e('Current Tag-Role Mappings', 'mxchat'); ?></h4>
                <div id="mxchat-mappings-container">
                    <div class="mxchat-loading-mappings" style="text-align: center; padding: 20px; color: var(--mxch-text-muted);">
                        <?php esc_html_e('Loading mappings...', 'mxchat'); ?>
                    </div>
                </div>
                <div id="mxchat-no-mappings" style="display: none; text-align: center; padding: 40px; color: var(--mxch-text-muted);">
                    <span class="dashicons dashicons-tag" style="font-size: 48px; opacity: 0.3;"></span>
                    <p><?php esc_html_e('No tag-role mappings yet. Add your first mapping above.', 'mxchat'); ?></p>
                </div>

                <div style="margin-top: 30px; padding-top: 24px; border-top: 1px solid var(--mxch-card-border);">
                    <h4 style="margin: 0 0 12px 0;"><?php esc_html_e('Bulk Update Existing Content', 'mxchat'); ?></h4>
                    <p class="mxch-field-description" style="margin-bottom: 16px;"><?php esc_html_e('Apply role restrictions to all existing content that has the mapped tags.', 'mxchat'); ?></p>
                    <button type="button" id="mxchat-bulk-update-roles" class="mxch-btn mxch-btn-secondary">
                        <span class="dashicons dashicons-update" style="font-size: 16px;"></span>
                        <?php esc_html_e('Update All Existing Content', 'mxchat'); ?>
                    </button>
                    <div id="mxchat-bulk-update-progress" style="display: none; margin-top: 15px;">
                        <div style="height: 8px; background: #e2e8f0; border-radius: 4px; overflow: hidden;">
                            <div class="mxchat-progress-fill" style="height: 100%; background: var(--mxch-primary); width: 0%; transition: width 0.3s;"></div>
                        </div>
                        <p class="mxchat-progress-text" style="margin-top: 10px; color: var(--mxch-text-secondary);"><?php esc_html_e('Processing...', 'mxchat'); ?></p>
                    </div>
                    <div id="mxchat-bulk-update-result" style="display: none; margin-top: 15px;"></div>
                </div>
            </div>
        </div>
    </div>
    <?php
}

/**
 * Render ACF Fields Section
 */
function mxchat_render_acf_fields_section($knowledge_manager) {
    $excluded_fields = get_option('mxchat_acf_excluded_fields', array());
    if (!is_array($excluded_fields)) {
        $excluded_fields = array();
    }
    ?>
    <div id="acf-fields" class="mxch-section">
        <div class="mxch-content-header">
            <h1 class="mxch-content-title"><?php esc_html_e('ACF Field Settings', 'mxchat'); ?></h1>
            <p class="mxch-content-subtitle"><?php esc_html_e('Control which Advanced Custom Fields are included in knowledge base embeddings.', 'mxchat'); ?></p>
        </div>

        <div class="mxch-card">
            <div class="mxch-card-body mxchat-autosave-section">
                <?php
                // Install-level ACF→PDF import extraction (plan 11720c) — moved
                // here from a per-import checkbox in the content-selector modal.
                // Default OFF, matching its own "recommended only if…" guidance.
                ?>
                <div class="mxch-field" style="margin-bottom: 20px; padding-bottom: 20px; border-bottom: 1px solid var(--mxch-card-border);">
                    <div style="display: flex; align-items: center; gap: 12px;">
                        <label class="mxchat-toggle-switch">
                            <input type="checkbox" name="mxchat_acf_pdf_extraction" id="mxchat_acf_pdf_extraction" class="mxchat-autosave-field" value="on" <?php checked(get_option('mxchat_acf_pdf_extraction', '0'), '1'); ?>>
                            <span class="mxchat-toggle-slider"></span>
                        </label>
                        <span style="font-weight: 500;"><?php esc_html_e('Extract text from PDFs linked in ACF File/Image fields during imports', 'mxchat'); ?></span>
                    </div>
                    <p class="mxch-field-description" style="margin-top: 8px;"><?php esc_html_e('Applies to WordPress Content imports. Adds 200-500ms per post and ~30 KB to each knowledge base entry. Recommended only if your ACF setup uses PDF attachments for primary content. Editor-save extraction has its own toggle under Auto-Sync.', 'mxchat'); ?></p>
                </div>
                <?php if (!function_exists('acf_get_field_groups')): ?>
                    <div class="mxch-notice mxch-notice-info">
                        <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                        <span><?php esc_html_e('Advanced Custom Fields (ACF) plugin is not detected. Install and activate ACF to use this feature.', 'mxchat'); ?></span>
                    </div>
                <?php else:
                    $all_acf_fields = $knowledge_manager->mxchat_get_all_acf_fields();

                    if (empty($all_acf_fields)): ?>
                        <div class="mxch-notice mxch-notice-info">
                            <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                            <span><?php esc_html_e('No ACF field groups found. Create field groups in ACF to control which fields are included in embeddings.', 'mxchat'); ?></span>
                        </div>
                    <?php else: ?>
                        <div class="mxch-notice mxch-notice-info" style="margin-bottom: 20px;">
                            <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                            <span><?php esc_html_e('Toggle fields ON to include them in knowledge base embeddings. Toggle OFF to exclude sensitive or irrelevant fields. Exclusions apply everywhere a field appears — ACF location rules (post types, templates) do not scope this list.', 'mxchat'); ?></span>
                        </div>

                        <?php foreach ($all_acf_fields as $group_key => $group):
                            $fields = $group['fields'];
                            // Group toggle state derives from the per-field state —
                            // never stored on its own (plan bf57e0).
                            $excluded_count = 0;
                            foreach ($fields as $field) {
                                if (in_array($field['key'], $excluded_fields, true) || in_array($field['name'], $excluded_fields, true)) {
                                    $excluded_count++;
                                }
                            }
                            $group_all_included = ($excluded_count === 0);
                            $group_partial = ($excluded_count > 0 && $excluded_count < count($fields));
                        ?>
                            <div class="mxchat-acf-field-group" style="margin-bottom: 24px;" data-mxchat-acf-group="<?php echo esc_attr($group_key); ?>">
                                <div style="display: flex; align-items: center; justify-content: space-between; margin: 0 0 12px 0;">
                                    <h4 style="margin: 0; color: var(--mxch-text-primary); font-weight: 600;">
                                        <?php echo esc_html($group['title']); ?>
                                    </h4>
                                    <label class="mxchat-toggle-switch" title="<?php esc_attr_e('Include or exclude every field in this group', 'mxchat'); ?>">
                                        <input type="checkbox"
                                               class="mxchat-acf-group-toggle"
                                               data-group-key="<?php echo esc_attr($group_key); ?>"
                                               data-nonce="<?php echo wp_create_nonce('mxchat_prompts_setting_nonce'); ?>"
                                               <?php if ($group_partial): ?>data-indeterminate="1"<?php endif; ?>
                                               <?php checked($group_all_included, true); ?>>
                                        <span class="mxchat-toggle-slider"></span>
                                    </label>
                                </div>
                                <div style="background: #f8fafc; border-radius: var(--mxch-radius-md); padding: 16px;">
                                    <?php foreach ($fields as $field):
                                        // Toggles identify fields by ACF field KEY — names are shared
                                        // across groups and collide (plan 30e81f). Legacy name entries
                                        // (group inactive at migration time) still count as excluded.
                                        $is_enabled = !in_array($field['key'], $excluded_fields, true) && !in_array($field['name'], $excluded_fields, true);
                                    ?>
                                        <div style="display: flex; align-items: center; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #e2e8f0;">
                                            <div>
                                                <span style="font-weight: 500;"><?php echo esc_html($field['label']); ?></span>
                                                <span style="color: var(--mxch-text-muted); font-size: 12px; margin-left: 8px;">(<?php echo esc_html($field['name']); ?>)</span>
                                                <span style="color: var(--mxch-text-muted); font-size: 11px; margin-left: 8px; background: #e2e8f0; padding: 2px 6px; border-radius: 4px;"><?php echo esc_html($field['type']); ?></span>
                                            </div>
                                            <label class="mxchat-toggle-switch">
                                                <input type="checkbox"
                                                       name="mxchat_acf_field_<?php echo esc_attr($field['key']); ?>"
                                                       class="mxchat-autosave-field"
                                                       value="on"
                                                       data-nonce="<?php echo wp_create_nonce('mxchat_prompts_setting_nonce'); ?>"
                                                       <?php checked($is_enabled, true); ?>>
                                                <span class="mxchat-toggle-slider"></span>
                                            </label>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php
}

/**
 * Render Custom Meta Section
 */
function mxchat_render_custom_meta_section() {
    $whitelist = get_option('mxchat_custom_meta_whitelist', '');
    ?>
    <div id="custom-meta" class="mxch-section">
        <div class="mxch-content-header">
            <h1 class="mxch-content-title"><?php esc_html_e('Custom Post Meta', 'mxchat'); ?></h1>
            <p class="mxch-content-subtitle"><?php esc_html_e('Include custom post meta fields (non-ACF) in knowledge base embeddings.', 'mxchat'); ?></p>
        </div>

        <div class="mxch-card">
            <div class="mxch-card-body mxchat-autosave-section">
                <div class="mxch-notice mxch-notice-info" style="margin-bottom: 20px;">
                    <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                    <span><?php esc_html_e('Enter post meta keys to include in embeddings. This is useful for OptionTree fields, theme meta boxes, or any custom post meta that is not managed by ACF.', 'mxchat'); ?></span>
                </div>

                <!-- Meta-key discovery scanner (plan-mxchat-20260709-fe8e4e): mirror the ACF picker's
                     discover-for-you UX for non-ACF meta, so owners click keys instead of typing them blind. -->
                <div class="mxch-field mxchat-meta-scan">
                    <label class="mxch-field-label"><?php esc_html_e('Discover meta keys', 'mxchat'); ?></label>
                    <p class="mxch-field-description" style="margin-top: 0;">
                        <?php esc_html_e('Scan your published content for custom meta keys, then click any you want to include. This gives non-ACF meta the same discover-and-click experience as the ACF picker.', 'mxchat'); ?>
                    </p>
                    <div class="mxchat-meta-scan-controls">
                        <button type="button" id="mxchat-scan-meta-btn" class="mxch-btn mxch-btn-secondary" data-nonce="<?php echo esc_attr(wp_create_nonce('mxchat_prompts_setting_nonce')); ?>">
                            <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                            <span class="mxchat-scan-label"><?php esc_html_e('Scan my content for meta keys', 'mxchat'); ?></span>
                        </button>
                        <label class="mxchat-meta-scan-internal">
                            <input type="checkbox" id="mxchat-scan-internal">
                            <?php esc_html_e('Include internal keys (underscore-prefixed)', 'mxchat'); ?>
                        </label>
                    </div>
                    <div id="mxchat-meta-scan-results" class="mxchat-meta-scan-results" aria-live="polite"></div>
                </div>

                <div class="mxch-field">
                    <label class="mxch-field-label" for="mxchat_custom_meta_whitelist">
                        <?php esc_html_e('Meta Key Whitelist', 'mxchat'); ?>
                    </label>
                    <textarea
                        name="mxchat_custom_meta_whitelist"
                        id="mxchat_custom_meta_whitelist"
                        class="mxch-textarea mxchat-autosave-field"
                        rows="6"
                        placeholder="speaker_profession&#10;speaker_company&#10;event_location&#10;_custom_field_key"
                        data-nonce="<?php echo wp_create_nonce('mxchat_prompts_setting_nonce'); ?>"
                        style="font-family: monospace;"
                    ><?php echo esc_textarea($whitelist); ?></textarea>
                    <p class="mxch-field-description">
                        <?php esc_html_e('Enter one meta key per line. These fields will be appended to the content during embedding. Text values are added as-is; array or repeater values are flattened into a comma-separated list. Empty values are skipped.', 'mxchat'); ?>
                    </p>
                </div>

                <div style="margin-top: 20px; padding: 16px; background: #f8fafc; border-radius: var(--mxch-radius-md);">
                    <h4 style="margin: 0 0 12px 0; font-size: 14px;"><?php esc_html_e('How to find meta keys:', 'mxchat'); ?></h4>
                    <ul style="margin: 0; padding-left: 20px; color: var(--mxch-text-secondary); font-size: 13px;">
                        <li><?php esc_html_e('Check your theme documentation for meta key names', 'mxchat'); ?></li>
                        <li><?php esc_html_e('Look in the wp_postmeta database table', 'mxchat'); ?></li>
                        <li><?php esc_html_e('Use the Scan my content for meta keys button above to discover the keys on your published content automatically', 'mxchat'); ?></li>
                        <li><?php esc_html_e('Meta keys starting with underscore (_) are usually hidden/internal', 'mxchat'); ?></li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
    <?php
}

/**
 * Render Pinecone Section
 */
function mxchat_render_pinecone_section() {
    $pinecone_options = get_option('mxchat_pinecone_addon_options', array());
    $use_pinecone = $pinecone_options['mxchat_use_pinecone'] ?? '0';
    ?>
    <div id="pinecone" class="mxch-section">
        <div class="mxch-content-header">
            <h1 class="mxch-content-title"><?php esc_html_e('Pinecone Vector Database', 'mxchat'); ?></h1>
            <p class="mxch-content-subtitle"><?php esc_html_e('Configure Pinecone for enhanced search performance with larger knowledge bases.', 'mxchat'); ?></p>
        </div>

        <div class="mxch-card">
            <div class="mxch-card-body">
                <div class="mxch-notice mxch-notice-info" style="margin-bottom: 20px;">
                    <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                    <span><strong><?php esc_html_e('Pinecone is optional.', 'mxchat'); ?></strong> <?php esc_html_e('MxChat works without it. When enabled, content is stored in Pinecone for faster similarity searches.', 'mxchat'); ?></span>
                </div>

                <form method="post" action="options.php">
                    <?php settings_fields('mxchat_pinecone_addon_options'); ?>

                    <div class="mxch-field">
                        <div style="display: flex; align-items: center; gap: 12px; margin-bottom: 20px;">
                            <label class="mxchat-toggle-switch">
                                <input type="checkbox" name="mxchat_pinecone_addon_options[mxchat_use_pinecone]" value="1" <?php checked($use_pinecone, '1'); ?>>
                                <span class="mxchat-toggle-slider"></span>
                            </label>
                            <span style="font-weight: 500;"><?php esc_html_e('Enable Pinecone Database', 'mxchat'); ?></span>
                        </div>
                    </div>

                    <div class="mxchat-pinecone-settings" <?php echo $use_pinecone ? '' : 'style="display: none;"'; ?>>
                        <?php if ($use_pinecone) : ?>
                            <div class="mxch-notice mxch-notice-success" style="margin-bottom: 20px;">
                                <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                                <span><?php esc_html_e('Pinecone is enabled. All new knowledge base content will be stored in Pinecone.', 'mxchat'); ?></span>
                            </div>
                        <?php endif; ?>

                        <div class="mxch-field">
                            <label class="mxch-field-label" for="mxchat_pinecone_api_key">
                                <?php esc_html_e('Pinecone API Key', 'mxchat'); ?> <span class="mxch-field-label-required">*</span>
                            </label>
                            <input type="password" id="mxchat_pinecone_api_key" name="mxchat_pinecone_addon_options[mxchat_pinecone_api_key]" value="<?php echo esc_attr($pinecone_options['mxchat_pinecone_api_key'] ?? ''); ?>" class="mxch-input" placeholder="pcsk_...">
                            <p class="mxch-field-description">
                                <?php esc_html_e('Found in your Pinecone dashboard under API Keys.', 'mxchat'); ?>
                                <a href="https://app.pinecone.io/" target="_blank"><?php esc_html_e('Open Pinecone Dashboard', 'mxchat'); ?></a>
                            </p>
                        </div>

                        <?php
                        // Index type (plan 362c31): the classic vector index (default) or a
                        // document index with full-text search. Same key, host and namespace.
                        $pc_index_type    = (($pinecone_options['mxchat_pinecone_index_type'] ?? 'vector') === 'document') ? 'document' : 'vector';
                        $pc_docs_cloud    = $pinecone_options['mxchat_pinecone_docs_cloud'] ?? 'aws';
                        $pc_docs_region   = $pinecone_options['mxchat_pinecone_docs_region'] ?? 'us-east-1';
                        $pc_docs_lang     = $pinecone_options['mxchat_pinecone_docs_language'] ?? 'en';
                        $pc_verified      = $pinecone_options['mxchat_pinecone_docs_verified_host'] ?? '';
                        $pc_vector_host   = $pinecone_options['mxchat_pinecone_vector_host'] ?? '';
                        $pc_current_host  = $pinecone_options['mxchat_pinecone_host'] ?? '';
                        $pc_docs_class    = class_exists('MxChat_Pinecone_Documents');
                        $pc_expected_dim  = $pc_docs_class ? MxChat_Pinecone_Documents::expected_dimension() : 1536;
                        $pc_migration     = $pc_docs_class ? MxChat_Pinecone_Documents::migration_get() : array();
                        $pc_host_verified = ($pc_current_host !== '' && strtolower(trim($pc_current_host, '/')) === strtolower($pc_verified));
                        $pc_clouds        = $pc_docs_class ? MxChat_Pinecone_Documents::clouds() : array('aws' => 'AWS');
                        $pc_languages     = $pc_docs_class ? MxChat_Pinecone_Documents::languages() : array('en' => 'English');
                        ?>
                        <div class="mxch-field" id="mxchat-pinecone-index-type-field">
                            <span class="mxch-field-label"><?php esc_html_e('Index type', 'mxchat'); ?></span>
                            <div style="display: flex; flex-direction: column; gap: 6px; margin-top: 8px;">
                                <label style="display: flex; align-items: baseline; gap: 8px; cursor: pointer;">
                                    <input type="radio" name="mxchat_pinecone_addon_options[mxchat_pinecone_index_type]" class="mxchat-pinecone-index-type" value="vector" <?php checked($pc_index_type, 'vector'); ?>>
                                    <span>
                                        <strong><?php esc_html_e('Vector index (current)', 'mxchat'); ?></strong>
                                        <span class="mxch-field-description" style="display: block; margin: 2px 0 0;"><?php esc_html_e('The classic Pinecone index. Nothing changes for existing setups.', 'mxchat'); ?></span>
                                    </span>
                                </label>
                                <label style="display: flex; align-items: baseline; gap: 8px; cursor: pointer;">
                                    <input type="radio" name="mxchat_pinecone_addon_options[mxchat_pinecone_index_type]" class="mxchat-pinecone-index-type" value="document" <?php checked($pc_index_type, 'document'); ?>>
                                    <span>
                                        <strong><?php esc_html_e('Document index with full-text search (new)', 'mxchat'); ?></strong>
                                        <span class="mxch-field-description" style="display: block; margin: 2px 0 0;"><?php esc_html_e('A Pinecone document index keeps a keyword index of your content next to the vectors, so questions with part numbers, SKUs and codes find the exact record. It is a new index: create one below and copy your existing index into it, no re-embedding needed. Turn on the Hybrid keyword boost under Retrieval to use it.', 'mxchat'); ?></span>
                                    </span>
                                </label>
                            </div>
                        </div>
                        <script type="application/json" id="mxchat-pinecone-docs-state"><?php echo wp_json_encode(array(
                            'verified_host' => $pc_verified,
                            'expected_dimension' => (int) $pc_expected_dim,
                            // 47c61f: the status notice's two texts, so the page can
                            // keep it in step with the host typed in the field.
                            'status_checked'   => __('Document index checked: %1$s (%2$d dimensions).', 'mxchat'),
                            'status_unchecked' => __('Not checked yet. Create a document index below, or enter its host above and click Check index. The index type only saves once the host has been checked.', 'mxchat'),
                            'migration' => $pc_migration,
                            // 3e83e4: what the LIVE chatbot is on right now, so the
                            // page can tell a copy-in-progress from a switch.
                            'index_type' => $pc_index_type,
                            'stored_host' => strtolower(trim((string) $pc_current_host, '/')),
                            'stored_index' => (string) ($pinecone_options['mxchat_pinecone_index'] ?? ''),
                        )); ?></script>

                        <div class="mxch-field">
                            <label class="mxch-field-label" for="mxchat_pinecone_environment"><?php esc_html_e('Region', 'mxchat'); ?></label>
                            <input type="text" id="mxchat_pinecone_environment" name="mxchat_pinecone_addon_options[mxchat_pinecone_environment]" value="<?php echo esc_attr($pinecone_options['mxchat_pinecone_environment'] ?? ''); ?>" class="mxch-input" placeholder="e.g., gcp-starter">
                            <p class="mxch-field-description"><?php esc_html_e('Your Pinecone environment/region (e.g., gcp-starter, us-west1-gcp)', 'mxchat'); ?></p>
                        </div>

                        <div class="mxch-field">
                            <label class="mxch-field-label" for="mxchat_pinecone_index">
                                <?php esc_html_e('Index Name', 'mxchat'); ?> <span class="mxch-field-label-required">*</span>
                            </label>
                            <input type="text" id="mxchat_pinecone_index" name="mxchat_pinecone_addon_options[mxchat_pinecone_index]" value="<?php echo esc_attr($pinecone_options['mxchat_pinecone_index'] ?? ''); ?>" class="mxch-input" placeholder="e.g., my-wordpress-vectors">
                            <p class="mxch-field-description"><?php esc_html_e('The name of your Pinecone index. Must be created in your Pinecone dashboard first.', 'mxchat'); ?></p>
                        </div>

                        <div class="mxch-field">
                            <label class="mxch-field-label" for="mxchat_pinecone_host">
                                <?php esc_html_e('Pinecone Host', 'mxchat'); ?> <span class="mxch-field-label-required">*</span>
                            </label>
                            <input type="text" id="mxchat_pinecone_host" name="mxchat_pinecone_addon_options[mxchat_pinecone_host]" value="<?php echo esc_attr($pinecone_options['mxchat_pinecone_host'] ?? ''); ?>" class="mxch-input" placeholder="e.g., my-index-xyz123.svc.pinecone.io">
                            <p class="mxch-field-description"><?php esc_html_e('The hostname from your Pinecone index URL (exclude https://). Found in index details.', 'mxchat'); ?></p>
                        </div>

                        <div class="mxchat-pinecone-docs-settings" <?php echo $pc_index_type === 'document' ? '' : 'style="display: none;"'; ?>>
                            <div class="mxch-notice <?php echo $pc_host_verified ? 'mxch-notice-success' : 'mxch-notice-warning'; ?>" id="mxchat-pinecone-docs-status" style="margin-bottom: 20px;">
                                <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                                <span id="mxchat-pinecone-docs-status-text"><?php
                                    if ($pc_host_verified) {
                                        printf(esc_html__('Document index checked: %1$s (%2$d dimensions).', 'mxchat'), esc_html($pc_verified), (int) $pc_expected_dim);
                                    } else {
                                        esc_html_e('Not checked yet. Create a document index below, or enter its host above and click Check index. The index type only saves once the host has been checked.', 'mxchat');
                                    }
                                ?></span>
                            </div>

                            <div class="mxch-field">
                                <label class="mxch-field-label" for="mxchat_pinecone_docs_cloud"><?php esc_html_e('Cloud and region for a new index', 'mxchat'); ?></label>
                                <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                                    <select id="mxchat_pinecone_docs_cloud" name="mxchat_pinecone_addon_options[mxchat_pinecone_docs_cloud]" class="mxch-select" style="max-width: 160px;">
                                        <?php foreach ($pc_clouds as $pc_cloud_key => $pc_cloud_label) : ?>
                                            <option value="<?php echo esc_attr($pc_cloud_key); ?>" <?php selected($pc_docs_cloud, $pc_cloud_key); ?>><?php echo esc_html($pc_cloud_label); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <input type="text" id="mxchat_pinecone_docs_region" name="mxchat_pinecone_addon_options[mxchat_pinecone_docs_region]" value="<?php echo esc_attr($pc_docs_region); ?>" class="mxch-input" style="max-width: 220px;" placeholder="us-east-1">
                                    <select id="mxchat_pinecone_docs_language" name="mxchat_pinecone_addon_options[mxchat_pinecone_docs_language]" class="mxch-select" style="max-width: 200px;">
                                        <?php foreach ($pc_languages as $pc_lang_key => $pc_lang_label) : ?>
                                            <option value="<?php echo esc_attr($pc_lang_key); ?>" <?php selected($pc_docs_lang, $pc_lang_key); ?>><?php echo esc_html($pc_lang_label); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <p class="mxch-field-description"><?php printf(esc_html__('Create index for me makes a new document index named after the Index Name field (a free name ending in -docs is suggested when you switch to this type), sized for your embedding model (%d dimensions, cosine), with full-text search on the content in the chosen language, then fills in the host. Check index confirms the host above points at a document index MxChat can use. Neither moves your chatbot — that happens when you save.', 'mxchat'), (int) $pc_expected_dim); ?></p>
                            </div>

                            <div class="mxch-field" style="display: flex; gap: 8px; flex-wrap: wrap;">
                                <button type="button" class="mxch-btn mxch-btn-secondary" id="mxchat-pinecone-docs-create"><?php esc_html_e('Create index for me', 'mxchat'); ?></button>
                                <button type="button" class="mxch-btn mxch-btn-secondary" id="mxchat-pinecone-docs-check"><?php esc_html_e('Check index', 'mxchat'); ?></button>
                            </div>
                            <div id="mxchat-pinecone-docs-result" style="display: none;"></div>
                            <p class="mxch-field-hint" id="mxchat-pinecone-docs-gate" style="display: none;"><?php esc_html_e('Check the document index host before saving.', 'mxchat'); ?></p>
                            <div class="mxch-field" id="mxchat-pinecone-docs-switch-gate" style="display: none;">
                                <p class="mxch-field-hint" id="mxchat-pinecone-docs-switch-gate-text"></p>
                                <label class="mxch-field-hint" style="display: flex; align-items: center; gap: 8px; cursor: pointer;">
                                    <input type="checkbox" id="mxchat_pinecone_docs_switch_anyway" name="mxchat_pinecone_addon_options[mxchat_pinecone_docs_switch_anyway]" value="1">
                                    <span><?php esc_html_e('Switch anyway — point the chatbot at the document index now and copy the rest afterwards', 'mxchat'); ?></span>
                                </label>
                            </div>

                            <div class="mxch-field" style="margin-top: 20px;">
                                <label class="mxch-field-label" for="mxchat_pinecone_vector_host"><?php esc_html_e('Copy from vector index host', 'mxchat'); ?></label>
                                <input type="text" id="mxchat_pinecone_vector_host" name="mxchat_pinecone_addon_options[mxchat_pinecone_vector_host]" value="<?php echo esc_attr($pc_vector_host); ?>" class="mxch-input" placeholder="my-index-xyz123.svc.pinecone.io">
                                <p class="mxch-field-description"><?php esc_html_e('Migrate copies every record of that index into the document index above — text, vector and metadata, same ids — with no embedding calls. It runs while your chatbot keeps answering from the vector index; save the Pinecone settings afterwards to switch. Safe to run again: records already copied are simply replaced, and an interrupted copy continues where it stopped. Both indexes must use the same embedding dimension.', 'mxchat'); ?></p>
                            </div>
                            <div class="mxch-field" style="display: flex; gap: 12px; align-items: center; flex-wrap: wrap;">
                                <button type="button" class="mxch-btn mxch-btn-secondary" id="mxchat-pinecone-docs-migrate"><?php esc_html_e('Migrate', 'mxchat'); ?></button>
                                <?php /* e50d2e: offered only when the source index holds records in more than one namespace (the JS shows it from the start response). No name attribute — it is not a saved setting. */ ?>
                                <label class="mxch-toggle" id="mxchat-pinecone-docs-all-namespaces" style="display: none;" title="<?php esc_attr_e('Copy the records of every namespace of the vector index, each into the same-named namespace of the document index, in one run.', 'mxchat'); ?>">
                                    <input type="checkbox" class="mxch-toggle-input" id="mxchat_pinecone_docs_all_namespaces" value="1">
                                    <span class="mxch-toggle-switch"></span>
                                    <span class="mxch-toggle-label"><?php esc_html_e('Copy every namespace', 'mxchat'); ?></span>
                                </label>
                                <span id="mxchat-pinecone-docs-migrate-counts" class="mxch-field-description"></span>
                            </div>
                            <div id="mxchat-pinecone-docs-migrate-progress" style="display: none; margin-bottom: 16px;">
                                <div class="mxch-progress-bar"><div class="mxch-progress-bar-fill" style="width: 0%;"></div></div>
                                <div class="mxch-progress-label"></div>
                            </div>

                            <div class="mxch-field" id="mxchat-pinecone-docs-delete-old" style="display: none;">
                                <label class="mxch-field-label" for="mxchat_pinecone_docs_delete_confirm"><?php esc_html_e('Delete old index', 'mxchat'); ?></label>
                                <p class="mxch-field-description"><?php esc_html_e('Available once the copy count matches. Type the old index name to confirm. This deletes the whole vector index at Pinecone and cannot be undone.', 'mxchat'); ?></p>
                                <div style="display: flex; gap: 8px; flex-wrap: wrap;">
                                    <input type="text" id="mxchat_pinecone_docs_delete_confirm" class="mxch-input" style="max-width: 320px;" placeholder="<?php esc_attr_e('old index name', 'mxchat'); ?>" autocomplete="off">
                                    <button type="button" class="mxch-btn mxch-btn-danger" id="mxchat-pinecone-docs-delete-old-btn"><?php esc_html_e('Delete old index', 'mxchat'); ?></button>
                                </div>
                            </div>
                        </div>

                        <div class="mxch-field">
                            <label class="mxch-field-label" for="mxchat_pinecone_top_k">
                                <?php esc_html_e('Results Per Query (topK)', 'mxchat'); ?>
                            </label>
                            <input type="number" id="mxchat_pinecone_top_k" name="mxchat_pinecone_addon_options[mxchat_pinecone_top_k]" value="<?php echo esc_attr($pinecone_options['mxchat_pinecone_top_k'] ?? '50'); ?>" class="mxch-input" min="1" max="1000" step="1" placeholder="50">
                            <p class="mxch-field-description"><?php esc_html_e('How many candidate matches each Pinecone query requests (1-1000, default 50). Higher values improve grouping of chunked content at the cost of slightly larger responses.', 'mxchat'); ?></p>
                        </div>
                    </div>

                    <?php submit_button(__('Save Pinecone Settings', 'mxchat'), 'primary', 'submit', true, array('class' => 'mxch-btn mxch-btn-primary')); ?>
                </form>
            </div>
        </div>
    </div>
    <?php
}

/**
 * Render OpenAI Vector Store Section
 */
function mxchat_render_openai_vectorstore_section() {
    $vectorstore_options = get_option('mxchat_openai_vectorstore_options', array());
    $use_vectorstore = $vectorstore_options['mxchat_use_openai_vectorstore'] ?? '0';
    $vectorstore_ids = $vectorstore_options['mxchat_vectorstore_ids'] ?? '';
    $max_results = $vectorstore_options['mxchat_vectorstore_max_results'] ?? 5;
    $sync_enabled = $vectorstore_options['mxchat_vectorstore_sync_enabled'] ?? '0';
    $sync_store_id = $vectorstore_options['mxchat_vectorstore_sync_store_id'] ?? '';
    $sync_config = class_exists('MxChat_Vectorstore_Manager') ? MxChat_Vectorstore_Manager::get_sync_config('default') : array('enabled' => false, 'store_id' => '');
    $mapped_count = class_exists('MxChat_Vectorstore_Manager') ? MxChat_Vectorstore_Manager::mapped_file_count() : 0;

    // Get current chat model to check compatibility
    $mxchat_options = get_option('mxchat_options', array());
    $current_model = $mxchat_options['model'] ?? 'gpt-5.6-sol';
    $is_openai_model = preg_match('/^(gpt-|o1-|o3-)/', $current_model);
    ?>
    <div id="openai-vectorstore" class="mxch-section">
        <div class="mxch-content-header">
            <h1 class="mxch-content-title"><?php esc_html_e('OpenAI Vector Store', 'mxchat'); ?></h1>
            <p class="mxch-content-subtitle"><?php esc_html_e('Use OpenAI\'s hosted vector database for knowledge retrieval. Your documents are stored and searched directly on OpenAI\'s platform.', 'mxchat'); ?></p>
        </div>

        <div class="mxch-card">
            <div class="mxch-card-body">
                <div class="mxch-notice mxch-notice-info" style="margin-bottom: 20px;">
                    <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>
                    <span><strong><?php esc_html_e('Requires OpenAI Chat Model.', 'mxchat'); ?></strong> <?php esc_html_e('Vector Store search only works with OpenAI models (gpt-5.6-sol, gpt-5.6-terra, etc.). Create Vector Stores in your OpenAI Dashboard.', 'mxchat'); ?></span>
                </div>

                <?php if (!$is_openai_model && $use_vectorstore === '1'): ?>
                <div class="mxch-notice mxch-notice-warning" style="margin-bottom: 20px;">
                    <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                    <span><strong><?php esc_html_e('Model Incompatible:', 'mxchat'); ?></strong> <?php printf(esc_html__('Your current chat model (%s) is not an OpenAI model. Vector Store search will not work until you switch to an OpenAI model.', 'mxchat'), esc_html($current_model)); ?></span>
                </div>
                <?php endif; ?>

                <form method="post" action="options.php" id="mxchat-vectorstore-form">
                    <?php settings_fields('mxchat_openai_vectorstore_options'); ?>

                    <div class="mxch-field">
                        <div style="display: flex; align-items: center; gap: 12px; margin-bottom: 20px;">
                            <label class="mxchat-toggle-switch">
                                <input type="checkbox" name="mxchat_openai_vectorstore_options[mxchat_use_openai_vectorstore]" value="1" <?php checked($use_vectorstore, '1'); ?> id="mxchat_use_openai_vectorstore">
                                <span class="mxchat-toggle-slider"></span>
                            </label>
                            <span style="font-weight: 500;"><?php esc_html_e('Enable OpenAI Vector Store', 'mxchat'); ?></span>
                        </div>
                    </div>

                    <div class="mxchat-vectorstore-settings" <?php echo $use_vectorstore === '1' ? '' : 'style="display: none;"'; ?>>
                        <?php if ($use_vectorstore === '1'): ?>
                            <div class="mxch-notice mxch-notice-success" style="margin-bottom: 20px;">
                                <svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
                                <span><?php esc_html_e('OpenAI Vector Store is enabled. Queries will search your Vector Store for relevant content.', 'mxchat'); ?></span>
                            </div>
                        <?php endif; ?>

                        <div class="mxch-field">
                            <label class="mxch-field-label" for="mxchat_vectorstore_ids">
                                <?php esc_html_e('Vector Store ID(s)', 'mxchat'); ?> <span class="mxch-field-label-required">*</span>
                            </label>
                            <input type="text" id="mxchat_vectorstore_ids" name="mxchat_openai_vectorstore_options[mxchat_vectorstore_ids]" value="<?php echo esc_attr($vectorstore_ids); ?>" class="mxch-input" placeholder="vs_abc123xyz">
                            <p class="mxch-field-description">
                                <?php esc_html_e('Enter your Vector Store ID from the OpenAI Dashboard. For multiple stores, separate with commas.', 'mxchat'); ?>
                                <a href="https://platform.openai.com/storage/vector_stores" target="_blank"><?php esc_html_e('Open OpenAI Vector Store Dashboard', 'mxchat'); ?></a>
                            </p>
                        </div>

                        <div class="mxch-field">
                            <label class="mxch-field-label" for="mxchat_vectorstore_max_results">
                                <?php esc_html_e('Max Results', 'mxchat'); ?>
                            </label>
                            <select id="mxchat_vectorstore_max_results" name="mxchat_openai_vectorstore_options[mxchat_vectorstore_max_results]" class="mxch-input" style="width: auto;">
                                <?php for ($i = 1; $i <= 10; $i++): ?>
                                    <option value="<?php echo $i; ?>" <?php selected($max_results, $i); ?>><?php echo $i; ?></option>
                                <?php endfor; ?>
                            </select>
                            <p class="mxch-field-description"><?php esc_html_e('Maximum number of content chunks to retrieve from the Vector Store.', 'mxchat'); ?></p>
                        </div>
                    </div>

                    <div class="mxch-field" style="border-top: 1px solid var(--mxch-border, #e2e4e7); padding-top: 20px; margin-top: 4px;">
                        <div style="display: flex; align-items: center; gap: 12px; margin-bottom: 8px;">
                            <label class="mxchat-toggle-switch">
                                <input type="checkbox" name="mxchat_openai_vectorstore_options[mxchat_vectorstore_sync_enabled]" value="1" <?php checked($sync_enabled, '1'); ?> id="mxchat_vectorstore_sync_enabled">
                                <span class="mxchat-toggle-slider"></span>
                            </label>
                            <span style="font-weight: 500;"><?php esc_html_e('Sync Knowledge Base to Vector Store', 'mxchat'); ?></span>
                        </div>
                        <p class="mxch-field-description" style="margin-bottom: 16px;">
                            <?php esc_html_e('Keeps your Vector Store up to date automatically: knowledge base additions, edits, and deletions are mirrored to the store (one file per entry, replaced on change). Without this, the store is frozen at whatever you uploaded manually. Role-restricted entries are never uploaded — OpenAI file search cannot filter by user role.', 'mxchat'); ?>
                        </p>

                        <label class="mxch-field-label" for="mxchat_vectorstore_sync_store_id">
                            <?php esc_html_e('Sync Target Vector Store ID', 'mxchat'); ?>
                        </label>
                        <input type="text" id="mxchat_vectorstore_sync_store_id" name="mxchat_openai_vectorstore_options[mxchat_vectorstore_sync_store_id]" value="<?php echo esc_attr($sync_store_id); ?>" class="mxch-input" placeholder="<?php echo esc_attr($sync_config['store_id'] ?: 'vs_abc123xyz'); ?>">
                        <p class="mxch-field-description">
                            <?php esc_html_e('Leave blank to use the first Vector Store ID above. Syncing writes to exactly one store.', 'mxchat'); ?>
                        </p>
                    </div>

                    <?php submit_button(__('Save Vector Store Settings', 'mxchat'), 'primary', 'submit', true, array('class' => 'mxch-btn mxch-btn-primary')); ?>
                </form>

                <?php if ($sync_config['enabled']): ?>
                <div class="mxch-field" id="mxchat-vs-import" style="border-top: 1px solid var(--mxch-border, #e2e4e7); padding-top: 20px;"
                     data-nonce="<?php echo esc_attr(wp_create_nonce('mxchat_admin_nonce')); ?>">
                    <label class="mxch-field-label"><?php esc_html_e('Import Existing Knowledge Base', 'mxchat'); ?></label>
                    <p class="mxch-field-description">
                        <?php printf(esc_html__('One-time (re-runnable) import of every knowledge base entry into the sync target store. Runs in the background via WP-Cron; safe to interrupt and resume — already-imported, unchanged entries are skipped. Currently mirrored: %s files.', 'mxchat'), '<strong id="mxchat-vs-mapped">' . esc_html(number_format_i18n($mapped_count)) . '</strong>'); ?>
                    </p>
                    <div style="display: flex; align-items: center; gap: 8px; margin: 10px 0;">
                        <button type="button" class="mxch-btn mxch-btn-secondary" id="mxchat-vs-import-start"><?php esc_html_e('Import Knowledge Base to Vector Store', 'mxchat'); ?></button>
                        <button type="button" class="mxch-btn" id="mxchat-vs-import-resume" style="display:none;"><?php esc_html_e('Resume Import', 'mxchat'); ?></button>
                        <button type="button" class="mxch-btn" id="mxchat-vs-import-cancel" style="display:none;"><?php esc_html_e('Cancel', 'mxchat'); ?></button>
                    </div>
                    <div id="mxchat-vs-import-bar" style="display:none; height: 8px; background: var(--mxch-border, #e2e4e7); border-radius: 4px; overflow: hidden; max-width: 420px;">
                        <div id="mxchat-vs-import-fill" style="height: 100%; width: 0%; background: #2271b1; transition: width .4s;"></div>
                    </div>
                    <p class="mxch-field-description" id="mxchat-vs-import-status" style="margin-top: 8px;"></p>
                </div>

                <script>
                (function() {
                    var wrap = document.getElementById('mxchat-vs-import');
                    if (!wrap) { return; }
                    var nonce = wrap.getAttribute('data-nonce');
                    var startBtn = document.getElementById('mxchat-vs-import-start');
                    var resumeBtn = document.getElementById('mxchat-vs-import-resume');
                    var cancelBtn = document.getElementById('mxchat-vs-import-cancel');
                    var bar = document.getElementById('mxchat-vs-import-bar');
                    var fill = document.getElementById('mxchat-vs-import-fill');
                    var statusEl = document.getElementById('mxchat-vs-import-status');
                    var mappedEl = document.getElementById('mxchat-vs-mapped');
                    var pollTimer = null;

                    function post(action, done) {
                        var body = 'action=' + encodeURIComponent(action) + '&nonce=' + encodeURIComponent(nonce);
                        fetch(ajaxurl, {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                            body: body
                        }).then(function(r) { return r.json(); }).then(done).catch(function() {
                            statusEl.textContent = '<?php echo esc_js(__('Request failed — check the browser console.', 'mxchat')); ?>';
                        });
                    }

                    function render(state, mapped) {
                        if (typeof mapped === 'number' && mappedEl) { mappedEl.textContent = mapped.toLocaleString(); }
                        var running = state.status === 'running';
                        startBtn.style.display = running ? 'none' : '';
                        cancelBtn.style.display = running ? '' : 'none';
                        resumeBtn.style.display = (running && state.stalled) ? '' : 'none';
                        bar.style.display = (running || state.status === 'done') ? '' : 'none';
                        var pct = state.total > 0 ? Math.min(100, Math.round(state.processed / state.total * 100)) : 0;
                        if (state.status === 'done') { pct = 100; }
                        fill.style.width = pct + '%';

                        var bits = [];
                        if (state.status === 'running') { bits.push(state.stalled ? '<?php echo esc_js(__('Import stalled (cron missed) — click Resume.', 'mxchat')); ?>' : '<?php echo esc_js(__('Importing…', 'mxchat')); ?>'); }
                        if (state.status === 'done') { bits.push('<?php echo esc_js(__('Import complete.', 'mxchat')); ?>'); }
                        if (state.status === 'cancelled') { bits.push('<?php echo esc_js(__('Import cancelled.', 'mxchat')); ?>'); }
                        if (state.status === 'error') { bits.push('<?php echo esc_js(__('Import error:', 'mxchat')); ?> ' + state.last_error); }
                        if (state.status !== 'idle') {
                            bits.push(state.processed + '/' + state.total
                                + ' — ' + state.imported + ' <?php echo esc_js(__('uploaded', 'mxchat')); ?>'
                                + ', ' + state.unchanged + ' <?php echo esc_js(__('unchanged', 'mxchat')); ?>'
                                + ', ' + state.skipped_restricted + ' <?php echo esc_js(__('skipped (role-restricted)', 'mxchat')); ?>'
                                + ', ' + state.failed + ' <?php echo esc_js(__('failed', 'mxchat')); ?>');
                            if (state.failed > 0 && state.last_error && state.status !== 'error') {
                                bits.push('<?php echo esc_js(__('Last error:', 'mxchat')); ?> ' + state.last_error);
                            }
                        }
                        statusEl.textContent = bits.join(' ');

                        if (running && !pollTimer) {
                            pollTimer = setInterval(function() {
                                post('mxchat_vectorstore_import_status', function(res) {
                                    if (res && res.success) { render(res.data.state, res.data.mapped); }
                                });
                            }, 3000);
                        } else if (!running && pollTimer) {
                            clearInterval(pollTimer);
                            pollTimer = null;
                        }
                    }

                    startBtn.addEventListener('click', function() {
                        startBtn.disabled = true;
                        statusEl.textContent = '<?php echo esc_js(__('Starting…', 'mxchat')); ?>';
                        post('mxchat_vectorstore_import_start', function(res) {
                            startBtn.disabled = false;
                            if (res && res.success) { render(res.data.state); }
                            else { statusEl.textContent = (res && res.data && res.data.message) ? res.data.message : '<?php echo esc_js(__('Could not start the import.', 'mxchat')); ?>'; }
                        });
                    });
                    resumeBtn.addEventListener('click', function() {
                        post('mxchat_vectorstore_import_resume', function(res) {
                            if (res && res.success) { render(res.data.state); }
                        });
                    });
                    cancelBtn.addEventListener('click', function() {
                        post('mxchat_vectorstore_import_cancel', function(res) {
                            if (res && res.success) { render(res.data.state); }
                        });
                    });

                    // Pick up an import already in flight when the page loads.
                    post('mxchat_vectorstore_import_status', function(res) {
                        if (res && res.success && res.data.state.status !== 'idle') { render(res.data.state, res.data.mapped); }
                    });
                })();
                </script>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php
}

/**
 * Render Content Selector Modal
 */
function mxchat_render_content_selector_modal() {
    ?>
    <div id="mxchat-kb-content-selector-modal" class="mxchat-kb-modal">
        <div class="mxchat-kb-modal-content">
            <div class="mxchat-kb-modal-header">
                <h3>
                    <?php esc_html_e('Select WordPress Content', 'mxchat'); ?><br>
                    <span class="mxchat-kb-header-note"><?php esc_html_e('(Content imported here will be tagged "In Knowledge Base")', 'mxchat'); ?></span>
                </h3>
                <span class="mxchat-kb-modal-close">&times;</span>
            </div>
            <div class="mxchat-kb-modal-filters">
                <div class="mxchat-kb-search-group">
                    <input type="text" id="mxchat-kb-content-search" placeholder="<?php esc_attr_e('Search...', 'mxchat'); ?>">
                </div>
                <div class="mxchat-kb-filter-group">
                    <select id="mxchat-kb-content-type-filter">
                        <option value="all"><?php esc_html_e('All Content Types', 'mxchat'); ?></option>
                        <option value="post"><?php esc_html_e('Posts', 'mxchat'); ?></option>
                        <option value="page"><?php esc_html_e('Pages', 'mxchat'); ?></option>
                        <?php
                        $post_types = get_post_types(array('public' => true), 'objects');
                        foreach ($post_types as $post_type) {
                            if (!in_array($post_type->name, array('post', 'page'))) {
                                echo '<option value="' . esc_attr($post_type->name) . '">' . esc_html($post_type->label) . '</option>';
                            }
                        }
                        ?>
                    </select>
                    <select id="mxchat-kb-content-status-filter">
                        <option value="publish"><?php esc_html_e('Published', 'mxchat'); ?></option>
                        <option value="draft"><?php esc_html_e('Drafts', 'mxchat'); ?></option>
                        <option value="all"><?php esc_html_e('All Statuses', 'mxchat'); ?></option>
                    </select>
                    <select id="mxchat-kb-processed-filter">
                        <option value="all"><?php esc_html_e('All Content', 'mxchat'); ?></option>
                        <option value="processed"><?php esc_html_e('In Knowledge Base', 'mxchat'); ?></option>
                        <option value="unprocessed"><?php esc_html_e('Not In Knowledge Base', 'mxchat'); ?></option>
                    </select>
                </div>
            </div>
            <?php
            // Shown only while Media is the selected type (plan 01010a). Media lists
            // just the files whose text MxChat can read; saying so here is clearer
            // than listing images and audio as rows that cannot be selected.
            ?>
            <div class="mxchat-kb-filter-note" id="mxchat-kb-media-note" hidden>
                <svg class="mxchat-kb-filter-note-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path>
                    <path d="M14 2v6h6"></path>
                </svg>
                <span><?php esc_html_e('Media lists PDF, Word, text and Markdown files — the types MxChat can read text from. Images, audio and video are not shown.', 'mxchat'); ?></span>
            </div>
            <div class="mxchat-kb-content-selection">
                <div class="mxchat-kb-selection-header">
                    <label>
                        <input type="checkbox" id="mxchat-kb-select-all">
                        <?php esc_html_e('Select All on Page', 'mxchat'); ?>
                    </label>
                    <span class="mxchat-kb-selection-count">0 <?php esc_html_e('selected', 'mxchat'); ?></span>
                    <span class="mxchat-kb-selection-hint" style="margin-left: auto; font-size: 12px; color: var(--mxch-text-muted);">
                        <span class="dashicons dashicons-info-outline" style="font-size: 14px; vertical-align: middle;"></span>
                        <?php esc_html_e('Selections persist across pages', 'mxchat'); ?>
                    </span>
                </div>
                <div class="mxchat-kb-content-list">
                    <div class="mxchat-kb-loading">
                        <span class="mxchat-kb-spinner is-active"></span>
                        <?php esc_html_e('Loading content...', 'mxchat'); ?>
                    </div>
                </div>
            </div>
            <div class="mxchat-kb-modal-footer">
                <div class="mxchat-kb-pagination"></div>
                <div class="mxchat-kb-footer-actions">
                    <button type="button" id="mxchat-kb-process-selected" class="mxchat-kb-button-primary" disabled>
                        <?php esc_html_e('Process Selected Content', 'mxchat'); ?>
                        <span class="mxchat-kb-selected-count">(0)</span>
                    </button>
                    <button type="button" class="mxchat-kb-button-secondary mxchat-kb-modal-close">
                        <?php esc_html_e('Cancel', 'mxchat'); ?>
                    </button>
                </div>
            </div>
        </div>
    </div>
    <?php
}

/**
 * Render Edit Entry Modal
 */
function mxchat_render_edit_entry_modal() {
    ?>
    <div id="mxchat-kb-edit-modal" class="mxchat-kb-modal">
        <div class="mxchat-kb-modal-content mxchat-kb-edit-modal-content">
            <div class="mxchat-kb-modal-header">
                <h3 id="mxchat-kb-edit-title"><?php esc_html_e('Edit Knowledge Entry', 'mxchat'); ?></h3>
                <span class="mxchat-kb-modal-close" id="mxchat-kb-edit-close">&times;</span>
            </div>
            <div class="mxchat-kb-edit-body">
                <div class="mxchat-kb-edit-source" id="mxchat-kb-edit-source"></div>
                <textarea id="mxchat-kb-edit-textarea" class="mxchat-kb-edit-textarea" placeholder="<?php esc_attr_e('Loading content...', 'mxchat'); ?>"></textarea>
                <div class="mxchat-kb-edit-meta">
                    <span id="mxchat-kb-edit-charcount"></span>
                    <span id="mxchat-kb-edit-chunkinfo"></span>
                </div>
            </div>
            <div class="mxchat-kb-edit-footer">
                <div class="mxchat-kb-edit-notice" id="mxchat-kb-edit-notice"></div>
                <div class="mxchat-kb-edit-actions">
                    <button type="button" id="mxchat-kb-edit-cancel" class="mxch-btn mxch-btn-ghost">
                        <?php esc_html_e('Cancel', 'mxchat'); ?>
                    </button>
                    <button type="button" id="mxchat-kb-edit-save" class="mxch-btn mxch-btn-primary">
                        <span class="mxchat-kb-edit-save-text"><?php esc_html_e('Save & Re-embed', 'mxchat'); ?></span>
                        <span class="mxchat-kb-edit-save-spinner" style="display:none;">
                            <span class="mxchat-kb-spinner is-active" style="margin: 0;"></span>
                            <?php esc_html_e('Saving...', 'mxchat'); ?>
                        </span>
                    </button>
                </div>
            </div>
        </div>
    </div>
    <?php
}

/**
 * Render the read-only Knowledge Inspector modal (plan-mxchat-20260628-d8cb4b).
 * Shows exactly what was indexed for an entry: the per-chunk stored text + lengths
 * and (for Pinecone) the stored metadata fields, rendered with the Testing tab's
 * own card components so the two surfaces feel like one system. Self-contained
 * markup + JS so it doesn't entangle the edit-modal init.
 */
function mxchat_render_inspect_entry_modal() {
    ?>
    <div id="mxchat-kb-inspect-modal" class="mxchat-kb-modal">
        <div class="mxchat-kb-modal-content mxchat-kb-inspect-modal-content">
            <div class="mxchat-kb-modal-header">
                <h3 id="mxchat-kb-inspect-title"><?php esc_html_e('Indexed Content', 'mxchat'); ?></h3>
                <span class="mxchat-kb-modal-close" id="mxchat-kb-inspect-close">&times;</span>
            </div>
            <div class="mxchat-kb-inspect-body">
                <div class="mxchat-kb-edit-source" id="mxchat-kb-inspect-source"></div>
                <div class="mxch-testing-results" id="mxchat-kb-inspect-results">
                    <div class="mxch-testing-no-data"><?php esc_html_e('Loading indexed content…', 'mxchat'); ?></div>
                </div>
            </div>
            <div class="mxchat-kb-edit-footer">
                <div class="mxchat-kb-edit-notice" id="mxchat-kb-inspect-notice"></div>
                <div class="mxchat-kb-edit-actions">
                    <button type="button" id="mxchat-kb-inspect-close-btn" class="mxch-btn mxch-btn-primary">
                        <?php esc_html_e('Close', 'mxchat'); ?>
                    </button>
                </div>
            </div>
        </div>
    </div>
    <script>
    (function() {
        'use strict';
        document.addEventListener('DOMContentLoaded', function() {
            var modal    = document.getElementById('mxchat-kb-inspect-modal');
            if (!modal) return;
            var closeX   = document.getElementById('mxchat-kb-inspect-close');
            var closeBtn = document.getElementById('mxchat-kb-inspect-close-btn');
            var sourceEl = document.getElementById('mxchat-kb-inspect-source');
            var resultsEl= document.getElementById('mxchat-kb-inspect-results');
            var titleEl  = document.getElementById('mxchat-kb-inspect-title');
            var noticeEl = document.getElementById('mxchat-kb-inspect-notice');

            var I18N = {
                title:    <?php echo wp_json_encode( esc_html__('Indexed Content', 'mxchat') ); ?>,
                loading:  <?php echo wp_json_encode( esc_html__('Loading indexed content…', 'mxchat') ); ?>,
                manual:   <?php echo wp_json_encode( esc_html__('Manual Content', 'mxchat') ); ?>,
                source:   <?php echo wp_json_encode( esc_html__('Source', 'mxchat') ); ?>,
                store:    <?php echo wp_json_encode( esc_html__('Storage', 'mxchat') ); ?>,
                type:     <?php echo wp_json_encode( esc_html__('Content type', 'mxchat') ); ?>,
                chunksLbl:<?php echo wp_json_encode( esc_html__('Chunks', 'mxchat') ); ?>,
                totalLen: <?php echo wp_json_encode( esc_html__('Total indexed length', 'mxchat') ); ?>,
                chunk:    <?php echo wp_json_encode( esc_html__('Chunk', 'mxchat') ); ?>,
                indexed:  <?php echo wp_json_encode( esc_html__('Indexed', 'mxchat') ); ?>,
                chars:    <?php echo wp_json_encode( esc_html__('chars', 'mxchat') ); ?>,
                showText: <?php echo wp_json_encode( esc_html__('Show indexed text', 'mxchat') ); ?>,
                hideText: <?php echo wp_json_encode( esc_html__('Hide indexed text', 'mxchat') ); ?>,
                wpStore:  <?php echo wp_json_encode( esc_html__('Local WordPress database', 'mxchat') ); ?>,
                pcStore:  <?php echo wp_json_encode( esc_html__('Pinecone', 'mxchat') ); ?>,
                meta:     <?php echo wp_json_encode( esc_html__('Vector metadata', 'mxchat') ); ?>,
                loadFail: <?php echo wp_json_encode( esc_html__('Failed to load indexed content.', 'mxchat') ); ?>,
                netErr:   <?php echo wp_json_encode( esc_html__('Network error: ', 'mxchat') ); ?>
            };

            function esc(str) {
                var d = document.createElement('div');
                d.textContent = (str === null || str === undefined) ? '' : String(str);
                return d.innerHTML;
            }
            function fmt(n) { try { return Number(n).toLocaleString(); } catch (e) { return n; } }

            document.addEventListener('click', function(e) {
                var btn = e.target.closest('.mxchat-inspect-entry-btn');
                if (btn) { e.preventDefault(); open(btn); }
            });
            if (closeX)   closeX.addEventListener('click', close);
            if (closeBtn) closeBtn.addEventListener('click', close);
            // Overlay click closes, but only when the whole gesture happened on the
            // overlay — otherwise selecting indexed text and releasing past the
            // dialog edge dispatches the click on the overlay and closes it.
            var downOnOverlay = false;
            modal.addEventListener('mousedown', function(e) { downOnOverlay = (e.target === modal); });
            modal.addEventListener('click', function(e) {
                var overlayGesture = downOnOverlay;
                downOnOverlay = false;
                if (e.target === modal && overlayGesture) close();
            });
            document.addEventListener('keydown', function(e) {
                if (e.key === 'Escape' && modal.classList.contains('active')) close();
            });

            function close() { modal.classList.remove('active'); }

            function open(btn) {
                var entry = {
                    sourceUrl:  btn.getAttribute('data-source-url') || '',
                    entryId:    btn.getAttribute('data-entry-id') || '',
                    dataSource: btn.getAttribute('data-data-source') || 'wordpress',
                    botId:      btn.getAttribute('data-bot-id') || 'default',
                    nonce:      btn.getAttribute('data-nonce') || ''
                };

                titleEl.textContent = I18N.title;
                noticeEl.textContent = '';
                noticeEl.className = 'mxchat-kb-edit-notice';
                resultsEl.innerHTML = '<div class="mxch-testing-no-data">' + esc(I18N.loading) + '</div>';

                if (entry.sourceUrl && entry.sourceUrl.indexOf('mxchat://') !== 0 && entry.sourceUrl.indexOf('_ungrouped_') !== 0) {
                    sourceEl.innerHTML = esc(I18N.source) + ': <a href="' + esc(entry.sourceUrl) + '" target="_blank" rel="noopener">' + esc(entry.sourceUrl) + '</a>';
                } else {
                    sourceEl.textContent = I18N.manual;
                }

                modal.classList.add('active');

                var fd = new FormData();
                fd.append('action', 'mxchat_inspect_entry');
                fd.append('nonce', entry.nonce);
                fd.append('source_url', entry.sourceUrl);
                fd.append('entry_id', entry.entryId);
                fd.append('data_source', entry.dataSource);
                fd.append('bot_id', entry.botId);

                fetch(ajaxurl, { method: 'POST', body: fd })
                    .then(function(r) { return r.json(); })
                    .then(function(resp) {
                        if (resp && resp.success) {
                            render(resp.data);
                        } else {
                            var msg = (resp && resp.data && resp.data.message) || I18N.loadFail;
                            resultsEl.innerHTML = '';
                            showNotice(msg, 'error');
                        }
                    })
                    .catch(function(err) {
                        resultsEl.innerHTML = '';
                        showNotice(I18N.netErr + err.message, 'error');
                    });
            }

            function render(data) {
                var storeLabel = data.store === 'pinecone' ? I18N.pcStore : I18N.wpStore;
                var html = '';

                // Summary card — what this entry is + how much was indexed.
                html += '<div class="match-card above-threshold">' +
                    '<div class="match-header">' +
                        '<div class="match-title"><span class="status-icon">&#128230;</span> ' + esc(data.chunk_count) + ' ' + esc(I18N.chunksLbl.toLowerCase()) + '</div>' +
                        '<span class="context-label">' + esc(storeLabel) + '</span>' +
                    '</div>' +
                    '<div class="mxch-testing-field"><label>' + esc(I18N.type) + '</label><code>' + esc(data.content_type || '—') + '</code> ' +
                        '&nbsp; <label style="display:inline; text-transform:none; letter-spacing:0; font-weight:600;">' + esc(I18N.totalLen) + ':</label> ' + esc(fmt(data.assembled_length)) + ' ' + esc(I18N.chars) + '</div>';
                if (data.metadata_note) {
                    html += '<div class="match-source"><span class="source-icon">&#8505;&#65039;</span> ' + esc(data.metadata_note) + '</div>';
                }
                html += '</div>';

                // One card per stored chunk — the actual embedded text.
                var chunks = data.chunks || [];
                chunks.forEach(function(chunk, i) {
                    var num = (chunk.index !== null && chunk.index !== undefined) ? (chunk.index + 1) : (i + 1);
                    var metaRows = '';
                    if (chunk.metadata && typeof chunk.metadata === 'object') {
                        var keys = Object.keys(chunk.metadata);
                        if (keys.length) {
                            metaRows += '<div class="chunk-detail-row chunk-used" style="display:block;"><span class="chunk-detail-num">' + esc(I18N.meta) + '</span></div>';
                            keys.forEach(function(k) {
                                metaRows += '<div class="chunk-detail-row"><span class="chunk-detail-num">' + esc(k) + '</span><span class="chunk-detail-score">' + esc(chunk.metadata[k]) + '</span></div>';
                            });
                        }
                    }
                    html += '<div class="match-card above-threshold">' +
                        '<div class="match-header">' +
                            '<div class="match-title"><span class="status-icon">&#10003;</span> ' + esc(I18N.chunk) + ' ' + esc(num) +
                                '<span class="chunk-summary">' + esc(fmt(chunk.length)) + ' ' + esc(I18N.chars) + '</span>' +
                            '</div>' +
                            '<span class="context-label">' + esc(I18N.indexed) + '</span>' +
                        '</div>' +
                        '<span class="chunk-expand-toggle" data-chunk="' + i + '">&#9654; ' + esc(I18N.showText) + '</span>' +
                        '<div class="chunk-details" data-chunk="' + i + '">' +
                            '<pre class="mxch-kb-inspect-chunk-text">' + esc(chunk.text) + '</pre>' +
                            metaRows +
                        '</div>' +
                    '</div>';
                });

                resultsEl.innerHTML = html;

                resultsEl.querySelectorAll('.chunk-expand-toggle').forEach(function(toggle) {
                    toggle.addEventListener('click', function() {
                        var id = this.getAttribute('data-chunk');
                        var details = resultsEl.querySelector('.chunk-details[data-chunk="' + id + '"]');
                        if (!details) return;
                        var expanded = details.classList.toggle('expanded');
                        this.innerHTML = (expanded ? '&#9660; ' + esc(I18N.hideText) : '&#9654; ' + esc(I18N.showText));
                    });
                });
            }

            function showNotice(msg, type) {
                noticeEl.textContent = msg;
                noticeEl.className = 'mxchat-kb-edit-notice' + (type ? ' ' + type : '');
            }
        });
    })();
    </script>
    <?php
}

/**
 * Render Knowledge Page Navigation Scripts
 */
function mxchat_render_knowledge_page_scripts() {
    ?>
    <script>
    (function() {
        'use strict';

        // Wait for DOM
        document.addEventListener('DOMContentLoaded', function() {
            // Tab navigation + mobile menu live in the shared shell script
            // (js/admin-sidebar.js), enqueued for this page by plan c192a4.
            initImportOptions();
            initCustomPostTypesToggle();
            // Sitemap detection is now initialized when user clicks the Sitemap Import option
        });

        function initImportOptions() {
            const importBoxes = document.querySelectorAll('.mxchat-import-box');
            const urlInputArea = document.getElementById('mxchat-url-input-area');
            const contentInputArea = document.getElementById('mxchat-content-input-area');
            const urlInput = document.getElementById('sitemap_url');
            const importTypeField = document.getElementById('import_type');
            const descriptionText = document.getElementById('url-description-text');

            // Sitemap detection elements
            const sitemapsLoading = document.getElementById('mxchat-sitemaps-loading');
            const detectedSitemaps = document.getElementById('mxchat-detected-sitemaps');
            const noSitemaps = document.getElementById('mxchat-no-sitemaps');

            // Helper to hide all sitemap detection UI
            function hideSitemapDetection() {
                if (sitemapsLoading) sitemapsLoading.style.display = 'none';
                if (detectedSitemaps) detectedSitemaps.style.display = 'none';
                if (noSitemaps) noSitemaps.style.display = 'none';
            }

            importBoxes.forEach(box => {
                box.addEventListener('click', function() {
                    const option = this.dataset.option;
                    const type = this.dataset.type;

                    // Remove active from all boxes
                    importBoxes.forEach(b => b.classList.remove('active'));
                    this.classList.add('active');

                    // Handle different import types
                    if (option === 'wordpress') {
                        // WordPress content selector - handled by existing modal
                        hideSitemapDetection();
                        return;
                    }

                    if (option === 'content') {
                        if (urlInputArea) urlInputArea.style.display = 'none';
                        if (contentInputArea) contentInputArea.style.display = 'block';
                        hideSitemapDetection();
                    } else if (type === 'sitemap' || type === 'url' || type === 'pdf') {
                        if (contentInputArea) contentInputArea.style.display = 'none';
                        if (urlInputArea) urlInputArea.style.display = 'block';

                        if (urlInput) {
                            urlInput.placeholder = this.dataset.placeholder || 'Enter URL here';
                        }
                        if (importTypeField) {
                            importTypeField.value = type;
                        }
                        if (descriptionText) {
                            const descriptions = {
                                'sitemap': '<?php echo esc_js(__('Use a content-specific sub-sitemap (e.g., post-sitemap.xml), not the main sitemap index.', 'mxchat')); ?>',
                                'url': '<?php echo esc_js(__('Enter the URL of any webpage to import its content.', 'mxchat')); ?>',
                                'pdf': '<?php echo esc_js(__('Enter the URL of a publicly accessible PDF file.', 'mxchat')); ?>'
                            };
                            descriptionText.textContent = descriptions[type] || '';
                        }

                        // Only show sitemap detection when Sitemap Import is selected
                        if (type === 'sitemap') {
                            // Initialize sitemap detection (function is defined in knowledge-processing.js)
                            if (typeof window.mxchatInitSitemapDetection === 'function') {
                                window.mxchatInitSitemapDetection();
                            }
                        } else {
                            hideSitemapDetection();
                        }
                    }
                });
            });
        }

        function initCustomPostTypesToggle() {
            const toggleBtn = document.getElementById('mxchat-custom-post-types-toggle');
            const container = document.getElementById('mxchat-custom-post-types-container');

            if (toggleBtn && container) {
                toggleBtn.addEventListener('click', function() {
                    const isHidden = container.style.display === 'none';
                    container.style.display = isHidden ? 'block' : 'none';
                    const icon = this.querySelector('span:last-child');
                    if (icon) {
                        icon.textContent = isHidden ? '▲' : '▼';
                    }
                });
            }
        }

        // Sitemap detection is now handled by knowledge-processing.js
        // It will be initialized when user clicks "Sitemap Import" option

        // ─── Edit Entry Modal ────────────────────────────────────
        initEditModal();

        function initEditModal() {
            var modal     = document.getElementById('mxchat-kb-edit-modal');
            var textarea  = document.getElementById('mxchat-kb-edit-textarea');
            var saveBtn   = document.getElementById('mxchat-kb-edit-save');
            var cancelBtn = document.getElementById('mxchat-kb-edit-cancel');
            var closeBtn  = document.getElementById('mxchat-kb-edit-close');
            var notice    = document.getElementById('mxchat-kb-edit-notice');
            var charCount = document.getElementById('mxchat-kb-edit-charcount');
            var chunkInfo = document.getElementById('mxchat-kb-edit-chunkinfo');
            var sourceEl  = document.getElementById('mxchat-kb-edit-source');
            var titleEl   = document.getElementById('mxchat-kb-edit-title');
            var saveText  = saveBtn ? saveBtn.querySelector('.mxchat-kb-edit-save-text') : null;
            var saveSpin  = saveBtn ? saveBtn.querySelector('.mxchat-kb-edit-save-spinner') : null;

            if (!modal) return;

            var currentEntry = {};
            var loadedContent = '';

            var EDIT_I18N = {
                discard: <?php echo wp_json_encode( __('Discard your unsaved changes to this entry?', 'mxchat') ); ?>
            };

            // Bind edit buttons (delegated)
            document.addEventListener('click', function(e) {
                var btn = e.target.closest('.mxchat-edit-entry-btn');
                if (btn) {
                    e.preventDefault();
                    openEditModal(btn);
                }
            });

            // Close handlers. The overlay deliberately has no click-to-close: a click
            // fires on the common ancestor of its mousedown and mouseup, so releasing
            // a text-selection drag past the dialog edge targets the overlay and would
            // discard the edit. Closing is explicit only, and confirms when dirty.
            if (closeBtn) closeBtn.addEventListener('click', requestClose);
            if (cancelBtn) cancelBtn.addEventListener('click', requestClose);
            document.addEventListener('keydown', function(e) {
                if (e.key === 'Escape' && modal.classList.contains('active')) requestClose();
            });

            // Character count
            if (textarea) {
                textarea.addEventListener('input', function() {
                    updateCharCount();
                });
            }

            // Save handler
            if (saveBtn) saveBtn.addEventListener('click', saveContent);

            function openEditModal(btn) {
                currentEntry = {
                    sourceUrl:  btn.getAttribute('data-source-url') || '',
                    entryId:    btn.getAttribute('data-entry-id') || '',
                    dataSource: btn.getAttribute('data-data-source') || 'wordpress',
                    botId:      btn.getAttribute('data-bot-id') || 'default',
                    nonce:      btn.getAttribute('data-nonce') || ''
                };

                // Reset state
                textarea.value = '';
                loadedContent = '';
                textarea.placeholder = 'Loading content...';
                textarea.disabled = true;
                saveBtn.disabled = true;
                notice.textContent = '';
                notice.className = 'mxchat-kb-edit-notice';
                charCount.textContent = '';
                chunkInfo.textContent = '';

                // Show source
                if (currentEntry.sourceUrl && currentEntry.sourceUrl.indexOf('mxchat://') !== 0) {
                    sourceEl.innerHTML = 'Source: <a href="' + escapeHtml(currentEntry.sourceUrl) + '" target="_blank">' + escapeHtml(truncate(currentEntry.sourceUrl, 60)) + '</a>';
                } else {
                    sourceEl.textContent = 'Manual Content';
                }

                // Show modal
                modal.classList.add('active');

                // Fetch content
                var formData = new FormData();
                formData.append('action', 'mxchat_get_entry_content');
                formData.append('nonce', currentEntry.nonce);
                formData.append('source_url', currentEntry.sourceUrl);
                formData.append('entry_id', currentEntry.entryId);
                formData.append('data_source', currentEntry.dataSource);
                formData.append('bot_id', currentEntry.botId);

                fetch(ajaxurl, { method: 'POST', body: formData })
                    .then(function(r) { return r.json(); })
                    .then(function(resp) {
                        if (resp.success) {
                            textarea.value = resp.data.content || '';
                            loadedContent = textarea.value;
                            textarea.disabled = false;
                            textarea.placeholder = 'Edit your content here...';
                            saveBtn.disabled = false;
                            currentEntry.contentType = resp.data.content_type || 'content';

                            updateCharCount();

                            if (resp.data.is_chunked) {
                                chunkInfo.textContent = resp.data.chunk_count + ' chunks — will be re-chunked on save';
                                titleEl.textContent = 'Edit Knowledge Entry (' + resp.data.chunk_count + ' chunks)';
                            } else {
                                chunkInfo.textContent = '';
                                titleEl.textContent = 'Edit Knowledge Entry';
                            }

                            textarea.focus();
                        } else {
                            textarea.placeholder = '';
                            showNotice((resp.data && resp.data.message) || 'Failed to load content.', 'error');
                        }
                    })
                    .catch(function(err) {
                        textarea.placeholder = '';
                        showNotice('Network error: ' + err.message, 'error');
                    });
            }

            function saveContent() {
                if (!textarea.value.trim()) {
                    showNotice('Content cannot be empty.', 'error');
                    return;
                }

                saveBtn.disabled = true;
                if (saveText) saveText.style.display = 'none';
                if (saveSpin) saveSpin.style.display = '';
                showNotice('Saving and re-embedding...', '');

                var formData = new FormData();
                formData.append('action', 'mxchat_save_entry_content');
                formData.append('nonce', currentEntry.nonce);
                formData.append('source_url', currentEntry.sourceUrl);
                formData.append('entry_id', currentEntry.entryId);
                formData.append('content', textarea.value);
                formData.append('data_source', currentEntry.dataSource);
                formData.append('bot_id', currentEntry.botId);
                formData.append('content_type', currentEntry.contentType || 'content');

                fetch(ajaxurl, { method: 'POST', body: formData })
                    .then(function(r) { return r.json(); })
                    .then(function(resp) {
                        if (saveText) saveText.style.display = '';
                        if (saveSpin) saveSpin.style.display = 'none';
                        saveBtn.disabled = false;

                        if (resp.success) {
                            if (currentEntry.dataSource === 'pinecone') {
                                // Pinecone list reads are eventually consistent — the reloaded
                                // table may show the old text for up to ~60 seconds.
                                showNotice('Saved! Pinecone changes may take up to 60 seconds to appear — use "Refresh Entries" if the list still shows the old text.', 'success');
                                setTimeout(function() {
                                    closeModal();
                                    window.location.reload();
                                }, 2500);
                            } else {
                                showNotice('Saved successfully!', 'success');
                                setTimeout(function() {
                                    closeModal();
                                    window.location.reload();
                                }, 1000);
                            }
                        } else {
                            showNotice((resp.data && resp.data.message) || 'Save failed.', 'error');
                        }
                    })
                    .catch(function(err) {
                        if (saveText) saveText.style.display = '';
                        if (saveSpin) saveSpin.style.display = 'none';
                        saveBtn.disabled = false;
                        showNotice('Network error: ' + err.message, 'error');
                    });
            }

            function isDirty() {
                return !textarea.disabled && textarea.value !== loadedContent;
            }

            function requestClose() {
                if (isDirty() && !window.confirm(EDIT_I18N.discard)) return;
                closeModal();
            }

            function closeModal() {
                modal.classList.remove('active');
            }

            function updateCharCount() {
                var len = textarea.value.length;
                charCount.textContent = len.toLocaleString() + ' characters';
            }

            function showNotice(msg, type) {
                notice.textContent = msg;
                notice.className = 'mxchat-kb-edit-notice' + (type ? ' ' + type : '');
            }

            function escapeHtml(str) {
                var div = document.createElement('div');
                div.textContent = str;
                return div.innerHTML;
            }

            function truncate(str, max) {
                return str.length > max ? str.substring(0, max) + '...' : str;
            }
        }

    })();
    </script>
    <?php
}
