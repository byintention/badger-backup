(function ($) {
    'use strict';

    var activeScheduleId = null;

    function setActiveScheduleIdFromTabKey(tabKey) {
        if (!tabKey || tabKey === 'new') {
            activeScheduleId = null;
            return;
        }
        activeScheduleId = String(tabKey);
    }

    function initTabs() {
        // Initial value from server-selected tab
        if (typeof BadgerBackup !== 'undefined' && BadgerBackup.activeTab) {
            setActiveScheduleIdFromTabKey(BadgerBackup.activeTab);
        }

        function forceFirstTabVisible() {
            var $root = $('.badgerbackup-tabs').first();
            if ($root.length === 0) return;

            // If any panel is active already, we're done.
            if ($root.find('.tabsPanel .tabContent.active').length > 0) {
                return;
            }

            var $firstTab = $root.find('.tabList [role="tab"]').first();
            var $firstLi = $firstTab.closest('li');
            var panelId = $firstTab.attr('aria-controls');

            // Tabs
            $root.find('.tabList [role="tab"]').attr('aria-selected', 'false');
            $root.find('.tabList li').removeClass('active').attr('aria-selected', 'false');
            $firstTab.attr('aria-selected', 'true');
            $firstLi.addClass('active').attr('aria-selected', 'true');

            // Panels
            $root.find('.tabsPanel .tabContent').removeClass('active');
            if (panelId) {
                $('#' + panelId).addClass('active');
            } else {
                $root.find('.tabsPanel .tabContent').first().addClass('active');
            }

            setActiveScheduleIdFromTabKey($firstTab.data('tab'));
        }

        $(document).on('click', '.badgerbackup-tabs [role="tab"]', function () {
            var $btn = $(this);
            var panelId = $btn.attr('aria-controls');
            var tabKey = $btn.data('tab'); // schedule id or 'new'

            // Tabs
            var $tabs = $btn.closest('.tabList').find('[role="tab"]');
            $tabs.attr('aria-selected', 'false').closest('li').removeClass('active').attr('aria-selected', 'false');
            $btn.attr('aria-selected', 'true').closest('li').addClass('active').attr('aria-selected', 'true');

            // Panels
            var $tabsPanel = $btn.closest('.badgerbackup-tabs').find('.tabsPanel');
            $tabsPanel.find('.tabContent').removeClass('active');
            $('#' + panelId).addClass('active');

            setActiveScheduleIdFromTabKey(tabKey);

            // Update URL for refresh/deep link
            try {
                var url = new URL(window.location.href);
                url.searchParams.set('tab', tabKey);
                window.history.replaceState({}, '', url.toString());
            } catch (e) {
                // ignore
            }
        });

        // Make sure the first panel is visible on initial load.
        forceFirstTabVisible();
    }

    function initSettingsToggle() {
        $(document).on('click', '.badgerbackup-toggle-settings', function () {
            var panel = $(this).closest('.tabContent');
            panel.find('.badgerbackup-settings').slideToggle(200);
        });
    }

    function initRunNowAjax() {
        $(document).on('submit', 'form', function (e) {
            var $form = $(this);
            var $action = $form.find('input[name="action"]');

            if ($action.length === 0 || $action.val() !== 'badgerbackup_run') {
                return;
            }

            e.preventDefault();

            var $panel = $form.closest('.tabContent');
            var scheduleId = $form.find('input[name="schedule_id"]').val();
            var $status = $panel.find('.badgerbackup-status');
            var $btn = $form.find('.badgerbackup-run-btn');

            if (!scheduleId) {
                showNotice('error', 'Missing schedule ID.');
                return;
            }

            activeScheduleId = scheduleId;

            $btn.prop('disabled', true);
            $status.html('<p><span class="spinner is-active" style="float:none;"></span> Starting backup…</p>');

            if (typeof wp !== 'undefined' && wp.heartbeat) {
                wp.heartbeat.interval('fast');
            }

            $.post(BadgerBackup.ajaxUrl, {
                action: 'badgerbackup_run_async',
                _ajax_nonce: BadgerBackup.runNonce,
                schedule_id: scheduleId
            }).done(function (resp, _textStatus, xhr) {
                // The async handler flushes early; heartbeat will drive actual progress UI.
                // Treat any HTTP 200 as started, even if parsing/json got weird.
                var ok = false;

                if (resp && resp.success === true) ok = true;
                if (!ok && xhr && xhr.status === 200) ok = true;

                if (!ok) {
                    showNotice('error', 'Could not start backup.');
                    $btn.prop('disabled', false);
                    $status.html('');
                    return;
                }

                // Some hosts block/slow Heartbeat; poll status + refresh backups table for ~60s.
                pollScheduleUntilDone(scheduleId, $panel);
            }).fail(function (xhr) {
                var msg = 'Could not start backup.';
                if (xhr && xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.message) {
                    msg = xhr.responseJSON.data.message;
                }
                if (msg === 'Could not start backup.' && xhr && xhr.responseText) {
                    msg = (xhr.responseText + '').slice(0, 300);
                }
                showNotice('error', msg);
                $btn.prop('disabled', false);
                $status.html('');
            });
        });
    }

    function pollScheduleUntilDone(scheduleId, $panel) {
        var start = Date.now();
        var maxMs = 60000;

        function tick() {
            $.post(BadgerBackup.ajaxUrl, {
                action: 'badgerbackup_get_schedule_status',
                _ajax_nonce: BadgerBackup.nonce,
                schedule_id: scheduleId
            }).done(function (resp) {
                if (!resp || !resp.success || !resp.data) {
                    return;
                }

                // Update status area
                var status = resp.data;
                var statusEl = $panel.find('.badgerbackup-status').get(0);
                var runBtn = $panel.find('.badgerbackup-run-btn').get(0);

                if (statusEl) {
                    if (status.running) {
                        var action = status.status && status.status.action ? status.status.action : BadgerBackup.running;
                        var progress = status.status && status.status.progress ? status.status.progress + '%' : '';
                        statusEl.innerHTML = '<p><span class="spinner is-active" style="float:none;"></span> ' + escHtml(action) + ' ' + escHtml(progress) + '</p>';
                        if (runBtn) runBtn.disabled = true;
                    } else {
                        statusEl.innerHTML = '';
                        if (runBtn) runBtn.disabled = false;
                    }
                }

                // Refresh backups table HTML
                if (status.backups_html) {
                    var $wrap = $panel.find('.badgerbackup-backups[data-schedule-id="' + scheduleId + '"]');
                    if ($wrap.length) {
                        $wrap.html(status.backups_html);
                    }
                }

                if (!status.running) {
                    return;
                }

                if ((Date.now() - start) < maxMs) {
                    setTimeout(tick, 1500);
                }
            });
        }

        setTimeout(tick, 500);
    }

    function showNotice(type, message) {
        var classes = 'notice is-dismissible notice-' + type;
        var html = '<div class="' + classes + '"><p>' + escHtml(message) + '</p>' +
            '<button type="button" class="notice-dismiss"><span class="screen-reader-text">Dismiss</span></button></div>';
        var $notice = $(html);
        $('.wrap > h1').after($notice);
        $notice.find('.notice-dismiss').on('click', function () { $notice.fadeOut(200, function () { $(this).remove(); }); });
    }

    function initDeleteBackup() {
        $(document).on('click', '.badgerbackup-delete-backup', function (e) {
            e.preventDefault();

            if (!confirm('Delete this backup?')) return;

            var $link = $(this);
            var $row = $link.closest('tr');
            var filename = $link.data('file');

            $link.text('Deleting…').css('pointer-events', 'none');

            $.post(BadgerBackup.ajaxUrl, {
                action: 'badgerbackup_delete_backup_ajax',
                _ajax_nonce: BadgerBackup.nonce,
                file: filename
            }).done(function (resp) {
                if (resp.success) {
                    $row.fadeOut(300, function () {
                        var $tbody = $row.closest('tbody');
                        $row.remove();
                        if ($tbody.children('tr').length === 0) {
                            $tbody.closest('table').replaceWith('<p class="description">No backups yet.</p>');
                        }
                    });
                } else {
                    showNotice('error', resp.data && resp.data.message ? resp.data.message : 'Could not delete backup.');
                    $link.text('Delete').css('pointer-events', '');
                }
            }).fail(function () {
                showNotice('error', 'Request failed. Please try again.');
                $link.text('Delete').css('pointer-events', '');
            });
        });
    }

    function initDeleteSchedule() {
        $(document).on('click', '.badgerbackup-delete-schedule', function (e) {
            e.preventDefault();

            if (!confirm('Delete this schedule and its settings?')) return;

            var $btn = $(this);
            var scheduleId = $btn.data('schedule-id');
            var $panel = $('[role="tabpanel"][data-schedule-id="' + scheduleId + '"]');

            $btn.text('Deleting…').css('pointer-events', 'none');

            $.post(BadgerBackup.ajaxUrl, {
                action: 'badgerbackup_delete_schedule_ajax',
                _ajax_nonce: BadgerBackup.nonce,
                schedule_id: scheduleId
            }).done(function (resp) {
                if (resp.success) {
                    $panel.fadeOut(300, function () {
                        $(this).remove();
                        var $newTab = $('#tab-new');
                        if ($newTab.length) {
                            $newTab.trigger('click');
                        }
                    });
                } else {
                    showNotice('error', resp.data && resp.data.message ? resp.data.message : 'Could not delete schedule.');
                    $btn.text('Delete Schedule').css('pointer-events', '');
                }
            }).fail(function () {
                showNotice('error', 'Request failed. Please try again.');
                $btn.text('Delete Schedule').css('pointer-events', '');
            });
        });
    }

    function initHeartbeat() {
        var backupRunning = !!BadgerBackup.anyRunning;

        $(document).on('heartbeat-send', function (e, data) {
            if (activeScheduleId) {
                data.badgerbackup_schedule_id = activeScheduleId;
            }
        });

        $(document).on('heartbeat-tick', function (e, data) {
            if (!data.badgerbackup_status) return;

            var status = data.badgerbackup_status;
            var panel = document.querySelector('.badgerbackup-panel[data-schedule-id="' + activeScheduleId + '"]');

            if (!panel) return;

            var statusEl = panel.querySelector('.badgerbackup-status');
            var runBtn = panel.querySelector('.badgerbackup-run-btn');

            if (status.running) {
                var action = status.status && status.status.action ? status.status.action : BadgerBackup.running;
                var progress = status.status && status.status.progress ? status.status.progress + '%' : '';
                statusEl.innerHTML = '<p><span class="spinner is-active" style="float:none;"></span> ' + escHtml(action) + ' ' + escHtml(progress) + '</p>';
                if (runBtn) runBtn.disabled = true;

                if (!backupRunning) {
                    backupRunning = true;
                    wp.heartbeat.interval('fast');
                }
            } else {
                statusEl.innerHTML = '';
                if (runBtn) runBtn.disabled = false;

                if (backupRunning) {
                    backupRunning = false;
                    wp.heartbeat.interval('standard');
                }
            }
        });

        if (typeof wp !== 'undefined' && wp.heartbeat) {
            wp.heartbeat.interval(backupRunning ? 'fast' : 'standard');
        }
    }

    function initFormToggles() {
        var weeklyValues = ['badgerbackup_weekly', 'badgerbackup_fortnightly'];
        var monthlyValue = 'badgerbackup_monthly';

        $(document).on('change', 'select[name="frequency"]', function () {
            var val = $(this).val();
            var $form = $(this).closest('form');

            $form.find('.badgerbackup-day-of-week-row').toggle(weeklyValues.indexOf(val) !== -1);
            $form.find('.badgerbackup-day-of-month-row').toggle(val === monthlyValue);
        });

        $(document).on('change', 'select[name="type"]', function () {
            var $form = $(this).closest('form');
            $form.find('.badgerbackup-excludes-section').toggle($(this).val() !== 'database');
        });
    }

    function escHtml(str) {
        var div = document.createElement('div');
        div.appendChild(document.createTextNode(str));
        return div.innerHTML;
    }

    $(function () {
        initTabs();
        initSettingsToggle();
        initFormToggles();
        initRunNowAjax();
        initDeleteBackup();
        initDeleteSchedule();
        initHeartbeat();
    });

})(jQuery);
