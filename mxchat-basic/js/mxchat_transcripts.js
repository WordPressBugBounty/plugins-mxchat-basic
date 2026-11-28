/**
 * MxChat Transcripts Page JavaScript - v3.0
 * Split-panel layout with chat list and conversation view
 */
jQuery(document).ready(function($) {
    // Read-only transcripts role (plan 93999a): the server sends can_manage '0'
    // and the delete controls this script draws (chat-list selection boxes, the
    // per-lead Delete button) are left out. Administrators get no flag and keep
    // every control.
    const canManage = !(typeof mxchatAdmin !== 'undefined' && mxchatAdmin && mxchatAdmin.can_manage === '0');

    // ==========================================================================
    // Sidebar Navigation
    // ==========================================================================

    // Desktop sidebar navigation
    $('.mxch-nav-link').on('click', function(e) {
        e.preventDefault();
        const target = $(this).data('target');

        // Update active states
        $('.mxch-nav-link').removeClass('active');
        $(this).addClass('active');

        // Show target section
        $('.mxch-section').removeClass('active');
        $('#' + target).addClass('active');

        // Reset scroll position of content area
        $('.mxch-content').scrollTop(0);

        // Also update mobile nav if open
        $('.mxch-mobile-nav-link').removeClass('active');
        $('.mxch-mobile-nav-link[data-target="' + target + '"]').addClass('active');

        // Load transcripts when switching to all-chats
        if (target === 'all-chats' && !transcriptsLoaded) {
            loadChatList(1, '');
        }
    });

    // Mobile menu toggle
    $('.mxch-mobile-menu-btn').on('click', function() {
        $('.mxch-mobile-menu').addClass('open');
        $('.mxch-mobile-overlay').addClass('open');
    });

    // Close mobile menu
    $('.mxch-mobile-menu-close, .mxch-mobile-overlay').on('click', function() {
        $('.mxch-mobile-menu').removeClass('open');
        $('.mxch-mobile-overlay').removeClass('open');
    });

    // Mobile navigation
    $('.mxch-mobile-nav-link').on('click', function(e) {
        e.preventDefault();
        const target = $(this).data('target');

        $('.mxch-mobile-nav-link').removeClass('active');
        $(this).addClass('active');

        $('.mxch-section').removeClass('active');
        $('#' + target).addClass('active');

        // Reset scroll position of content area
        $('.mxch-content').scrollTop(0);

        $('.mxch-nav-link').removeClass('active');
        $('.mxch-nav-link[data-target="' + target + '"]').addClass('active');

        $('.mxch-mobile-menu').removeClass('open');
        $('.mxch-mobile-overlay').removeClass('open');
    });

    // Quick action buttons
    $('.mxch-quick-action-btn[data-action="view-chats"]').on('click', function() {
        $('.mxch-nav-link[data-target="all-chats"]').trigger('click');
    });

    $('.mxch-quick-action-btn[data-action="settings"]').on('click', function() {
        $('.mxch-nav-link[data-target="notifications"]').trigger('click');
    });

    // ==========================================================================
    // Mobile Panel Management
    // ==========================================================================

    function isMobile() {
        return window.innerWidth <= 782;
    }

    function showMobileConversationPanel() {
        if (isMobile()) {
            $('.mxch-chat-list-panel').addClass('panel-hidden');
            $('#mxch-conversation-panel').addClass('panel-active');
            $('#mxch-transcript-back-btn').show();
        }
    }

    function hideMobileConversationPanel() {
        if (isMobile()) {
            $('#mxch-conversation-panel').removeClass('panel-active');
            $('.mxch-chat-list-panel').removeClass('panel-hidden');
            $('#mxch-transcript-back-btn').hide();
        }
    }

    // Mobile back button handler
    $('#mxch-transcript-back-btn').on('click', function(e) {
        e.preventDefault();
        hideMobileConversationPanel();
        $('.mxch-chat-item').removeClass('active');
        currentSessionId = null;
    });

    // Handle window resize
    $(window).on('resize', function() {
        if (!isMobile()) {
            // Reset panel states when switching to desktop
            $('.mxch-chat-list-panel').removeClass('panel-hidden');
            $('#mxch-conversation-panel').removeClass('panel-active');
            $('#mxch-transcript-back-btn').hide();
        }
        updateMobileViewportHeight();
    });

    // Fix for mobile browser address bar - sets CSS custom property for accurate viewport height
    function updateMobileViewportHeight() {
        if (isMobile()) {
            // Use visualViewport if available (most reliable for mobile)
            const vh = window.visualViewport ? window.visualViewport.height : window.innerHeight;
            document.documentElement.style.setProperty('--mxch-mobile-vh', vh + 'px');
        }
    }

    // Update on load and viewport changes
    updateMobileViewportHeight();
    if (window.visualViewport) {
        window.visualViewport.addEventListener('resize', updateMobileViewportHeight);
    }

    // ==========================================================================
    // Chat List - Split Panel
    // ==========================================================================

    let currentPage = 1;
    const perPage = 50;
    let totalPages = 1;
    let currentSessionId = null;
    let transcriptsLoaded = false;
    let selectedSessions = new Set();
    let currentSortOrder = 'desc'; // newest first

    // Load chat list on page load
    loadChatList(1, '');

    // Search functionality with debounce
    let searchTimeout;
    $('#mxch-search-transcripts').on('input', function() {
        clearTimeout(searchTimeout);
        const searchTerm = $(this).val().toLowerCase();

        searchTimeout = setTimeout(function() {
            currentPage = 1;
            loadChatList(currentPage, searchTerm);
        }, 300);
    });

    // Refresh button
    $('#mxch-refresh-list').on('click', function() {
        const $btn = $(this);
        $btn.addClass('spinning');
        loadChatList(currentPage, $('#mxch-search-transcripts').val());
        setTimeout(() => $btn.removeClass('spinning'), 500);
    });

    // ==========================================================================
    // Bulk Selection & Actions
    // ==========================================================================

    // Select all checkbox
    $('#mxch-select-all').on('change', function() {
        const isChecked = $(this).is(':checked');
        $('.mxch-chat-checkbox').prop('checked', isChecked);

        if (isChecked) {
            $('.mxch-chat-item').each(function() {
                // Use .attr() — jQuery's .data() coerces "null"/"true"/numeric strings to JS types,
                // which causes fetch/delete of those sessions to silently fail.
                selectedSessions.add($(this).attr('data-session-id'));
                $(this).addClass('selected');
            });
            $('#mxch-chat-list').addClass('selection-mode');
        } else {
            selectedSessions.clear();
            $('.mxch-chat-item').removeClass('selected');
            $('#mxch-chat-list').removeClass('selection-mode');
        }

        updateSelectionUI();
    });

    // Update selection UI
    function updateSelectionUI() {
        const count = selectedSessions.size;
        const $countEl = $('#mxch-selected-count');
        const $deleteBtn = $('#mxch-delete-selected');

        if (count > 0) {
            $countEl.text(count + ' selected').addClass('has-selection');
            $deleteBtn.prop('disabled', false);
            $('#mxch-chat-list').addClass('selection-mode');
        } else {
            $countEl.removeClass('has-selection');
            $deleteBtn.prop('disabled', true);
            $('#mxch-chat-list').removeClass('selection-mode');
        }

        // Update select all checkbox state
        const totalItems = $('.mxch-chat-checkbox').length;
        const checkedItems = $('.mxch-chat-checkbox:checked').length;
        $('#mxch-select-all').prop('checked', totalItems > 0 && checkedItems === totalItems);
        $('#mxch-select-all').prop('indeterminate', checkedItems > 0 && checkedItems < totalItems);
    }

    // Sort button — opens a small menu with 4 sort modes (plan-a5b006 adds rating sorts).
    $('#mxch-sort-btn').on('click', function(e) {
        e.stopPropagation();
        const $btn = $(this);
        let $menu = $('#mxch-sort-menu');
        if (!$menu.length) {
            $menu = $(
                '<div id="mxch-sort-menu" class="mxch-sort-menu" role="menu">' +
                '  <button type="button" class="mxch-sort-option" data-sort="desc" role="menuitem">Newest first</button>' +
                '  <button type="button" class="mxch-sort-option" data-sort="asc" role="menuitem">Oldest first</button>' +
                '  <button type="button" class="mxch-sort-option" data-sort="rating_positive" role="menuitem"><span class="mxch-sort-option-icon mxch-rating-thumb-up"><svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M7 10v12"/><path d="M15 5.88 14 10h5.83a2 2 0 0 1 1.92 2.56l-2.33 8A2 2 0 0 1 17.5 22H7"/><path d="M3 10h4"/></svg></span>Positive ratings first</button>' +
                '  <button type="button" class="mxch-sort-option" data-sort="rating_negative" role="menuitem"><span class="mxch-sort-option-icon mxch-rating-thumb-down"><svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 14V2"/><path d="M9 18.12 10 14H4.17a2 2 0 0 1-1.92-2.56l2.33-8A2 2 0 0 1 6.5 2H17"/><path d="M21 14h-4"/></svg></span>Negative ratings first</button>' +
                '</div>'
            );
            $('body').append($menu);
            $menu.on('click', '.mxch-sort-option', function() {
                currentSortOrder = $(this).data('sort');
                $menu.find('.mxch-sort-option').removeClass('active');
                $(this).addClass('active');
                $menu.hide();
                loadChatList(1, $('#mxch-search-transcripts').val());
            });
            $(document).on('click.mxchSortMenu', function(ev) {
                if (!$(ev.target).closest('#mxch-sort-menu, #mxch-sort-btn').length) {
                    $menu.hide();
                }
            });
        }
        $menu.find('.mxch-sort-option').removeClass('active');
        $menu.find('[data-sort="' + currentSortOrder + '"]').addClass('active');
        const offset = $btn.offset();
        const btnHeight = $btn.outerHeight();
        $menu.css({
            position: 'absolute',
            top: (offset.top + btnHeight + 4) + 'px',
            left: offset.left + 'px'
        }).toggle();
    });

    // Render a rating badge for a session row. Uses inline SVG so the glyph
    // renders the same across OSes (emoji fonts vary). Tooltip surfaces the
    // optional feedback text. The badge is built with DOM APIs so visitor
    // feedback only ever reaches the page through setAttribute(), never through
    // an HTML string (CVE-2026-110662).
    const RATING_ICON_UP = '<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M7 10v12"/><path d="M15 5.88 14 10h5.83a2 2 0 0 1 1.92 2.56l-2.33 8A2 2 0 0 1 17.5 22H7"/><path d="M3 10h4"/></svg>';
    const RATING_ICON_DOWN = '<svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17 14V2"/><path d="M9 18.12 10 14H4.17a2 2 0 0 1-1.92-2.56l2.33-8A2 2 0 0 1 6.5 2H17"/><path d="M21 14h-4"/></svg>';

    function renderRatingBadge(session) {
        const value = (session && typeof session.rating_value === 'number') ? session.rating_value : null;
        const feedback = (session && session.rating_feedback) ? String(session.rating_feedback) : '';
        const badge = document.createElement('span');
        let title;
        if (value === 1) {
            badge.className = 'mxch-chat-rating mxch-chat-rating-up';
            title = feedback ? ('Visitor: ' + feedback) : 'Visitor rated this chat positively';
            badge.innerHTML = RATING_ICON_UP;
        } else if (value === -1) {
            badge.className = 'mxch-chat-rating mxch-chat-rating-down';
            title = feedback ? ('Visitor: ' + feedback) : 'Visitor rated this chat negatively';
            badge.innerHTML = RATING_ICON_DOWN;
        } else {
            badge.className = 'mxch-chat-rating mxch-chat-rating-empty';
            title = 'No rating yet';
            badge.textContent = '—';
        }
        badge.setAttribute('title', title);
        badge.setAttribute('aria-label', title);
        return badge.outerHTML;
    }

    // Delete selected button — opens the shared confirm modal with the "also delete lead" checkbox.
    $('#mxch-delete-selected').on('click', function() {
        const count = selectedSessions.size;
        if (count === 0) return;
        openTranscriptConfirm(Array.from(selectedSessions), count);
    });

    // Transcript delete confirm (shared by bulk + individual) ---------------------------
    let transcriptConfirmSessionIds = [];

    function openTranscriptConfirm(sessionIds, count) {
        transcriptConfirmSessionIds = sessionIds.slice();
        const n = count || sessionIds.length;
        $('#mxch-transcript-confirm-title').text(n === 1 ? 'Delete conversation?' : 'Delete ' + n + ' conversations?');
        $('#mxch-transcript-confirm-body').text(
            n === 1
                ? 'This removes the conversation and its messages.'
                : 'This removes ' + n + ' conversations and their messages.'
        );
        $('#mxch-transcript-also-delete-lead').prop('checked', false);
        $('#mxch-transcript-confirm').fadeIn(120);
    }

    function closeTranscriptConfirm() {
        $('#mxch-transcript-confirm').fadeOut(120);
        transcriptConfirmSessionIds = [];
    }

    $(document).on('click', '[data-mxch-transcript-close]', closeTranscriptConfirm);

    $('#mxch-transcript-confirm-go').on('click', function() {
        const ids = transcriptConfirmSessionIds.slice();
        if (!ids.length) { closeTranscriptConfirm(); return; }
        const alsoDeleteLead = $('#mxch-transcript-also-delete-lead').is(':checked');
        closeTranscriptConfirm();
        deleteMultipleSessions(ids, alsoDeleteLead);
    });

    // Delete multiple sessions
    function deleteMultipleSessions(sessionIds, alsoDeleteLead) {
        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_delete_chat_history',
                delete_session_ids: sessionIds,
                also_delete_lead: alsoDeleteLead ? '1' : '0',
                security: $('#mxchat_delete_chat_nonce').val()
            },
            success: function(response) {
                try {
                    const jsonResponse = typeof response === 'object' ? response : JSON.parse(response);

                    if (jsonResponse.success) {
                        // Clear selection
                        selectedSessions.clear();
                        $('#mxch-select-all').prop('checked', false);
                        updateSelectionUI();

                        // If current conversation was deleted, reset panel
                        if (sessionIds.includes(currentSessionId)) {
                            currentSessionId = null;
                            $('#mxch-conversation-content').hide();
                            $('#mxch-conversation-empty').show();
                            $('#mxch-details-drawer').hide();
                        }

                        // Reload list
                        loadChatList(currentPage, $('#mxch-search-transcripts').val());

                        // The Leads tab shares this data (Chat deleted pill, nav badge,
                        // stats) — invalidate it so switching tabs re-fetches instead of
                        // showing stale "active lead" rows.
                        invalidateLeadsData();

                        // Their questions leave the Unanswered list too (plan 5ea6e4).
                        document.dispatchEvent(new CustomEvent('mxch:chats-deleted'));
                    } else if (jsonResponse.error) {
                        alert('Error: ' + jsonResponse.error);
                    }
                } catch (e) {
                    alert('An error occurred while processing the response.');
                }
            },
            error: function() {
                alert('An error occurred while deleting conversations.');
            }
        });
    }

    // Load chat list function
    function loadChatList(page, searchTerm) {
        const $container = $('#mxch-chat-list');
        $container.html('<div class="mxch-list-loading"><span class="spinner is-active"></span></div>');

        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_fetch_chat_history',
                page: page,
                per_page: perPage,
                search: searchTerm,
                sort_order: currentSortOrder
            },
            success: function(response) {
                transcriptsLoaded = true;

                if (response.success && response.sessions && response.sessions.length > 0) {
                    renderChatList(response.sessions);
                    currentPage = response.page;
                    totalPages = response.total_pages;
                    updateChatCount(response.showing_start, response.showing_end, response.total_sessions);
                    renderPagination(response.page, response.total_pages, searchTerm);
                } else {
                    $container.html('<div class="mxch-list-empty"><p>No chats found</p></div>');
                    updateChatCount(0, 0, 0);
                    $('#mxch-pagination').html('');
                }
            },
            error: function() {
                $container.html('<div class="mxch-list-empty"><p>Error loading chats</p></div>');
            }
        });
    }

    // Render chat list items
    function renderChatList(sessions) {
        const $container = $('#mxch-chat-list');
        let html = '';

        sessions.forEach(function(session) {
            const isActive = session.session_id === currentSessionId ? ' active' : '';
            const isSelected = selectedSessions.has(session.session_id) ? ' selected' : '';
            const isChecked = selectedSessions.has(session.session_id) ? ' checked' : '';
            html += `
                <div class="mxch-chat-item${isActive}${isSelected}" data-session-id="${escapeHtml(session.session_id)}">
                    ${canManage ? `<input type="checkbox" class="mxch-chat-checkbox"${isChecked}>` : ''}
                    <div class="mxch-chat-avatar">
                        <span>${escapeHtml(session.initials)}</span>
                    </div>
                    <div class="mxch-chat-info">
                        <div class="mxch-chat-name">${escapeHtml(session.display_name)}</div>
                        <div class="mxch-chat-preview">${escapeHtml(session.preview)}</div>
                    </div>
                    <div class="mxch-chat-meta">
                        ${renderRatingBadge(session)}
                        <span class="mxch-chat-time">${escapeHtml(session.time_display)}</span>
                        <span class="mxch-chat-count">${session.message_count}</span>
                    </div>
                </div>
            `;
        });

        $container.html(html);

        // Attach checkbox handlers
        $('.mxch-chat-checkbox').on('click', function(e) {
            e.stopPropagation(); // Prevent triggering chat item click
            const $item = $(this).closest('.mxch-chat-item');
            const sessionId = $item.attr('data-session-id');

            if ($(this).is(':checked')) {
                selectedSessions.add(sessionId);
                $item.addClass('selected');
            } else {
                selectedSessions.delete(sessionId);
                $item.removeClass('selected');
            }

            updateSelectionUI();
        });

        // Attach click handlers for selecting chat
        $('.mxch-chat-item').on('click', function(e) {
            // Don't trigger if clicking on checkbox
            if ($(e.target).is('.mxch-chat-checkbox')) return;

            const sessionId = $(this).attr('data-session-id');
            selectChat(sessionId);

            // Update active state
            $('.mxch-chat-item').removeClass('active');
            $(this).addClass('active');

            // Show conversation panel on mobile
            showMobileConversationPanel();
        });

        // Update selection UI after render
        updateSelectionUI();
    }

    // Update chat count display
    function updateChatCount(start, end, total) {
        if (total === 0) {
            $('#mxch-chat-count').text('0 chats');
        } else {
            $('#mxch-chat-count').text(`${start}-${end} / ${total} chats`);
        }
    }

    // Render pagination
    function renderPagination(currentPage, totalPages, searchTerm) {
        const $container = $('#mxch-pagination');

        if (totalPages <= 1) {
            $container.html('');
            return;
        }

        let html = '<div class="mxch-pagination-btns">';

        if (currentPage > 1) {
            html += `<button class="mxch-page-btn" data-page="${currentPage - 1}">&laquo;</button>`;
        }

        html += `<span class="mxch-page-info">${currentPage} / ${totalPages}</span>`;

        if (currentPage < totalPages) {
            html += `<button class="mxch-page-btn" data-page="${currentPage + 1}">&raquo;</button>`;
        }

        html += '</div>';
        $container.html(html);

        // Pagination click handlers
        $('.mxch-page-btn').on('click', function() {
            const pageNum = $(this).data('page');
            loadChatList(pageNum, searchTerm);
        });
    }

    // ==========================================================================
    // Conversation Panel
    // ==========================================================================

    // A message to point out once its conversation is drawn (plan 5ea6e4).
    let pointOutMessage = 0;

    // The Unanswered section opens a chat here, on the visitor's question, and a
    // reply's match details. Events rather than functions: this closure keeps its
    // own, and a page without that section never fires them (plan 5ea6e4).
    document.addEventListener('mxch:open-chat', function(e) {
        const detail = e.detail || {};
        if (!detail.session) return;
        $('.mxch-nav-link[data-target="all-chats"]').trigger('click');
        setTimeout(function() {
            $('.mxch-chat-item').removeClass('active').filter(function() {
                return $(this).attr('data-session-id') === String(detail.session);
            }).addClass('active');
            selectChat(String(detail.session));
            pointOutMessage = parseInt(detail.message, 10) || 0;
            showMobileConversationPanel();
        }, 30);
    });

    document.addEventListener('mxch:open-context', function(e) {
        const messageId = e.detail ? parseInt(e.detail.message, 10) : 0;
        if (messageId) {
            openRagContextModal(messageId);
        }
    });

    // Select and load a chat conversation
    function selectChat(sessionId) {
        currentSessionId = sessionId;
        pointOutMessage = 0;

        // Reset translation state when selecting new chat
        if (typeof resetTranslationState === 'function') {
            resetTranslationState();
        }

        // Show loading in conversation panel
        $('#mxch-conversation-empty').hide();
        $('#mxch-conversation-content').show();
        $('#mxch-messages-area').html('<div class="mxch-messages-loading"><span class="spinner is-active"></span> Loading conversation...</div>');

        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_fetch_conversation',
                session_id: sessionId
            },
            success: function(response) {
                if (response.success) {
                    renderConversation(response);
                    // Load saved translation after rendering
                    if (typeof loadSavedTranslation === 'function') {
                        setTimeout(function() {
                            loadSavedTranslation(sessionId);
                        }, 100);
                    }
                } else {
                    $('#mxch-messages-area').html('<div class="mxch-messages-error">Failed to load conversation</div>');
                }
            },
            error: function() {
                $('#mxch-messages-area').html('<div class="mxch-messages-error">Error loading conversation</div>');
            }
        });
    }

    // A reply's text and its html part (product cards, a gallery, a form) are
    // stored as two rows; the live chat showed them as one message (plan
    // e19ea8). The server marks each bot row's part ('html', 'embed', 'none');
    // a part joins the AI message just before it when no other row came
    // between and it was written within 10 seconds of it, one blank line after
    // the reply text (plan 45d9b5: two line breaks after text on one line, one
    // after text that ends in a paragraph, which two would have pushed down two
    // lines). A part that renders nothing (the Add to Cart script, the cart
    // signal) is not shown; a YouTube embed stays its own message. Same
    // grouping as the widget's replay (chat-script.js loadChatHistory). Rows
    // from older servers carry no part and show as before.
    function groupReplyParts(messages) {
        const entries = [];
        let turn = null;
        (messages || []).forEach(function(msg, rowIndex) {
            const part = msg.part || '';
            if (msg.role === 'bot' && part) {
                if (part === 'none') {
                    return;
                }
                const sameTurn = turn && part !== 'embed' &&
                    (!msg.ts || !turn.ts || Math.abs(msg.ts - turn.ts) <= 10);
                if (sameTurn) {
                    const textHtml = turn.entry.parts[0].content || '';
                    const sep = (!turn.hasHtml && $('<div>').html(textHtml).text().trim() !== '')
                        ? (/<\/p>\s*$/i.test(textHtml) ? '<br>' : '<br><br>')
                        : '';
                    turn.entry.parts.push({ index: rowIndex, content: msg.content, sep: sep });
                    turn.hasHtml = true;
                    // Usage and Sources normally sit on the text row; keep them
                    // if the integrator put them on the part instead.
                    const target = turn.entry.msg;
                    if (!target.usage && msg.usage) { target.usage = msg.usage; }
                    if (!target.retrieval_usage && msg.retrieval_usage) { target.retrieval_usage = msg.retrieval_usage; }
                    if (!target.has_rag && msg.has_rag) { target.has_rag = true; target.rag_id = msg.id; }
                    return;
                }
            }
            const entry = { msg: $.extend({}, msg), parts: [{ index: rowIndex, content: msg.content, sep: '' }] };
            entries.push(entry);
            turn = (msg.role === 'bot' && part !== 'embed')
                ? { entry: entry, ts: msg.ts || 0, hasHtml: part === 'html' }
                : null;
        });
        return entries;
    }

    // A message's bubble markup. Each stored row stays one translation unit
    // (data-mxch-tr-index = its row number), so translations saved before rows
    // were joined still land on the row they were made for.
    function bubbleContent(entry) {
        if (entry.parts.length === 1) {
            return { attr: ` data-mxch-tr-index="${entry.parts[0].index}"`, html: entry.parts[0].content };
        }
        return {
            attr: '',
            html: entry.parts.map(function(p) {
                return `${p.sep}<div class="mxch-message-part" data-mxch-tr-index="${p.index}">${p.content}</div>`;
            }).join('')
        };
    }

    // Render conversation content
    function renderConversation(data) {
        // Update header
        $('#mxch-user-avatar span').text(data.user.initials);
        $('#mxch-user-name').text(data.user.name);
        $('#mxch-user-meta').text(data.user.sub);

        // Update details drawer
        $('#mxch-detail-messages').text(data.message_count);
        $('#mxch-detail-started').text(data.started);

        if (data.page.url) {
            $('#mxch-detail-page').html(`<a href="${escapeHtml(data.page.url)}" target="_blank">${escapeHtml(data.page.title || data.page.url)}</a>`);
        } else {
            $('#mxch-detail-page').text('-');
        }

        // IP row — the server sends user.ip only when the guest's identifier is a
        // valid address; a logged-in visitor (identified by login) keeps it hidden.
        if (data.user && data.user.ip) {
            $('#mxch-detail-ip').text(data.user.ip);
            $('#mxch-detail-ip-row').show();
        } else {
            $('#mxch-detail-ip').text('-');
            $('#mxch-detail-ip-row').hide();
        }

        if (data.user.email) {
            $('#mxch-detail-email').text(data.user.email);
            $('#mxch-detail-email-row').show();
        } else {
            $('#mxch-detail-email-row').hide();
        }

        // Feedback row — .text() (not .html()) for XSS-safe display of user-submitted text.
        // rating_feedback is already sanitize_text_field()'d + mb_substr(200) on save.
        var feedback = (data && data.rating_feedback) ? String(data.rating_feedback).trim() : '';
        if (feedback) {
            $('#mxch-detail-feedback').text(feedback);
            $('#mxch-detail-feedback-row').show();
        } else {
            $('#mxch-detail-feedback-row').hide();
        }

        // Clicked links
        if (data.clicked_urls && data.clicked_urls.length > 0) {
            let linksHtml = '';
            data.clicked_urls.forEach(function(url) {
                linksHtml += `<a href="${escapeHtml(url)}" target="_blank" class="mxch-clicked-link">${escapeHtml(url)}</a>`;
            });
            $('#mxch-clicked-links').html(linksHtml);
            $('#mxch-clicked-section').show();
        } else {
            $('#mxch-clicked-section').hide();
        }

        // Chat token total (plan 705b6c): text APIs only; hidden when no reply
        // recorded usage (every chat saved before 3.2.26).
        const usageTotal = (data && data.usage_total && data.usage_total.label) ? data.usage_total : null;
        if (usageTotal) {
            $('#mxch-conversation-usage-value').text(String(usageTotal.label));
            $('#mxch-conversation-usage').attr('title', String(usageTotal.title || '')).prop('hidden', false);
        } else {
            $('#mxch-conversation-usage-value').text('');
            $('#mxch-conversation-usage').removeAttr('title').prop('hidden', true);
        }

        // Render messages
        let messagesHtml = '';
        groupReplyParts(data.messages).forEach(function(entry) {
            const msg = entry.msg;
            const bubble = bubbleContent(entry);
            if (msg.is_user) {
                messagesHtml += `
                    <div class="mxch-message mxch-message-user" data-message-id="${msg.id}">
                        <div class="mxch-message-row">
                            <div class="mxch-message-bubble"${bubble.attr}>
                                ${bubble.html}
                            </div>
                        </div>
                        <div class="mxch-message-time">${escapeHtml(msg.timestamp)}</div>
                    </div>
                `;
            } else {
                // Live-agent replies (role 'agent') get their own label and never
                // carry a Sources link; bot/assistant rows render exactly as before.
                const isAgent = !!msg.is_agent;
                const ragLink = (!isAgent && msg.has_rag) ? `<a href="#" class="mxch-rag-link" data-message-id="${msg.rag_id || msg.id}">Sources</a>` : '';
                const senderLabel = isAgent
                    ? '<span class="mxch-agent-label">Live Agent</span>'
                    : '<span class="mxch-bot-label">AI Assistant</span>';
                // Model and tokens of this reply (plan 705b6c), beside the time.
                // Replies without recorded usage keep the time line alone.
                const usage = (!isAgent && msg.usage && msg.usage.label) ? msg.usage : null;
                // Tokens of the calls that found the answer (vector store search,
                // search query rewrite), kept apart from the reply's own (plan 65366b).
                const retrieval = (!isAgent && msg.retrieval_usage && msg.retrieval_usage.text) ? msg.retrieval_usage : null;
                const timeLine = `<div class="mxch-message-time">${escapeHtml(msg.timestamp)}</div>`;
                const footer = (usage || retrieval)
                    ? `<div class="mxch-message-foot">
                            ${timeLine}
                            ${usage ? `<div class="mxch-message-usage">${usage.model ? `<span class="mxch-message-usage-model">${escapeHtml(usage.model)}</span> ` : ''}<span class="mxch-message-usage-tokens">${escapeHtml(usage.label)}</span></div>` : ''}
                            ${retrieval ? `<div class="mxch-message-usage mxch-message-usage-retrieval" title="${escapeHtml(String(retrieval.title || ''))}">${escapeHtml(retrieval.text)}</div>` : ''}
                        </div>`
                    : timeLine;
                messagesHtml += `
                    <div class="mxch-message mxch-message-bot${isAgent ? ' mxch-message-agent' : ''}" data-message-id="${msg.id}">
                        <div class="mxch-message-header">
                            ${senderLabel}
                            ${ragLink}
                        </div>
                        <div class="mxch-message-row">
                            <div class="mxch-message-bubble"${bubble.attr}>
                                ${bubble.html}
                            </div>
                        </div>
                        ${footer}
                    </div>
                `;
            }
        });

        $('#mxch-messages-area').html(messagesHtml);

        // Scroll to bottom
        const $area = $('#mxch-messages-area');
        $area.scrollTop($area[0].scrollHeight);

        // Or to the question it was opened for (plan 5ea6e4).
        if (pointOutMessage) {
            const $message = $area.find('.mxch-message[data-message-id="' + pointOutMessage + '"]').first();
            pointOutMessage = 0;
            if ($message.length) {
                $message.addClass('is-pointed-out')[0].scrollIntoView({ block: 'center' });
            }
        }

        // Attach RAG link handlers
        $('.mxch-rag-link').on('click', function(e) {
            e.preventDefault();
            const messageId = $(this).data('message-id');
            if (messageId) {
                openRagContextModal(messageId);
            }
        });
    }

    // Toggle details drawer
    $('#mxch-toggle-details').on('click', function() {
        const $drawer = $('#mxch-details-drawer');
        const $btn = $(this);

        if ($drawer.is(':visible')) {
            $drawer.slideUp(200);
            $btn.removeClass('active');
        } else {
            $drawer.slideDown(200);
            $btn.addClass('active');
        }
    });

    // Delete current chat — opens the shared confirm modal.
    $('#mxch-delete-current').on('click', function() {
        if (!currentSessionId) return;
        openTranscriptConfirm([currentSessionId], 1);
    });

    // Delete session function
    function deleteSession(sessionId, alsoDeleteLead) {
        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_delete_chat_history',
                delete_session_ids: [sessionId],
                also_delete_lead: alsoDeleteLead ? '1' : '0',
                security: $('#mxchat_delete_chat_nonce').val()
            },
            success: function(response) {
                try {
                    const jsonResponse = typeof response === 'object' ? response : JSON.parse(response);

                    if (jsonResponse.success) {
                        // Reset conversation panel
                        currentSessionId = null;
                        $('#mxch-conversation-content').hide();
                        $('#mxch-conversation-empty').show();
                        $('#mxch-details-drawer').hide();

                        // Reload list
                        loadChatList(currentPage, $('#mxch-search-transcripts').val());
                    } else if (jsonResponse.error) {
                        alert('Error: ' + jsonResponse.error);
                    }
                } catch (e) {
                    alert('An error occurred while processing the response.');
                }
            },
            error: function() {
                alert('An error occurred while deleting the conversation.');
            }
        });
    }

    // ==========================================================================
    // Export Functionality
    // ==========================================================================

    $('#mxch-export-btn, #mxch-export-current').on('click', function() {
        const $button = $(this);
        $button.prop('disabled', true).addClass('loading');

        const $form = $('<form>', {
            method: 'post',
            action: ajaxurl
        });

        $form.append($('<input>', {
            type: 'hidden',
            name: 'action',
            value: 'mxchat_export_transcripts'
        }));

        $form.append($('<input>', {
            type: 'hidden',
            name: 'security',
            value: mxchatAdmin.export_nonce
        }));

        $form.appendTo('body').submit();

        setTimeout(function() {
            $button.prop('disabled', false).removeClass('loading');
        }, 2000);
    });

    // ==========================================================================
    // Translation Functionality
    // ==========================================================================

    // Store original messages for reverting
    let originalMessages = null;
    let isTranslated = false;
    let currentTranslationLang = null;

    // Load saved language preference from localStorage
    const savedLang = localStorage.getItem('mxch_translate_lang');
    if (savedLang) {
        $('#mxch-translate-lang').val(savedLang);
    }

    // Save language preference when changed
    $('#mxch-translate-lang').on('change', function() {
        localStorage.setItem('mxch_translate_lang', $(this).val());
    });

    // Translation units: one per stored row, numbered by row (plan e19ea8), so
    // a reply whose text and html part share a message keeps two units and a
    // translation saved before they were joined lands where it was made for.
    function translationUnits() {
        return $('#mxch-messages-area [data-mxch-tr-index]');
    }

    function rememberOriginalMessages() {
        if (originalMessages) {
            return;
        }
        originalMessages = {};
        translationUnits().each(function() {
            originalMessages[$(this).attr('data-mxch-tr-index')] = $(this).html();
        });
    }

    function restoreOriginalMessages() {
        translationUnits().each(function() {
            const key = $(this).attr('data-mxch-tr-index');
            if (originalMessages[key]) {
                $(this).html(originalMessages[key]);
            }
        });
        $('#mxch-messages-area .mxch-message-bubble').removeClass('translated');
    }

    // Apply translations to messages
    function applyTranslations(translations) {
        // Store original messages if not already stored
        rememberOriginalMessages();

        // Apply translations
        translations.forEach(function(item) {
            const $unit = translationUnits().filter(function() {
                return $(this).attr('data-mxch-tr-index') === String(item.index);
            });
            if ($unit.length) {
                // A translation is model output from the messages' plain text
                // (visitor-written), so it is shown as text; line breaks kept.
                $unit.html(escapeHtml(item.translated).replace(/\r?\n/g, '<br>'));
                $unit.closest('.mxch-message-bubble').addClass('translated');
            }
        });

        isTranslated = true;
        $('#mxch-show-original-btn').show();
    }

    // Load saved translation for current session
    function loadSavedTranslation(sessionId) {
        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_get_transcript_translation',
                session_id: sessionId
            },
            success: function(response) {
                if (response.success && response.has_translation) {
                    currentTranslationLang = response.language;
                    applyTranslations(response.translations);
                    // Update language selector to show saved language
                    $('#mxch-translate-lang').val(response.language);
                }
            }
        });
    }

    // Translate button click handler
    $('#mxch-translate-btn').on('click', function() {
        if (!currentSessionId) return;

        const $btn = $(this);
        const targetLang = $('#mxch-translate-lang').val();

        // Disable button and show loading state
        $btn.prop('disabled', true);
        $btn.find('.mxch-translate-text').text('Translating...');
        $btn.find('svg').addClass('mxch-translate-spinner');

        // Store original messages before translation
        rememberOriginalMessages();

        // If already translated, restore originals first before re-translating
        if (isTranslated) {
            restoreOriginalMessages();
        }

        // Collect all message content (from originals), one entry per row
        const messages = [];
        translationUnits().each(function() {
            const key = $(this).attr('data-mxch-tr-index');
            // Create temp element to get text content
            const $temp = $('<div>').html(originalMessages[key] || '');
            messages.push({
                index: parseInt(key, 10),
                content: $temp.text().trim()
            });
        });

        // Send translation request
        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_translate_messages',
                session_id: currentSessionId,
                target_lang: targetLang,
                messages: JSON.stringify(messages),
                security: mxchatAdmin.translate_nonce || ''
            },
            success: function(response) {
                if (response.success && response.translations) {
                    currentTranslationLang = response.language;
                    applyTranslations(response.translations);
                    $btn.find('.mxch-translate-text').text('Translate');
                } else {
                    alert(response.error || 'Translation failed. Please try again.');
                    $btn.find('.mxch-translate-text').text('Translate');
                }
            },
            error: function() {
                alert('Translation request failed. Please try again.');
                $btn.find('.mxch-translate-text').text('Translate');
            },
            complete: function() {
                $btn.prop('disabled', false);
                $btn.find('svg').removeClass('mxch-translate-spinner');
            }
        });
    });

    // Show original button click handler
    $('#mxch-show-original-btn').on('click', function() {
        if (!originalMessages) return;

        // Restore original messages
        restoreOriginalMessages();

        isTranslated = false;
        $(this).hide();
    });

    // Reset translation state (called when selecting new chat)
    function resetTranslationState() {
        originalMessages = null;
        isTranslated = false;
        currentTranslationLang = null;
        $('#mxch-show-original-btn').hide();
    }

    // Make functions available to selectChat
    window.resetTranslationState = resetTranslationState;
    window.loadSavedTranslation = loadSavedTranslation;

    // ==========================================================================
    // RAG Context Modal (Sources & Actions Tabs)
    // ==========================================================================

    function openRagContextModal(messageId) {
        const $modal = $('#mxch-rag-modal');
        const $loading = $modal.find('.mxch-rag-loading');
        const $sourcesContent = $modal.find('.mxch-rag-content');
        const $actionsContent = $modal.find('.mxch-actions-content');

        // Reset to Sources tab
        $modal.find('.mxch-context-tab').removeClass('active');
        $modal.find('.mxch-context-tab[data-tab="sources"]').addClass('active');
        $('#mxch-tab-sources').show();
        $('#mxch-tab-actions').hide();

        // Reset badge counts
        $('#mxch-sources-count, #mxch-actions-count').hide().text('0');

        $modal.fadeIn(200);
        $loading.show();
        $sourcesContent.html('');
        $actionsContent.html('');

        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_get_rag_context',
                message_id: messageId
            },
            success: function(response) {
                $loading.hide();

                if (response.success && response.data) {
                    // Render sources tab
                    renderRagContext(response.data, $sourcesContent);

                    // Render actions tab
                    renderActionsContext(response.data, $actionsContent);

                    // Update badge counts
                    const sourcesCount = response.data.top_matches ? response.data.top_matches.length : 0;
                    // 470f68: the Actions tab now carries two mechanisms — tools
                    // that ran and trigger phrases that scored. Badge counts both.
                    const toolCallsCount = response.data.tool_calls ? response.data.tool_calls.length : 0;
                    const actionsCount = (response.data.action_analysis ? response.data.action_analysis.length : 0) + toolCallsCount;

                    if (sourcesCount > 0) {
                        $('#mxch-sources-count').text(sourcesCount).show();
                    }
                    if (actionsCount > 0) {
                        $('#mxch-actions-count').text(actionsCount).show();
                    }
                } else {
                    $sourcesContent.html('<div class="mxch-rag-error">Unable to load document context.</div>');
                    $actionsContent.html('<div class="mxch-rag-error">No action data available.</div>');
                }
            },
            error: function() {
                $loading.hide();
                $sourcesContent.html('<div class="mxch-rag-error">Error loading context. Please try again.</div>');
                $actionsContent.html('<div class="mxch-rag-error">Error loading context. Please try again.</div>');
            }
        });
    }

    // Tab switching
    $(document).on('click', '.mxch-context-tab', function() {
        const $tab = $(this);
        const tabName = $tab.data('tab');

        // Update active tab
        $('.mxch-context-tab').removeClass('active');
        $tab.addClass('active');

        // Show/hide content
        $('.mxch-tab-content').hide();
        $('#mxch-tab-' + tabName).show();
    });

    function renderRagContext(data, $container) {
        let html = '';

        // 67fc92: "the KB was searched and nothing matched" and "nothing was
        // recorded for this row" are different facts. Retrieval keys present
        // means the search ran and was recorded (top_matches may be empty);
        // no retrieval keys means there is simply no record (older rows, or
        // turns that never consulted the knowledge base).
        const retrievalRecorded = typeof data.total_documents_checked !== 'undefined'
            || (data.top_matches && data.top_matches.length > 0);

        if (!retrievalRecorded) {
            html += '<div class="mxch-no-results"><p>No retrieval data was recorded for this response.</p></div>';
            $container.html(html);
            return;
        }

        // Hybrid keyword boost (38ffa1): rows carry matched_via + fused_rank
        // when hybrid retrieval was on for this response. Cosine % stays the
        // anchor; the chip explains WHY a low-% row ranked high.
        const topMatches = data.top_matches || [];
        const hybridOn = topMatches.some(function(m) { return m.matched_via; });

        html += '<div class="mxch-rag-summary">';
        html += '<div class="mxch-rag-summary-item"><span class="mxch-rag-label">Knowledge Base:</span> <span class="mxch-rag-value">' + escapeHtml(data.knowledge_base_type || 'WordPress Database') + '</span></div>';
        html += '<div class="mxch-rag-summary-item"><span class="mxch-rag-label">Similarity Threshold:</span> <span class="mxch-rag-value">' + Math.round((data.similarity_threshold || 0.35) * 100) + '%</span></div>';
        html += '<div class="mxch-rag-summary-item"><span class="mxch-rag-label">Documents Checked:</span> <span class="mxch-rag-value">' + (data.total_documents_checked || 0) + '</span></div>';
        if (hybridOn) {
            html += '<div class="mxch-rag-summary-item"><span class="mxch-rag-label">Retrieval:</span> <span class="mxch-rag-value">Hybrid</span></div>';
        }
        // Which keyword search ran on a Pinecone document index (plan e758fd).
        if (data.keyword_search) {
            html += '<div class="mxch-rag-summary-item"><span class="mxch-rag-value">' + escapeHtml(String(data.keyword_search)) + '</span></div>';
        }
        html += '</div>';

        if (topMatches.length === 0) {
            html += '<div class="mxch-no-results"><p>The knowledge base was searched &mdash; no documents matched this response.</p></div>';
            $container.html(html);
            return;
        }

        const groupedByUrl = {};

        data.top_matches.forEach(function(match) {
            const url = match.source_display || 'Unknown';
            if (!groupedByUrl[url]) {
                groupedByUrl[url] = {
                    url: url,
                    isUrl: url.startsWith('http'),
                    bestScore: 0,
                    usedForContext: false,
                    matchedChunks: [],
                    bestFusedRank: Infinity,
                    viaSet: {}
                };
            }

            if (match.similarity_percentage > groupedByUrl[url].bestScore) {
                groupedByUrl[url].bestScore = match.similarity_percentage;
            }

            if (match.used_for_context) {
                groupedByUrl[url].usedForContext = true;
            }

            if (match.fused_rank && match.fused_rank < groupedByUrl[url].bestFusedRank) {
                groupedByUrl[url].bestFusedRank = match.fused_rank;
            }
            if (match.matched_via) {
                groupedByUrl[url].viaSet[match.matched_via] = true;
            }

            groupedByUrl[url].matchedChunks.push({
                chunkIndex: match.chunk_index,
                score: match.similarity_percentage,
                usedForContext: match.used_for_context
            });
        });

        // Hybrid on: order by fused rank (rows without one sort last);
        // otherwise by cosine, exactly as before.
        const urlGroups = Object.values(groupedByUrl).sort(function(a, b) {
            if (hybridOn && a.bestFusedRank !== b.bestFusedRank) {
                return a.bestFusedRank - b.bestFusedRank;
            }
            return b.bestScore - a.bestScore;
        });
        const usedUrlCount = data.sources_used > 0 ? data.sources_used : urlGroups.filter(g => g.usedForContext).length;
        const chunksInfo = data.total_chunks_used > 0 ? data.total_chunks_used + ' chunks sent to AI' : '';

        html += '<div class="mxch-rag-matches">';
        html += '<h3>Retrieved Documents</h3>';
        html += '<p style="color: var(--mxch-text-secondary); font-size: 13px; margin-bottom: 16px;">' + usedUrlCount + ' source' + (usedUrlCount === 1 ? '' : 's') + ' used for response' + (chunksInfo ? ' &middot; ' + chunksInfo : '') + '</p>';

        urlGroups.forEach(function(group) {
            const cardClass = group.usedForContext ? 'mxch-rag-match-used' : 'mxch-rag-match-below';
            const statusIcon = group.usedForContext ? '&#10003;' : '&#10007;';
            const statusLabel = group.usedForContext ? 'Used' : 'Not Used';

            html += '<div class="mxch-rag-match-card ' + cardClass + '">';
            html += '<div class="mxch-rag-match-header">';
            html += '<span class="mxch-rag-match-score">' + group.bestScore + '%</span>';

            if (hybridOn) {
                const vias = Object.keys(group.viaSet);
                if (vias.length) {
                    const viaLabel = (vias.length > 1 || vias[0] === 'both') ? 'Both'
                        : (vias[0] === 'keyword' ? 'Keyword' : 'Vector');
                    html += '<span class="mxch-rag-via-chip mxch-rag-via-' + viaLabel.toLowerCase() + '">' + viaLabel + '</span>';
                }
            }

            if (group.matchedChunks.length > 1) {
                html += '<span class="mxch-rag-chunk-badge">' + group.matchedChunks.length + ' chunks</span>';
            }

            html += '<span class="mxch-rag-match-status ' + (group.usedForContext ? 'status-used' : 'status-below') + '">' + statusIcon + ' ' + statusLabel + '</span>';
            html += '</div>';

            html += '<div class="mxch-rag-match-source">';
            if (group.isUrl) {
                html += '<a href="' + escapeHtml(group.url) + '" target="_blank">' + escapeHtml(group.url) + '</a>';
            } else {
                html += escapeHtml(group.url);
            }
            html += '</div>';
            html += '</div>';
        });

        html += '</div>';
        $container.html(html);
    }

    // AI Tools trace (470f68): one card per tool EXECUTION for this message.
    // Rendered ABOVE the trigger-phrase scores — a tool that actually ran
    // outranks a phrase that merely scored.
    function renderToolCalls(toolCalls) {
        const failed = toolCalls.filter(function(t) { return !t.ok; }).length;

        let html = '<div class="mxch-rag-summary">';
        html += '<div class="mxch-rag-summary-item"><span class="mxch-rag-label">Tools Used:</span> <span class="mxch-rag-value">' + toolCalls.length + '</span></div>';
        if (failed > 0) {
            html += '<div class="mxch-rag-summary-item"><span class="mxch-rag-label">Failed:</span> <span class="mxch-rag-value" style="color: #ef4444; font-weight: 600;">' + failed + '</span></div>';
        }
        html += '</div>';

        html += '<div class="mxch-rag-matches">';
        html += '<h3>AI Tools</h3>';
        html += '<p style="color: var(--mxch-text-secondary); font-size: 13px; margin-bottom: 16px;">Tools the assistant chose and ran for this message, in order.</p>';

        toolCalls.forEach(function(tool) {
            const ok = !!tool.ok;
            const cardClass = ok ? 'mxch-rag-match-used' : 'mxch-tool-failed';
            const statusClass = ok ? 'status-used' : 'status-failed';
            const statusIcon = ok ? '&#10003;' : '&#10007;';
            const statusLabel = ok ? 'Ran' : 'Failed';

            html += '<div class="mxch-rag-match-card ' + cardClass + '">';
            html += '<div class="mxch-rag-match-header">';
            html += '<span class="mxch-rag-match-score">&#9889;</span>';
            if (typeof tool.ms === 'number') {
                html += '<span class="mxch-tool-duration">' + tool.ms + ' ms</span>';
            }
            html += '<span class="mxch-rag-match-status ' + statusClass + '">' + statusIcon + ' ' + statusLabel + '</span>';
            html += '</div>';

            html += '<div class="mxch-action-details">';
            html += '<div class="mxch-action-label">' + escapeHtml(tool.label || tool.name) + '</div>';
            html += '<div class="mxch-action-callback"><span class="mxch-action-callback-label">Tool:</span> ' + escapeHtml(tool.name) + '</div>';
            html += '</div>';

            if (!ok && tool.error) {
                html += '<div class="mxch-tool-error">' + escapeHtml(tool.error) + '</div>';
            }

            if (tool.args_redacted === 'sensitive') {
                html += '<div class="mxch-tool-redacted">Arguments not recorded &mdash; this tool is marked sensitive.</div>';
            } else if (tool.args_excerpt) {
                html += '<details class="mxch-tool-args"><summary>Arguments</summary>';
                html += '<div class="mxch-tool-args-body">' + escapeHtml(tool.args_excerpt) + '</div></details>';
            }

            html += '</div>';
        });

        html += '</div>';
        return html;
    }

    function renderActionsContext(data, $container) {
        let html = '';

        const toolCalls = (data.tool_calls && data.tool_calls.length) ? data.tool_calls : [];
        const actions = (data.action_analysis && data.action_analysis.length) ? data.action_analysis : [];

        // 95d79d's empty state now shows only when NEITHER mechanism produced
        // anything — the string itself is unchanged.
        if (toolCalls.length === 0 && actions.length === 0) {
            html += '<div class="mxch-no-results"><p>No trigger-phrase analysis for this message.</p><p style="color: var(--mxch-text-secondary); font-size: 13px; margin-top: 8px;">This panel shows how your <strong>Trigger Phrases</strong> scored &mdash; it stays empty if you have none enabled for this bot, or if the answer came from <strong>AI Tools</strong>, which don\'t produce similarity scores. It\'s recorded when the answer is generated, so it won\'t appear on older conversations.</p></div>';
            $container.html(html);
            return;
        }

        if (toolCalls.length > 0) {
            html += renderToolCalls(toolCalls);
        }

        if (actions.length === 0) {
            $container.html(html);
            return;
        }
        const triggeredAction = actions.find(a => a.triggered);
        const actionsAboveThreshold = actions.filter(a => a.above_threshold).length;

        // Summary section
        html += '<div class="mxch-rag-summary">';
        html += '<div class="mxch-rag-summary-item"><span class="mxch-rag-label">Actions Evaluated:</span> <span class="mxch-rag-value">' + actions.length + '</span></div>';
        html += '<div class="mxch-rag-summary-item"><span class="mxch-rag-label">Above Threshold:</span> <span class="mxch-rag-value">' + actionsAboveThreshold + '</span></div>';
        if (triggeredAction) {
            html += '<div class="mxch-rag-summary-item"><span class="mxch-rag-label">Triggered:</span> <span class="mxch-rag-value" style="color: #10b981; font-weight: 600;">' + escapeHtml(triggeredAction.intent_label) + '</span></div>';
        }
        html += '</div>';

        // Actions list
        html += '<div class="mxch-rag-matches">';
        html += '<h3>Action Scores</h3>';
        html += '<p style="color: var(--mxch-text-secondary); font-size: 13px; margin-bottom: 16px;">Showing all evaluated actions sorted by similarity score</p>';

        actions.forEach(function(action) {
            let cardClass = 'mxch-rag-match-below';
            let statusIcon = '&#10007;';
            let statusLabel = 'Below Threshold';

            if (action.triggered) {
                cardClass = 'mxch-action-triggered';
                statusIcon = '&#9889;';
                statusLabel = 'Triggered';
            } else if (action.above_threshold) {
                cardClass = 'mxch-rag-match-used';
                statusIcon = '&#10003;';
                statusLabel = 'Above Threshold';
            }

            html += '<div class="mxch-rag-match-card ' + cardClass + '">';
            html += '<div class="mxch-rag-match-header">';
            html += '<span class="mxch-rag-match-score">' + action.similarity_percentage + '%</span>';
            html += '<span class="mxch-action-threshold-badge">Threshold: ' + action.threshold_percentage + '%</span>';
            html += '<span class="mxch-rag-match-status ' + (action.triggered ? 'status-triggered' : (action.above_threshold ? 'status-used' : 'status-below')) + '">' + statusIcon + ' ' + statusLabel + '</span>';
            html += '</div>';

            html += '<div class="mxch-action-details">';
            html += '<div class="mxch-action-label">' + escapeHtml(action.intent_label) + '</div>';
            html += '<div class="mxch-action-callback"><span class="mxch-action-callback-label">Callback:</span> ' + escapeHtml(action.callback_function) + '</div>';
            html += '</div>';

            // Score bar visualization
            const scoreBarWidth = Math.min(action.similarity_percentage, 100);
            const thresholdPos = Math.min(action.threshold_percentage, 100);
            html += '<div class="mxch-action-score-bar">';
            html += '<div class="mxch-action-score-fill" style="width: ' + scoreBarWidth + '%;"></div>';
            html += '<div class="mxch-action-threshold-marker" style="left: ' + thresholdPos + '%;"></div>';
            html += '</div>';

            html += '</div>';
        });

        html += '</div>';
        $container.html(html);
    }

    // Escapes for both text and attribute contexts (quotes included), so a value
    // can never break out of title="", href="" or data-*="" (CVE-2026-110662).
    function escapeHtml(text) {
        if (!text && text !== 0) return '';
        return String(text)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    // Close RAG modal
    $('.mxch-modal-close').on('click', function() {
        $(this).closest('.mxch-modal-overlay').fadeOut(200);
    });

    $('.mxch-modal-overlay').on('click', function(e) {
        if ($(e.target).is('.mxch-modal-overlay')) {
            $(this).fadeOut(200);
        }
    });

    $(document).on('keydown', function(e) {
        if (e.key === 'Escape') {
            $('.mxch-modal-overlay').fadeOut(200);
        }
    });

    // ==========================================================================
    // Activity Chart
    // ==========================================================================

    // Simple chart implementation (no external dependencies)
    class SimpleChart {
        constructor(canvas, config) {
            this.canvas = canvas;
            this.ctx = canvas.getContext('2d');
            this.config = config;
            this.padding = { top: 20, right: 20, bottom: 40, left: 50 };
            this.render();
        }

        destroy() {
            this.ctx.clearRect(0, 0, this.canvas.width, this.canvas.height);
        }

        render() {
            const dpr = window.devicePixelRatio || 1;
            const rect = this.canvas.getBoundingClientRect();

            this.canvas.width = rect.width * dpr;
            this.canvas.height = rect.height * dpr;
            this.ctx.scale(dpr, dpr);

            this.canvas.style.width = rect.width + 'px';
            this.canvas.style.height = rect.height + 'px';

            const width = rect.width - this.padding.left - this.padding.right;
            const height = rect.height - this.padding.top - this.padding.bottom;

            // Find max value
            let maxValue = 0;
            this.config.datasets.forEach(dataset => {
                const max = Math.max(...dataset.data);
                if (max > maxValue) maxValue = max;
            });

            // Add some padding to max value
            maxValue = Math.ceil(maxValue * 1.1);
            if (maxValue === 0) maxValue = 10;

            // Draw grid lines
            this.ctx.strokeStyle = '#e5e7eb';
            this.ctx.lineWidth = 1;
            const gridLines = 5;

            for (let i = 0; i <= gridLines; i++) {
                const y = this.padding.top + (height / gridLines) * i;
                this.ctx.beginPath();
                this.ctx.moveTo(this.padding.left, y);
                this.ctx.lineTo(this.padding.left + width, y);
                this.ctx.stroke();

                // Draw y-axis labels
                const value = maxValue - (maxValue / gridLines) * i;
                this.ctx.fillStyle = '#6b7280';
                this.ctx.font = '12px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif';
                this.ctx.textAlign = 'right';
                this.ctx.fillText(Math.round(value), this.padding.left - 10, y + 4);
            }

            // Draw datasets
            this.config.datasets.forEach(dataset => {
                const points = [];
                const xStep = width / (this.config.labels.length - 1 || 1);

                dataset.data.forEach((value, index) => {
                    const x = this.padding.left + (xStep * index);
                    const y = this.padding.top + height - (value / maxValue * height);
                    points.push({ x, y, value });
                });

                // Draw filled area
                if (dataset.fill && dataset.backgroundColor) {
                    this.ctx.fillStyle = dataset.backgroundColor;
                    this.ctx.beginPath();
                    this.ctx.moveTo(points[0].x, this.padding.top + height);
                    points.forEach(point => {
                        this.ctx.lineTo(point.x, point.y);
                    });
                    this.ctx.lineTo(points[points.length - 1].x, this.padding.top + height);
                    this.ctx.closePath();
                    this.ctx.fill();
                }

                // Draw line
                this.ctx.strokeStyle = dataset.borderColor;
                this.ctx.lineWidth = 3;
                this.ctx.lineCap = 'round';
                this.ctx.lineJoin = 'round';

                this.ctx.beginPath();
                points.forEach((point, index) => {
                    if (index === 0) {
                        this.ctx.moveTo(point.x, point.y);
                    } else {
                        this.ctx.lineTo(point.x, point.y);
                    }
                });
                this.ctx.stroke();

                // Draw points
                points.forEach(point => {
                    this.ctx.fillStyle = '#ffffff';
                    this.ctx.beginPath();
                    this.ctx.arc(point.x, point.y, 5, 0, Math.PI * 2);
                    this.ctx.fill();
                    this.ctx.strokeStyle = dataset.borderColor;
                    this.ctx.lineWidth = 2;
                    this.ctx.stroke();
                });
            });

            // Draw x-axis labels
            const xStep = width / (this.config.labels.length - 1 || 1);
            this.ctx.fillStyle = '#6b7280';
            this.ctx.font = '12px -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif';
            this.ctx.textAlign = 'center';

            this.config.labels.forEach((label, index) => {
                const x = this.padding.left + (xStep * index);
                this.ctx.fillText(label, x, this.padding.top + height + 20);
            });
        }
    }

    // Initialize activity chart
    function initActivityChart() {
        console.log('[MxChat Chart] initActivityChart called');

        const canvas = document.getElementById('mxchat-activity-chart');
        console.log('[MxChat Chart] Canvas element:', canvas);

        if (!canvas) {
            console.log('[MxChat Chart] Canvas not found, aborting');
            return;
        }

        console.log('[MxChat Chart] mxchatChartData exists:', typeof mxchatChartData !== 'undefined');
        if (typeof mxchatChartData === 'undefined') {
            console.log('[MxChat Chart] mxchatChartData is undefined, aborting');
            return;
        }

        console.log('[MxChat Chart] Raw mxchatChartData:', mxchatChartData);

        // Check if chart already exists and destroy it
        if (canvas.chartInstance) {
            canvas.chartInstance.destroy();
        }

        const ctx = canvas.getContext('2d');
        console.log('[MxChat Chart] Canvas context:', ctx);
        console.log('[MxChat Chart] Canvas dimensions:', canvas.getBoundingClientRect());

        // Create gradient for chats line
        const chatsGradient = ctx.createLinearGradient(0, 0, 0, 300);
        chatsGradient.addColorStop(0, 'rgba(102, 126, 234, 0.3)');
        chatsGradient.addColorStop(1, 'rgba(102, 126, 234, 0.05)');

        // Create gradient for messages line
        const messagesGradient = ctx.createLinearGradient(0, 0, 0, 300);
        messagesGradient.addColorStop(0, 'rgba(118, 75, 162, 0.3)');
        messagesGradient.addColorStop(1, 'rgba(118, 75, 162, 0.05)');

        // Convert wp_localize_script objects to arrays (WordPress converts indexed arrays to objects)
        const labels = Object.values(mxchatChartData.labels);
        const chatsData = Object.values(mxchatChartData.chats).map(Number);
        const messagesData = Object.values(mxchatChartData.messages).map(Number);

        console.log('[MxChat Chart] Processed labels:', labels);
        console.log('[MxChat Chart] Processed chatsData:', chatsData);
        console.log('[MxChat Chart] Processed messagesData:', messagesData);

        // Create chart
        try {
            canvas.chartInstance = new SimpleChart(canvas, {
                labels: labels,
                datasets: [
                    {
                        label: 'Chats',
                        data: chatsData,
                        borderColor: '#667eea',
                        backgroundColor: chatsGradient,
                        fill: true
                    },
                    {
                        label: 'Messages',
                        data: messagesData,
                        borderColor: '#764ba2',
                        backgroundColor: messagesGradient,
                        fill: true
                    }
                ]
            });
            console.log('[MxChat Chart] Chart created successfully');
        } catch (error) {
            console.error('[MxChat Chart] Error creating chart:', error);
        }
    }

    // Initialize chart on page load (dashboard is shown by default)
    setTimeout(function() {
        initActivityChart();
    }, 100);

    // Reinitialize chart on window resize
    let resizeTimeout;
    $(window).on('resize', function() {
        clearTimeout(resizeTimeout);
        resizeTimeout = setTimeout(function() {
            initActivityChart();
        }, 250);
    });

    // ==========================================================================
    // Leads Tab
    // ==========================================================================

    const leadsState = {
        loaded: false,
        page: 1,
        perPage: 25,
        totalPages: 1,
        totalCount: 0,
        selected: new Set(),
        filters: {
            search: '',
            dateRange: 'all',
            status: 'all',
            pageUrl: '',
            pageTitle: ''
        },
        pendingDelete: [],
        leadsRows: [] // last-rendered rows for quick lookup
    };

    function $leads() { return $('#leads'); }

    // Called after a transcript delete from the All Chats side. Marks the Leads tab
    // data stale so the next tab visit re-fetches, and refreshes immediately if the
    // Leads tab happens to already be visible.
    function invalidateLeadsData() {
        leadsState.loaded = false;
        if ($('#leads').hasClass('active')) {
            loadLeads(1);
        }
    }

    function escapeHtmlLeads(s) {
        if (s === null || typeof s === 'undefined') return '';
        return String(s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function leadsFiltersActive() {
        const f = leadsState.filters;
        return f.search !== '' || f.dateRange !== 'all' || f.status !== 'all' || f.pageUrl !== '';
    }

    function updateClearFiltersButton() {
        if (leadsFiltersActive()) {
            $('#mxch-leads-clear-filters').show();
        } else {
            $('#mxch-leads-clear-filters').hide();
        }
    }

    function setPageFilterChip(url, title) {
        leadsState.filters.pageUrl = url || '';
        leadsState.filters.pageTitle = title || url || '';
        const $chip = $('#mxch-leads-active-page-filter');
        if (url) {
            $chip.find('.mxch-leads-page-chip-label').text('Page: ' + (title || url));
            $chip.show();
        } else {
            $chip.hide();
        }
        updateClearFiltersButton();
    }

    function loadLeads(page) {
        if (typeof page === 'number') leadsState.page = page;

        const $tbody = $('#mxch-leads-tbody');
        $tbody.html('<tr><td colspan="6" class="mxch-leads-loading"><span class="spinner is-active"></span></td></tr>');

        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_fetch_leads',
                page: leadsState.page,
                per_page: leadsState.perPage,
                search: leadsState.filters.search,
                date_range: leadsState.filters.dateRange,
                status: leadsState.filters.status,
                page_url: leadsState.filters.pageUrl
            },
            success: function(response) {
                leadsState.loaded = true;
                if (!response || !response.success) {
                    $tbody.html('<tr><td colspan="7" class="mxch-leads-empty">Error loading leads</td></tr>');
                    return;
                }
                leadsState.totalPages = response.total_pages || 1;
                leadsState.totalCount = response.total_count || 0;
                leadsState.leadsRows = response.leads || [];

                renderLeadsStats(response.stats || {});
                renderLeadsTopPages(response.top_pages || []);
                renderLeadsTable(response.leads || []);
                renderLeadsCount(response.showing_start, response.showing_end, response.total_count);
                renderLeadsPagination(response.page, response.total_pages);

                // Nav badge
                if (response.stats && typeof response.stats.total_leads === 'number') {
                    const $badge = $('#mxch-leads-nav-badge');
                    if (response.stats.total_leads > 0) {
                        $badge.text(response.stats.total_leads).show();
                    } else {
                        $badge.hide();
                    }
                }
            },
            error: function() {
                $tbody.html('<tr><td colspan="7" class="mxch-leads-empty">Error loading leads</td></tr>');
            }
        });
    }

    function renderLeadsStats(stats) {
        $('#mxch-leads-stat-total').text(stats.total_leads || 0);
        $('#mxch-leads-stat-new').text(stats.new_this_week || 0);
        $('#mxch-leads-stat-avg').text(stats.avg_convos || 0);
        const pct = stats.orphan_pct || 0;
        $('#mxch-leads-stat-orphan').text(pct + '%');
        const orphanCount = stats.orphan_count || 0;
        $('#mxch-leads-stat-orphan-sub').text(orphanCount + (orphanCount === 1 ? ' lead captured but never chatted' : ' leads captured but never chatted'));
    }

    function renderLeadsTopPages(pages) {
        const $wrap = $('#mxch-leads-toppages-list');
        if (!pages || pages.length === 0) {
            $wrap.html('<div class="mxch-leads-empty-mini">No page data yet.</div>');
            return;
        }
        let html = '';
        pages.forEach(function(p) {
            const isActive = leadsState.filters.pageUrl === p.url ? ' is-active' : '';
            html += `
                <button type="button" class="mxch-leads-toppage-row${isActive}" data-url="${escapeHtmlLeads(p.url)}" data-title="${escapeHtmlLeads(p.title)}">
                    <span class="mxch-leads-toppage-title">${escapeHtmlLeads(p.title || p.url)}</span>
                    <span class="mxch-leads-toppage-count">${p.lead_count}</span>
                </button>
            `;
        });
        $wrap.html(html);
    }

    // A lead's key is its email address, or "session:<id>" when the capture
    // had no address (c0cfaf). Email keys are lowercased exactly as before;
    // session keys pass through untouched, because the server resolves them
    // back to a real session id and case matters there. Both shapes travel on
    // the same wire field the tab has always used, so the selection set, the
    // delete call and the export call need no new parameter.
    function leadKeyOf(r) {
        const email = (r && r.email ? String(r.email) : '').trim();
        if (email) return email.toLowerCase();
        if (r && r.lead_key) return String(r.lead_key);
        return 'session:' + (r && r.latest_session_id ? r.latest_session_id : '');
    }

    function normalizeLeadKey(value) {
        const key = (value === undefined || value === null) ? '' : String(value);
        return key.indexOf('session:') === 0 ? key : key.toLowerCase();
    }

    function renderLeadsTable(rows) {
        const $tbody = $('#mxch-leads-tbody');
        if (!rows || rows.length === 0) {
            $tbody.html(`
                <tr><td colspan="7" class="mxch-leads-empty">
                    <div class="mxch-leads-empty-wrap">
                        <svg xmlns="http://www.w3.org/2000/svg" width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="8" y1="12" x2="16" y2="12"/></svg>
                        <p>No leads match the current filters.</p>
                    </div>
                </td></tr>
            `);
            return;
        }

        let html = '';
        rows.forEach(function(r) {
            const emailKey = leadKeyOf(r);
            const isChecked = leadsState.selected.has(emailKey) ? ' checked' : '';
            // Status: 'active' (has conversations), 'chat_deleted' (admin removed the chat), 'orphan' (no chat ever).
            const status = r.status || (r.is_orphan ? 'orphan' : 'active');
            const isOrphan = (status === 'orphan');
            const isChatDeleted = (status === 'chat_deleted');
            const nameLine = r.name
                ? `<span class="mxch-leads-lead-name">${escapeHtmlLeads(r.name)}</span>`
                : '';
            // A lead captured with no email address (c0cfaf) still has a
            // name; show that on the primary line rather than an empty cell,
            // and say plainly that there is no address.
            const primaryLine = r.email
                ? `<span class="mxch-leads-lead-email" title="${escapeHtmlLeads(r.email)}">${escapeHtmlLeads(r.email)}</span>`
                : `<span class="mxch-leads-lead-email">${escapeHtmlLeads(r.name || 'Unnamed lead')}</span>`;
            const secondaryLine = r.email
                ? nameLine
                : '<span class="mxch-leads-muted">No email address</span>';
            const leadCell = `
                <div class="mxch-leads-lead-cell">
                    ${primaryLine}
                    ${secondaryLine}
                </div>`;
            let countCell;
            if (isOrphan) {
                countCell = `<span class="mxch-leads-pill mxch-leads-pill-orphan">Orphan</span>`;
            } else if (isChatDeleted) {
                countCell = `<span class="mxch-leads-pill mxch-leads-pill-deleted" title="Chat was deleted by an admin">Chat deleted</span>`;
            } else {
                countCell = `<span class="mxch-leads-pill">${r.conversation_count}</span>`;
            }
            const lastCell = escapeHtmlLeads(r.last_seen_display || (isOrphan ? 'No conversation yet' : ''));
            const pageCell = r.top_page_url
                ? `<a href="${escapeHtmlLeads(r.top_page_url)}" target="_blank" rel="noopener" class="mxch-leads-page-link" title="${escapeHtmlLeads(r.top_page_url)}">${escapeHtmlLeads(r.top_page_title || r.top_page_url)}</a>`
                : '<span class="mxch-leads-muted">—</span>';
            // Consent (b062c4): 'yes'/'no' are recorded decisions; '' means the
            // capture predates the checkbox — "Not recorded", never "No".
            let consentCell;
            if (r.consent === 'yes' || r.consent === 'no') {
                const consentTitle = (r.consent_at ? 'Recorded ' + r.consent_at : '') +
                    (r.consent_label ? (r.consent_at ? ' — ' : '') + '"' + r.consent_label + '"' : '');
                consentCell = `<span class="mxch-leads-pill${r.consent === 'yes' ? ' mxch-leads-pill-consent-yes' : ' mxch-leads-pill-consent-no'}" title="${escapeHtmlLeads(consentTitle)}">${r.consent === 'yes' ? 'Yes' : 'No'}</span>`;
            } else {
                consentCell = '<span class="mxch-leads-muted" title="Captured before the consent checkbox was enabled">Not recorded</span>';
            }
            // View Convo only for active leads (orphans and chat_deleted have no viewable session).
            const viewBtn = (status === 'active' && r.latest_session_id)
                ? `<button type="button" class="mxch-btn mxch-btn-ghost mxch-btn-sm mxch-leads-view" data-session-id="${escapeHtmlLeads(r.latest_session_id)}" title="View latest conversation">
                        <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                        <span>View convo</span>
                    </button>`
                : '';
            const deleteBtn = !canManage ? '' : `<button type="button" class="mxch-btn mxch-btn-ghost mxch-btn-sm mxch-btn-danger-ghost mxch-leads-delete-row" data-email="${escapeHtmlLeads(emailKey)}" title="Delete lead">
                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/></svg>
                </button>`;

            const rowStateClass = isOrphan ? ' is-orphan' : (isChatDeleted ? ' is-chat-deleted' : '');
            html += `
                <tr class="mxch-leads-row${rowStateClass}" data-email="${escapeHtmlLeads(emailKey)}">
                    <td class="mxch-leads-col-check"><input type="checkbox" class="mxch-leads-rowcheck"${isChecked}></td>
                    <td class="mxch-leads-col-lead">${leadCell}</td>
                    <td class="mxch-leads-col-count">${countCell}</td>
                    <td class="mxch-leads-col-last">${lastCell}</td>
                    <td class="mxch-leads-col-page">${pageCell}</td>
                    <td class="mxch-leads-col-consent">${consentCell}</td>
                    <td class="mxch-leads-col-actions">${viewBtn}${deleteBtn}</td>
                </tr>
            `;
        });

        $tbody.html(html);
        updateLeadsSelectionUI();
    }

    function renderLeadsCount(start, end, total) {
        if (!total) {
            $('#mxch-leads-count').text('0 leads');
        } else {
            $('#mxch-leads-count').text(start + '-' + end + ' / ' + total + ' leads');
        }
    }

    function renderLeadsPagination(currentPage, totalPages) {
        const $c = $('#mxch-leads-pagination');
        if (!totalPages || totalPages <= 1) { $c.html(''); return; }
        let html = '<div class="mxch-pagination-btns">';
        if (currentPage > 1) {
            html += `<button class="mxch-page-btn" data-page="${currentPage - 1}">&laquo;</button>`;
        }
        html += `<span class="mxch-page-info">${currentPage} / ${totalPages}</span>`;
        if (currentPage < totalPages) {
            html += `<button class="mxch-page-btn" data-page="${currentPage + 1}">&raquo;</button>`;
        }
        html += '</div>';
        $c.html(html);
    }

    function updateLeadsSelectionUI() {
        const count = leadsState.selected.size;
        const $countEl = $('#mxch-leads-selected-count');
        const $del = $('#mxch-leads-delete-selected');
        if (count > 0) {
            $countEl.text(count + ' selected').addClass('has-selection');
            $del.prop('disabled', false);
        } else {
            $countEl.text('0').removeClass('has-selection');
            $del.prop('disabled', true);
        }
        // Selected-scope export menu items
        $('#mxch-leads-export-menu button[data-scope="selected"]').prop('disabled', count === 0);

        // Select-all checkbox state
        const $checks = $('.mxch-leads-rowcheck');
        const checked = $checks.filter(':checked').length;
        const total = $checks.length;
        $('#mxch-leads-select-all').prop('checked', total > 0 && checked === total);
        $('#mxch-leads-select-all').prop('indeterminate', checked > 0 && checked < total);
    }

    // Trigger leads load when switching to the tab (works alongside the main nav handler above).
    $('.mxch-nav-link[data-target="leads"], .mxch-mobile-nav-link[data-target="leads"]').on('click', function() {
        if (!leadsState.loaded) {
            loadLeads(1);
        }
    });

    // Filter: search (debounced)
    let leadsSearchTimer;
    $('#mxch-leads-search').on('input', function() {
        clearTimeout(leadsSearchTimer);
        const val = $(this).val();
        leadsSearchTimer = setTimeout(function() {
            leadsState.filters.search = (val || '').trim();
            updateClearFiltersButton();
            loadLeads(1);
        }, 300);
    });

    // Filter: date range
    $('#mxch-leads-date-range').on('change', function() {
        leadsState.filters.dateRange = $(this).val();
        updateClearFiltersButton();
        loadLeads(1);
    });

    // Filter: status
    $('#mxch-leads-status').on('change', function() {
        leadsState.filters.status = $(this).val();
        updateClearFiltersButton();
        loadLeads(1);
    });

    // Clear filters
    $('#mxch-leads-clear-filters').on('click', function() {
        leadsState.filters = { search: '', dateRange: 'all', status: 'all', pageUrl: '', pageTitle: '' };
        $('#mxch-leads-search').val('');
        $('#mxch-leads-date-range').val('all');
        $('#mxch-leads-status').val('all');
        setPageFilterChip('', '');
        loadLeads(1);
    });

    // Remove page chip
    $leads().on('click', '.mxch-leads-page-chip-remove', function() {
        setPageFilterChip('', '');
        loadLeads(1);
    });

    // Top Pages click -> set filter
    $leads().on('click', '.mxch-leads-toppage-row', function() {
        const url = $(this).data('url') || '';
        const title = $(this).data('title') || '';
        setPageFilterChip(url, title);
        loadLeads(1);
    });

    // Pagination click
    $leads().on('click', '#mxch-leads-pagination .mxch-page-btn', function() {
        const p = parseInt($(this).data('page'), 10);
        if (p > 0) loadLeads(p);
    });

    // Select-all
    $('#mxch-leads-select-all').on('change', function() {
        const on = $(this).is(':checked');
        $('.mxch-leads-rowcheck').prop('checked', on);
        $('.mxch-leads-row').each(function() {
            const email = normalizeLeadKey($(this).data('email'));
            if (on) {
                leadsState.selected.add(email);
            } else {
                leadsState.selected.delete(email);
            }
        });
        updateLeadsSelectionUI();
    });

    // Row checkbox
    $leads().on('change', '.mxch-leads-rowcheck', function() {
        const email = normalizeLeadKey($(this).closest('.mxch-leads-row').data('email'));
        if ($(this).is(':checked')) {
            leadsState.selected.add(email);
        } else {
            leadsState.selected.delete(email);
        }
        updateLeadsSelectionUI();
    });

    // View convo -> jump to All Chats tab and open the session
    $leads().on('click', '.mxch-leads-view', function() {
        const sid = $(this).attr('data-session-id');
        if (!sid) return;
        $('.mxch-nav-link[data-target="all-chats"]').trigger('click');
        // selectChat is defined earlier in this closure
        if (typeof selectChat === 'function') {
            setTimeout(function() { selectChat(sid); }, 30);
        }
    });

    // Row delete -> confirm for one
    $leads().on('click', '.mxch-leads-delete-row', function() {
        const email = $(this).data('email');
        if (!email) return;
        openLeadsConfirm([String(email)]);
    });

    // Bulk delete -> confirm for N
    $('#mxch-leads-delete-selected').on('click', function() {
        if (leadsState.selected.size === 0) return;
        openLeadsConfirm(Array.from(leadsState.selected));
    });

    function openLeadsConfirm(emails) {
        leadsState.pendingDelete = emails;
        const count = emails.length;
        const msg = count === 1
            ? 'Delete lead "' + emails[0] + '" and all of their conversations?'
            : 'Delete ' + count + ' leads and all of their conversations?';
        $('#mxch-leads-confirm-body').text(msg);
        $('#mxch-leads-confirm').fadeIn(120);
    }

    function closeLeadsConfirm() {
        $('#mxch-leads-confirm').fadeOut(120);
        leadsState.pendingDelete = [];
    }

    $leads().on('click', '[data-mxch-leads-close]', closeLeadsConfirm);

    $('#mxch-leads-confirm-go').on('click', function() {
        const emails = leadsState.pendingDelete.slice();
        if (!emails.length) { closeLeadsConfirm(); return; }

        const $btn = $(this).prop('disabled', true).text('Deleting...');

        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_delete_leads',
                security: $('#mxchat_leads_delete_nonce').val(),
                emails: emails
            },
            success: function(response) {
                $btn.prop('disabled', false).text('Delete permanently');
                closeLeadsConfirm();
                if (response && response.success) {
                    emails.forEach(function(e) { leadsState.selected.delete(normalizeLeadKey(e)); });
                    loadLeads(leadsState.page);
                } else {
                    alert((response && response.data && response.data.message) || 'Failed to delete leads.');
                }
            },
            error: function() {
                $btn.prop('disabled', false).text('Delete permanently');
                alert('Network error while deleting.');
            }
        });
    });

    // Export dropdown
    $('#mxch-leads-export-btn').on('click', function(e) {
        e.stopPropagation();
        $('#mxch-leads-export-menu').toggleClass('is-open');
    });

    $(document).on('click', function() {
        $('#mxch-leads-export-menu').removeClass('is-open');
    });

    $('#mxch-leads-export-menu').on('click', function(e) { e.stopPropagation(); });

    $('#mxch-leads-export-menu button').on('click', function() {
        if ($(this).prop('disabled')) return;
        const scope = $(this).data('scope') || 'all';
        const fields = $(this).data('fields') || 'email_and_name';
        submitLeadsExport(scope, fields);
        $('#mxch-leads-export-menu').removeClass('is-open');
    });

    function submitLeadsExport(scope, fields) {
        const $form = $('<form>', { method: 'POST', action: ajaxurl, style: 'display:none;' });
        $form.append($('<input>', { type: 'hidden', name: 'action', value: 'mxchat_export_leads' }));
        $form.append($('<input>', { type: 'hidden', name: 'security', value: $('#mxchat_leads_export_nonce').val() }));
        $form.append($('<input>', { type: 'hidden', name: 'scope', value: scope }));
        $form.append($('<input>', { type: 'hidden', name: 'fields', value: fields }));
        if (scope === 'selected') {
            Array.from(leadsState.selected).forEach(function(e) {
                $form.append($('<input>', { type: 'hidden', name: 'emails[]', value: e }));
            });
        }
        $form.appendTo('body').submit().remove();
    }

    // Preload leads metadata on page load (for the nav badge count only) without rendering.
    // We keep this light — the full fetch only runs when the tab is clicked.
    $.ajax({
        url: ajaxurl,
        type: 'POST',
        data: { action: 'mxchat_fetch_leads', page: 1, per_page: 1 },
        success: function(response) {
            if (response && response.success && response.stats) {
                const total = response.stats.total_leads || 0;
                const $badge = $('#mxch-leads-nav-badge');
                if (total > 0) $badge.text(total).show();
            }
        }
    });
});
