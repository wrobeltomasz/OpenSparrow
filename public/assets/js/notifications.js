// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

document.addEventListener('DOMContentLoaded', () => {
    const badge    = document.getElementById('notif-badge');
    const dropdown = document.getElementById('notif-dropdown');
    const list     = document.getElementById('notif-list');
    const wrapper  = document.querySelector('.notifications-wrapper');

    if (!wrapper) return;

    const NOTIF_BUCKET_KEYS = {
        today: 'header.date_today',
        month: 'header.date_this_month',
        older: 'header.date_older',
    };

    function notifDate(value) {
        return new Date(String(value).replace(' ', 'T'));
    }

    function notifBucket(value) {
        const date = notifDate(value);
        if (Number.isNaN(date.getTime())) return 'older';
        const now = new Date();
        const startOfToday = new Date(now.getFullYear(), now.getMonth(), now.getDate());
        if (date >= startOfToday) return 'today';
        if (date.getFullYear() === now.getFullYear() && date.getMonth() === now.getMonth()) return 'month';
        return 'older';
    }

    function notifBucketLabel(bucket) {
        const key = NOTIF_BUCKET_KEYS[bucket] ?? NOTIF_BUCKET_KEYS.older;
        return window.I18n ? window.I18n.t(key) : key;
    }

    function notifRelativeTime(value) {
        const date = notifDate(value);
        if (Number.isNaN(date.getTime())) return '';
        const time = date.toLocaleString(undefined, { timeStyle: 'short' });
        if (notifBucket(value) === 'today') return notifBucketLabel('today') + ', ' + time;
        if (notifBucket(value) === 'month') {
            return date.toLocaleString(undefined, { day: 'numeric', month: 'short' }) + ', ' + time;
        }
        return date.toLocaleString(undefined, { dateStyle: 'short', timeStyle: 'short' });
    }

    function appendGroupHeader(bucket) {
        const header = document.createElement('li');
        header.className = 'um-group-header';
        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'um-group-toggle';
        toggle.setAttribute('aria-expanded', 'true');
        const label = document.createElement('span');
        label.className = 'um-group-label';
        label.textContent = notifBucketLabel(bucket);
        const arrow = document.createElement('span');
        arrow.className = 'um-group-arrow';
        arrow.setAttribute('aria-hidden', 'true');
        toggle.append(label, arrow);
        header.appendChild(toggle);
        list.appendChild(header);
    }

    list.addEventListener('click', event => {
        const toggle = event.target.closest('.um-group-toggle');
        if (!toggle) return;
        const header = toggle.closest('.um-group-header');
        const collapsed = header.classList.toggle('collapsed');
        toggle.setAttribute('aria-expanded', String(!collapsed));
        let sibling = header.nextElementSibling;
        while (sibling && !sibling.classList.contains('um-group-header')) {
            sibling.classList.toggle('um-item-collapsed', collapsed);
            sibling = sibling.nextElementSibling;
        }
    });

    const overlay = document.createElement('div');
    overlay.className = 'bp-overlay';
    document.body.appendChild(overlay);
    document.body.appendChild(dropdown);

    function openDropdown() {
        dropdown.classList.add('active');
        overlay.classList.add('active');
        loadNotifications();
    }

    function closeDropdown() {
        dropdown.classList.remove('active');
        overlay.classList.remove('active');
    }

    async function checkNotifications() {
        try {
            const result  = await fetch('api/notifications.php?action=get_count', {
                headers: { 'X-Requested-With': 'XMLHttpRequest' }
            });
            const data = await result.json();
            if (badge) {
                if (data.count > 0) {
                    badge.style.display = 'block';
                    badge.textContent   = data.count;
                } else {
                    badge.style.display = 'none';
                }
            }
        } catch (error) {
            console.error('Notification check failed:', error);
        }
    }

    function loadNotifications() {
        fetch('api/notifications.php?action=get_list', {
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        })
        .then(response => response.json())
        .then(data => {
            if (!list) return;
            list.innerHTML = '';
            const items = (data.notifications ?? []).slice().sort((first, second) =>
                notifDate(second.created_at) - notifDate(first.created_at));
            if (items.length > 0) {
                let currentBucket = null;
                items.forEach(notification => {
                    const bucket = notifBucket(notification.created_at);
                    if (bucket !== currentBucket) {
                        currentBucket = bucket;
                        appendGroupHeader(bucket);
                    }

                    const li = document.createElement('li');
                    li.className = 'um-item' + (notification.is_read === 't' ? '' : ' um-item-unread');

                    const title = document.createElement('div');
                    title.className = 'um-item-body';
                    title.textContent = notification.title;
                    li.appendChild(title);

                    const time = document.createElement('div');
                    time.className = 'um-item-meta';
                    time.textContent = notifRelativeTime(notification.created_at);
                    li.appendChild(time);

                    if (notification.link) {
                        li.style.cursor = 'pointer';
                        li.title = notification.link;
                        li.addEventListener('click', async () => {
                            await fetch('api/notifications.php?action=mark_read', {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'X-Requested-With': 'XMLHttpRequest',
                                    'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? ''
                                },
                                body: JSON.stringify({ id: parseInt(notification.id) })
                            }).catch(() => {});
                            try {
                                const target = new URL(notification.link, window.location.origin);
                                if (target.origin === window.location.origin) {
                                    window.location.href = target.href;
                                }
                            } catch (_) {}
                        });
                    }
                    list.appendChild(li);
                });
            } else {
                const empty = document.createElement('li');
                empty.className = 'dc-empty';
                empty.textContent = window.I18n ? window.I18n.t('notifications.none') : 'No new notifications';
                list.appendChild(empty);
            }
        })
        .catch(error => console.error('Notification load failed:', error));
    }

    wrapper.addEventListener('click', error => {
        error.stopPropagation();
        if (!dropdown) return;
        if (dropdown.classList.contains('active')) {
            closeDropdown();
        } else {
            openDropdown();
        }
    });

    overlay.addEventListener('click', closeDropdown);

    const closeButton = document.getElementById('notif-close');
    if (closeButton) closeButton.addEventListener('click', closeDropdown);

    document.addEventListener('click', event => {
        if (dropdown && !event.target.closest('.notifications-wrapper') && !event.target.closest('#notif-dropdown')) {
            closeDropdown();
        }
    });

    checkNotifications();
    setInterval(checkNotifications, 120000);
});
