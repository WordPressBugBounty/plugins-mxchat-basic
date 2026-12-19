jQuery(document).ready(function($) {
    // ========================================
    // UNIQUE URL GENERATOR FOR DIRECT CONTENT
    // ========================================

    // Show/hide generate button based on checkbox
    $('#mxchat-unique-url-toggle').on('change', function() {
        const $button = $('#mxchat-generate-unique-url');
        const $urlInput = $('#article_url');

        if ($(this).is(':checked')) {
            $button.show();
            // If URL field is empty and checkbox is enabled, generate immediately
            if (!$urlInput.val()) {
                generateUniqueUrl();
            }
        } else {
            $button.hide();
        }
    });

    // Generate unique URL when button is clicked
    $('#mxchat-generate-unique-url').on('click', function() {
        generateUniqueUrl();
    });

    // Function to generate unique URL
    function generateUniqueUrl() {
        const $urlInput = $('#article_url');
        let baseUrl = $urlInput.val().trim();

        // If no URL provided, use a default
        if (!baseUrl) {
            baseUrl = window.location.origin;
        }

        // Split URL into base and hash fragment
        let hashFragment = '';
        if (baseUrl.includes('#')) {
            const parts = baseUrl.split('#');
            baseUrl = parts[0];
            hashFragment = '#' + parts[1];
        }

        // Remove any existing ref parameter (matches ref=anything up to & or end of string)
        baseUrl = baseUrl.replace(/[?&]ref=[^&]+(&|$)/, function(match, ending) {
            // If it ends with &, keep it; otherwise remove the whole thing
            return ending === '&' ? '&' : '';
        });

        // Clean up any trailing ? or & from URL
        baseUrl = baseUrl.replace(/[?&]$/, '');

        // Generate unique reference (timestamp only for cleaner URLs)
        const timestamp = Date.now();
        const uniqueRef = timestamp;

        // Add the unique reference as a query parameter (before hash)
        const separator = baseUrl.includes('?') ? '&' : '?';
        const uniqueUrl = baseUrl + separator + 'ref=' + uniqueRef + hashFragment;

        // Update the input field
        $urlInput.val(uniqueUrl);

        // Visual feedback
        $urlInput.css('background-color', '#e7f7e7');
        setTimeout(function() {
            $urlInput.css('background-color', '');
        }, 1000);
    }

    // ========================================
    // QUEUE PROCESSING SYSTEM
    // ========================================

    let isProcessingQueue = false;
    let currentQueueId = null;
    let currentQueueType = null;
    let waitingInFlight = 0; // rows of the queue still in flight elsewhere, shown on the card (plan 15eaa6)

    // Items processed at a time (plan 2704af): 5 on a server that keeps up. After a batch with a
    // request that did not come back, or one that took over 30 s: 2, then 1. Up again after three
    // clean batches.
    const BATCH_STEPS = [5, 2, 1];
    const SLOW_BATCH_MS = 30000;
    // An HTTP 500 within this long is PHP that stopped with an error; a slower one may be a proxy giving up
    // while PHP works on, and is taken as a lost request (the server's DEAD_REQUEST_QUICK, plan 2704af).
    const DEAD_QUICK_MS = 10000;
    const CLEAN_BATCHES_UP = 3;
    let batchStep = 0;
    let cleanBatches = 0;

    // How long to leave a server alone after lost requests, by how many times in a row (plan 2704af)
    const PAUSES_MS = [2000, 5000, 10000, 20000, 30000, 60000];
    let lostInARow = 0;
    let refusedInARow = 0;
    let unreadableInARow = 0;

    // Past this a request is not waited for: its row is handed out again after 5 minutes anyway (plan 2704af)
    const REQUEST_TIMEOUT_MS = 300000;

    // Requests that did not come back, told to the server with the next call (plan 2704af)
    let failedReports = [];

    // While rows of the queue are still in flight elsewhere (a closed tab, an interrupted
    // request), check again after this long (plan 15eaa6)
    const WAIT_POLL_MS = 10000;

    // Check if we should start queue processing on page load
    checkForActiveQueues();
    
    // Form submission handler - triggers queue processing
    $('#mxchat-url-form').on('submit', function(e) {
        //console.log('MxChat: Form submitted, queue will be created');

        // Don't prevent default - let form submit normally
        // But schedule a check after redirect
        localStorage.setItem('mxchat_check_queue_after_submit', Date.now().toString());
    });

    // Check if we just submitted a form and need to start processing
    const justSubmitted = localStorage.getItem('mxchat_check_queue_after_submit');
    if (justSubmitted) {
        const submitTime = parseInt(justSubmitted);
        const now = Date.now();
        
        // If submitted within last 10 seconds, wait for queue to be created
        if (now - submitTime < 10000) {
            //console.log('MxChat: Form was just submitted, waiting for queue creation...');
            localStorage.removeItem('mxchat_check_queue_after_submit');
            
            // Show processing message
            if ($('.mxchat-processing-message').length === 0) {
                const message = $('<div class="mxchat-processing-message" style="text-align: center; padding: 15px; background: #f0f7ff; border-radius: 8px; margin-top: 15px;">⏳ Queue created! Processing will start in a moment...</div>');
                $('.mxchat-import-section').after(message);
            }
            
            // Check for queue multiple times with increasing delays
            setTimeout(function() { checkForActiveQueues(); }, 1000);
            setTimeout(function() { checkForActiveQueues(); }, 2000);
            setTimeout(function() { checkForActiveQueues(); }, 3000);
            setTimeout(function() { checkForActiveQueues(); }, 5000);
        }
    }
    
function checkForActiveQueues() {
    $.ajax({
        url: ajaxurl,
        type: 'POST',
        data: {
            action: 'mxchat_get_status_updates',
            nonce: mxchatAdmin.status_nonce
        },
        success: function(response) {
            //console.log('MxChat: Checking for active queues...', response);
            
            if (response.sitemap_queue_id && response.sitemap_status) {
                if (response.sitemap_status.status === 'processing') {
                    //console.log('MxChat: Found active sitemap queue:', response.sitemap_queue_id);
                    startQueueProcessing(response.sitemap_queue_id, 'sitemap');
                } else if (response.sitemap_status.status === 'complete') {
                    //console.log('MxChat: Sitemap queue already complete');
                    // ADD THIS LINE:
                    $('.mxchat-processing-message').remove();
                    // Show completed status card (no auto-refresh)
                    updateSitemapStatus(response.sitemap_status);
                }
            }
            
            if (response.pdf_queue_id && response.pdf_status) {
                if (response.pdf_status.status === 'processing') {
                    //console.log('MxChat: Found active PDF queue:', response.pdf_queue_id);
                    startQueueProcessing(response.pdf_queue_id, 'pdf');
                } else if (response.pdf_status.status === 'complete') {
                    //console.log('MxChat: PDF queue already complete');
                    // ADD THIS LINE:
                    $('.mxchat-processing-message').remove();
                    // Show completed status card (no auto-refresh)
                    updatePdfStatus(response.pdf_status);
                }
            }

            // A long document imported a chunk at a time (plan 15eaa6)
            if (response.document_queue_id && response.document_status) {
                if (response.document_status.status === 'processing') {
                    startQueueProcessing(response.document_queue_id, 'document');
                } else if (response.document_status.status === 'complete') {
                    $('.mxchat-processing-message').remove();
                    updateDocumentStatus(response.document_status);
                }
            }
            
            // ADD THIS: If no queues found at all, remove the message
            if (!response.sitemap_queue_id && !response.pdf_queue_id && !response.document_queue_id) {
                $('.mxchat-processing-message').remove();
            }
        },
        error: function(xhr, status, error) {
            console.error('MxChat: Error checking for active queues:', error);
            // ADD THIS: Remove message on error too
            $('.mxchat-processing-message').remove();
        }
    });
}
    
    /**
     * Start processing a queue
     */
    function startQueueProcessing(queueId, queueType) {
        if (isProcessingQueue) {
            //console.log('MxChat: Already processing a queue, skipping');
            return;
        }

        isProcessingQueue = true;
        currentQueueId = queueId;
        currentQueueType = queueType;
        batchStep = 0;
        cleanBatches = 0;
        lostInARow = 0;
        refusedInARow = 0;
        unreadableInARow = 0;
        failedReports = [];

        //console.log('MxChat: Starting queue processing:', queueId, queueType);

        // Remove any "waiting" messages
        $('.mxchat-processing-message').remove();

        // Create or update status card
        createOrUpdateStatusCard(queueType);

        // Start real-time entries polling if function exists
        if (typeof startEntriesPolling === 'function') {
            startEntriesPolling();
        }

        // Start the batch processing loop
        processNextBatch();
    }

    /**
     * A call about the queue, taking along the requests that did not come back since the last one
     * (plan 2704af): the server writes down why. Kept for the next call when this one fails too.
     * Fails with { httpStatus, unreadable }: an answer that came but is not one (text printed in front
     * of it, a page instead of it) is unreadable, whatever type it came as.
     */
    function queueCall(data) {
        const reports = failedReports;
        if (reports.length > 0) {
            failedReports = [];
            data.failed_requests = JSON.stringify(reports);
        }
        return new Promise(function(resolve, reject) {
            $.ajax({
                url: ajaxurl,
                type: 'POST',
                timeout: REQUEST_TIMEOUT_MS,
                data: data
            }).then(function(response) {
                refusedInARow = 0;
                if (response && typeof response === 'object') {
                    resolve(response);
                } else {
                    reject({ httpStatus: 200, unreadable: true });
                }
            }, function(xhr, status) {
                const unreadable = status === 'parsererror';
                if (!unreadable) {
                    failedReports = reports.concat(failedReports).slice(-25);
                }
                reject({ httpStatus: (xhr && xhr.status) || 0, unreadable: unreadable });
            });
        });
    }

    /**
     * Fewer items at a time while the server struggles, more again once it keeps up (plan 2704af)
     */
    function adaptBatchSize(struggling) {
        if (struggling) {
            cleanBatches = 0;
            batchStep = Math.min(batchStep + 1, BATCH_STEPS.length - 1);
        } else if (batchStep > 0 && ++cleanBatches >= CLEAN_BATCHES_UP) {
            cleanBatches = 0;
            batchStep--;
        }
    }

    /**
     * Go on, after a breather when requests were just lost (plan 2704af)
     */
    function continueAfterPause(next) {
        if (lostInARow === 0) {
            next();
            return;
        }
        setTimeout(function() {
            if (isProcessingQueue) {
                next();
            }
        }, PAUSES_MS[Math.min(lostInARow, PAUSES_MS.length) - 1]);
    }

    /**
     * A call about the queue did not work (plan 2704af). The import is not reported complete for that.
     */
    function queueCallFailed(failure) {
        if (!isProcessingQueue) {
            return;
        }
        if (failure && failure.unreadable) {
            answerUnreadable();
        } else {
            serverUnreachable((failure && failure.httpStatus) || 0);
        }
    }

    /**
     * The server does not answer: say so and try again, a little later each time. Refused calls (an
     * expired session, a firewall) are not going to work later: the import pauses until the page is
     * reloaded.
     */
    function serverUnreachable(httpStatus) {
        adaptBatchSize(true);
        lostInARow++;
        const refused = httpStatus >= 400 && httpStatus < 500 && httpStatus !== 408 && httpStatus !== 429;
        refusedInARow = refused ? refusedInARow + 1 : 0;
        if (refusedInARow >= 3) {
            pauseImport('paused', httpStatus);
            return;
        }
        showServerNote('unreachable', httpStatus);
        continueAfterPause(verifyQueueCompletion);
    }

    /**
     * The server answers, but not with an answer that can be read. That says nothing about how it
     * keeps up, so the pace stays. Every unread answer can be items handed out and not processed:
     * after three rounds the import pauses instead of using their attempts up.
     */
    function answerUnreadable() {
        unreadableInARow++;
        if (unreadableInARow >= 3) {
            pauseImport('unreadablePaused', 0);
            return;
        }
        showServerNote('unreadable', 0);
        setTimeout(function() {
            if (isProcessingQueue) {
                verifyQueueCompletion();
            }
        }, WAIT_POLL_MS);
    }

    function pauseImport(note, httpStatus) {
        isProcessingQueue = false;
        waitingInFlight = 0;
        if (typeof stopEntriesPolling === 'function') {
            stopEntriesPolling();
        }
        showServerNote(note, httpStatus);
    }

    /**
     * A line under the card's progress about the server itself (plan 2704af); the next progress redraw
     * replaces it.
     */
    function showServerNote(kind, httpStatus) {
        const text = window.mxchatQueueText || {};
        const fallback = {
            unreachable: 'The server is not answering (%s). Trying again shortly.',
            paused: 'The server is not answering (%s). The import is paused: reload this page to go on with it.',
            unreadable: 'The answer from the server could not be read. Trying again shortly.',
            unreadablePaused: 'The answers from the server could not be read. The import is paused: reload this page to go on with it.'
        };
        const reason = httpStatus ? 'HTTP ' + httpStatus : (text.noConnection || 'no connection');
        const title = currentQueueType === 'pdf' ? 'PDF Processing' : (currentQueueType === 'document' ? 'Document Processing' : 'Sitemap Processing');
        const $card = $('.mxchat-status-card:contains("' + title + '")');
        $card.find('.mxchat-status-waiting-note, .mxchat-status-server-note').remove();
        $card.find('.mxchat-status-details').append(
            $('<p class="mxchat-status-server-note" role="status"></p>').text((text[kind] || fallback[kind]).replace('%s', reason))
        );
    }

    /**
     * Requests that did not finish and why, as the server sums them up (plan 2704af). Text only.
     */
    function queueProblemsHtml(problems) {
        if (!problems || !Array.isArray(problems.lines) || problems.lines.length === 0) {
            return '';
        }
        let html = '<div class="mxch-notice mxch-notice-warning mxch-notice-block mxchat-queue-problems">';
        html += '<svg class="mxch-notice-icon" xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>';
        html += '<div class="mxch-notice-body"><strong>' + escapeQueueText(problems.title) + '</strong>';
        problems.lines.forEach(function(line) {
            html += '<p>' + escapeQueueText(line) + '</p>';
        });
        if (problems.advice) {
            html += '<p>' + escapeQueueText(problems.advice) + '</p>';
        }
        return html + '</div></div>';
    }

    /**
     * Process the next batch of items (5 at a time, fewer while the server struggles)
     */
    function processNextBatch() {
        if (!isProcessingQueue) {
            //console.log('MxChat: Processing stopped');
            return;
        }

        // Fetch the next batch of items
        const asked = BATCH_STEPS[batchStep];
        const fetchPromises = [];

        for (let i = 0; i < asked; i++) {
            const promise = queueCall({
                action: 'mxchat_get_next_queue_item',
                nonce: mxchatAdmin.queue_nonce,
                queue_id: currentQueueId
            }).catch(function(failure) {
                // The others may have been handed items: those are processed, not left behind (plan 2704af)
                return { failure: failure };
            });
            fetchPromises.push(promise);
        }

        // Wait for all fetch requests to complete
        Promise.all(fetchPromises).then(function(responses) {
            // Filter out completed/error responses and extract items
            const items = [];
            let queueComplete = false;
            let queueWaiting = false;
            let lostCalls = 0;
            let failure = null;

            for (let response of responses) {
                if (response.failure) {
                    // One that was not answered at all says more than one that could not be read
                    if (!response.failure.unreadable) {
                        lostCalls++;
                    }
                    if (!failure || failure.unreadable) {
                        failure = response.failure;
                    }
                } else if (response.success && response.data && response.data.item) {
                    items.push(response.data.item);
                } else if (response.data && response.data.wait) {
                    // Rows of this queue are still in flight elsewhere (plan 15eaa6)
                    queueWaiting = true;
                } else if (response.data && response.data.complete) {
                    queueComplete = true;
                }
            }

            // No items to process: done only when the server says so and nothing is in flight;
            // otherwise check the queue, which waits for rows still in flight (plan 15eaa6)
            if (items.length === 0) {
                if (failure) {
                    queueCallFailed(failure);
                } else if (queueComplete && !queueWaiting) {
                    handleQueueComplete();
                } else {
                    verifyQueueCompletion();
                }
                return;
            }

            // Items again: nothing to wait for (plan 15eaa6)
            waitingInFlight = 0;
            unreadableInARow = 0;

            // Process all items in this batch simultaneously
            const batchStarted = Date.now();
            const processPromises = items.map(item => processQueueItem(item));

            // Wait for all items to finish processing
            Promise.all(processPromises).then(function(outcomes) {
                // Requests that did not come back, and how long the batch took, set the pace (plan 2704af).
                // A sitemap batch waits for the pages it fetches: that says nothing about this server.
                // Only a server that did not take or finish a request gets a breather; one whose PHP
                // stopped with an error (a quick HTTP 500, the reason is on the row) goes on at once, fewer at a time.
                const lost = lostCalls > 0 || outcomes.indexOf('lost') !== -1;
                const died = outcomes.indexOf('died') !== -1;
                const slow = currentQueueType !== 'sitemap' && Date.now() - batchStarted > SLOW_BATCH_MS;
                adaptBatchSize(lost || died || slow);
                lostInARow = lost ? lostInARow + 1 : 0;

                // Update progress after batch completes
                updateQueueProgress();

                // If we got fewer items than asked for, queue might be done
                if (items.length < asked || queueComplete) {
                    continueAfterPause(verifyQueueCompletion);
                } else {
                    // Process next batch immediately
                    continueAfterPause(processNextBatch);
                }
            }).catch(function(error) {
                console.error('MxChat: Error processing batch:', error);
                // Continue anyway
                updateQueueProgress();
                setTimeout(function() {
                    processNextBatch();
                }, 1000);
            });

        }).catch(function(error) {
            console.error('MxChat: Error fetching batch:', error);
            // Verify queue status before retrying
            setTimeout(function() {
                verifyQueueCompletion();
            }, 2000);
        });
    }
    
    /**
     *   Verify if queue is actually complete
     * Prevents infinite loops when last item fails
     */
    function verifyQueueCompletion() {
        //console.log('MxChat: Verifying queue completion status...');
        
        queueCall({
            action: 'mxchat_get_queue_status',
            nonce: mxchatAdmin.queue_nonce,
            queue_id: currentQueueId
        }).then(function(response) {
                if (response.success) {
                    const status = response.data;
                    
                    // Done only when nothing is pending, in flight or failed. Failed rows get one
                    // more round of get-next calls: those hand a row out again while it has
                    // attempts left, else answer complete (plan 15eaa6)
                    if (status.pending === 0 && status.processing === 0 && !status.failed) {
                        handleQueueComplete();
                    } else if (status.pending === 0 && status.processing > 0) {
                        // Only rows another request still holds: wait for them and check again.
                        // They are handed out again once they are 5 minutes old (plans 495b92, 15eaa6)
                        waitForInFlight(status);
                    } else {
                        // Still has items, try to continue
                        processNextBatch();
                    }
                } else {
                    // Can't verify, assume complete to prevent infinite loop
                    //console.log('MxChat: Could not verify queue status, assuming complete');
                    handleQueueComplete();
                }
        }, function(failure) {
            // No answer says nothing about the queue: it used to be reported complete here (plan 2704af)
            queueCallFailed(failure);
        });
    }
    
    /**
     * Wait for rows of the queue still in flight elsewhere (plan 15eaa6): say so on the card and
     * check the queue again shortly. The card never says Complete while rows are outstanding.
     */
    function waitForInFlight(status) {
        if (!isProcessingQueue) {
            return;
        }
        waitingInFlight = Number(status.processing) || 0;
        if (currentQueueType === 'pdf') {
            updatePdfStatusFromQueue(status);
        } else if (currentQueueType === 'document') {
            updateDocumentStatusFromQueue(status);
        } else {
            updateSitemapStatusFromQueue(status);
        }
        appendWaitingNote();
        setTimeout(function() {
            if (isProcessingQueue) {
                verifyQueueCompletion();
            }
        }, WAIT_POLL_MS);
    }

    /**
     * The waiting note under the card's progress (plan 15eaa6), while rows are in flight elsewhere.
     */
    function appendWaitingNote() {
        if (!waitingInFlight || !isProcessingQueue) {
            return;
        }
        const title = currentQueueType === 'pdf' ? 'PDF Processing' : (currentQueueType === 'document' ? 'Document Processing' : 'Sitemap Processing');
        const unit = currentQueueType === 'pdf' ? 'pages' : (currentQueueType === 'document' ? 'chunks' : 'URLs');
        const $card = $('.mxchat-status-card:contains("' + title + '")');
        $card.find('.mxchat-status-waiting-note').remove();
        $card.find('.mxchat-status-details').append(
            '<p class="mxchat-status-waiting-note"><strong>Waiting:</strong> ' + waitingInFlight + ' ' + unit +
            ' still in progress. Any left behind by a closed tab are picked up again after 5 minutes.</p>'
        );
    }

    /**
     * Process a single queue item
     * Returns a Promise that resolves when processing is complete: 'done', 'failed' (the server said
     * why), 'died' (PHP stopped with an error: HTTP 500) or 'lost' (no answer came back)
     */
    function processQueueItem(item) {
        const started = Date.now();
        return $.ajax({
            url: ajaxurl,
            type: 'POST',
            timeout: REQUEST_TIMEOUT_MS,
            data: {
                action: 'mxchat_process_queue_item',
                nonce: mxchatAdmin.queue_nonce,
                item_id: item.id,
                attempt: item.attempt, // whose claim this is: a late request cannot speak for a newer one (plan 2704af)
                item_type: item.type,
                item_data: item.data,
                bot_id: item.bot_id
            }
        }).then(function(response) {
            if (response.success) {
                // Item processed successfully
                //console.log('MxChat: Item processed successfully:', item.id);
                return 'done';
            } else {
                // Item failed but we KEEP GOING
                console.warn('MxChat: Item processing failed (will continue):', item.type, item.id);
                console.warn('MxChat: Error details:', response.data);
                return 'failed';
            }
        }).catch(function(xhr, status, error) {
            // Network error - log it but KEEP GOING, and tell the server what was seen (plan 2704af)
            console.error('MxChat: AJAX/Network error processing item:', item.id, error);
            const httpStatus = (xhr && xhr.status) || 0;
            let kind = httpStatus ? 'http' : 'network';
            if (status === 'timeout') {
                kind = 'timeout';
            } else if (status === 'parsererror') {
                // An answer came, with something printed in front of it: not a server that cannot keep up
                kind = 'parse';
            }
            failedReports.push({
                id: item.id,
                attempt: item.attempt,
                status: httpStatus,
                seconds: Math.round((Date.now() - started) / 1000),
                kind: kind
            });
            if (kind === 'parse') {
                return 'failed';
            }
            return httpStatus === 500 && Date.now() - started < DEAD_QUICK_MS ? 'died' : 'lost';
        });
    }
    
    /**
     * Update queue progress (fetches latest stats)
     */
    function updateQueueProgress() {
        queueCall({
            action: 'mxchat_get_queue_status',
            nonce: mxchatAdmin.queue_nonce,
            queue_id: currentQueueId
        }).then(function(response) {
                if (response.success) {
                    const status = response.data;
                    
                    // Update the appropriate status card
                    if (currentQueueType === 'pdf') {
                        updatePdfStatusFromQueue(status);
                    } else if (currentQueueType === 'document') {
                        updateDocumentStatusFromQueue(status);
                    } else {
                        updateSitemapStatusFromQueue(status);
                    }
                    // A redraw that lands after the queue started waiting keeps the note (plan 15eaa6)
                    appendWaitingNote();
                }
        }, function() {
            // Only a redraw: the next one tries again
        });
    }
    
    /**
     * Handle queue completion
     *  NO AUTO-REFRESH - Show completed card with errors until dismissed
     */
    function handleQueueComplete() {
        isProcessingQueue = false;
        waitingInFlight = 0;

        // Stop real-time entries polling if function exists
        if (typeof stopEntriesPolling === 'function') {
            stopEntriesPolling();
        }

        // Refresh the knowledge base table with properly grouped entries
        refreshKnowledgeBaseTable();

        // Get final status with error details
        queueCall({
            action: 'mxchat_get_queue_status',
            nonce: mxchatAdmin.queue_nonce,
            queue_id: currentQueueId
        }).then(function(response) {
                if (response.success) {
                    const status = response.data;
                    
                    // Show completed status card (NO REFRESH)
                    if (currentQueueType === 'pdf') {
                        showCompletedPdfCard(status);
                    } else if (currentQueueType === 'document') {
                        showCompletedDocumentCard(documentResultFromQueue(status));
                    } else {
                        showCompletedSitemapCard(status);
                    }
                    
                    // Mark the queue as complete on server
                    markQueueAsComplete(currentQueueId);
                    
                    // Show notification based on results
                    if (status.failed > 0) {
                        showNotification('warning', 
                            `Processing completed: ${status.completed} succeeded, ${status.failed} failed. ` +
                            `Review errors below and dismiss when ready.`
                        );
                    } else {
                        showNotification('success', 
                            `Processing completed successfully! All ${status.completed} items processed. ` +
                            `Dismiss the status card when ready.`
                        );
                    }
                    
                    // NO AUTO-REFRESH - User must manually dismiss
                } else {
                    // Couldn't get final status, just show generic completion
                    showNotification('success', 'Processing completed! Refresh page to see final results.');
                }
        }, function() {
            // Error getting final status
            showNotification('success', 'Processing completed! Refresh page to see final results.');
        });
    }
    
    /**
     *   Show completed PDF card with full error details (NO RETRY BUTTON)
     */
    function showCompletedPdfCard(status) {
        let $card = $('.mxchat-status-card:contains("PDF Processing")');
        
        if ($card.length === 0) {
            return;
        }
        
        // Remove processing UI elements
        $card.find('.mxchat-stop-form').remove();
        $card.find('.mxchat-status-warning').remove();
        
        // Update header with completion badge
        $card.find('.mxchat-status-badge').remove();
        if (status.failed > 0) {
            $card.find('.mxchat-status-header h4').after(
                '<span class="mxchat-status-badge mxchat-status-warning" style="margin-left: 10px; padding: 4px 12px; border-radius: 4px; font-size: 12px; font-weight: normal;">Completed with ' + 
                status.failed + (Number(status.failed) === 1 ? ' failure' : ' failures') + ' - Refresh to view entries</span>'
            );
        } else {
            $card.find('.mxchat-status-header h4').after(
                '<span class="mxchat-status-badge mxchat-status-success" style="margin-left: 10px; padding: 4px 12px; border-radius: 4px; font-size: 12px; font-weight: normal;">✓ Complete - Refresh to view entries</span>'
            );
        }
                
        // Add dismiss button
        addDismissButton($card);
        
        // Update progress bar to 100%
        $card.find('.mxchat-progress-fill').css('width', '100%');
        
        // Update details with final stats
        let detailsHtml = '<div style="background: #f0f7ff; padding: 15px; border-radius: 4px; margin-bottom: 15px;">';
        detailsHtml += '<h4 style="margin: 0 0 10px 0;">Final Results</h4>';
        detailsHtml += '<p style="margin: 5px 0;"><strong>Total Pages:</strong> ' + status.total + '</p>';
        detailsHtml += '<p style="margin: 5px 0; color: #2ea44f;"><strong>✓ Successfully Processed:</strong> ' + status.completed + '</p>';
        
        if (status.failed > 0) {
            detailsHtml += '<p style="margin: 5px 0; color: #cf222e;"><strong>✗ Failed:</strong> ' + status.failed + '</p>';
        }
        
        detailsHtml += '</div>';
        detailsHtml += queueProblemsHtml(status.problems);
        
        // Add error details if there are failures (NO RETRY BUTTON)
        if (status.failed > 0 && status.failed_items && status.failed_items.length > 0) {
            detailsHtml += '<div class="mxchat-error-summary" style="background: #fff3cd; border-left: 4px solid #ffc107; padding: 15px; margin-top: 15px;">';
            detailsHtml += '<h4 style="margin: 0 0 10px 0; color: #856404;">Failed Pages</h4>';
            
            detailsHtml += '<div style="margin-top: 10px; max-height: 400px; overflow-y: auto;">';
            detailsHtml += '<table style="width: 100%; border-collapse: collapse;">';
            detailsHtml += '<thead><tr style="background: #f5f5f5;"><th style="padding: 8px; text-align: left;">Page</th><th style="padding: 8px; text-align: left;">Error</th><th style="padding: 8px; text-align: left;">Attempts</th></tr></thead>';
            detailsHtml += '<tbody>';

            status.failed_items.forEach(function(item) {
                let data;
                try { data = JSON.parse(item.item_data); } catch(e) { data = {}; }
                const pageNum = data.page_number || 'Unknown';

                // Server text is written as text (plan 15eaa6)
                detailsHtml += '<tr style="border-bottom: 1px solid #ddd;">';
                detailsHtml += '<td style="padding: 8px;">Page ' + escapeQueueText(pageNum) + '</td>';
                detailsHtml += '<td style="padding: 8px; word-break: break-word;">' + escapeQueueText(item.error_message || 'Unknown error') + '</td>';
                detailsHtml += '<td style="padding: 8px;">' + escapeQueueText(item.attempts) + '</td>';
                detailsHtml += '</tr>';
            });

            detailsHtml += '</tbody></table>';
            detailsHtml += '</div>';

            detailsHtml += '</div>';
        }
        
        $card.find('.mxchat-status-details').html(detailsHtml);
    }
    
    /**
     *   Show completed sitemap card with full error details (NO RETRY BUTTON)
     */
    function showCompletedSitemapCard(status) {
        let $card = $('.mxchat-status-card:contains("Sitemap Processing")');
        
        if ($card.length === 0) {
            return;
        }
        
        // Remove processing UI elements
        $card.find('.mxchat-stop-form').remove();
        $card.find('.mxchat-status-warning').remove();
        
        // Update header with completion badge
        $card.find('.mxchat-status-badge').remove();
        if (status.failed > 0) {
            $card.find('.mxchat-status-header h4').after(
                '<span class="mxchat-status-badge mxchat-status-warning" style="margin-left: 10px; padding: 4px 12px; border-radius: 4px; font-size: 12px; font-weight: normal;">Completed with ' + 
                status.failed + (Number(status.failed) === 1 ? ' failure' : ' failures') + ' - Refresh to view entries</span>'
            );
        } else {
            $card.find('.mxchat-status-header h4').after(
                '<span class="mxchat-status-badge mxchat-status-success" style="margin-left: 10px; padding: 4px 12px; border-radius: 4px; font-size: 12px; font-weight: normal;">✓ Complete - Refresh to view entries</span>'
            );
        }
        
        // Add dismiss button
        addDismissButton($card);
        
        // Update progress bar to 100%
        $card.find('.mxchat-progress-fill').css('width', '100%');
        
        // Update details with final stats
        let detailsHtml = '<div style="background: #f0f7ff; padding: 15px; border-radius: 4px; margin-bottom: 15px;">';
        detailsHtml += '<h4 style="margin: 0 0 10px 0;">Final Results</h4>';
        detailsHtml += '<p style="margin: 5px 0;"><strong>Total URLs:</strong> ' + status.total + '</p>';
        detailsHtml += '<p style="margin: 5px 0; color: #2ea44f;"><strong>✓ Successfully Processed:</strong> ' + status.completed + '</p>';
        
        if (status.failed > 0) {
            detailsHtml += '<p style="margin: 5px 0; color: #cf222e;"><strong>✗ Failed:</strong> ' + status.failed + '</p>';
        }
        
        detailsHtml += '</div>';
        detailsHtml += queueProblemsHtml(status.problems);
        
        // Add error details if there are failures (NO RETRY BUTTON)
        if (status.failed > 0 && status.failed_items && status.failed_items.length > 0) {
            detailsHtml += '<div class="mxchat-error-summary" style="background: #fff3cd; border-left: 4px solid #ffc107; padding: 15px; margin-top: 15px;">';
            detailsHtml += '<h4 style="margin: 0 0 10px 0; color: #856404;">Failed URLs</h4>';
            
            detailsHtml += '<div style="margin-top: 10px; max-height: 400px; overflow-y: auto;">';
            detailsHtml += '<table style="width: 100%; border-collapse: collapse;">';
            detailsHtml += '<thead><tr style="background: #f5f5f5;"><th style="padding: 8px; text-align: left;">URL</th><th style="padding: 8px; text-align: left;">Error</th><th style="padding: 8px; text-align: left;">Attempts</th></tr></thead>';
            detailsHtml += '<tbody>';

            status.failed_items.forEach(function(item) {
                let data;
                try { data = JSON.parse(item.item_data); } catch(e) { data = {}; }
                const url = String(data.url || data.pdf_url || 'Unknown URL');
                const pageInfo = data.page_number ? ' (page ' + data.page_number + ')' : '';
                const displayUrl = (url.length > 60 ? url.substring(0, 57) + '...' : url) + pageInfo;

                // Server and sitemap text is written as text, and only a web address becomes a link (plan 15eaa6)
                const urlCell = /^https?:\/\//i.test(url)
                    ? '<a href="' + escapeQueueText(url) + '" target="_blank" rel="noopener noreferrer" style="color: #0073aa; text-decoration: none;">' + escapeQueueText(displayUrl) + '</a>'
                    : escapeQueueText(displayUrl);
                detailsHtml += '<tr style="border-bottom: 1px solid #ddd;">';
                detailsHtml += '<td style="padding: 8px;">' + urlCell + '</td>';
                detailsHtml += '<td style="padding: 8px; word-break: break-word;">' + escapeQueueText(item.error_message || 'Unknown error') + '</td>';
                detailsHtml += '<td style="padding: 8px;">' + escapeQueueText(item.attempts) + '</td>';
                detailsHtml += '</tr>';
            });

            detailsHtml += '</tbody></table>';
            detailsHtml += '</div>';

            detailsHtml += '</div>';
        }

        $card.find('.mxchat-status-details').html(detailsHtml);
    }
    
    /**
     *   Mark queue as complete on server side
     * This prevents it from auto-starting on page refresh
     */
    function markQueueAsComplete(queueId) {
        // This is a fire-and-forget call to update queue status
        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_mark_queue_complete',
                nonce: mxchatAdmin.queue_nonce,
                queue_id: queueId
            },
            success: function(response) {
                //console.log('MxChat: Queue marked as complete on server');
            },
            error: function() {
                //console.log('MxChat: Could not mark queue as complete, but continuing');
            }
        });
    }
    
    /**
     * Stop processing button handler
     */
    $(document).on('submit', '.mxchat-stop-form', function() {
        //console.log('MxChat: Stop processing requested');
        isProcessingQueue = false;
        currentQueueId = null;
        currentQueueType = null;
    });
    
    /**
     * Create or update status card
     */
    function createOrUpdateStatusCard(queueType) {
        const cardTitle = queueType === 'pdf' ? 'PDF Processing Status' : (queueType === 'document' ? 'Document Processing Status' : 'Sitemap Processing Status');
        let $card = $('.mxchat-status-card:contains("' + cardTitle + '")');
        
        if ($card.length === 0) {
            // Create new card
            // A document card carries its queue id, so Dismiss clears that queue (plan 15eaa6).
            let html = queueType === 'document'
                ? '<div class="mxchat-status-card" data-card-type="document" data-queue-id="' + String(currentQueueId || '').replace(/[^A-Za-z0-9_]/g, '') + '">'
                : '<div class="mxchat-status-card">';
            html += '<div class="mxchat-status-header">';
            html += '<h4>' + cardTitle + '</h4>';
            html += '<div class="mxchat-status-warning" style="background: #fff3cd; color: #856404; padding: 8px 12px; border-radius: 4px; font-size: 13px; margin: 10px 0;">';
            html += '<strong>Keep this tab open</strong> - Processing runs in your browser';
            html += '</div>';
            html += '<form method="post" class="mxchat-stop-form" action="' + 
                   mxchatAdmin.admin_url + 'admin-post.php?action=mxchat_stop_processing">';
            html += '<input type="hidden" name="mxchat_stop_processing_nonce" value="' + 
                   mxchatAdmin.stop_nonce + '">';
            html += '<button type="submit" name="stop_processing" class="mxchat-button-secondary">';
            html += 'Stop Processing</button></form>';
            html += '</div>';
            html += '<div class="mxchat-progress-bar">';
            html += '<div class="mxchat-progress-fill" style="width: 0%"></div>';
            html += '</div>';
            html += '<div class="mxchat-status-details">';
            html += '<p>Initializing...</p>';
            html += '</div>';
            html += '</div>';
            
            // Insert card
            let $importSection = $('.mxchat-import-section');
            if ($importSection.length > 0) {
                $importSection.after($(html));
            }
        }
    }
    
    /**
     * Update PDF status from queue data (DURING PROCESSING)
     */
    function updatePdfStatusFromQueue(status) {
        let $card = $('.mxchat-status-card:contains("PDF Processing")');
        
        if ($card.length === 0) {
            return;
        }
        
        // Update progress bar
        $card.find('.mxchat-progress-fill').css('width', status.percentage + '%');
        
        // Update details
        let detailsHtml = '<p>Progress: ' + (status.completed + status.failed) + ' of ' + 
                         status.total + ' pages (' + status.percentage + '%)</p>';
        
        if (status.completed > 0) {
            detailsHtml += '<p><strong>✓ Processed successfully:</strong> ' + status.completed + '</p>';
        }
        
        if (status.failed > 0) {
            detailsHtml += '<p class="error-count"><strong>✗ Failed pages:</strong> ' + status.failed + '</p>';
        }
        
        detailsHtml += '<p><strong>Status:</strong> Processing</p>';
        detailsHtml += queueProblemsHtml(status.problems);
        
        $card.find('.mxchat-status-details').html(detailsHtml);
    }
    
    /**
     * Update sitemap status from queue data (DURING PROCESSING)
     */
    function updateSitemapStatusFromQueue(status) {
        let $card = $('.mxchat-status-card:contains("Sitemap Processing")');
        
        if ($card.length === 0) {
            return;
        }
        
        // Update progress bar
        $card.find('.mxchat-progress-fill').css('width', status.percentage + '%');
        
        // Update details
        let detailsHtml = '<p>Progress: ' + (status.completed + status.failed) + ' of ' + 
                         status.total + ' URLs (' + status.percentage + '%)</p>';
        
        if (status.completed > 0) {
            detailsHtml += '<p><strong>✓ Processed successfully:</strong> ' + status.completed + '</p>';
        }
        
        if (status.failed > 0) {
            detailsHtml += '<p class="error-count"><strong>✗ Failed URLs:</strong> ' + status.failed + '</p>';
        }
        
        detailsHtml += '<p><strong>Status:</strong> Processing</p>';
        detailsHtml += queueProblemsHtml(status.problems);
        
        $card.find('.mxchat-status-details').html(detailsHtml);
    }
    
    // ========================================
    // STATUS UPDATES FOR COMPLETED QUEUES (FROM SERVER)
    // ========================================
    
    /**
     * Dismiss completed status button handler
     */
    $(document).on('click', '.mxchat-dismiss-button', function() {
        const $button = $(this);
        const $card = $button.closest('.mxchat-status-card');
        
        let cardType = $card.data('card-type');
        if (!cardType) {
            cardType = $card.find('h4').text().includes('PDF') ? 'pdf' : 'sitemap';
        }
        
        $card.fadeOut(300, function() {
            $(this).remove();
        });
        
        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_clear_queue',
                nonce: mxchatAdmin.queue_nonce,
                queue_id: $card.data('queue-id') || ''
            },
            success: function(response) {
                //console.log('MxChat: Queue cleared');
            }
        });
    });
    
    /**
     * Update PDF status card (for already completed queues on page load)
     */
    function updatePdfStatus(status) {
        let $pdfCard = $('.mxchat-status-card:contains("PDF Processing")');
        
        if ($pdfCard.length === 0 && status) {
            createPdfStatusCard(status);
            $pdfCard = $('.mxchat-status-card:contains("PDF Processing")');
        }
        
        if ($pdfCard.length > 0 && status.status === 'complete') {
            // Show as completed (same as showCompletedPdfCard but from server data, in its shape: plan 15eaa6)
            showCompletedPdfCard(queueResultFromPageStatus(status, 'pdf'));
        }
    }
    
    /**
     * Update sitemap status card (for already completed queues on page load)
     */
    function updateSitemapStatus(status) {
        let $sitemapCard = $('.mxchat-status-card:contains("Sitemap Processing")');
        
        if ($sitemapCard.length === 0 && status) {
            createSitemapStatusCard(status);
            $sitemapCard = $('.mxchat-status-card:contains("Sitemap Processing")');
        }
        
        if ($sitemapCard.length > 0 && status.status === 'complete') {
            // Show as completed (same as showCompletedSitemapCard but from server data, in its shape: plan 15eaa6)
            showCompletedSitemapCard(queueResultFromPageStatus(status, 'sitemap'));
        }
    }
    
    /**
     * Create PDF status card
     */
    function createPdfStatusCard(status) {
        let html = '<div class="mxchat-status-card" data-queue-id="' + String(status.queue_id || '').replace(/[^A-Za-z0-9_]/g, '') + '">';
        html += '<div class="mxchat-status-header">';
        html += '<h4>PDF Processing Status</h4>';
        html += '</div>';
        html += '<div class="mxchat-progress-bar">';
        html += '<div class="mxchat-progress-fill" style="width: ' + Number(status.percentage || 0) + '%"></div>';
        html += '</div>';
        html += '<div class="mxchat-status-details">';
        html += '<p>Progress: ' + Number(status.processed_pages || 0) + ' of ' + Number(status.total_pages || 0) + ' pages</p>';
        html += '</div>';
        html += '</div>';
        
        $('.mxchat-import-section').after($(html));
    }
    
    /**
     * Create sitemap status card
     */
    function createSitemapStatusCard(status) {
        let html = '<div class="mxchat-status-card" data-queue-id="' + String(status.queue_id || '').replace(/[^A-Za-z0-9_]/g, '') + '">';
        html += '<div class="mxchat-status-header">';
        html += '<h4>Sitemap Processing Status</h4>';
        html += '</div>';
        html += '<div class="mxchat-progress-bar">';
        html += '<div class="mxchat-progress-fill" style="width: ' + Number(status.percentage || 0) + '%"></div>';
        html += '</div>';
        html += '<div class="mxchat-status-details">';
        html += '<p>Progress: ' + Number(status.processed_urls || 0) + ' of ' + Number(status.total_urls || 0) + ' URLs</p>';
        html += '</div>';
        html += '</div>';
        
        $('.mxchat-import-section').after($(html));
    }
    
    // ========================================
    // DOCUMENT QUEUE CARD (plan 15eaa6)
    // ========================================
    // A long document imported a chunk at a time: the PDF card's pattern, counted in chunks
    // (the unit the Knowledge list shows for these entries), with no emoji.

    function escapeQueueText(value) {
        return String(value === undefined || value === null ? '' : value).replace(/[&<>"']/g, function(c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    /**
     * The page-load status answer (pdf_status / sitemap_status from mxchat_get_status_updates) in the
     * shape the completed PDF and sitemap cards read, the queue status answer's: the page-load answer
     * names its counts differently, so the card said "Total Pages: undefined" (plan 15eaa6).
     */
    function queueResultFromPageStatus(status, type) {
        const isPdf = type === 'pdf';
        const total = Number(isPdf ? status.total_pages : status.total_urls) || 0;
        const processed = Number(isPdf ? status.processed_pages : status.processed_urls) || 0;
        const failed = Number(isPdf ? status.failed_pages : status.failed_urls) || 0;
        const list = (isPdf ? status.failed_pages_list : status.failed_urls_list) || [];
        return {
            total: total,
            completed: Math.max(0, processed - failed),
            failed: failed,
            problems: status.problems,
            failed_items: list.map(function(item) {
                const data = isPdf ? { pdf_url: item.url, page_number: item.page } : { url: item.url };
                if (!isPdf && item.page) {
                    data.page_number = item.page;
                }
                return { item_data: JSON.stringify(data), error_message: item.error, attempts: item.retries };
            })
        };
    }

    /**
     * The queue status answer (mxchat_get_queue_status) as the completed card reads it.
     */
    function documentResultFromQueue(status) {
        const rows = (status.failed_items || []).map(function(item) {
            let data;
            try { data = JSON.parse(item.item_data); } catch (e) { data = {}; }
            return {
                chunk: (data && data.chunk_index !== undefined) ? Number(data.chunk_index) + 1 : '',
                error: item.error_message,
                attempts: item.attempts
            };
        });
        return { total: status.total, completed: status.completed, failed: status.failed, rows: rows, problems: status.problems };
    }

    /**
     * The page-load status answer (document_status from mxchat_get_status_updates) the same way.
     */
    function documentResultFromPageStatus(status) {
        const failed = Number(status.failed_chunks || 0);
        const rows = (status.failed_chunks_list || []).map(function(item) {
            return { chunk: item.chunk, error: item.error, attempts: item.retries };
        });
        return { total: status.total_chunks, completed: Number(status.processed_chunks || 0) - failed, failed: failed, rows: rows, problems: status.problems };
    }

    /**
     * Update the document card from queue data (DURING PROCESSING)
     */
    function updateDocumentStatusFromQueue(status) {
        const $card = $('.mxchat-status-card:contains("Document Processing")');
        if ($card.length === 0) {
            return;
        }

        $card.find('.mxchat-progress-fill').css('width', status.percentage + '%');

        let detailsHtml = '<p>Progress: ' + (status.completed + status.failed) + ' of ' +
                         status.total + ' chunks (' + status.percentage + '%)</p>';
        if (status.completed > 0) {
            detailsHtml += '<p><strong>Processed successfully:</strong> ' + status.completed + '</p>';
        }
        if (status.failed > 0) {
            detailsHtml += '<p class="error-count"><strong>Failed chunks:</strong> ' + status.failed + '</p>';
        }
        detailsHtml += '<p><strong>Status:</strong> Processing</p>';
        detailsHtml += queueProblemsHtml(status.problems);

        $card.find('.mxchat-status-details').html(detailsHtml);
    }

    /**
     * Show the completed document card with its failed chunks (NO RETRY BUTTON)
     */
    function showCompletedDocumentCard(result) {
        const $card = $('.mxchat-status-card:contains("Document Processing")');
        if ($card.length === 0) {
            return;
        }

        $card.find('.mxchat-stop-form').remove();
        $card.find('.mxchat-status-warning').remove();
        $card.find('.mxchat-status-badge').remove();

        const failed = Number(result.failed || 0);
        if (failed > 0) {
            $card.find('.mxchat-status-header h4').after(
                '<span class="mxchat-status-badge mxchat-status-warning" style="margin-left: 10px; padding: 4px 12px; border-radius: 4px; font-size: 12px; font-weight: normal;">Completed with ' +
                failed + (failed === 1 ? ' failure' : ' failures') + ' - Refresh to view entries</span>'
            );
        } else {
            $card.find('.mxchat-status-header h4').after(
                '<span class="mxchat-status-badge mxchat-status-success" style="margin-left: 10px; padding: 4px 12px; border-radius: 4px; font-size: 12px; font-weight: normal;">Complete - Refresh to view entries</span>'
            );
        }

        addDismissButton($card);
        $card.find('.mxchat-progress-fill').css('width', '100%');

        let detailsHtml = '<div style="background: #f0f7ff; padding: 15px; border-radius: 4px; margin-bottom: 15px;">';
        detailsHtml += '<h4 style="margin: 0 0 10px 0;">Final Results</h4>';
        detailsHtml += '<p style="margin: 5px 0;"><strong>Total Chunks:</strong> ' + escapeQueueText(result.total) + '</p>';
        detailsHtml += '<p style="margin: 5px 0; color: #2ea44f;"><strong>Successfully Processed:</strong> ' + escapeQueueText(result.completed) + '</p>';
        if (failed > 0) {
            detailsHtml += '<p style="margin: 5px 0; color: #cf222e;"><strong>Failed:</strong> ' + failed + '</p>';
        }
        detailsHtml += '</div>';
        detailsHtml += queueProblemsHtml(result.problems);

        if (failed > 0 && result.rows && result.rows.length > 0) {
            detailsHtml += '<div class="mxchat-error-summary" style="background: #fff3cd; border-left: 4px solid #ffc107; padding: 15px; margin-top: 15px;">';
            detailsHtml += '<h4 style="margin: 0 0 10px 0; color: #856404;">Failed Chunks</h4>';
            detailsHtml += '<div style="margin-top: 10px; max-height: 400px; overflow-y: auto;">';
            detailsHtml += '<table style="width: 100%; border-collapse: collapse;">';
            detailsHtml += '<thead><tr style="background: #f5f5f5;"><th style="padding: 8px; text-align: left;">Chunk</th><th style="padding: 8px; text-align: left;">Error</th><th style="padding: 8px; text-align: left;">Attempts</th></tr></thead>';
            detailsHtml += '<tbody>';
            result.rows.forEach(function(row) {
                detailsHtml += '<tr style="border-bottom: 1px solid #ddd;">';
                detailsHtml += '<td style="padding: 8px;">Chunk ' + escapeQueueText(row.chunk) + '</td>';
                detailsHtml += '<td style="padding: 8px; word-break: break-word;">' + escapeQueueText(row.error || 'Unknown error') + '</td>';
                detailsHtml += '<td style="padding: 8px;">' + escapeQueueText(row.attempts) + '</td>';
                detailsHtml += '</tr>';
            });
            detailsHtml += '</tbody></table>';
            detailsHtml += '</div>';
            detailsHtml += '</div>';
        }

        $card.find('.mxchat-status-details').html(detailsHtml);
    }

    /**
     * Update the document card (for an already completed queue on page load)
     */
    function updateDocumentStatus(status) {
        let $card = $('.mxchat-status-card:contains("Document Processing")');
        if ($card.length === 0 && status) {
            createDocumentStatusCard(status);
            $card = $('.mxchat-status-card:contains("Document Processing")');
        }
        if ($card.length > 0 && status.status === 'complete') {
            showCompletedDocumentCard(documentResultFromPageStatus(status));
        }
    }

    /**
     * Create the document card
     */
    function createDocumentStatusCard(status) {
        let html = '<div class="mxchat-status-card" data-card-type="document" data-queue-id="' + String(status.queue_id || '').replace(/[^A-Za-z0-9_]/g, '') + '">';
        html += '<div class="mxchat-status-header">';
        html += '<h4>Document Processing Status</h4>';
        html += '</div>';
        html += '<div class="mxchat-progress-bar">';
        html += '<div class="mxchat-progress-fill" style="width: ' + Number(status.percentage || 0) + '%"></div>';
        html += '</div>';
        html += '<div class="mxchat-status-details">';
        html += '<p>Progress: ' + Number(status.processed_chunks || 0) + ' of ' + Number(status.total_chunks || 0) + ' chunks</p>';
        html += '</div>';
        html += '</div>';

        $('.mxchat-import-section').after($(html));
    }

    /**
     * Add dismiss button to completed cards
     */
    function addDismissButton($card) {
        if ($card.find('.mxchat-dismiss-button').length === 0) {
            const dismissButton = $('<button type="button" class="mxchat-dismiss-button" style="padding: 6px 12px; background: #666; color: white; border: none; border-radius: 3px; cursor: pointer; margin-left: 10px;">Dismiss</button>');
            $card.find('.mxchat-status-header').append(dismissButton);
        }
    }
    
    /**
     * Show notification helper
     */
    function showNotification(type, message) {
        const $notification = $('<div class="mxchat-kb-notification ' + type + '">' + message + '</div>');
        $('.mxchat-content, body').first().prepend($notification);
        
        setTimeout(function() {
            $notification.fadeOut(300, function() {
                $(this).remove();
            });
        }, 5000);
    }
    
    // ========================================
    // ROLE-BASED CONTENT RESTRICTIONS (Keep existing code)
    // ========================================
    
    if ($('#mxchat-mappings-container').length > 0) {
        loadTagRoleMappings();
    }
    
    $('#mxchat-add-tag-role').on('click', function() {
        const tagSlug = $('#mxchat-tag-input').val().trim();
        const roleRestriction = $('#mxchat-role-select').val();
        
        if (!tagSlug) {
            alert('Please enter a tag name');
            return;
        }
        
        const $btn = $(this);
        $btn.prop('disabled', true).html('<span class="dashicons dashicons-update-alt"></span> Adding...');
        
        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_add_tag_role_mapping',
                nonce: mxchatAdmin.settings_nonce,
                tag_slug: tagSlug,
                role_restriction: roleRestriction
            },
            success: function(response) {
                if (response.success) {
                    $('#mxchat-tag-input').val('');
                    $('#mxchat-role-select').val('public');
                    loadTagRoleMappings();
                    showNotification('success', 'Tag-role mapping added successfully!');
                } else {
                    alert('Error: ' + response.data);
                }
                $btn.prop('disabled', false).html('<span class="dashicons dashicons-plus-alt"></span> Add Mapping');
            },
            error: function() {
                alert('Network error occurred');
                $btn.prop('disabled', false).html('<span class="dashicons dashicons-plus-alt"></span> Add Mapping');
            }
        });
    });
    
    $(document).on('click', '.mxchat-delete-mapping', function() {
        if (!confirm('Are you sure you want to delete this mapping?')) {
            return;
        }
        
        const $btn = $(this);
        const $row = $btn.closest('tr');
        const tagSlug = $btn.data('tag-slug');
        
        $btn.html('<span class="dashicons dashicons-update-alt"></span> Deleting...');
        $row.addClass('mxchat-row-deleting');
        
        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_delete_tag_role_mapping',
                nonce: mxchatAdmin.settings_nonce,
                tag_slug: tagSlug
            },
            success: function(response) {
                if (response.success) {
                    $row.fadeOut(300, function() {
                        $(this).remove();
                        if ($('.mxchat-mappings-table tbody tr').length === 0) {
                            $('.mxchat-mappings-table').hide();
                            $('#mxchat-no-mappings').show();
                        }
                    });
                    showNotification('success', 'Mapping deleted successfully!');
                } else {
                    alert('Error: ' + response.data);
                    $btn.html('<span class="dashicons dashicons-trash"></span> Delete');
                    $row.removeClass('mxchat-row-deleting');
                }
            },
            error: function() {
                alert('Network error occurred');
                $btn.html('<span class="dashicons dashicons-trash"></span> Delete');
                $row.removeClass('mxchat-row-deleting');
            }
        });
    });
    
    $('#mxchat-bulk-update-roles').on('click', function() {
        if (!confirm('This will update role restrictions for all existing content with mapped tags. Continue?')) {
            return;
        }
        
        const $btn = $(this);
        const $progress = $('#mxchat-bulk-update-progress');
        const $result = $('#mxchat-bulk-update-result');
        
        $progress.show();
        $result.hide();
        $btn.prop('disabled', true);
        
        $progress.find('.mxchat-progress-text').text('Starting bulk update...');
        $progress.find('.mxchat-progress-fill').css('width', '0%');
        
        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_bulk_update_tag_roles',
                nonce: mxchatAdmin.settings_nonce
            },
            success: function(response) {
                $progress.hide();
                $btn.prop('disabled', false);
                
                if (response.success) {
                    $result.removeClass('error').addClass('success');
                    
                    let resultHtml = '<h5>Bulk Update Complete</h5>';
                    resultHtml += '<p><strong>Total Updated:</strong> ' + response.data.updated_count + '</p>';
                    resultHtml += '<p><strong>Tags Processed:</strong> ' + response.data.tags_processed + '</p>';
                    
                    if (response.data.details && response.data.details.length > 0) {
                        resultHtml += '<ul>';
                        response.data.details.forEach(function(detail) {
                            resultHtml += '<li>' + detail + '</li>';
                        });
                        resultHtml += '</ul>';
                    }
                    
                    $result.html(resultHtml).show();
                    showNotification('success', 'Bulk update completed successfully!');
                } else {
                    $result.removeClass('success').addClass('error');
                    $result.html('<h5>Update Failed</h5><p>' + response.data + '</p>').show();
                }
            },
            error: function() {
                $progress.hide();
                $btn.prop('disabled', false);
                $result.removeClass('success').addClass('error');
                $result.html('<h5>Network Error</h5><p>Please try again.</p>').show();
            }
        });
    });
    
    function loadTagRoleMappings() {
        const $container = $('#mxchat-mappings-container');
        $container.html('<div class="mxchat-loading-mappings"><span class="mxchat-role-spinner is-active"></span> Loading mappings...</div>');
        
        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_get_tag_role_mappings',
                nonce: mxchatAdmin.settings_nonce
            },
            success: function(response) {
                if (response.success && response.data.mappings.length > 0) {
                    $('#mxchat-no-mappings').hide();
                    
                    let html = '<table class="mxchat-mappings-table">';
                    html += '<thead><tr><th>Tag</th><th>Role Restriction</th><th>Posts with Tag</th><th>Actions</th></tr></thead><tbody>';
                    
                    response.data.mappings.forEach(function(mapping) {
                        html += '<tr>';
                        html += '<td><span class="mxchat-tag-badge"><span class="dashicons dashicons-tag"></span>' + mapping.tag_slug + '</span></td>';
                        html += '<td><span class="mxchat-role-badge ' + mapping.role_restriction + '">' + mapping.role_label + '</span></td>';
                        html += '<td><span class="mxchat-post-count"><span class="dashicons dashicons-admin-post"></span>' + mapping.post_count + '</span></td>';
                        html += '<td><div class="mxchat-mapping-actions"><button class="mxchat-delete-mapping" data-tag-slug="' + mapping.tag_slug + '"><span class="dashicons dashicons-trash"></span> Delete</button></div></td>';
                        html += '</tr>';
                    });
                    
                    html += '</tbody></table>';
                    $container.html(html);
                } else {
                    $container.html('');
                    $('#mxchat-no-mappings').show();
                }
            },
            error: function() {
                $container.html('<div class="mxchat-error">Failed to load mappings. Please refresh the page.</div>');
            }
        });
    }
    
    // ========================================
    // PINECONE DELETE HANDLER (Keep existing code)
    // ========================================
    
    $(document).on('click', '.delete-button-ajax', function(e) {
        e.preventDefault();
        
        if (!confirm('Are you sure you want to delete this entry?')) {
            return;
        }
        
        var $button = $(this);
        var $row = $button.closest('tr');
        var vectorId = $button.data('vector-id');
        var botId = $button.data('bot-id') || 'default';
        var nonce = $button.data('nonce');
        
        $button.prop('disabled', true);
        $button.find('.dashicons').removeClass('dashicons-trash').addClass('dashicons-update-alt');
        $row.addClass('mxchat-row-deleting');
        
        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_delete_pinecone_prompt',
                nonce: nonce,
                vector_id: vectorId,
                bot_id: botId
            },
            success: function(response) {
                if (response.success) {
                    $row.fadeOut(500, function() {
                        $(this).remove();
                        // Update entry count displays (header and sidebar)
                        var $countSpan = $('#mxchat-entry-count');
                        if ($countSpan.length) {
                            var currentCount = readEntryCount($countSpan);
                            if (!isNaN(currentCount)) {
                                var newCount = Math.max(0, currentCount - 1);
                                updateEntryCount(newCount);
                            }
                        }
                    });

                    $('<div class="notice notice-success is-dismissible"><p>Entry deleted successfully from Pinecone.</p></div>')
                        .insertAfter('.mxchat-hero')
                        .delay(3000)
                        .fadeOut();
                } else {
                    $button.prop('disabled', false);
                    $button.find('.dashicons').removeClass('dashicons-update-alt').addClass('dashicons-trash');
                    $row.removeClass('mxchat-row-deleting');
                    alert('Error: ' + response.data);
                }
            },
            error: function() {
                $button.prop('disabled', false);
                $button.find('.dashicons').removeClass('dashicons-update-alt').addClass('dashicons-trash');
                $row.removeClass('mxchat-row-deleting');
                alert('Network error occurred');
            }
        });
    });

    // ========================================
    // WORDPRESS DATABASE DELETE HANDLER (AJAX)
    // ========================================

    $(document).on('click', '.delete-button-wordpress', function(e) {
        e.preventDefault();

        if (!confirm('Are you sure you want to delete this entry?')) {
            return;
        }

        var $button = $(this);
        var $row = $button.closest('tr');
        var entryId = $button.data('entry-id');
        // Multi-Bot (12-06): the server refuses a delete from another bot's view
        // of the shared table, so it needs to know which bot is selected.
        var botId = $button.data('bot-id') || 'default';
        var nonce = $button.data('nonce');

        $button.prop('disabled', true);
        $button.find('.dashicons').removeClass('dashicons-trash').addClass('dashicons-update-alt spin');
        $row.addClass('mxchat-row-deleting');

        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_delete_wordpress_prompt',
                nonce: nonce,
                entry_id: entryId,
                bot_id: botId
            },
            success: function(response) {
                if (response.success) {
                    $row.fadeOut(500, function() {
                        $(this).remove();
                        // Update entry count displays (header and sidebar)
                        var $countSpan = $('#mxchat-entry-count');
                        if ($countSpan.length) {
                            var currentCount = readEntryCount($countSpan);
                            if (!isNaN(currentCount)) {
                                var newCount = Math.max(0, currentCount - 1);
                                updateEntryCount(newCount);
                            }
                        }
                    });

                    $('<div class="notice notice-success is-dismissible"><p>Entry deleted successfully.</p></div>')
                        .insertAfter('.mxchat-hero')
                        .delay(3000)
                        .fadeOut();
                } else {
                    $button.prop('disabled', false);
                    $button.find('.dashicons').removeClass('dashicons-update-alt spin').addClass('dashicons-trash');
                    $row.removeClass('mxchat-row-deleting');
                    alert('Error: ' + response.data);
                }
            },
            error: function() {
                $button.prop('disabled', false);
                $button.find('.dashicons').removeClass('dashicons-update-alt spin').addClass('dashicons-trash');
                $row.removeClass('mxchat-row-deleting');
                alert('Network error occurred');
            }
        });
    });

    // ========================================
    // BULK SELECTION FOR KNOWLEDGE ENTRIES
    // ========================================

    var selectedKnowledgeEntries = new Set();

    // Update selection UI
    function updateKnowledgeSelectionUI() {
        var count = selectedKnowledgeEntries.size;
        var $countEl = $('#mxchat-selected-entry-count');
        var $deleteBtn = $('#mxchat-delete-selected-entries');
        var $deleteAllForm = $('#mxchat-delete-all-form');

        if (count > 0) {
            // Show Delete Selected button, hide Delete All form
            $deleteAllForm.hide();
            $deleteBtn.show();
            $countEl.text('(' + count + ')');
        } else {
            // Show Delete All form, hide Delete Selected button
            $deleteAllForm.show();
            $deleteBtn.hide();
            $countEl.text('');
        }

        // Update select all checkbox state
        var totalItems = $('.mxchat-entry-checkbox').length;
        var checkedItems = $('.mxchat-entry-checkbox:checked').length;
        $('.mxchat-entry-checkbox-all').prop('checked', totalItems > 0 && checkedItems === totalItems);
        $('.mxchat-entry-checkbox-all').prop('indeterminate', checkedItems > 0 && checkedItems < totalItems);
    }

    // Select all checkbox handler
    $(document).on('change', '.mxchat-entry-checkbox-all', function() {
        var isChecked = $(this).is(':checked');

        // Sync all select-all checkboxes
        $('.mxchat-entry-checkbox-all').prop('checked', isChecked);

        $('.mxchat-entry-checkbox').prop('checked', isChecked);

        if (isChecked) {
            $('.mxchat-entry-checkbox').each(function() {
                var entryData = {
                    id: $(this).data('entry-id'),
                    source: $(this).data('source'),
                    sourceUrl: $(this).data('source-url'),
                    isGroup: $(this).data('is-group'),
                    chunkCount: $(this).data('chunk-count') || 1
                };
                selectedKnowledgeEntries.add(JSON.stringify(entryData));
                $(this).closest('tr').addClass('selected');
            });
        } else {
            selectedKnowledgeEntries.clear();
            $('tr.selected').removeClass('selected');
        }

        updateKnowledgeSelectionUI();
    });

    // Individual checkbox handler
    $(document).on('change', '.mxchat-entry-checkbox', function() {
        var $checkbox = $(this);
        var $row = $checkbox.closest('tr');
        var entryData = {
            id: $checkbox.data('entry-id'),
            source: $checkbox.data('source'),
            sourceUrl: $checkbox.data('source-url'),
            isGroup: $checkbox.data('is-group'),
            chunkCount: $checkbox.data('chunk-count') || 1
        };
        var entryKey = JSON.stringify(entryData);

        if ($checkbox.is(':checked')) {
            selectedKnowledgeEntries.add(entryKey);
            $row.addClass('selected');
        } else {
            selectedKnowledgeEntries.delete(entryKey);
            $row.removeClass('selected');
        }

        updateKnowledgeSelectionUI();
    });

    // Bulk delete button handler
    $(document).on('click', '#mxchat-delete-selected-entries', function() {
        var count = selectedKnowledgeEntries.size;
        if (count === 0) return;

        if (!confirm('Are you sure you want to delete ' + count + ' selected entries? This action cannot be undone.')) {
            return;
        }

        var $button = $(this);
        var nonce = $button.data('nonce');
        var botId = $button.data('bot-id');

        // Parse selected entries
        var entries = Array.from(selectedKnowledgeEntries).map(function(entryStr) {
            return JSON.parse(entryStr);
        });

        // Show loading state
        $button.prop('disabled', true);
        $button.find('.mxchat-bulk-delete-text').text('Deleting...');
        $button.find('.dashicons').removeClass('dashicons-trash').addClass('dashicons-update spin');

        // Mark rows as deleting
        entries.forEach(function(entry) {
            $('#prompt-' + entry.id).addClass('mxchat-row-deleting');
        });

        $.ajax({
            url: ajaxurl,
            type: 'POST',
            timeout: 120000, // 120 seconds — matches server-side set_time_limit
            data: {
                action: 'mxchat_bulk_delete_knowledge',
                entries: entries,
                bot_id: botId,
                nonce: nonce
            },
            success: function(response) {
                if (response.success) {
                    var data = response.data;

                    // Remove successful rows
                    if (data.success_ids && data.success_ids.length > 0) {
                        data.success_ids.forEach(function(id) {
                            var $row = $('#prompt-' + id);
                            // Also remove child chunk rows if it's a group
                            var groupId = $row.data('group-id');
                            if (groupId) {
                                $('.mxchat-chunk-row.' + groupId).fadeOut(300, function() {
                                    $(this).remove();
                                });
                            }
                            $row.fadeOut(300, function() {
                                $(this).remove();
                            });
                        });
                    }

                    // Handle failed entries
                    if (data.failed_ids && data.failed_ids.length > 0) {
                        data.failed_ids.forEach(function(id) {
                            $('#prompt-' + id).removeClass('mxchat-row-deleting').addClass('mxchat-row-error');
                        });
                    }

                    // Show result message
                    var successCount = data.success_ids ? data.success_ids.length : 0;
                    var failedCount = data.failed_ids ? data.failed_ids.length : 0;
                    var message = 'Deleted ' + successCount + ' entries.';
                    if (failedCount > 0) {
                        message += ' ' + failedCount + ' entries failed to delete.';
                    }

                    $('<div class="notice notice-success is-dismissible"><p>' + message + '</p></div>')
                        .insertAfter('.mxchat-hero')
                        .delay(5000)
                        .fadeOut();

                    // Clear selection
                    selectedKnowledgeEntries.clear();
                    updateKnowledgeSelectionUI();

                    // Update entry count displays (header and sidebar)
                    if (successCount > 0) {
                        var $countSpan = $('#mxchat-entry-count');
                        if ($countSpan.length) {
                            var currentCount = readEntryCount($countSpan);
                            if (!isNaN(currentCount)) {
                                var newCount = Math.max(0, currentCount - successCount);
                                updateEntryCount(newCount);
                            }
                        }
                    }

                } else {
                    alert('Error: ' + (response.data || 'Unknown error'));
                    $('tr.mxchat-row-deleting').removeClass('mxchat-row-deleting');
                }
            },
            error: function(jqXHR, textStatus) {
                var message = 'An error occurred while deleting entries.';
                if (textStatus === 'timeout') {
                    message = 'The deletion request timed out. Please refresh the page to check which entries were deleted, then try again for any remaining.';
                } else if (textStatus === 'error' && jqXHR.status === 0) {
                    message = 'Network error: The server took too long to respond. Please refresh and try deleting fewer entries at a time.';
                } else if (jqXHR.responseJSON && jqXHR.responseJSON.data) {
                    message = 'Error: ' + jqXHR.responseJSON.data;
                }
                alert(message);
                $('tr.mxchat-row-deleting').removeClass('mxchat-row-deleting');
            },
            complete: function() {
                $button.prop('disabled', selectedKnowledgeEntries.size === 0);
                $button.find('.mxchat-bulk-delete-text').text('Delete Selected');
                $button.find('.dashicons').removeClass('dashicons-update spin').addClass('dashicons-trash');
            }
        });
    });

    // Clear selection when page changes
    $(document).on('click', '.mxchat-page-link', function() {
        selectedKnowledgeEntries.clear();
        updateKnowledgeSelectionUI();
    });

    // ========================================
    // AJAX PAGINATION FOR KNOWLEDGE BASE ENTRIES
    // ========================================

    // Handle pagination link clicks
    $(document).on('click', '.mxchat-page-link', function(e) {
        e.preventDefault();

        var $link = $(this);
        var page = $link.data('page');
        var $paginationWrapper = $('#mxchat-kb-pagination');
        var $tbody = $('#mxchat-entries-tbody');

        if (!page || $link.hasClass('loading')) {
            return;
        }

        // Show loading state
        $link.addClass('loading');
        $tbody.css('opacity', '0.5');

        // Add loading indicator to pagination
        var $loadingIndicator = $('<span class="mxchat-pagination-loading"><span class="dashicons dashicons-update spin"></span></span>');
        $paginationWrapper.find('.mxchat-ajax-pagination').append($loadingIndicator);

        // Get search and filter values from pagination wrapper
        var searchQuery = $paginationWrapper.data('search') || '';
        var contentType = $paginationWrapper.data('content-type') || '';

        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_paginate_entries',
                nonce: mxchatAdmin.entries_nonce,
                bot_id: mxchatAdmin.bot_id || 'default',
                page: page,
                search: searchQuery,
                content_type: contentType
            },
            success: function(response) {
                $link.removeClass('loading');
                $tbody.css('opacity', '1');
                $loadingIndicator.remove();

                if (response.success && response.data) {
                    // Update the table body with new HTML
                    $tbody.html(response.data.html);

                    // Update the pagination - find the inner container
                    if (response.data.pagination_html) {
                        // Replace the inner pagination div content
                        $paginationWrapper.html(response.data.pagination_html);
                    }

                    // Update data attributes on wrapper (preserve search/filter for next pagination)
                    $paginationWrapper.attr('data-current-page', response.data.page);
                    if (response.data.total_pages) {
                        $paginationWrapper.attr('data-total-pages', response.data.total_pages);
                    }
                    // Preserve search and content_type on the wrapper from the inner pagination div
                    var $innerPagination = $paginationWrapper.find('.mxchat-ajax-pagination');
                    if ($innerPagination.length) {
                        $paginationWrapper.attr('data-search', $innerPagination.data('search') || '');
                        $paginationWrapper.attr('data-content-type', $innerPagination.data('content-type') || '');
                    }

                    // Scroll to top of the table smoothly
                    $('html, body').animate({
                        scrollTop: $('#knowledge-base').offset().top - 50
                    }, 300);

                    // Update URL hash to stay on knowledge-base tab
                    if (window.history && window.history.replaceState) {
                        window.history.replaceState(null, '', window.location.pathname + window.location.search + '#knowledge-base');
                    }

                    // Show success feedback
                    showNotification('success', 'Page ' + response.data.page + ' loaded');
                } else {
                    showNotification('error', 'Failed to load page: ' + (response.data?.message || 'Unknown error'));
                }
            },
            error: function(xhr, status, error) {
                $link.removeClass('loading');
                $tbody.css('opacity', '1');
                $loadingIndicator.remove();
                showNotification('error', 'Network error while loading page');
            }
        });
    });

    // ========================================
    // PINECONE REFRESH ENTRIES BUTTON
    // ========================================

    $('#mxchat-refresh-pinecone-entries').on('click', function() {
        var $button = $(this);
        var $icon = $button.find('.dashicons');
        var $tbody = $('#mxchat-entries-tbody');
        var $paginationWrapper = $('#mxchat-kb-pagination');

        // Show loading state
        $button.prop('disabled', true);
        $icon.addClass('spin');
        $tbody.css('opacity', '0.5');

        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_refresh_pinecone_entries',
                nonce: mxchatAdmin.entries_nonce,
                bot_id: mxchatAdmin.bot_id || 'default',
                page: 1
            },
            success: function(response) {
                $button.prop('disabled', false);
                $icon.removeClass('spin');
                $tbody.css('opacity', '1');

                if (response.success && response.data) {
                    // Update the table body with new HTML
                    $tbody.html(response.data.html);

                    // Update the pagination (same pattern as refreshKnowledgeBaseTable)
                    if ($paginationWrapper.length) {
                        if (response.data.pagination_html) {
                            $paginationWrapper.html(response.data.pagination_html);
                            $paginationWrapper.attr('style', 'padding: 16px; border-top: 1px solid var(--mxch-card-border); text-align: center;');
                        } else {
                            $paginationWrapper.html('');
                            $paginationWrapper.attr('style', '');
                        }
                    }

                    // Update the count display
                    if (response.data.total_count !== undefined) {
                        updateEntryCount(response.data.total_count, response.data.count_unit);
                    }

                    // Show success feedback
                    showNotification('success', 'Entries refreshed successfully!');
                } else {
                    showNotification('error', 'Failed to refresh entries: ' + (response.data?.message || 'Unknown error'));
                }
            },
            error: function(xhr, status, error) {
                $button.prop('disabled', false);
                $icon.removeClass('spin');
                $tbody.css('opacity', '1');
                showNotification('error', 'Network error while refreshing entries');
            }
        });
    });

    // ========================================
    // ACCORDION FUNCTIONALITY
    // ========================================

    // Handle expand/collapse toggle
    $(document).on('click', '.mxchat-expand-toggle', function(e) {
        e.preventDefault();
        e.stopPropagation();

        const $button = $(this);
        const $wrapper = $button.closest('.mxchat-accordion-wrapper');
        const $preview = $wrapper.find('.mxchat-content-preview');
        const $fullContent = $wrapper.find('.mxchat-content-full');

        // Toggle expanded state
        if ($fullContent.is(':visible')) {
            // Collapse
            $fullContent.slideUp(300);
            $button.removeClass('expanded');
        } else {
            // Expand
            $fullContent.slideDown(300);
            $button.addClass('expanded');
        }
    });

    // Click anywhere on preview to toggle (expand or collapse)
    $(document).on('click', '.mxchat-content-preview', function(e) {
        // Only trigger if not clicking the button directly
        if (!$(e.target).closest('.mxchat-expand-toggle').length) {
            const $preview = $(this);
            const $wrapper = $preview.closest('.mxchat-accordion-wrapper');
            const $button = $preview.find('.mxchat-expand-toggle');

            // Only trigger if there's a button (meaning content is long enough to expand)
            if ($button.length) {
                $button.trigger('click');
            }
        }
    });

    // ========================================
    // CHUNK GROUP TOGGLE FUNCTIONALITY
    // ========================================

    // Handle chunk group expand/collapse toggle
    $(document).on('click', '.mxchat-chunk-toggle', function(e) {
        e.preventDefault();
        e.stopPropagation();

        const $button = $(this);
        const groupId = $button.data('group-id');
        const $chunkRows = $('.mxchat-chunk-row.' + groupId);

        // Toggle expanded state
        if ($button.hasClass('expanded')) {
            // Collapse
            $chunkRows.slideUp(300);
            $button.removeClass('expanded');
        } else {
            // Expand
            $chunkRows.slideDown(300);
            $button.addClass('expanded');
        }
    });

    // Handle delete button for chunk groups
    $(document).on('click', '.delete-button-group', function(e) {
        e.preventDefault();
        e.stopPropagation();

        const $button = $(this);
        const sourceUrl = $button.data('source-url');
        const chunkCount = $button.data('chunk-count');
        const dataSource = $button.data('data-source');
        const botId = $button.data('bot-id');
        const nonce = $button.data('nonce');

        // Confirm deletion
        if (!confirm('Are you sure you want to delete all ' + chunkCount + ' chunks for this URL? This action cannot be undone.')) {
            return;
        }

        // Show loading state
        $button.prop('disabled', true);
        $button.find('.dashicons').removeClass('dashicons-trash').addClass('dashicons-update spin');

        // Make AJAX request to delete all chunks for this URL
        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_delete_chunks_by_url',
                source_url: sourceUrl,
                data_source: dataSource,
                bot_id: botId,
                nonce: nonce
            },
            success: function(response) {
                if (response.success) {
                    // Remove the group header row and all chunk rows
                    const $headerRow = $button.closest('tr');
                    const groupId = $headerRow.data('group-id');
                    $('.mxchat-chunk-row.' + groupId).fadeOut(300, function() {
                        $(this).remove();
                    });
                    $headerRow.fadeOut(300, function() {
                        $(this).remove();
                    });
                } else {
                    var errorMsg = response.data || 'Unknown error';
                    if (typeof response.data === 'object' && response.data.message) {
                        errorMsg = response.data.message;
                    }
                    alert('Error deleting chunks: ' + errorMsg);
                    $button.prop('disabled', false);
                    $button.find('.dashicons').removeClass('dashicons-update spin').addClass('dashicons-trash');
                }
            },
            error: function(xhr, status, error) {
                console.error('AJAX error:', xhr.responseText);
                alert('Error deleting chunks: ' + (error || 'Server error'));
                $button.prop('disabled', false);
                $button.find('.dashicons').removeClass('dashicons-update spin').addClass('dashicons-trash');
            }
        });
    });

    // ========================================
    // REAL-TIME KNOWLEDGE ENTRIES UPDATE
    // ========================================

    let lastEntryId = 0;
    let entriesPollingInterval = null;
    let isEntriesPolling = false;

    // Initialize: get the highest ID from the current table
    function initializeLastEntryId() {
        const $tbody = $('#mxchat-entries-tbody');
        if ($tbody.length === 0) return;

        // Get the highest ID from the table
        $tbody.find('tr').each(function() {
            const idText = $(this).find('td:first').text().trim();
            const id = parseInt(idText);
            if (!isNaN(id) && id > lastEntryId) {
                lastEntryId = id;
            }
        });
    }

    // Poll for new entries during processing
    function startEntriesPolling() {
        if (entriesPollingInterval) return; // Already polling

        isEntriesPolling = true;

        // Fetch immediately, then start interval
        fetchNewEntries();

        entriesPollingInterval = setInterval(function() {
            fetchNewEntries();
        }, 3000); // Poll every 3 seconds
    }

    function stopEntriesPolling() {
        if (entriesPollingInterval) {
            clearInterval(entriesPollingInterval);
            entriesPollingInterval = null;
        }
        isEntriesPolling = false;
    }

    // Track Pinecone count for change detection
    var lastPineconeCount = 0;
    var pineconeRefreshPending = false;

    // Fetch new entries from server
    function fetchNewEntries() {
        if (!mxchatAdmin.entries_nonce) {
            return;
        }

        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_get_recent_entries',
                nonce: mxchatAdmin.entries_nonce,
                last_id: lastEntryId,
                bot_id: mxchatAdmin.bot_id || 'default',
                limit: 20
            },
            success: function(response) {
                if (response.success && response.data) {
                    // Update count
                    if (response.data.total_count !== undefined) {
                        updateEntryCount(response.data.total_count, response.data.count_unit);
                    }

                    // Handle Pinecone data source differently
                    if (response.data.data_source === 'pinecone') {
                        var newCount = response.data.total_count || 0;

                        // If count changed and we haven't scheduled a refresh yet
                        if (newCount !== lastPineconeCount && !pineconeRefreshPending) {
                            lastPineconeCount = newCount;

                            // Schedule a table refresh after processing completes
                            // Show a "refresh to see entries" message
                            var $tbody = $('#mxchat-entries-tbody');
                            var $refreshNotice = $tbody.find('.mxchat-pinecone-refresh-notice');

                            if ($refreshNotice.length === 0 && newCount > 0) {
                                var noticeHtml = '<tr class="mxchat-pinecone-refresh-notice">' +
                                    '<td colspan="4" style="padding: 20px; text-align: center; background: #f0f7ff; border-bottom: 1px solid var(--mxch-card-border);">' +
                                    '<span class="dashicons dashicons-update" style="color: #7873f5; margin-right: 8px;"></span>' +
                                    '<strong>' + newCount + ' entries in Pinecone.</strong> ' +
                                    '<a href="#" class="mxchat-refresh-table-link" style="color: #7873f5; text-decoration: underline;">Refresh to see new entries</a>' +
                                    '</td></tr>';
                                $tbody.prepend(noticeHtml);

                                // Handle refresh link click
                                $tbody.find('.mxchat-refresh-table-link').on('click', function(e) {
                                    e.preventDefault();
                                    location.reload();
                                });
                            } else if ($refreshNotice.length > 0) {
                                // Update the count in existing notice
                                $refreshNotice.find('strong').text(newCount + ' entries in Pinecone.');
                            }
                        }
                    } else {
                        // WordPress DB - Track new entries and show refresh notice
                        // Don't add rows individually during processing as they need to be grouped by source_url
                        if (response.data.entries && response.data.entries.length > 0) {
                            // Update last ID to track progress
                            if (response.data.max_id > lastEntryId) {
                                lastEntryId = response.data.max_id;
                            }

                            // Show/update refresh notice (similar to Pinecone handling)
                            var $tbody = $('#mxchat-entries-tbody');
                            var $refreshNotice = $tbody.find('.mxchat-wordpress-refresh-notice');
                            var newCount = response.data.total_count || 0;

                            if ($refreshNotice.length === 0 && newCount > 0) {
                                var noticeHtml = '<tr class="mxchat-wordpress-refresh-notice mxchat-new-entry">' +
                                    '<td colspan="4" style="padding: 16px 20px; text-align: center; background: linear-gradient(135deg, rgba(120, 115, 245, 0.08) 0%, rgba(167, 139, 250, 0.05) 100%); border-bottom: 1px solid var(--mxch-card-border);">' +
                                    '<span class="dashicons dashicons-update spin" style="color: #7873f5; margin-right: 8px;"></span>' +
                                    '<strong style="color: var(--mxch-text-primary);">Processing... <span class="mxchat-processing-count">' + newCount + '</span> entries</strong>' +
                                    '</td></tr>';
                                $tbody.prepend(noticeHtml);
                            } else if ($refreshNotice.length > 0) {
                                // Update the count in existing notice
                                $refreshNotice.find('.mxchat-processing-count').text(newCount);
                            }
                        } else {
                            // Update last ID even if no new entries
                            if (response.data.max_id > lastEntryId) {
                                lastEntryId = response.data.max_id;
                            }
                        }
                    }
                }
            },
            error: function(xhr, status, error) {
                console.error('MxChat: Error fetching new entries:', error, xhr.responseText);
            }
        });
    }

    // Read the heading's count from its data attribute, not from the text: the
    // text now carries a thousands separator and a unit ("(1,240 vectors)") on
    // the Pinecone cursor path (plan dd6e10).
    function readEntryCount($countSpan) {
        var stored = parseInt($countSpan.attr('data-count'), 10);
        if (!isNaN(stored)) {
            return stored;
        }
        var match = $countSpan.text().match(/\(([\d,]+)/);
        return match ? parseInt(match[1].replace(/,/g, ''), 10) : NaN;
    }

    // Update the entry count display. `unit` is 'vectors' on the Pinecone
    // cursor path and '' otherwise; omitted = keep whatever the span carries.
    function updateEntryCount(count, unit) {
        // Update main table count
        const $countSpan = $('#mxchat-entry-count');
        if ($countSpan.length) {
            if (unit === undefined) {
                unit = $countSpan.attr('data-unit') || '';
            }
            var shown = Number(count).toLocaleString();
            $countSpan.attr('data-count', count).attr('data-unit', unit);
            $countSpan.text('(' + shown + (unit === 'vectors' ? ' vectors' : '') + ')');

            // Flash animation to indicate update
            $countSpan.addClass('mxchat-count-updated');
            setTimeout(function() {
                $countSpan.removeClass('mxchat-count-updated');
            }, 1000);
        }

        // Update sidebar badge count
        const $sidebarCount = $('#mxchat-sidebar-count');
        if ($sidebarCount.length) {
            $sidebarCount.text(count);

            // Flash animation for sidebar too
            $sidebarCount.addClass('mxchat-count-updated');
            setTimeout(function() {
                $sidebarCount.removeClass('mxchat-count-updated');
            }, 1000);
        }
    }

    // Refresh the knowledge base table via AJAX pagination
    // This ensures entries are properly grouped by source_url
    function refreshKnowledgeBaseTable() {
        var $paginationWrapper = $('#mxchat-kb-pagination');
        var $tbody = $('#mxchat-entries-tbody');

        if ($tbody.length === 0) {
            return;
        }

        // Remove any processing notice
        $tbody.find('.mxchat-wordpress-refresh-notice, .mxchat-pinecone-refresh-notice').remove();

        // Show loading state
        $tbody.css('opacity', '0.5');

        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_paginate_entries',
                nonce: mxchatAdmin.entries_nonce,
                bot_id: mxchatAdmin.bot_id || 'default',
                page: 1 // Always go to first page to see newest entries
            },
            success: function(response) {
                $tbody.css('opacity', '1');

                if (response.success && response.data) {
                    // Update the table body with properly grouped HTML
                    $tbody.html(response.data.html);

                    // Update the pagination
                    if ($paginationWrapper.length) {
                        if (response.data.pagination_html) {
                            // Add pagination content and styling
                            $paginationWrapper.html(response.data.pagination_html);
                            $paginationWrapper.attr('style', 'padding: 16px; border-top: 1px solid var(--mxch-card-border); text-align: center;');
                        } else {
                            // No pagination needed - clear and hide
                            $paginationWrapper.html('');
                            $paginationWrapper.attr('style', '');
                        }
                    }

                    // Update count display
                    if (response.data.total_count !== undefined) {
                        updateEntryCount(response.data.total_count, response.data.count_unit);
                    }
                }
            },
            error: function(xhr, status, error) {
                $tbody.css('opacity', '1');
                console.error('MxChat: Error refreshing table:', error);
            }
        });
    }

    // Expose refreshKnowledgeBaseTable for external access (content-selector.js)
    window.refreshKnowledgeBaseTable = refreshKnowledgeBaseTable;

    // Add new entries to the table (kept for backwards compatibility but not used during processing)
    function addNewEntriesToTable(entries) {
        const $tbody = $('#mxchat-entries-tbody');
        if ($tbody.length === 0) return;

        // Remove "no entries" message if present
        const $noEntries = $tbody.find('td[colspan="4"]').closest('tr');
        if ($noEntries.length) {
            $noEntries.remove();
        }

        // Add entries in reverse order (oldest first, so newest ends up at top)
        entries.reverse().forEach(function(entry) {
            // Check if entry already exists
            if ($tbody.find('tr[data-entry-id="' + entry.id + '"]').length > 0) {
                return;
            }

            // The Source cell comes from the server (plan b339c0): a link for a
            // web source, the file name for an uploaded file, the muted label
            // for manual content. The old two-way build stays as the fallback.
            const sourceHtml = entry.source_html || (entry.has_link
                ? '<a href="' + entry.source_url + '" target="_blank" style="color: var(--mxch-primary); text-decoration: none;"><span class="dashicons dashicons-external" style="font-size: 14px;"></span> View</a>'
                : '<span style="color: var(--mxch-text-muted);">Manual</span>');

            const deleteUrl = mxchatAdmin.admin_url + 'admin-post.php?action=mxchat_delete_prompt&id=' + entry.id + '&bot_id=' + encodeURIComponent(mxchatAdmin.bot_id || 'default') + '&_wpnonce=' + entry.delete_nonce;

            // Check if content needs expand button (content longer than preview)
            const needsExpand = entry.content_length > entry.preview_length;

            // Build accordion-style content cell (matching initial page load structure)
            let contentHtml = '<div class="mxchat-accordion-wrapper">' +
                '<div class="mxchat-content-preview">' +
                    '<span class="preview-text">' + entry.preview + '</span>';

            if (needsExpand) {
                contentHtml += '<button class="mxchat-expand-toggle" type="button">' +
                    '<span class="dashicons dashicons-arrow-down-alt2"></span>' +
                '</button>';
            }

            contentHtml += '</div>' +
                '<div class="mxchat-content-full" style="display: none;">' +
                    '<div class="content-view">' + entry.full_content + '</div>' +
                '</div>' +
            '</div>';

            const $row = $('<tr id="prompt-' + entry.id + '" data-entry-id="' + entry.id + '" data-source="wordpress" style="border-bottom: 1px solid var(--mxch-card-border); display: none;">' +
                '<td style="padding: 12px 16px; font-size: 13px;">' + entry.id + '</td>' +
                '<td class="mxchat-content-cell" style="padding: 12px 16px; font-size: 13px;">' + contentHtml + '</td>' +
                '<td class="mxchat-url-cell" style="padding: 12px 16px; font-size: 13px;">' + sourceHtml + '</td>' +
                '<td style="padding: 12px 16px; white-space: nowrap;">' +
                    '<button type="button" class="mxch-btn mxch-btn-ghost mxch-btn-sm mxchat-edit-entry-btn"' +
                        ' data-source-url="' + (entry.source_url || '') + '"' +
                        ' data-entry-id="' + entry.id + '"' +
                        ' data-data-source="wordpress"' +
                        ' data-bot-id="' + (entry.bot_id || 'default') + '"' +
                        ' data-nonce="' + (entry.edit_nonce || '') + '"' +
                        ' title="Edit content">' +
                        '<span class="dashicons dashicons-edit" style="font-size: 14px;"></span>' +
                    '</button>' +
                    '<a href="' + deleteUrl + '" class="mxch-btn mxch-btn-ghost mxch-btn-sm" style="color: var(--mxch-error);" onclick="return confirm(\'Delete this entry?\');">' +
                        '<span class="dashicons dashicons-trash" style="font-size: 14px;"></span>' +
                    '</a>' +
                '</td>' +
            '</tr>');

            // Add highlight class and prepend to tbody
            $row.addClass('mxchat-new-entry');
            $tbody.prepend($row);
            $row.slideDown(300);

            // Remove highlight after animation
            setTimeout(function() {
                $row.removeClass('mxchat-new-entry');
            }, 2000);
        });
    }

    // Initialize entry ID tracking
    initializeLastEntryId();

    // Check on page load if there's already active processing (e.g., page was refreshed during processing)
    if ($('.mxchat-status-card').length > 0) {
        // Check if processing is active via AJAX
        $.ajax({
            url: ajaxurl,
            type: 'POST',
            data: {
                action: 'mxchat_get_status_updates',
                nonce: mxchatAdmin.status_nonce
            },
            success: function(response) {
                if (response.is_processing) {
                    startEntriesPolling();
                }
            }
        });
    }

    // Expose functions for external access
    window.mxchatEntriesPolling = {
        start: startEntriesPolling,
        stop: stopEntriesPolling,
        fetch: fetchNewEntries
    };

    // ========================================
    // SITEMAP DETECTION FUNCTIONALITY
    // ========================================

    let sitemapDetectionInitialized = false;

    /**
     * Initialize sitemap detection when Sitemap Import is clicked
     */
    function initSitemapDetection() {
        if (sitemapDetectionInitialized) return;

        const loadingEl = document.getElementById('mxchat-sitemaps-loading');
        const detectedEl = document.getElementById('mxchat-detected-sitemaps');
        const noSitemapsEl = document.getElementById('mxchat-no-sitemaps');
        const listEl = document.getElementById('mxchat-sitemaps-list');
        const refreshBtn = document.getElementById('mxchat-refresh-sitemaps');
        const nonceEl = document.getElementById('mxchat-detect-sitemaps-nonce');

        if (!loadingEl || !nonceEl) return;

        sitemapDetectionInitialized = true;

        function detectSitemaps() {
            // Show loading
            loadingEl.style.display = 'block';
            if (detectedEl) detectedEl.style.display = 'none';
            if (noSitemapsEl) noSitemapsEl.style.display = 'none';

            // Disable refresh button
            if (refreshBtn) {
                refreshBtn.disabled = true;
                var refreshIcon = refreshBtn.querySelector('.dashicons');
                if (refreshIcon) refreshIcon.classList.add('spin');
            }

            $.ajax({
                url: ajaxurl,
                type: 'POST',
                data: {
                    action: 'mxchat_detect_sitemaps',
                    nonce: nonceEl.value
                },
                timeout: 60000, // 60 second timeout for slow servers
                success: function(data) {
                    loadingEl.style.display = 'none';

                    // Re-enable refresh button
                    if (refreshBtn) {
                        refreshBtn.disabled = false;
                        var refreshIcon = refreshBtn.querySelector('.dashicons');
                        if (refreshIcon) refreshIcon.classList.remove('spin');
                    }

                    if (data.success && data.data && data.data.sitemaps && data.data.sitemaps.length > 0) {
                        renderSitemaps(data.data.sitemaps);
                        if (detectedEl) detectedEl.style.display = 'block';
                    } else {
                        if (noSitemapsEl) {
                            noSitemapsEl.style.display = 'block';
                            $(noSitemapsEl).data('was-shown', true);
                        }
                    }
                },
                error: function(xhr, status, error) {
                    loadingEl.style.display = 'none';
                    if (noSitemapsEl) {
                        noSitemapsEl.style.display = 'block';
                        $(noSitemapsEl).data('was-shown', true);
                    }
                    if (refreshBtn) {
                        refreshBtn.disabled = false;
                        var refreshIcon = refreshBtn.querySelector('.dashicons');
                        if (refreshIcon) refreshIcon.classList.remove('spin');
                    }
                }
            });
        }

        function renderSitemaps(sitemaps) {
            if (!listEl) return;

            var html = '';
            var botIdEl = document.getElementById('mxchat-sitemap-bot-id');
            var botId = botIdEl ? botIdEl.value : '';

            sitemaps.forEach(function(sitemap) {
                if (sitemap.type === 'index' && sitemap.sub_sitemaps && sitemap.sub_sitemaps.length > 0) {
                    // Render sitemap index with sub-sitemaps
                    html += '<div class="mxchat-sitemap-group">';
                    html += '<div class="mxchat-sitemap-group-header">';
                    html += '<div style="display: flex; align-items: center; gap: 10px;">';
                    html += '<span class="dashicons dashicons-arrow-right-alt2" style="transition: transform 0.2s;"></span>';
                    html += '<span class="dashicons dashicons-list-view" style="color: #7873f5;"></span>';
                    html += '<div>';
                    html += '<strong style="font-size: 13px;">Sitemap Index</strong>';
                    html += '<span style="color: #666; font-size: 12px; margin-left: 8px;">' + sitemap.source + '</span>';
                    html += '</div>';
                    html += '</div>';
                    html += '<span style="background: rgba(120, 115, 245, 0.1); color: #7873f5; padding: 2px 8px; border-radius: 10px; font-size: 11px; font-weight: 600;">';
                    html += sitemap.sub_sitemaps.length + ' sitemaps';
                    html += '</span>';
                    html += '</div>';
                    html += '<div class="mxchat-sitemap-sub-list">';
                    sitemap.sub_sitemaps.forEach(function(sub) {
                        html += renderSitemapRow(sub, botId, true);
                    });
                    html += '</div>';
                    html += '</div>';
                } else if (sitemap.type !== 'index') {
                    // Render standalone sitemap
                    html += renderSitemapRow(sitemap, botId, false);
                }
            });

            listEl.innerHTML = html;

            // Add click handlers for group toggles
            $(listEl).find('.mxchat-sitemap-group-header').on('click', function() {
                var $group = $(this).parent();
                var $subList = $group.find('.mxchat-sitemap-sub-list');
                var $arrow = $(this).find('.dashicons-arrow-right-alt2');

                $group.toggleClass('expanded');

                if ($group.hasClass('expanded')) {
                    $subList.slideDown(200);
                    $arrow.css('transform', 'rotate(90deg)');
                } else {
                    $subList.slideUp(200);
                    $arrow.css('transform', 'rotate(0deg)');
                }
            });

            // Add click handlers for process buttons
            $(listEl).find('.mxchat-process-sitemap-btn').on('click', function() {
                var url = $(this).data('url');
                var type = $(this).data('sitemap-type');
                processSitemap(url, type, this);
            });
        }

        function renderSitemapRow(sitemap, botId, isSubItem) {
            var typeLabels = {
                'content': 'Content',
                'taxonomy': 'Taxonomy',
                'author': 'Authors'
            };
            var typeLabel = typeLabels[sitemap.type] || sitemap.type;
            var displayName = sitemap.name || sitemap.url.split('/').pop();
            var urlCount = sitemap.url_count || 0;
            var paddingLeft = isSubItem ? '40px' : '16px';

            var html = '<div class="mxchat-sitemap-row" style="padding-left: ' + paddingLeft + ';">';
            html += '<div style="display: flex; align-items: center; gap: 10px; flex: 1; min-width: 0;">';
            html += '<span class="dashicons dashicons-media-text" style="color: #666; flex-shrink: 0;"></span>';
            html += '<div style="min-width: 0; flex: 1;">';
            html += '<div style="font-size: 13px; font-weight: 500; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" title="' + sitemap.url + '">';
            html += displayName;
            html += '</div>';
            html += '<div style="font-size: 11px; color: #666;">';
            html += '<span style="background: #f0f0f0; padding: 1px 6px; border-radius: 3px; margin-right: 8px;">' + typeLabel + '</span>';
            if (urlCount > 0) {
                html += urlCount + ' URLs';
            }
            html += '</div>';
            html += '</div>';
            html += '</div>';
            html += '<button type="button" class="mxchat-process-sitemap-btn mxch-btn mxch-btn-primary mxch-btn-sm" data-url="' + sitemap.url + '" data-sitemap-type="' + sitemap.type + '">';
            html += '<span class="dashicons dashicons-download" style="font-size: 14px; margin-top: 3px;"></span> Process';
            html += '</button>';
            html += '</div>';

            return html;
        }

        function processSitemap(url, type, buttonEl) {
            var $button = $(buttonEl);
            var originalHtml = $button.html();

            // Update button to show loading
            $button.prop('disabled', true);
            $button.html('<span class="dashicons dashicons-update spin" style="font-size: 14px; margin-top: 3px;"></span> Processing...');

            // Fill in the sitemap URL form and submit
            var $form = $('#mxchat-url-form');
            var $urlInput = $('#sitemap_url');
            var $importType = $('#import_type');

            if ($urlInput.length) {
                $urlInput.val(url);
            }

            if ($importType.length) {
                $importType.val('sitemap');
            }

            // Add a hidden submit field if not present (required by the PHP handler)
            if ($form.find('input[name="submit_sitemap"]').length === 0) {
                $form.append('<input type="hidden" name="submit_sitemap" value="1">');
            }

            // Submit the form
            $form.submit();
        }


        // Refresh button handler
        if (refreshBtn) {
            $(refreshBtn).on('click', detectSitemaps);
        }

        // Start detection
        detectSitemaps();
    }

    // Expose initSitemapDetection globally so it can be called from the import options handler
    window.mxchatInitSitemapDetection = initSitemapDetection;

    // ========================================
    // ADMIN NOTICE DISMISS FUNCTIONALITY
    // ========================================

    // Initialize dismissible notices - add dismiss button if missing
    function initDismissibleNotices() {
        $('.notice.is-dismissible').each(function() {
            var $notice = $(this);

            // Skip if already has a dismiss button
            if ($notice.find('.notice-dismiss').length > 0) {
                return;
            }

            // Add dismiss button
            var $dismissButton = $('<button type="button" class="notice-dismiss"><span class="screen-reader-text">Dismiss this notice.</span></button>');
            $notice.append($dismissButton);
        });
    }

    // Initialize on page load
    initDismissibleNotices();

    // Use event delegation for dismiss button clicks - works for existing and dynamically added notices
    $(document).on('click', '.notice.is-dismissible .notice-dismiss', function(e) {
        e.preventDefault();
        e.stopPropagation();

        var $notice = $(this).closest('.notice');
        $notice.fadeTo(100, 0, function() {
            $notice.slideUp(100, function() {
                $notice.remove();
            });
        });
    });

    // Re-initialize when new notices are added dynamically (e.g., via AJAX)
    $(document).on('DOMNodeInserted', function(e) {
        if ($(e.target).hasClass('notice') && $(e.target).hasClass('is-dismissible')) {
            setTimeout(initDismissibleNotices, 10);
        }
    });

    // ========================================
    // CUSTOM META-KEY DISCOVERY PICKER (plan-mxchat-20260709-fe8e4e)
    // Mirror the ACF picker's discover-and-click UX for non-ACF post meta: scan
    // published content for meta keys, render clickable chips, and append chosen
    // keys into the existing whitelist textarea (its autosave then persists them).
    // ========================================
    (function() {
        var $scanBtn = $('#mxchat-scan-meta-btn');
        if (!$scanBtn.length) { return; }

        var $results  = $('#mxchat-meta-scan-results');
        var $textarea = $('#mxchat_custom_meta_whitelist');
        var $internal = $('#mxchat-scan-internal');
        var $label    = $scanBtn.find('.mxchat-scan-label');
        var defaultLabel = $label.text();

        function currentKeys() {
            return ($textarea.val() || '')
                .split('\n')
                .map(function(k) { return k.trim(); })
                .filter(function(k) { return k.length; });
        }

        function addKey(key) {
            var keys = currentKeys();
            if (keys.indexOf(key) !== -1) { return false; }
            keys.push(key);
            $textarea.val(keys.join('\n'));
            // Fire the existing autosave (bound on 'change' in mxchat-admin.js).
            $textarea.trigger('change');
            return true;
        }

        function escapeHtml(s) {
            return String(s).replace(/[&<>"']/g, function(c) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
            });
        }

        function humanize(key) {
            var h = key.replace(/^_+/, '').replace(/[_-]+/g, ' ').trim();
            return h.length ? h.charAt(0).toUpperCase() + h.slice(1) : key;
        }

        function renderChips(keys) {
            if (!keys || !keys.length) {
                $results.html('<p class="mxchat-meta-scan-empty">' +
                    'No custom meta keys found on your published content. Try enabling internal keys, or add keys manually below.' +
                    '</p>');
                return;
            }
            var existing = currentKeys();
            var html = '<div class="mxchat-meta-chip-grid">';
            keys.forEach(function(item) {
                var already = existing.indexOf(item.key) !== -1;
                html += '<button type="button" class="mxchat-meta-chip' + (already ? ' is-added' : '') +
                    '" data-key="' + escapeHtml(item.key) + '"' + (already ? ' aria-pressed="true"' : '') + '>' +
                        '<span class="mxchat-meta-chip-main">' +
                            '<span class="mxchat-meta-chip-name">' + escapeHtml(humanize(item.key)) + '</span>' +
                            '<span class="mxchat-meta-chip-key">' + escapeHtml(item.key) + '</span>' +
                        '</span>' +
                        '<span class="mxchat-meta-chip-meta">on ' + item.count + ' post' + (item.count === 1 ? '' : 's') +
                            (item.sample ? ' · e.g. ' + escapeHtml(item.sample) : '') + '</span>' +
                        '<span class="mxchat-meta-chip-tick">' + (already ? '✓ Added' : '+ Add') + '</span>' +
                    '</button>';
            });
            html += '</div>';
            $results.html(html);
        }

        $scanBtn.on('click', function() {
            var nonce = $scanBtn.data('nonce') ||
                (window.mxchatAdmin && mxchatAdmin.settings_nonce) || '';
            var ajaxUrl = (window.mxchatAdmin && (mxchatAdmin.ajax_url || mxchatAdmin.ajaxurl)) ||
                window.ajaxurl || '/wp-admin/admin-ajax.php';

            $scanBtn.prop('disabled', true);
            $label.text('Scanning…');
            $results.html('<p class="mxchat-meta-scan-loading">Scanning your content for meta keys…</p>');

            $.post(ajaxUrl, {
                action: 'mxchat_scan_custom_meta_keys',
                _ajax_nonce: nonce,
                include_internal: $internal.is(':checked') ? '1' : '0'
            }).done(function(resp) {
                if (resp && resp.success && resp.data && resp.data.keys) {
                    renderChips(resp.data.keys);
                } else {
                    var msg = (resp && resp.data && resp.data.message) ? resp.data.message : 'Scan failed. Please try again.';
                    $results.html('<p class="mxchat-meta-scan-empty">' + escapeHtml(msg) + '</p>');
                }
            }).fail(function() {
                $results.html('<p class="mxchat-meta-scan-empty">Scan request failed. Please try again.</p>');
            }).always(function() {
                $scanBtn.prop('disabled', false);
                $label.text(defaultLabel);
            });
        });

        // Chip click -> add the raw key to the whitelist textarea (dedup) + autosave.
        $results.on('click', '.mxchat-meta-chip', function() {
            var $chip = $(this);
            if ($chip.hasClass('is-added')) { return; }
            var key = String($chip.data('key'));
            if (addKey(key)) {
                $chip.addClass('is-added').attr('aria-pressed', 'true');
                $chip.find('.mxchat-meta-chip-tick').text('✓ Added');
            }
        });
    })();

    // ========================================
    // VIDEO CARDS — threshold follows the master switch (plan f52492)
    // ========================================
    // Presentation only. The server gate does NOT consult the threshold when
    // the switch is off, so hiding the field never changes behavior — it just
    // stops the page offering a number that is currently inert. Mirrors the
    // YouTube import form's own show/hide idiom on this same page. Autosave is
    // untouched: both fields keep their own change handler in mxchat-admin.js.
    $('#mxchat_video_embed_enabled').on('change', function() {
        $('#mxchat-video-embed-threshold-field').toggle($(this).is(':checked'));
    });
});