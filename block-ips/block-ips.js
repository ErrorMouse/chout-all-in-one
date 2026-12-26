jQuery(document).ready(function($) {
    const ajax_url   = choutAioBlockIps.ajax_url;
    const nonce      = choutAioBlockIps.nonce;
    const texts      = choutAioBlockIps.texts;
    const currentIp  = choutAioBlockIps.current_ip || '';

    // =============================================
    // Horizontal Tabs Navigation
    // =============================================
    const DEFAULT_TAB = 'aio-blocklist';
    const validTabs   = new Set(['aio-blocklist', 'custom-lists', 'block-history']);
    let activeTab     = DEFAULT_TAB;
    let pollTimer     = null;

    function activateTab(tabId, updateUrlHash = true) {
        if (!validTabs.has(tabId)) {
            tabId = DEFAULT_TAB;
        }
        activeTab = tabId;

        $('.caio-tab-btn').each(function() {
            const isTarget = $(this).data('tab') === tabId;
            $(this)
                .toggleClass('is-active', isTarget)
                .attr('aria-selected', isTarget ? 'true' : 'false');
        });

        $('.caio-tab-panel').each(function() {
            const isTarget = $(this).data('tab-panel') === tabId;
            $(this)
                .toggleClass('is-active', isTarget)
                .prop('hidden', !isTarget);
        });

        if (updateUrlHash && window.history && typeof window.history.replaceState === 'function') {
            const baseUrl = window.location.pathname + window.location.search;
            const newUrl  = tabId === DEFAULT_TAB ? baseUrl : baseUrl + '#tab-' + tabId;
            window.history.replaceState(null, '', newUrl);
        }

        // Refresh Block History when user clicks onto the History tab (not on initial PHP-rendered load)
        if (updateUrlHash && tabId === 'block-history' && typeof refreshHistory === 'function') {
            clearTimeout(pollTimer);
            refreshHistory();
        }
    }

    $('.caio-tabs-nav').on('click', '.caio-tab-btn', function() {
        activateTab($(this).data('tab'), true);
    });

    // Keyboard navigation (Left/Right arrow keys on tab buttons)
    $('.caio-tabs-nav').on('keydown', '.caio-tab-btn', function(e) {
        if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') {
            return;
        }
        e.preventDefault();
        const $btns = $('.caio-tab-btn');
        const idx   = $btns.index(this);
        const next  = e.key === 'ArrowRight'
            ? (idx + 1) % $btns.length
            : (idx - 1 + $btns.length) % $btns.length;
        $btns.eq(next).trigger('focus').trigger('click');
    });

    // Initialize tab from URL hash if present (keeps user on same tab after reload);
    // fresh visits from the admin menu have no hash and always default to AIO Blocklist.
    const hashMatch = window.location.hash.match(/^#tab-([a-z-]+)$/);
    if (hashMatch && validTabs.has(hashMatch[1])) {
        activateTab(hashMatch[1], false);
    }

    function showMessage(msg, isError = false) {
        if (typeof caioShowToast === 'function') {
            caioShowToast(msg, isError);
        } else {
            alert(msg);
        }
    }

    // Toggle AIO IPs
    $('#caio_use_aio_ips').on('change', function() {
        const use_aio = $(this).is(':checked') ? 1 : 0;
        if(use_aio) {
            $('.caio-aio-list-container').slideDown();
        } else {
            $('.caio-aio-list-container').slideUp();
        }

        $.post(ajax_url, {
            action: 'chout_aio_block_ips_action',
            type: 'save_aio_setting',
            nonce: nonce,
            use_aio: use_aio
        }, function(res) {
            if(res.success) {
                showMessage(res.data.message);
                if(use_aio) {
                    setTimeout(() => location.reload(), 1000);
                }
            } else {
                showMessage(res.data.message || texts.error, true);
            }
        });
    });

    // Toggle Early Blocking (MU-Plugin)
    $('#caio_early_mu_plugin').on('change', function() {
        const $cb    = $(this);
        const enable = $cb.is(':checked') ? 1 : 0;
        $cb.prop('disabled', true);

        $.post(ajax_url, {
            action: 'chout_aio_block_ips_action',
            type: 'toggle_early_mu_plugin',
            nonce: nonce,
            enable: enable
        }, function(res) {
            $cb.prop('disabled', false);
            if (res.success) {
                showMessage(res.data.message);
            } else {
                $cb.prop('checked', !enable);
                showMessage((res.data && res.data.message) || texts.error, true);
            }
        }).fail(function() {
            $cb.prop('disabled', false);
            $cb.prop('checked', !enable);
            showMessage(texts.error, true);
        });
    });

    // Sync Now (AIO Blocklist)
    $('#caio_sync_aio_btn').on('click', function() {
        const $btn   = $(this);
        const $label = $btn.find('span:last');
        $btn.prop('disabled', true).addClass('is-syncing');
        $label.text(texts.syncing || 'Syncing...');

        $.post(ajax_url, {
            action: 'chout_aio_block_ips_action',
            type: 'sync_aio_ips',
            nonce: nonce
        }, function(res) {
            $btn.prop('disabled', false).removeClass('is-syncing');
            $label.text(texts.sync_now || 'Sync Now');

            if (res.success) {
                if (typeof res.data.ips_text === 'string') {
                    $('#caio_aio_ips_textarea').val(res.data.ips_text);
                }
                if (typeof res.data.count === 'number') {
                    $('#caio_aio_count_badge').text(res.data.count.toLocaleString());
                }
                if (res.data.last_sync) {
                    $('#caio_last_sync_text').text(res.data.last_sync);
                }
                showMessage(res.data.message);
            } else {
                showMessage((res.data && res.data.message) || texts.error, true);
            }
        }).fail(function() {
            $btn.prop('disabled', false).removeClass('is-syncing');
            $label.text(texts.sync_now || 'Sync Now');
            showMessage(texts.error, true);
        });
    });

    // Whitelist: Add My Current IP
    $('#caio_add_my_ip_whitelist_btn').on('click', function() {
        if (!currentIp) {
            return;
        }
        const $ta   = $('#caio_whitelist_textarea');
        const lines = $ta.val().split(/\r?\n/).map(s => s.trim()).filter(Boolean);
        if (lines.includes(currentIp)) {
            showMessage(texts.ip_already_whitelisted || 'Your current IP is already in the whitelist.');
            return;
        }
        lines.push(currentIp);
        $ta.val(lines.join('\n'));
        $('#caio_save_whitelist_btn').trigger('click');
    });

    // Whitelist: Save
    $('#caio_save_whitelist_btn').on('click', function() {
        const $btn = $(this);
        const origText = $btn.text();
        $btn.prop('disabled', true).text(texts.saving || 'Saving...');

        $.post(ajax_url, {
            action: 'chout_aio_block_ips_action',
            type: 'save_whitelist',
            nonce: nonce,
            whitelist: $('#caio_whitelist_textarea').val()
        }, function(res) {
            $btn.prop('disabled', false).text(origText);
            if (res.success) {
                if (typeof res.data.whitelist_text === 'string') {
                    $('#caio_whitelist_textarea').val(res.data.whitelist_text);
                }
                showMessage(res.data.message);
            } else {
                showMessage((res.data && res.data.message) || texts.error, true);
            }
        }).fail(function() {
            $btn.prop('disabled', false).text(origText);
            showMessage(texts.error, true);
        });
    });

    // Bulk Add panel toggle
    $('#caio_toggle_bulk_add_btn').on('click', function() {
        const $panel = $('#caio_bulk_add_panel');
        const isExpanded = $(this).attr('aria-expanded') === 'true';
        $(this).attr('aria-expanded', isExpanded ? 'false' : 'true').toggleClass('is-active', !isExpanded);
        $panel.stop(true, true).slideToggle(180);
    });

    // Bulk Add submit
    $('#caio_bulk_add_submit_btn').on('click', function() {
        const ipsText     = $('#caio_bulk_ips_textarea').val().trim();
        const defaultNote = $('#caio_bulk_default_note').val().trim();

        if (!ipsText) {
            showMessage(texts.empty_bulk_ips || 'Please paste at least one IP address, prefix, or CIDR range.', true);
            return;
        }

        const $btn     = $(this);
        const origText = $btn.text();
        $btn.prop('disabled', true).text(texts.adding || 'Adding...');

        $.post(ajax_url, {
            action: 'chout_aio_block_ips_action',
            type: 'bulk_add_ips',
            nonce: nonce,
            ips_text: ipsText,
            default_note: defaultNote
        }, function(res) {
            $btn.prop('disabled', false).text(origText);
            if (res.success) {
                showMessage(res.data.message);
                $('#caio_bulk_ips_textarea').val('');
                setTimeout(() => location.reload(), 800);
            } else {
                showMessage((res.data && res.data.message) || texts.error, true);
            }
        }).fail(function() {
            $btn.prop('disabled', false).text(origText);
            showMessage(texts.error, true);
        });
    });

    // Add IP
    $('#caio_add_ip_btn').on('click', function() {
        const ip = $('#caio_new_ip').val().trim();
        const note = $('#caio_new_note').val().trim();

        if(!ip) {
            showMessage(texts.empty_ip || 'Please enter an IP address.', true);
            return;
        }

        $(this).prop('disabled', true);
        $.post(ajax_url, {
            action: 'chout_aio_block_ips_action',
            type: 'add_ip',
            nonce: nonce,
            ip: ip,
            note: note
        }, function(res) {
            $('#caio_add_ip_btn').prop('disabled', false);
            if(res.success) {
                showMessage(res.data.message);
                setTimeout(() => location.reload(), 500); // Reload to see new item in sorted list
            } else {
                showMessage(res.data.message || texts.error, true);
            }
        });
    });

    // Trigger file selection
    $('#caio_upload_csv_btn').on('click', function() {
        $('#caio_csv_file').click();
    });

    // Auto upload on file selection
    $('#caio_csv_file').on('change', function() {
        const fileInput = this;
        if(fileInput.files.length === 0) {
            return;
        }

        const formData = new FormData();
        formData.append('action', 'chout_aio_block_ips_action');
        formData.append('type', 'upload_csv');
        formData.append('nonce', nonce);
        formData.append('csv_file', fileInput.files[0]);

        $('#caio_upload_csv_btn').prop('disabled', true);
        $.ajax({
            url: ajax_url,
            type: 'POST',
            data: formData,
            processData: false,
            contentType: false,
            success: function(res) {
                $('#caio_upload_csv_btn').prop('disabled', false);
                $(fileInput).val(''); // Reset file input
                if(res.success) {
                    showMessage(res.data.message);
                    setTimeout(() => location.reload(), 1000);
                } else {
                    showMessage(res.data.message || texts.error, true);
                }
            },
            error: function() {
                $('#caio_upload_csv_btn').prop('disabled', false);
                $(fileInput).val(''); // Reset file input
                showMessage(texts.error, true);
            }
        });
    });

    // Delete Single IP
    $('.caio-delete-btn').on('click', function() {
        if(!confirm(texts.confirm_delete)) return;
        
        const ip = $(this).data('ip');
        const row = $(this).closest('tr');

        $.post(ajax_url, {
            action: 'chout_aio_block_ips_action',
            type: 'delete_ips',
            nonce: nonce,
            ips: [ip]
        }, function(res) {
            if(res.success) {
                row.fadeOut(function() { $(this).remove(); });
                showMessage(res.data.message);
            } else {
                showMessage(res.data.message || texts.error, true);
            }
        });
    });

    // Bulk Delete
    $('#cb-select-all').on('change', function() {
        $('#the-list input[type="checkbox"]').prop('checked', $(this).is(':checked'));
        toggleBulkDeleteBtn();
    });

    $('#the-list').on('change', 'input[type="checkbox"]', function() {
        toggleBulkDeleteBtn();
    });

    function toggleBulkDeleteBtn() {
        if($('#the-list input[type="checkbox"]:checked').length > 0) {
            $('#caio_bulk_delete_btn').show();
        } else {
            $('#caio_bulk_delete_btn').hide();
            $('#cb-select-all').prop('checked', false);
        }
    }

    $('#caio_bulk_delete_btn').on('click', function() {
        if(!confirm(texts.confirm_delete)) return;

        const ips = [];
        $('#the-list input[type="checkbox"]:checked').each(function() {
            ips.push($(this).val());
        });

        if(ips.length === 0) return;

        $(this).prop('disabled', true);
        $.post(ajax_url, {
            action: 'chout_aio_block_ips_action',
            type: 'delete_ips',
            nonce: nonce,
            ips: ips
        }, function(res) {
            $('#caio_bulk_delete_btn').prop('disabled', false).hide();
            if(res.success) {
                showMessage(res.data.message);
                setTimeout(() => location.reload(), 500);
            } else {
                showMessage(res.data.message || texts.error, true);
            }
        });
    });

    // Client-side Search
    $('#caio_search_ip').on('input', function() {
        const val = $(this).val().toLowerCase();
        $('#the-list tr:not(.no-items)').each(function() {
            const ipText = $(this).find('.ip-col').text().toLowerCase();
            const noteText = $(this).find('.note-col').text().toLowerCase();
            if(ipText.indexOf(val) > -1 || noteText.indexOf(val) > -1) {
                $(this).show();
            } else {
                $(this).hide();
            }
        });
    });

    // Client-side Sort
    $('#caio_ips_table th.sortable a').on('click', function(e) {
        e.preventDefault();
        const th = $(this).parent();
        const sortType = th.data('sort'); // 'ip' or 'date'
        const isAsc = !th.hasClass('asc');

        // Reset all inactive columns to default desc arrow
        $('#caio_ips_table th.sortable').removeClass('asc sorted').addClass('desc');
        th.removeClass('desc').addClass('sorted').addClass(isAsc ? 'asc' : 'desc');

        const rows = $('#the-list tr:not(.no-items)').get();
        rows.sort(function(a, b) {
            let valA = $(a).find(sortType === 'ip' ? '.ip-col' : '.date-col').text().trim().toLowerCase();
            let valB = $(b).find(sortType === 'ip' ? '.ip-col' : '.date-col').text().trim().toLowerCase();
            
            if(valA < valB) return isAsc ? -1 : 1;
            if(valA > valB) return isAsc ? 1 : -1;
            return 0;
        });

        $.each(rows, function(index, row) {
            $('#the-list').append(row);
        });
    });

    // =============================================
    // Block History
    // =============================================

    // Save Max History Records & Log Throttle
    function saveMaxHistoryRecords() {
        const rawMax      = $('#caio_max_history_records').val().trim();
        const rawThrottle = $('#caio_log_throttle_seconds').val().trim();
        if (rawMax === '' || !/^\d+$/.test(rawMax) || rawThrottle === '' || !/^\d+$/.test(rawThrottle)) {
            showMessage(texts.invalid_max_history || 'Please enter a valid number (0 or greater).', true);
            return;
        }

        const $btn = $('#caio_save_max_history_btn');
        $btn.prop('disabled', true);

        $.post(ajax_url, {
            action: 'chout_aio_block_ips_action',
            type: 'save_max_history',
            nonce: nonce,
            max_records: rawMax,
            log_throttle: rawThrottle
        }, function(res) {
            $btn.prop('disabled', false);
            if (res.success) {
                $('#caio_max_history_records').val(res.data.max_records);
                if (typeof res.data.log_throttle !== 'undefined') {
                    $('#caio_log_throttle_seconds').val(res.data.log_throttle);
                }
                showMessage(res.data.message);
                refreshHistory();
            } else {
                showMessage(res.data.message || texts.error, true);
            }
        }).fail(function() {
            $btn.prop('disabled', false);
            showMessage(texts.error, true);
        });
    }

    $('#caio_save_max_history_btn').on('click', function() {
        saveMaxHistoryRecords();
    });

    $('#caio_max_history_records, #caio_log_throttle_seconds').on('keydown', function(e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            saveMaxHistoryRecords();
        }
    });

    // Custom stepper buttons (supports click, Shift+click, and press-and-hold)
    let stepperHoldTimeout  = null;
    let stepperHoldInterval = null;

    function clearStepperHold() {
        clearTimeout(stepperHoldTimeout);
        clearInterval(stepperHoldInterval);
        stepperHoldTimeout  = null;
        stepperHoldInterval = null;
    }

    function stepNumberInput($input, direction, shiftKey) {
        const current   = parseInt($input.val(), 10);
        const base      = isNaN(current) ? 0 : current;
        const shiftStep = parseInt($input.data('shift-step'), 10) || 100;
        const delta     = (shiftKey ? shiftStep : 1) * direction;
        $input.val(Math.max(0, base + delta));
    }

    $('.caio-number-stepper').on('mousedown', '.caio-step-btn', function(e) {
        if (e.button !== 0) return;
        e.preventDefault();
        const $input    = $(this).closest('.caio-number-stepper').find('input[type="number"]');
        const direction = $(this).hasClass('caio-step-up') ? 1 : -1;
        const useShift  = e.shiftKey;

        stepNumberInput($input, direction, useShift);
        clearStepperHold();

        stepperHoldTimeout = setTimeout(function() {
            stepperHoldInterval = setInterval(function() {
                stepNumberInput($input, direction, useShift);
            }, 65);
        }, 350);
    });

    $(document).on('mouseup blur', clearStepperHold);
    $('.caio-number-stepper').on('mouseleave', '.caio-step-btn', clearStepperHold);

    let historySortField = 'date';
    let historySortAsc   = false; // Default newest first

    function getHistoryDataRows() {
        return $('#history-list tr:not(.no-items):not(.caio-no-filter-results)');
    }

    // Select All visible history rows
    $('#cb-history-select-all').on('change', function() {
        const isChecked = $(this).is(':checked');
        if (isChecked) {
            getHistoryDataRows().filter(':visible').find('input[type="checkbox"]').prop('checked', true);
        } else {
            getHistoryDataRows().find('input[type="checkbox"]').prop('checked', false);
        }
        toggleHistoryBulkDeleteBtn();
    });

    $('#history-list').on('change', 'input[type="checkbox"]', function() {
        toggleHistoryBulkDeleteBtn();
    });

    function toggleHistoryBulkDeleteBtn() {
        const $visibleRows = getHistoryDataRows().filter(':visible');
        const checkedCount = getHistoryDataRows().find('input[type="checkbox"]:checked').length;

        if (checkedCount > 0) {
            $('#caio_history_bulk_delete_btn').show();
            const visibleChecked = $visibleRows.find('input[type="checkbox"]:checked').length;
            $('#cb-history-select-all').prop('checked', $visibleRows.length > 0 && visibleChecked === $visibleRows.length);
        } else {
            $('#caio_history_bulk_delete_btn').hide();
            $('#cb-history-select-all').prop('checked', false);
        }
    }

    // Sort Block History table
    function applyHistorySort() {
        const rows = getHistoryDataRows().get();
        if (rows.length <= 1) {
            return;
        }

        const collatorOpts = { numeric: true, sensitivity: 'base' };

        rows.sort(function(a, b) {
            let cmp = 0;

            if (historySortField === 'ip') {
                const ipA = a.getAttribute('data-ip') || '';
                const ipB = b.getAttribute('data-ip') || '';
                cmp = ipA.localeCompare(ipB, undefined, collatorOpts);
            } else if (historySortField === 'accessed') {
                const urlA = a.getAttribute('data-url') || '';
                const urlB = b.getAttribute('data-url') || '';
                cmp = urlA.localeCompare(urlB, undefined, collatorOpts);
                if (cmp === 0) {
                    const uaA = a.getAttribute('data-ua') || '';
                    const uaB = b.getAttribute('data-ua') || '';
                    cmp = uaA.localeCompare(uaB, undefined, collatorOpts);
                }
            } else {
                const dateA = a.getAttribute('data-date') || '';
                const dateB = b.getAttribute('data-date') || '';
                cmp = dateA.localeCompare(dateB);
            }

            if (cmp === 0) {
                const idxA = parseInt(a.getAttribute('data-index') || '0', 10);
                const idxB = parseInt(b.getAttribute('data-index') || '0', 10);
                // Larger DB id means newer record
                cmp = idxA - idxB;
            }

            return historySortAsc ? cmp : -cmp;
        });

        const $tbody = $('#history-list');
        const $noFilterRow = $tbody.find('tr.caio-no-filter-results');
        $.each(rows, function(_, row) {
            $tbody.append(row);
        });
        if ($noFilterRow.length) {
            $tbody.append($noFilterRow);
        }
    }

    $('#caio_history_table th.sortable a').on('click', function(e) {
        e.preventDefault();
        const th = $(this).parent();
        const sortType = th.data('sort'); // 'ip', 'date', or 'accessed'

        historySortAsc   = !th.hasClass('asc');
        historySortField = sortType;

        $('#caio_history_table th.sortable').removeClass('asc sorted').addClass('desc');
        th.removeClass('desc').addClass('sorted').addClass(historySortAsc ? 'asc' : 'desc');

        applyHistorySort();
    });

    // Advanced Filter toggle & Reset
    $('#caio_toggle_advanced_filter_btn').on('click', function() {
        const $panel = $('#caio_history_advanced_filter');
        const isExpanded = $(this).attr('aria-expanded') === 'true';
        $(this).attr('aria-expanded', isExpanded ? 'false' : 'true');
        $panel.stop(true, true).slideToggle(180);
    });

    $('#caio_reset_history_filters_btn').on('click', function() {
        $('#caio_filter_history_ip, #caio_filter_history_url, #caio_filter_history_ua, #caio_search_history').val('');
        applyHistoryFilters();
    });

    function getActiveAdvancedFilterCount() {
        let count = 0;
        if ($('#caio_filter_history_ip').val().trim() !== '') count++;
        if ($('#caio_filter_history_url').val().trim() !== '') count++;
        if ($('#caio_filter_history_ua').val().trim() !== '') count++;
        return count;
    }

    function applyHistoryFilters() {
        const quickVal = $('#caio_search_history').val().trim().toLowerCase();
        const ipVal    = $('#caio_filter_history_ip').val().trim().toLowerCase();
        const urlVal   = $('#caio_filter_history_url').val().trim().toLowerCase();
        const uaVal    = $('#caio_filter_history_ua').val().trim().toLowerCase();

        const advCount = getActiveAdvancedFilterCount();
        const $badge   = $('#caio_active_filter_badge');
        if (advCount > 0) {
            $badge.text(advCount).show();
            $('#caio_toggle_advanced_filter_btn').addClass('is-active');
        } else {
            $badge.hide();
            $('#caio_toggle_advanced_filter_btn').removeClass('is-active');
        }

        const $rows = getHistoryDataRows();
        const totalCount = $rows.length;
        let visibleCount = 0;

        $rows.each(function() {
            const ip   = (this.getAttribute('data-ip') || '').toLowerCase();
            const date = (this.getAttribute('data-date') || '').toLowerCase();
            const url  = (this.getAttribute('data-url') || '').toLowerCase();
            const ua   = (this.getAttribute('data-ua') || '').toLowerCase();

            const matchQuick = !quickVal || ip.indexOf(quickVal) > -1 || date.indexOf(quickVal) > -1 || url.indexOf(quickVal) > -1 || ua.indexOf(quickVal) > -1;
            const matchIp    = !ipVal || ip.indexOf(ipVal) > -1;
            const matchUrl   = !urlVal || url.indexOf(urlVal) > -1;
            const matchUa    = !uaVal || ua.indexOf(uaVal) > -1;

            if (matchQuick && matchIp && matchUrl && matchUa) {
                $(this).show();
                visibleCount++;
            } else {
                $(this).hide().find('input[type="checkbox"]').prop('checked', false);
            }
        });

        const $tbody = $('#history-list');
        $tbody.find('tr.caio-no-filter-results').remove();

        if (totalCount > 0 && visibleCount === 0) {
            const noMatchText = escapeHtml(texts.no_matching_records || 'No matching records found.');
            $tbody.append(`<tr class="no-items caio-no-filter-results"><td class="colspanchange" colspan="5">${noMatchText}</td></tr>`);
        }

        if (totalCount > 0) {
            $('#caio_history_footer').show();
            $('.caio-history-badge').text(totalCount);
            const isFiltering = Boolean(quickVal || ipVal || urlVal || uaVal);
            if (isFiltering) {
                $('.caio-history-filtered-count').text(visibleCount);
                $('#caio_history_showing_wrap').show();
            } else {
                $('#caio_history_showing_wrap').hide();
            }
        } else {
            $('#caio_history_footer').hide();
        }

        toggleHistoryBulkDeleteBtn();
    }

    $('#caio_search_history, #caio_filter_history_ip, #caio_filter_history_url, #caio_filter_history_ua').on('input', function() {
        applyHistoryFilters();
    });

    // Export Dropdown & CSV/TXT Export
    $('#caio_export_history_btn').on('click', function(e) {
        e.stopPropagation();
        const $menu = $('#caio_export_history_menu');
        const isOpen = $menu.is(':visible');
        $menu.toggle(!isOpen);
        $(this).attr('aria-expanded', isOpen ? 'false' : 'true');
    });

    $(document).on('click', function(e) {
        if (!$(e.target).closest('.caio-export-dropdown').length) {
            $('#caio_export_history_menu').hide();
            $('#caio_export_history_btn').attr('aria-expanded', 'false');
        }
    });

    $(document).on('keydown', function(e) {
        if (e.key === 'Escape') {
            $('#caio_export_history_menu').hide();
            $('#caio_export_history_btn').attr('aria-expanded', 'false');
        }
    });

    function buildExportTimestamp() {
        const now = new Date();
        const pad = (n) => String(n).padStart(2, '0');
        return `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}-${pad(now.getHours())}${pad(now.getMinutes())}${pad(now.getSeconds())}`;
    }

    function triggerBlobDownload(content, mimeType, filename) {
        const blob = new Blob([content], { type: mimeType });
        const url  = URL.createObjectURL(blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = filename;
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    }

    function csvEscapeCell(val) {
        const str = val === null || val === undefined ? '' : String(val);
        return '"' + str.replace(/"/g, '""') + '"';
    }

    $('.caio-export-option').on('click', function(e) {
        e.preventDefault();
        const format = $(this).data('format');
        $('#caio_export_history_menu').hide();
        $('#caio_export_history_btn').attr('aria-expanded', 'false');

        const visibleRows = getHistoryDataRows().filter(':visible').get();
        if (visibleRows.length === 0) {
            showMessage(texts.no_export_data || 'No records available to export.', true);
            return;
        }

        const timestamp = buildExportTimestamp();

        if (format === 'csv') {
            const headers = [
                texts.csv_col_ip || 'Blocked IP',
                texts.csv_col_date || 'Date & Time',
                texts.csv_col_url || 'URL',
                texts.csv_col_ua || 'User Agent'
            ].map(csvEscapeCell).join(',');

            const lines = [headers];
            visibleRows.forEach(function(tr) {
                lines.push([
                    tr.getAttribute('data-ip') || '',
                    tr.getAttribute('data-date') || '',
                    tr.getAttribute('data-url') || '',
                    tr.getAttribute('data-ua') || ''
                ].map(csvEscapeCell).join(','));
            });

            // Prepend UTF-8 BOM so spreadsheet editors render Unicode properly
            const csvContent = '\uFEFF' + lines.join('\r\n');
            triggerBlobDownload(csvContent, 'text/csv;charset=utf-8;', `block-history-${timestamp}.csv`);
            showMessage((texts.exported_csv || 'Exported %d record(s) to CSV.').replace('%d', visibleRows.length));
        } else if (format === 'txt') {
            const seen = new Set();
            const ips  = [];
            visibleRows.forEach(function(tr) {
                const ip = (tr.getAttribute('data-ip') || '').trim();
                if (ip && !seen.has(ip)) {
                    seen.add(ip);
                    ips.push(ip);
                }
            });

            if (ips.length === 0) {
                showMessage(texts.no_export_data || 'No records available to export.', true);
                return;
            }

            triggerBlobDownload(ips.join('\n'), 'text/plain;charset=utf-8;', `blocked-ips-${timestamp}.txt`);
            showMessage((texts.exported_txt || 'Exported %d IP(s) to TXT.').replace('%d', ips.length));
        }
    });

    // Delete single history entry
    $('#history-list').on('click', '.caio-history-delete-btn', function() {
        if (!confirm(texts.confirm_delete_history || 'Are you sure you want to delete this entry?')) return;

        const index = $(this).data('index');
        const row = $(this).closest('tr');

        $.post(ajax_url, {
            action: 'chout_aio_block_ips_action',
            type: 'delete_history_entries',
            nonce: nonce,
            indexes: [index]
        }, function(res) {
            if (res.success) {
                row.fadeOut(function() {
                    $(this).remove();
                    if (getHistoryDataRows().length === 0) {
                        const noHistoryText = escapeHtml(texts.no_history || 'No block history yet.');
                        $('#history-list').html(`<tr class="no-items"><td class="colspanchange" colspan="5">${noHistoryText}</td></tr>`);
                        $('#caio_clear_history_btn, #caio_history_bulk_delete_btn, #caio_history_footer').hide();
                        $('#caio_tab_history_count').text('0').hide();
                    } else {
                        $('#caio_tab_history_count').text(getHistoryDataRows().length).show();
                        applyHistoryFilters();
                    }
                });
                showMessage(res.data.message);
            } else {
                showMessage(res.data.message || texts.error, true);
            }
        });
    });

    // Bulk delete history entries
    $('#caio_history_bulk_delete_btn').on('click', function() {
        if (!confirm(texts.confirm_delete_history || 'Are you sure you want to delete the selected entries?')) return;

        const indexes = [];
        getHistoryDataRows().find('input[type="checkbox"]:checked').each(function() {
            indexes.push(parseInt($(this).val(), 10));
        });

        if (indexes.length === 0) return;

        $(this).prop('disabled', true);
        $.post(ajax_url, {
            action: 'chout_aio_block_ips_action',
            type: 'delete_history_entries',
            nonce: nonce,
            indexes: indexes
        }, function(res) {
            $('#caio_history_bulk_delete_btn').prop('disabled', false);
            if (res.success) {
                showMessage(res.data.message);
                setTimeout(() => location.reload(), 500);
            } else {
                showMessage(res.data.message || texts.error, true);
            }
        });
    });

    // Clear all history
    $(document).on('click', '#caio_clear_history_btn', function() {
        if (!confirm(texts.confirm_clear_history || 'Are you sure you want to clear all block history?')) return;

        const $btn = $(this);
        $btn.prop('disabled', true);
        $.post(ajax_url, {
            action: 'chout_aio_block_ips_action',
            type: 'clear_block_history',
            nonce: nonce
        }, function(res) {
            $btn.prop('disabled', false);
            if (res.success) {
                showMessage(res.data.message);
                setTimeout(() => location.reload(), 500);
            } else {
                showMessage(res.data.message || texts.error, true);
            }
        });
    });

    // =============================================
    // Auto-refresh Block History
    // =============================================

    // Fast HTML escaping function instead of using jQuery
    function escapeHtml(unsafe) {
        if (!unsafe) return '';
        return String(unsafe)
             .replace(/&/g, "&amp;")
             .replace(/</g, "&lt;")
             .replace(/>/g, "&gt;")
             .replace(/"/g, "&quot;")
             .replace(/'/g, "&#039;");
    }

    // Build a single table row HTML from a history entry object
    function buildHistoryRow(index, entry) {
        const ip       = escapeHtml(entry.ip || '');
        const date     = escapeHtml(entry.date || '');
        const url      = escapeHtml(entry.url || '');
        const ua       = escapeHtml(entry.user_agent || '');
        const delLabel = escapeHtml(texts.delete_label || 'Delete');
        const uaTitle  = escapeHtml(texts.show_user_agent || 'Show User Agent');
        const urlLabel = escapeHtml(texts.url_label || 'URL:');
        const uaLabel  = escapeHtml(texts.user_agent_label || 'User Agent:');
        return `<tr class="hide" data-index="${index}" data-ip="${ip}" data-date="${date}" data-url="${url}" data-ua="${ua}">
            <th scope="row" class="check-column">
                <input type="checkbox" name="history_index[]" value="${index}">
            </th>
            <td class="history-ip-col" title="${ip}">${ip}</td>
            <td class="history-date-col">${date}</td>
            <td class="history-url-col">
                <span class="hide-text" hidden>
                    <button type="button" class="caio-ua-toggle" title="${uaTitle}" aria-expanded="false">
                        <span class="dashicons dashicons-visibility"></span>
                    </button>
                    <span class="caio-url-text hide" hidden title="${url}">
                        <span><strong>${urlLabel}</strong><br></span>
                        ${url}
                    </span>
                    <span class="caio-ua-text hide" hidden>
                        <strong>${uaLabel}</strong><br>
                        ${ua}
                    </span>
                </span>
            </td>
            <td>
                <button type="button" class="button button-secondary caio-history-delete-btn" data-index="${index}">${delLabel}</button>
            </td>
        </tr>`;
    }

    // Toggle User Agent visibility
    $('#history-list').on('click', '.caio-ua-toggle', function() {
        const $btn  = $(this);
        const $text = $btn.siblings('.hide');
        const expanded = $btn.attr('aria-expanded') === 'true';

        if (expanded) {
            $btn.parent().parent().parent().addClass('hide');
            $text.prop('hidden', true);
            $btn.attr('aria-expanded', 'false')
                .find('.dashicons')
                .removeClass('dashicons-hidden')
                .addClass('dashicons-visibility');
            
        } else {
            $btn.parent().parent().parent().removeClass('hide');
            $text.prop('hidden', false);
            $btn.attr('aria-expanded', 'true')
                .find('.dashicons')
                .removeClass('dashicons-visibility')
                .addClass('dashicons-hidden');
        }
    });

    // Hash to track history state (uses total count + first entry's IP and Date)
    let lastHistoryHash = '';

    function isUserInteractingWithHistory() {
        // Pause polling if user is searching, filtering, exporting, or has rows checked
        const hasSearch   = $('#caio_search_history').val().trim() !== '';
        const hasFilter   = getActiveAdvancedFilterCount() > 0;
        const hasExport   = $('#caio_export_history_menu').is(':visible');
        const hasChecked  = getHistoryDataRows().find('input[type="checkbox"]:checked').length > 0;
        return hasSearch || hasFilter || hasExport || hasChecked;
    }

    const POLL_INTERVAL = 10000; // 10 seconds

    function schedulePoll() {
        pollTimer = setTimeout(function() {
            // Skip polling if browser tab is hidden or user is not viewing the Block History tab
            if (document.visibilityState === 'hidden' || activeTab !== 'block-history') {
                schedulePoll();
                return;
            }
            refreshHistory();
        }, POLL_INTERVAL);
    }

    function refreshHistory() {
        if (isUserInteractingWithHistory() || document.visibilityState === 'hidden' || activeTab !== 'block-history') {
            schedulePoll();
            return;
        }

        $.post(ajax_url, {
            action: 'chout_aio_block_ips_action',
            type:   'get_block_history',
            nonce:  nonce
        }, function(res) {
            if (res.success) {
                const history = res.data.history;
                const count   = history ? history.length : 0;
                
                // Determine new hash based on count and the first record's properties
                let newHash = count + '-';
                if (count > 0 && history[0]) {
                    newHash += history[0].ip + '-' + history[0].date;
                }

                if (newHash !== lastHistoryHash) {
                    lastHistoryHash = newHash;

                    if (!history || count === 0) {
                        const noHistoryText = escapeHtml(texts.no_history || 'No block history yet.');
                        $('#history-list').html(`<tr class="no-items"><td class="colspanchange" colspan="5">${noHistoryText}</td></tr>`);
                        $('#caio_clear_history_btn, #caio_history_bulk_delete_btn, #caio_history_footer').hide();
                        $('#caio_tab_history_count').text('0').hide();
                        $('#cb-history-select-all').prop('checked', false);
                    } else {
                        const rows = history.map((entry) => buildHistoryRow(entry.id || 0, entry));
                        $('#history-list').html(rows.join(''));
                        $('#caio_clear_history_btn').show();
                        $('#caio_tab_history_count').text(count).show();

                        applyHistorySort();
                        applyHistoryFilters();
                    }
                }
            }
        }).always(function() {
            // Schedule next poll ONLY after this one finishes
            schedulePoll();
        });
    }

    // Resume polling when tab becomes visible again
    document.addEventListener('visibilitychange', function() {
        if (document.visibilityState === 'visible') {
            clearTimeout(pollTimer);
            refreshHistory();
        }
    });

    // Initialize hash from initial HTML to prevent first-load flash
    const initCount = getHistoryDataRows().length;
    if (initCount > 0) {
        const $firstRow = getHistoryDataRows().first();
        const initIp = $firstRow.attr('data-ip') || '';
        const initDate = $firstRow.attr('data-date') || '';
        lastHistoryHash = initCount + '-' + initIp + '-' + initDate;
    } else {
        lastHistoryHash = '0-';
    }

    // Kick off first poll
    schedulePoll();
});
