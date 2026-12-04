(function () {
    'use strict';

    const dialog = document.getElementById('notification-details-modal');
    if (!dialog) return;

    const appScript = Array.from(document.scripts).find(function (script) {
        return /\/assets\/js\/modal\.js(?:\?|$)/.test(script.src);
    });
    const appBase = appScript
        ? appScript.src.replace(/\/assets\/js\/modal\.js(?:\?.*)?$/, '')
        : '';
    const endpoint = appBase + '/api/notifications.php';

    const pendingReads = new Set();
    const readNotifications = new Set();
    const markAllForm = document.querySelector('.notification-mark-all');

    if (markAllForm) {
        markAllForm.addEventListener('submit', function (event) {
            event.preventDefault();
            const submitButton = markAllForm.querySelector('button[type="submit"]');
            if (submitButton && submitButton.disabled) return;
            if (submitButton) submitButton.disabled = true;

            const csrfMeta = document.querySelector('meta[name="csrf-token"]');
            if (!csrfMeta || !csrfMeta.content) {
                if (submitButton) submitButton.disabled = false;
                reportReadFailure(new Error('The security token is unavailable. Reload the page and try again.'));
                return;
            }

            const formData = new FormData();
            formData.append('csrf_token', csrfMeta.content);
            formData.append('action', 'mark_all_read');

            fetch(endpoint, {
                method: 'POST',
                body: formData,
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest'
                }
            }).then(function (response) {
                return response.json().then(function (result) {
                    if (!response.ok || !result || result.success !== true) {
                        throw new Error(result && result.message ? result.message : 'Notifications could not be marked as read.');
                    }
                    return result;
                });
            }).then(function (result) {
                applyUnreadCount(result.notification_count);
                document.querySelectorAll('.notification-card.is-unread').forEach(function (card) {
                    card.classList.remove('is-unread');
                    card.dataset.notificationUnread = 'false';
                    const newBadge = card.querySelector('.notification-new');
                    if (newBadge) newBadge.remove();
                });
                if (new URLSearchParams(window.location.search).get('filter') === 'unread') {
                    document.querySelectorAll('.notification-card').forEach(function (card) {
                        card.remove();
                    });
                    const emptyState = document.getElementById('notification-empty-state');
                    if (emptyState) emptyState.hidden = false;
                }
            }).catch(function (error) {
                if (submitButton) submitButton.disabled = false;
                reportReadFailure(error);
            });
        });
    }

    function applyUnreadCount(count) {
        const nextCount = Math.max(0, Number(count) || 0);
        const unreadCount = document.getElementById('notification-unread-count');
        const unreadTabCount = document.getElementById('notification-unread-tab-count');
        if (unreadCount) {
            unreadCount.dataset.count = String(nextCount);
            unreadCount.textContent = nextCount + ' unread';
        }
        if (unreadTabCount) {
            unreadTabCount.dataset.count = String(nextCount);
            unreadTabCount.textContent = String(nextCount);
        }
        const markAllButton = document.querySelector('.notification-mark-all button');
        if (markAllButton) markAllButton.disabled = nextCount === 0;
        window.dispatchEvent(new CustomEvent('cvcarts:notification-count', {
            detail: { count: nextCount }
        }));
    }

    document.addEventListener('click', function (event) {
        const target = event.target instanceof Element ? event.target : null;
        const trigger = target ? target.closest('.notification-card') : null;
        if (!trigger) return;

        const notificationId = trigger.dataset.notificationId;
        dialog.dataset.notificationId = notificationId;
        dialog.dataset.notificationUnread = trigger.dataset.notificationUnread;
        document.getElementById('notification-modal-title').textContent = trigger.dataset.notificationTitle || '';
        document.getElementById('notification-modal-message').textContent = trigger.dataset.notificationMessage || '';
        document.getElementById('notification-modal-date').textContent = trigger.dataset.notificationDate || '';

        const reference = document.getElementById('notification-modal-reference');
        const referenceNumber = trigger.dataset.notificationReference || '';
        reference.textContent = referenceNumber ? 'Order: ' + referenceNumber : '';
        reference.hidden = referenceNumber === '';
        markNotificationRead(notificationId);
    }, true);

    function markNotificationRead(notificationId) {
        const trigger = document.querySelector('.notification-card[data-notification-id="' + notificationId + '"]');
        if (!notificationId || !trigger || trigger.dataset.notificationUnread !== 'true'
            || pendingReads.has(notificationId) || readNotifications.has(notificationId)) {
            return;
        }

        const csrfMeta = document.querySelector('meta[name="csrf-token"]');
        if (!csrfMeta || !csrfMeta.content) {
            reportReadFailure(new Error('The security token is unavailable. Reload the page and try again.'));
            return;
        }

        const formData = new FormData();
        formData.append('csrf_token', csrfMeta.content);
        formData.append('action', 'mark_read');
        formData.append('notification_id', notificationId);
        pendingReads.add(notificationId);

        fetch(endpoint, {
            method: 'POST',
            body: formData,
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        }).then(function (response) {
            const contentType = response.headers.get('content-type') || '';
            if (!/application\/json/i.test(contentType)) {
                throw new Error('The notification update returned an unexpected response. Reload the page and try again.');
            }
            return response.json().then(function (result) {
                if (!response.ok || !result || result.success !== true) {
                    throw new Error(result && result.message ? result.message : 'The notification could not be marked as read.');
                }
                return result;
            });
        }).then(function (result) {
            readNotifications.add(notificationId);
            const trigger = document.querySelector('.notification-card[data-notification-id="' + notificationId + '"]');
            if (trigger) {
                trigger.dataset.notificationUnread = 'false';
                trigger.classList.remove('is-unread');
                const newBadge = trigger.querySelector('.notification-new');
                if (newBadge) newBadge.remove();
                const filter = new URLSearchParams(window.location.search).get('filter');
                if (filter === 'unread') trigger.remove();
                if (!document.querySelector('.notification-card')) {
                    const emptyState = document.getElementById('notification-empty-state');
                    if (emptyState) emptyState.hidden = false;
                }
            }
            if (typeof result.notification_count === 'number') {
                applyUnreadCount(result.notification_count);
            }
        }).catch(reportReadFailure).finally(function () {
            pendingReads.delete(notificationId);
        });
    }

    function reportReadFailure(error) {
        console.error('Unable to mark the notification as read.', error);
        if (typeof window.cvcartsAlert === 'function') {
            window.cvcartsAlert('error', 'Notification update failed', error.message || 'The notification could not be marked as read.');
        }
    }
}());
