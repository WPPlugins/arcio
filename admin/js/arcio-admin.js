/**
 * Arcio Admin JavaScript
 *
 * Handles all admin UI interactions for the Arcio plugin.
 */
/* global arcioData, $ */
(function ($) {
    'use strict';

    // =========================================================================
    // Rate Limiting Configuration
    // =========================================================================

    /** Delay in milliseconds between API calls during bulk operations. */
    var API_CALL_DELAY = 1500;

    /** Pause duration in milliseconds when a rate limit (429) is received. */
    var RATE_LIMIT_PAUSE = 30000;

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Escape a string for safe insertion into HTML.
     *
     * @param {string} str - The untrusted string.
     * @returns {string} The HTML-escaped string.
     */
    function escapeHtml(str) {
        var div = document.createElement('div');
        div.appendChild(document.createTextNode(str));
        return div.innerHTML;
    }

    /**
     * Insert a dismissible WordPress-style admin notice into #arcio-notices.
     *
     * @param {string} message - The message to display.
     * @param {string} type    - 'success' or 'error'.
     */
    function showNotice(message, type) {
        var $container = $('#arcio-notices');
        if (!$container.length) {
            return;
        }

        var $notice = $('<div>')
            .addClass('notice notice-' + escapeHtml(type) + ' is-dismissible')
            .append(
                $('<p>').text(message),
                $('<button type="button" class="notice-dismiss">').append(
                    $('<span class="screen-reader-text">').text(arcioData.strings.dismiss_notice)
                )
            );

        $notice.find('.notice-dismiss').on('click', function () {
            $notice.fadeOut(200, function () { $(this).remove(); });
        });

        // Scroll notice into view.
        if ($('.arcio-dashboard').length) {
            $container.append($notice);
        } else {
            $container.empty().append($notice); // Legacy non-dashboard logic
        }
        $('html, body').animate({ scrollTop: $container.offset().top - 32 }, 300);
    }

    /**
     * Show a persistent (non-dismissible) error notice.
     *
     * @param {string} message - The message to display (may contain HTML).
     */
    function showPersistentError(message) {
        var $container = $('#arcio-notices');
        if (!$container.length) {
            return;
        }

        var $notice = $('<div class="notice notice-error">').append(
            $('<p>').append(
                $('<strong>').text(message)
            )
        );

        $container.append($notice);
        $('html, body').animate({ scrollTop: $container.offset().top - 32 }, 300);
    }

    /**
     * Format a string by replacing %d with a number (simple printf-style).
     *
     * @param {string} template
     * @param {number} value
     * @returns {string}
     */
    function formatString(template, value) {
        return template.replace('%d', value).replace('%s', value);
    }

    /**
     * Show a confirmation dialog before a bulk operation.
     *
     * @param {object}   opts
     * @param {string}   opts.title     - Operation name (e.g. "Re-analyze All Posts").
     * @param {number}   opts.postCount - Number of posts to process.
     * @param {function} opts.onConfirm - Called if the user confirms.
     */
    function showCostEstimate(opts) {
        var message =
            formatString(arcioData.strings.cost_estimation, opts.title) + '\n' +
            '────────────────────────────────\n' +
            formatString(arcioData.strings.posts_to_process, opts.postCount.toLocaleString()) + '\n\n' +
            arcioData.strings.cost_note + '\n' +
            arcioData.strings.cost_check + '\n\n' +
            arcioData.strings.proceed;

        if (window.confirm(message)) {
            opts.onConfirm();
        }
    }

    /**
     * Show or update the throttle indicator in the progress area.
     *
     * @param {string} text - Text to display (e.g., "Throttle: 1.5s delay between requests").
     */
    function showThrottleIndicator(text) {
        var $indicator = $('#arcio-throttle-indicator');
        if (!$indicator.length) {
            $indicator = $('<div id="arcio-throttle-indicator" style="' +
                'margin: 6px 0; padding: 4px 10px; background: #f0f6fc; ' +
                'border-left: 3px solid #2271b1; color: #2271b1; font-size: 12px;">' +
                '</div>');
            $('#analysis-progress').after($indicator);
        }
        $indicator.text(text).show();
    }

    /**
     * Hide the throttle indicator.
     */
    function hideThrottleIndicator() {
        $('#arcio-throttle-indicator').hide();
    }

    // =========================================================================
    // Settings Page
    // =========================================================================

    // -------------------------------------------------------------------------
    // 1. Tab switching
    // -------------------------------------------------------------------------
    $(document).on('click', '.nav-tab', function (e) {
        e.preventDefault();

        var $tab    = $(this);
        var target  = $tab.data('tab');

        // Update active tab link.
        $('.nav-tab').removeClass('nav-tab-active');
        $tab.addClass('nav-tab-active');

        // Show matching content pane, hide others.
        $('.arcio-tab-content').hide();
        $('#' + target).show();

        // Persist active tab in the URL hash so a page refresh returns here.
        if (window.history && window.history.replaceState) {
            window.history.replaceState(null, '', '#tab-' + target);
        }
    });

    // Restore active tab from URL hash on page load.
    (function restoreTab() {
        var hash = window.location.hash;
        if (hash && hash.indexOf('#tab-') === 0) {
            var tabName = hash.replace('#tab-', '');
            var $target = $('.nav-tab[data-tab="' + tabName + '"]');
            if ($target.length) {
                $target.trigger('click');
                return;
            }
        }
        // Default: show first tab.
        var $first = $('.nav-tab').first();
        if ($first.length) {
            $first.trigger('click');
        }
    }());

    // -------------------------------------------------------------------------
    // 4. Settings form submit
    // -------------------------------------------------------------------------
    $(document).on('submit', '#arcio-settings-form', function (e) {
        e.preventDefault();

        var $form   = $(this);
        var $btn    = $form.find('[type="submit"]');
        var $status = $('#save-settings-status');

        // Serialize all form fields using their actual name= attributes so every
        // field is picked up automatically without needing to be listed explicitly.
        var fields = $form.serializeArray();

        fields.push({ name: 'action', value: 'arcio_save_settings' });
        fields.push({ name: 'nonce',  value: arcioData.nonces.settings });

        var data = fields;

        var originalBtnText = $btn.val() || $btn.text();
        $btn.prop('disabled', true);
        if ($btn.is('input')) {
            $btn.val(arcioData.strings.saving);
        } else {
            $btn.text(arcioData.strings.saving);
        }
        $status.text('');

        $.ajax({
            url:    arcioData.ajaxUrl,
            method: 'POST',
            data:   data
        })
        .done(function (response) {
            if (response && response.success) {
                var msg = (response.data && response.data.message) ? response.data.message : arcioData.strings.settings_saved;
                $status.empty().append($('<span style="color:#00a32a;">').text('\u2713 ' + msg));
                showNotice(msg, 'success');
            } else {
                var errMsg = (response && response.data && response.data.message)
                    ? response.data.message
                    : arcioData.strings.error;
                $status.empty().append($('<span style="color:#d63638;">').text(errMsg));
                showNotice(errMsg, 'error');
            }
        })
        .fail(function () {
            $status.empty().append($('<span style="color:#d63638;">').text(arcioData.strings.error));
            showNotice(arcioData.strings.error, 'error');
        })
        .always(function () {
            $btn.prop('disabled', false);
            if ($btn.is('input')) {
                $btn.val(originalBtnText);
            } else {
                $btn.text(originalBtnText);
            }
        });
    });

    // -------------------------------------------------------------------------
    // 5. Auto-insert toggle
    // -------------------------------------------------------------------------
    $(document).on('change', '#arcio_auto_insert', function () {
        var $warning = $('#auto-insert-warning');
        if ($(this).is(':checked')) {
            $warning.show();
        } else {
            $warning.hide();
        }
    });

    // -------------------------------------------------------------------------
    // 6. Confidence range slider
    // -------------------------------------------------------------------------
    $(document).on('input', '#arcio_confidence_threshold', function () {
        $('#confidence-display').text($(this).val());
    });

    // =========================================================================
    // Dashboard Page
    // =========================================================================

    /**
     * Fetch current analysis progress and update the UI.
     *
     * @param {boolean} stopWhenDone - Unused; preserved for signature compatibility.
     */
    function fetchProgress(stopWhenDone) {
        $.ajax({
            url:    arcioData.ajaxUrl,
            method: 'POST',
            data: {
                action: 'arcio_get_progress',
                nonce:  arcioData.nonces.progress
            }
        })
        .done(function (response) {
            if (!response || !response.success || !response.data) {
                return;
            }

            var d             = response.data;
            var analyzed      = parseInt(d.analyzed_posts, 10)  || 0;
            var total         = parseInt(d.total_posts, 10)      || 0;
            var pending       = parseInt(d.pending_suggestions, 10) || 0;
            var pct           = total > 0 ? Math.round((analyzed / total) * 100) : 0;

            // Update progress bar
            $('#analysis-progress .arcio-progress-bar').css('width', pct + '%');

            // Update progress text
            var progressText = arcioData.strings.progress_text
                .replace('%1$d', analyzed)
                .replace('%2$d', total)
                .replace('%3$d', pending);
            $('#analysis-progress-text').text(progressText);

            // Update stat cards if they exist on the page
            updateStatCard('analyzed', analyzed);
            updateStatCard('total',    total);
            updateStatCard('pending',  pending);
        });
    }

    /**
     * Update a stat card number by its data-stat attribute.
     *
     * @param {string} stat
     * @param {number} value
     */
    function updateStatCard(stat, value) {
        $('[data-stat="' + stat + '"]').text(value);
    }

    /**
     * Reload the stat cards by fetching fresh progress data.
     */
    function reloadStats() {
        $.ajax({
            url:    arcioData.ajaxUrl,
            method: 'POST',
            data: {
                action: 'arcio_get_progress',
                nonce:  arcioData.nonces.progress
            }
        })
        .done(function (response) {
            if (!response || !response.success || !response.data) {
                return;
            }
            var d = response.data;
            $.each(d, function (key, value) {
                updateStatCard(key, value);
            });
        });
    }

    /**
     * Start a background analysis job via Action Scheduler.
     *
     * Sends a single AJAX request and returns immediately; the server
     * schedules all posts for background processing.
     *
     * @param {string} postIds - '' for unanalyzed, 'all' for all posts.
     */
    function startBackgroundAnalysis(postIds) {
        var data = {
            action:         'arcio_start_analysis',
            nonce:          arcioData.nonces.analyze,
            use_background: 1
        };
        if (postIds === 'all') {
            data.post_ids = 'all';
        }

        $.ajax({
            url:    arcioData.ajaxUrl,
            method: 'POST',
            data:   data
        })
        .done(function (response) {
            if (response && response.success) {
                var msg = (response.data && response.data.message)
                    ? response.data.message
                    : arcioData.strings.done;
                showNotice(msg, 'success');
            } else {
                var errMsg = (response && response.data && response.data.message)
                    ? response.data.message
                    : arcioData.strings.error;
                showNotice(errMsg, 'error');
            }
        })
        .fail(function () {
            showNotice(arcioData.strings.error, 'error');
        });
    }

    /**
     * Start a background indexing job via Action Scheduler.
     */
    function startBackgroundIndexing() {
        $.ajax({
            url:    arcioData.ajaxUrl,
            method: 'POST',
            data: {
                action:         'arcio_start_indexing',
                nonce:          arcioData.nonces.index,
                use_background: 1
            }
        })
        .done(function (response) {
            if (response && response.success) {
                var msg = (response.data && response.data.message)
                    ? response.data.message
                    : arcioData.strings.done;
                showNotice(msg, 'success');
            } else {
                var errMsg = (response && response.data && response.data.message)
                    ? response.data.message
                    : arcioData.strings.error;
                showNotice(errMsg, 'error');
            }
        })
        .fail(function () {
            showNotice(arcioData.strings.error, 'error');
        });
    }

    /**
     * Start an analysis job without polling.
     *
     * @param {string} postIds - '' for unanalyzed, 'all' for all posts.
     */
    function startAnalysis(postIds) {
        var $progress = $('#analysis-progress');

        $progress.show();
        $('#analysis-progress-text').text(
            postIds === 'all'
                ? formatString(arcioData.strings.analyzing_n, 0)
                : arcioData.strings.analyzing
        );
        $('#analysis-progress .arcio-progress-bar').css('width', '0%');

        $.ajax({
            url:    arcioData.ajaxUrl,
            method: 'POST',
            data: {
                action:   'arcio_start_analysis',
                nonce:    arcioData.nonces.analyze,
                post_ids: postIds
            }
        })
        .done(function (response) {
            if (response && response.success) {
                var idsToProcess = (response.data && response.data.post_ids) ? response.data.post_ids : [];

                if (idsToProcess.length > 0) {
                    processAnalysisQueue(idsToProcess, 0, idsToProcess.length);
                } else {
                    $('#analysis-progress-text').text(arcioData.strings.done);
                    showNotice(arcioData.strings.done, 'success');
                }
            } else {
                var msg = (response && response.data && response.data.message)
                    ? response.data.message
                    : arcioData.strings.error;
                showNotice(msg, 'error');
                $progress.hide();
            }
        })
        .fail(function () {
            showNotice(arcioData.strings.error, 'error');
            $progress.hide();
        });
    }

    function processAnalysisQueue(ids, index, total) {
        var currentIndex = index;
        var completedCount = index;
        var errorCount = 0;
        var MAX_CONCURRENT = 1;
        var aborted = false;

        // Show throttle indicator
        var delaySeconds = (API_CALL_DELAY / 1000).toFixed(1);
        showThrottleIndicator(formatString(arcioData.strings.throttle_active, delaySeconds));

        function updateProgress() {
            var pct = Math.round((completedCount / total) * 100);
            $('#analysis-progress .arcio-progress-bar').css('width', pct + '%');
            if (completedCount < total && !aborted) {
                $('#analysis-progress-text').text(arcioData.strings.analyzing_progress.replace('%1$d', completedCount).replace('%2$d', total));
            }
        }

        function abortQueue(reason) {
            aborted = true;
            currentIndex = total + MAX_CONCURRENT;
            hideThrottleIndicator();
            $('#analysis-progress-text').text(reason);
        }

        /**
         * Show a countdown notice and resume after RATE_LIMIT_PAUSE ms.
         *
         * @param {Function} callback - Called when the countdown finishes.
         */
        function rateLimitCountdown(callback) {
            var remaining = Math.ceil(RATE_LIMIT_PAUSE / 1000);
            var $countdown = $('#arcio-rate-limit-countdown');

            if (!$countdown.length) {
                $countdown = $(
                    '<div id="arcio-rate-limit-countdown" style="' +
                    'margin: 8px 0; padding: 8px 12px; background: #fff3cd; ' +
                    'border-left: 4px solid #ffc107; color: #856404; font-weight: 500;">' +
                    '</div>'
                );
                $('#analysis-progress').after($countdown);
            }

            $countdown.text(formatString(arcioData.strings.rate_limit_retry, remaining)).show();

            var interval = setInterval(function () {
                remaining--;
                if (remaining <= 0) {
                    clearInterval(interval);
                    $countdown.hide();
                    callback();
                } else {
                    $countdown.text(formatString(arcioData.strings.rate_limit_retry, remaining));
                }
            }, 1000);
        }

        function runNextWorker() {
            if (aborted) {
                return;
            }

            if (completedCount >= total) {
                // Ensure UI only finalizes exactly once.
                if (currentIndex === total + MAX_CONCURRENT) return;
                currentIndex = total + MAX_CONCURRENT; // Sentinel to prevent overlapping completion triggers

                hideThrottleIndicator();

                if (errorCount > 0) {
                    $('#analysis-progress-text').text(formatString(arcioData.strings.finished_errors, errorCount));
                    showNotice(formatString(arcioData.strings.done_with_errors, errorCount), 'warning');
                } else {
                    $('#analysis-progress-text').text(arcioData.strings.done);
                    showNotice(arcioData.strings.done, 'success');
                }
                reloadStats();
                return;
            }

            if (currentIndex >= total) {
                return;
            }

            var myIndex = currentIndex++;

            $.ajax({
                url:    arcioData.ajaxUrl,
                method: 'POST',
                data: {
                    action:   'arcio_analyze_single_post',
                    nonce:    arcioData.nonces.analyze,
                    post_id:  ids[myIndex]
                }
            })
            .done(function(response) {
                if (!response || !response.success) {
                    var errorCode = (response && response.data && response.data.error_code) ? response.data.error_code : '';
                    var msg = (response && response.data && response.data.message) ? response.data.message : arcioData.strings.unknown_error;

                    // Handle insufficient funds: stop the entire queue.
                    if (errorCode === 'insufficient_funds') {
                        abortQueue(arcioData.strings.stopped_funds);
                        showPersistentError(
                            arcioData.strings.insufficient_funds_detail
                        );
                        return;
                    }

                    // Handle rate limiting: pause and retry.
                    if (errorCode === 'rate_limited') {
                        // Put the index back so we retry this post.
                        currentIndex = myIndex;
                        completedCount--; // Will be incremented back in .always()

                        rateLimitCountdown(function () {
                            completedCount++;
                            updateProgress();
                            runNextWorker();
                        });
                        return;
                    }

                    errorCount++;
                    showNotice(arcioData.strings.post_failed.replace('%1$s', ids[myIndex]).replace('%2$s', msg), 'error');
                }
            })
            .fail(function(jqXHR, textStatus, errorThrown) {
                errorCount++;
                var detail = errorThrown || textStatus || 'HTTP Err';
                var statusText = jqXHR.status ? ' (' + jqXHR.status + ')' : '';

                if (jqXHR.status === 503 || jqXHR.status === 504) {
                    detail = arcioData.strings.server_timeout_detail;
                    abortQueue(arcioData.strings.stopped_timeout);
                    showNotice(arcioData.strings.post_failed.replace('%1$s', ids[myIndex]).replace('%2$s', detail + statusText), 'error');
                    return;
                }

                showNotice(arcioData.strings.post_failed.replace('%1$s', ids[myIndex]).replace('%2$s', detail + statusText), 'error');
            })
            .always(function() {
                if (aborted) {
                    return;
                }

                completedCount++;
                updateProgress();

                // Delay before the next API call to respect rate limits.
                setTimeout(function () {
                    runNextWorker();
                }, API_CALL_DELAY);
            });
        }

        updateProgress();
        for (var i = 0; i < MAX_CONCURRENT; i++) {
            runNextWorker();
        }
    }

    // -------------------------------------------------------------------------
    // 7. Analyze Unanalyzed Posts (with cost estimation)
    // -------------------------------------------------------------------------
    $(document).on('click', '#analyze-unanalyzed', function (e) {
        e.preventDefault();

        var $dashboard  = $('.arcio-dashboard');
        var postCount   = parseInt($dashboard.data('unanalyzed-posts'), 10) || 0;

        if (postCount === 0) {
            // Fallback: no data attribute, just confirm auto-insert if needed.
            if (arcioData.autoInsert === '1') {
                if (!window.confirm(arcioData.strings.confirm_auto)) {
                    return;
                }
            }
            startAnalysis('');
            return;
        }

        showCostEstimate({
            title:        arcioData.strings.analyze_unanalyzed,
            postCount:    postCount,
            onConfirm: function () {
                if (arcioData.autoInsert === '1') {
                    if (!window.confirm(arcioData.strings.confirm_auto)) {
                        return;
                    }
                }
                startAnalysis('');
            }
        });
    });

    // -------------------------------------------------------------------------
    // 8. Analyze All Posts (with cost estimation)
    // -------------------------------------------------------------------------
    $(document).on('click', '#analyze-all', function (e) {
        e.preventDefault();

        var $dashboard = $('.arcio-dashboard');
        var postCount  = parseInt($dashboard.data('total-posts'), 10) || 0;

        if (postCount === 0) {
            if (arcioData.autoInsert === '1') {
                if (!window.confirm(arcioData.strings.confirm_auto)) {
                    return;
                }
            }
            startAnalysis('all');
            return;
        }

        showCostEstimate({
            title:        arcioData.strings.reanalyze_all,
            postCount:    postCount,
            onConfirm: function () {
                if (arcioData.autoInsert === '1') {
                    if (!window.confirm(arcioData.strings.confirm_auto)) {
                        return;
                    }
                }
                startAnalysis('all');
            }
        });
    });

    // -------------------------------------------------------------------------
    // 10. Refresh Stats (#check-progress)
    // -------------------------------------------------------------------------
    $(document).on('click', '#check-progress', function (e) {
        e.preventDefault();

        var $btn = $(this);
        $btn.prop('disabled', true);

        fetchProgress(false);

        setTimeout(function () {
            $btn.prop('disabled', false);
        }, 1000);
    });

    // =========================================================================
    // Suggestions Page
    // =========================================================================

    // -------------------------------------------------------------------------
    // Helper: build updated action buttons HTML for a row
    // -------------------------------------------------------------------------
    /**
     * Return updated status badge HTML for a given status string.
     *
     * @param {string} status
     * @returns {string}
     */
    function buildStatusBadge(status) {
        var statusLabels = {
            'pending':  arcioData.strings.pending,
            'approved': arcioData.strings.approved,
            'applied':  arcioData.strings.applied,
            'rejected': arcioData.strings.rejected
        };
        var label = statusLabels[status] || (status.charAt(0).toUpperCase() + status.slice(1));
        return $('<span>')
            .addClass('arcio-status-' + escapeHtml(status))
            .text(label)[0].outerHTML;
    }

    /**
     * Return updated action buttons HTML based on the new status.
     *
     * @param {string} status
     * @param {string} suggestionId
     * @returns {string}
     */
    function buildActionButtons(status, suggestionId) {
        var $container = $('<span>');
        var s = arcioData.strings;

        function makeBtn(actionClass, actionName, label) {
            return $('<button>')
                .addClass('button button-small arcio-suggestion-action ' + actionClass)
                .attr('data-id', suggestionId)
                .attr('data-action', actionName)
                .text(label);
        }

        if (status === 'pending') {
            $container.append(makeBtn('approve', 'approve', s.approve), ' ',
                              makeBtn('reject', 'reject', s.reject), ' ');
        }

        if (status === 'approved') {
            $container.append(makeBtn('apply', 'apply', s.apply), ' ',
                              makeBtn('reject', 'reject', s.reject), ' ');
        }

        if (status === 'applied') {
            $container.append(makeBtn('revert', 'revert', s.revert), ' ');
        }

        // Delete is always available.
        $container.append(makeBtn('delete', 'delete', s.delete));

        return $container.html();
    }

    // -------------------------------------------------------------------------
    // 11. Suggestion action buttons
    // -------------------------------------------------------------------------
    $(document).on('click', '.arcio-suggestion-action', function (e) {
        e.preventDefault();

        var $btn         = $(this);
        var suggestionId = $btn.data('id');
        var action       = $btn.data('action');

        // Require confirmation for destructive / side-effect actions.
        if (action === 'apply') {
            if (!window.confirm(arcioData.strings.confirm_apply)) {
                return;
            }
        } else if (action === 'revert') {
            if (!window.confirm(arcioData.strings.confirm_revert)) {
                return;
            }
        }

        var ajaxAction = (action === 'revert')
            ? 'arcio_revert_suggestion'
            : 'arcio_update_suggestion';

        $btn.prop('disabled', true);

        $.ajax({
            url:    arcioData.ajaxUrl,
            method: 'POST',
            data: {
                action:        ajaxAction,
                nonce:         arcioData.nonces.suggestions,
                suggestion_id: suggestionId,
                action_type:   action
            }
        })
        .done(function (response) {
            if (response && response.success) {
                var $row = $btn.closest('tr');

                if (action === 'delete') {
                    $row.fadeOut(300, function () { $(this).remove(); });
                    showNotice(arcioData.strings.deleted, 'success');
                } else {
                    // Determine new status for display.
                    var newStatus;
                    if (action === 'approve')  { newStatus = 'approved'; }
                    else if (action === 'reject') { newStatus = 'rejected'; }
                    else if (action === 'apply')  { newStatus = 'applied'; }
                    else if (action === 'revert') { newStatus = 'approved'; }
                    else { newStatus = action; }

                    // Update status badge.
                    $row.find('[class^="arcio-status-"]').replaceWith(buildStatusBadge(newStatus));

                    // Update action buttons.
                    $row.find('.arcio-suggestion-actions').html(
                        buildActionButtons(newStatus, suggestionId)
                    );

                    showNotice(arcioData.strings.updated, 'success');
                }
            } else {
                var msg = (response && response.data && response.data.message)
                    ? response.data.message
                    : arcioData.strings.error;
                showNotice(msg, 'error');
                $btn.prop('disabled', false);
            }
        })
        .fail(function () {
            showNotice(arcioData.strings.error, 'error');
            $btn.prop('disabled', false);
        });
    });

    // -------------------------------------------------------------------------
    // 12. Bulk actions
    // -------------------------------------------------------------------------
    $(document).on('submit', '#bulk-action-form, .arcio-bulk-form', function (e) {
        var $form      = $(this);
        var actionTop  = $form.find('#bulk-action-selector-top').val()    || '';
        var actionBot  = $form.find('#bulk-action-selector-bottom').val() || '';
        var bulkAction = actionTop !== '-1' && actionTop !== '' ? actionTop : actionBot;

        // If no valid bulk action selected, let the form submit normally.
        if (!bulkAction || bulkAction === '-1') {
            return true;
        }

        e.preventDefault();

        // Collect checked suggestion IDs.
        var ids = [];
        $form.find('input[name="suggestion_ids[]"]:checked, ' +
                   'input[name="suggestion_id"]:checked').each(function () {
            ids.push($(this).val());
        });

        if (ids.length === 0) {
            showNotice(arcioData.strings.select_one, 'error');
            return;
        }

        if (bulkAction === 'apply') {
            if (!window.confirm(arcioData.strings.confirm_apply)) {
                return;
            }
        }

        $.ajax({
            url:    arcioData.ajaxUrl,
            method: 'POST',
            data: {
                action:         'arcio_bulk_action',
                nonce:          arcioData.nonces.suggestions,
                suggestion_ids: ids,
                action_type:    bulkAction
            }
        })
        .done(function (response) {
            if (response && response.success) {
                window.location.reload();
            } else {
                var msg = (response && response.data && response.data.message)
                    ? response.data.message
                    : arcioData.strings.error;
                showNotice(msg, 'error');
            }
        })
        .fail(function () {
            showNotice(arcioData.strings.error, 'error');
        });
    });

    // =========================================================================
    // Background Analysis / Indexing buttons (Action Scheduler)
    // =========================================================================

    // -------------------------------------------------------------------------
    // Background Analyze Unanalyzed
    // -------------------------------------------------------------------------
    $(document).on('click', '#analyze-unanalyzed-bg', function (e) {
        e.preventDefault();
        if (arcioData.autoInsert === '1') {
            if (!window.confirm(arcioData.strings.confirm_auto)) {
                return;
            }
        }
        startBackgroundAnalysis('');
    });

    // -------------------------------------------------------------------------
    // Background Analyze All
    // -------------------------------------------------------------------------
    $(document).on('click', '#analyze-all-bg', function (e) {
        e.preventDefault();
        if (arcioData.autoInsert === '1') {
            if (!window.confirm(arcioData.strings.confirm_auto)) {
                return;
            }
        }
        startBackgroundAnalysis('all');
    });

    // -------------------------------------------------------------------------
    // Background Index
    // -------------------------------------------------------------------------
    $(document).on('click', '#arcio-index-next-bg', function (e) {
        e.preventDefault();
        startBackgroundIndexing();
    });

    // =========================================================================
    // Page initialisation
    // =========================================================================
    $(function () {
        // Initialise auto-insert warning visibility on page load.
        var $autoInsert = $('#arcio_auto_insert');
        if ($autoInsert.length) {
            if ($autoInsert.is(':checked')) {
                $('#auto-insert-warning').show();
            } else {
                $('#auto-insert-warning').hide();
            }
        }

        // Initialise confidence display on page load.
        var $slider = $('#arcio_confidence_threshold');
        if ($slider.length) {
            $('#confidence-display').text($slider.val());
        }

        // Hide progress bar on load (shown when analysis starts).
        $('#analysis-progress').hide();

        // If Action Scheduler is available, inject "Run in Background" buttons
        // alongside the existing analysis and indexing buttons.
        if (arcioData.hasActionScheduler) {
            // Dashboard: after analyze buttons
            var $analyzeUnanalyzed = $('#analyze-unanalyzed');
            if ($analyzeUnanalyzed.length) {
                $analyzeUnanalyzed.after(
                    ' <button id="analyze-unanalyzed-bg" class="button" title="Uses Action Scheduler — no need to keep the tab open">' +
                        'Analyze Unanalyzed (Background)' +
                    '</button>'
                );
            }

            var $analyzeAll = $('#analyze-all');
            if ($analyzeAll.length) {
                $analyzeAll.after(
                    ' <button id="analyze-all-bg" class="button" title="Uses Action Scheduler — no need to keep the tab open">' +
                        'Re-analyze All (Background)' +
                    '</button>'
                );
            }

            // Post Index page: after the "Index Next 10" button
            var $indexNext = $('#arcio-index-next');
            if ($indexNext.length) {
                $indexNext.after(
                    ' <button id="arcio-index-next-bg" class="button" title="Uses Action Scheduler — no need to keep the tab open">' +
                        'Index All (Background)' +
                    '</button>'
                );
            }
        }
    });

}(jQuery));
