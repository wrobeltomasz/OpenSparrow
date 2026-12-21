// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

import { showToast } from './toast.js';
import { I18n } from './i18n.js';
import { BulkPanel } from './bulk_panel.js';
import { openNotesPanel } from './notes-panel.js';
import { openChatPanel } from './chat-panel.js';
import { formatDateTime, dateBucket, dateBucketLabel, formatRelativeDate } from './util/format-value.js';
import { escHtml } from './util/esc.js';
import { AVATAR_COLORS, avatarColor, renderAvatar } from './avatar.js';
import { getThemeMode, nextThemeMode, applyTheme, initTheme } from './theme.js';

const AVATAR_COUNT = AVATAR_COLORS.length;

function headerUsername() {
    const tooltip = document.querySelector('#userAvatarBtn .user-avatar-tooltip');
    return tooltip?.textContent?.trim() || '?';
}

import { apiFetch as sharedApiFetch } from './util/api.js';

function apiFetch(action, body) {
    return sharedApiFetch(`api.php?action=${action}`, {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body,
    });
}

function buildAvatarModal(currentId, username) {
    const overlay = document.createElement('div');
    overlay.className = 'um-overlay';
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.setAttribute('aria-label', I18n.t('header.change_avatar'));

    const box = document.createElement('div');
    box.className = 'um-box';
    box.innerHTML = `
        <button class="um-close" aria-label="${escHtml(I18n.t('header.close'))}">&times;</button>
        <h3>${escHtml(I18n.t('header.choose_avatar'))}</h3>
        <div class="um-picker form-group">
            <label for="umAvatarSelect">${escHtml(I18n.t('header.avatar_options'))}</label>
            <div class="um-color-row">
                <span class="um-color-preview"></span>
                <select class="um-select" id="umAvatarSelect"></select>
            </div>
        </div>
        <div class="um-actions">
            <button class="um-btn um-btn-secondary" id="umAvatarClear">${escHtml(I18n.t('header.default_color'))}</button>
            <button class="um-btn um-btn-primary" id="umAvatarSave" disabled>${escHtml(I18n.t('common.save'))}</button>
        </div>`;

    const select  = box.querySelector('#umAvatarSelect');
    const preview = box.querySelector('.um-color-preview');
    let selected = currentId ?? null;

    for (let i = 1; i <= AVATAR_COUNT; i++) {
        const option = document.createElement('option');
        option.value = String(i);
        option.textContent = I18n.t('header.avatar_option', { n: i });
        option.style.color = AVATAR_COLORS[i - 1];
        select.appendChild(option);
    }

    const paintPreview = id => {
        preview.replaceChildren(renderAvatar(id, username));
        select.style.color = avatarColor(id);
    };

    select.value = String(selected ?? 1);
    paintPreview(selected ?? null);

    select.addEventListener('change', () => {
        selected = parseInt(select.value, 10);
        paintPreview(selected);
        box.querySelector('#umAvatarSave').disabled = false;
    });

    box.querySelector('.um-close').addEventListener('click', () => closeModal(overlay));
    overlay.addEventListener('click', event => { if (event.target === overlay) closeModal(overlay); });

    box.querySelector('#umAvatarClear').addEventListener('click', async () => {
        await saveAvatar(overlay, null);
    });

    box.querySelector('#umAvatarSave').addEventListener('click', async () => {
        await saveAvatar(overlay, selected);
    });

    overlay.addEventListener('keydown', event => {
        if (event.key === 'Escape') closeModal(overlay);
    });

    overlay.appendChild(box);
    return overlay;
}

async function saveAvatar(overlay, avatarId) {
    const saveButton = overlay.querySelector('#umAvatarSave');
    if (saveButton) saveButton.disabled = true;

    try {
        const result = await apiFetch('update_avatar', { avatar_id: avatarId });
        const data = await result.json();
        if (!result.ok || !data.ok) throw new Error(data.error ?? I18n.t('header.error_saving_avatar'));
        showToast(I18n.t('header.avatar_updated'), 'success');
        closeModal(overlay);
        updateHeaderAvatar(avatarId);
    } catch (error) {
        showToast(error.message, 'error');
        if (saveButton) saveButton.disabled = false;
    }
}

function updateHeaderAvatar(avatarId) {
    const button = document.getElementById('userAvatarBtn');
    if (!button) return;

    const tooltip = button.querySelector('.user-avatar-tooltip');
    const existing = button.querySelector('.avatar');
    if (!existing) return;

    existing.replaceWith(renderAvatar(avatarId, tooltip?.textContent?.trim() ?? '?'));

    if (avatarId) {
        button.dataset.avatarId = String(avatarId);
    } else {
        delete button.dataset.avatarId;
    }
}

function buildPasswordModal() {
    const overlay = document.createElement('div');
    overlay.className = 'um-overlay';
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.setAttribute('aria-label', I18n.t('auth.change_password'));

    const box = document.createElement('div');
    box.className = 'um-box';
    box.innerHTML = `
        <button class="um-close" aria-label="${escHtml(I18n.t('header.close'))}">&times;</button>
        <h3>${escHtml(I18n.t('auth.change_password'))}</h3>
        <p class="um-error" id="umPwdError"></p>
        <form class="um-form" id="umPwdForm" autocomplete="off">
            <label for="umPwdCurrent">${escHtml(I18n.t('auth.current_password'))}</label>
            <input type="password" id="umPwdCurrent" autocomplete="current-password" required />
            <label for="umPwdNew">${escHtml(I18n.t('auth.new_password'))}</label>
            <input type="password" id="umPwdNew" autocomplete="new-password" required minlength="8" />
            <label for="umPwdConfirm">${escHtml(I18n.t('auth.confirm_password'))}</label>
            <input type="password" id="umPwdConfirm" autocomplete="new-password" required minlength="8" />
            <div class="um-actions">
                <button type="button" class="um-btn um-btn-secondary" id="umPwdCancel">${escHtml(I18n.t('common.cancel'))}</button>
                <button type="submit" class="um-btn um-btn-primary">${escHtml(I18n.t('common.save'))}</button>
            </div>
        </form>`;

    const errorElement  = box.querySelector('#umPwdError');
    const form   = box.querySelector('#umPwdForm');
    const submit = form.querySelector('[type="submit"]');

    box.querySelector('.um-close').addEventListener('click', () => closeModal(overlay));
    box.querySelector('#umPwdCancel').addEventListener('click', () => closeModal(overlay));
    overlay.addEventListener('click', event => { if (event.target === overlay) closeModal(overlay); });
    overlay.addEventListener('keydown', event => { if (event.key === 'Escape') closeModal(overlay); });

    form.addEventListener('submit', async event => {
        event.preventDefault();
        errorElement.classList.remove('visible');

        const current = form.querySelector('#umPwdCurrent').value;
        const newPassword  = form.querySelector('#umPwdNew').value;
        const confirm = form.querySelector('#umPwdConfirm').value;

        if (newPassword !== confirm) {
            errorElement.textContent = I18n.t('auth.passwords_no_match');
            errorElement.classList.add('visible');
            return;
        }
        if (newPassword.length < 8) {
            errorElement.textContent = I18n.t('auth.password_too_short');
            errorElement.classList.add('visible');
            return;
        }

        submit.disabled = true;
        try {
            const result  = await apiFetch('change_password', { current_password: current, new_password: newPassword });
            const data = await result.json();
            if (!result.ok || !data.ok) throw new Error(data.error ?? I18n.t('auth.error_changing_password'));
            showToast(I18n.t('auth.password_changed'), 'success');
            closeModal(overlay);
        } catch (error) {
            errorElement.textContent = error.message;
            errorElement.classList.add('visible');
            submit.disabled = false;
        }
    });

    overlay.appendChild(box);
    return overlay;
}

function openModal(overlay) {
    document.body.appendChild(overlay);

    requestAnimationFrame(() => overlay.classList.add('open'));
    overlay.querySelector('button')?.focus();
}

function closeModal(overlay) {
    overlay.classList.remove('open');
    overlay.addEventListener('transitionend', () => overlay.remove(), { once: true });

    setTimeout(() => { if (overlay.parentNode) overlay.remove(); }, 300);
    document.getElementById('userAvatarBtn')?.focus();
}

let myRecordsPanel = null;

function appendGroupHeader(list, bucket) {
    const header = document.createElement('li');
    header.className = 'um-group-header';
    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'um-group-toggle';
    toggle.setAttribute('aria-expanded', 'true');
    const label = document.createElement('span');
    label.className = 'um-group-label';
    label.textContent = dateBucketLabel(bucket);
    const arrow = document.createElement('span');
    arrow.className = 'um-group-arrow';
    arrow.setAttribute('aria-hidden', 'true');
    toggle.append(label, arrow);
    header.appendChild(toggle);
    list.appendChild(header);
}

function wireGroupToggles(list) {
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
}

function renderMyRecords(bodyElement, records) {
    bodyElement.textContent = '';

    if (!records.length) {
        const empty = document.createElement('p');
        empty.className = 'dc-empty';
        empty.textContent = I18n.t('header.my_records_empty');
        bodyElement.appendChild(empty);
        return;
    }

    const list = document.createElement('ul');
    list.className = 'um-list';
    wireGroupToggles(list);

    let currentBucket = null;

    for (const record of records) {
        const bucket = dateBucket(record.assigned_at);
        if (bucket !== currentBucket) {
            currentBucket = bucket;
            appendGroupHeader(list, bucket);
        }

        const item = document.createElement('li');
        item.className = 'um-item';

        const link = document.createElement('a');
        link.className = 'um-item-link';
        link.href = 'edit.php?table=' + encodeURIComponent(record.table)
            + '&id=' + encodeURIComponent(record.id);
        link.textContent = `${record.table_display} → ${record.label}`;
        item.appendChild(link);

        const meta = document.createElement('div');
        meta.className = 'um-item-meta';
        meta.textContent = I18n.t('header.my_records_assigned', {
            date: formatRelativeDate(record.assigned_at),
        });
        item.appendChild(meta);

        list.appendChild(item);
    }

    bodyElement.appendChild(list);
}

async function openMyRecordsPanel() {
    if (!myRecordsPanel) {
        myRecordsPanel = new BulkPanel({
            id: 'myRecordsPanel',
            title: I18n.t('header.my_records'),
            showApply: false,
        });
    }

    myRecordsPanel.open();
    myRecordsPanel.clearStatus();
    myRecordsPanel.setStatus(I18n.t('common.loading'));
    myRecordsPanel.bodyElement.textContent = '';

    try {
        const result = await fetch('api/owners.php?action=mine', {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });
        const data = await result.json();
        if (!result.ok || !data.success) throw new Error(data.error ?? I18n.t('common.error_generic'));

        myRecordsPanel.clearStatus();
        renderMyRecords(myRecordsPanel.bodyElement, data.records ?? []);
    } catch (error) {
        myRecordsPanel.setStatus(error.message, true);
    }
}

const MY_COMMENT_SNIPPET_MAX = 140;

let myCommentsPanel = null;

function stripRecordLinks(raw, links) {
    return String(raw ?? '').replace(/\[Record:\s*([a-zA-Z0-9_]+):(\d+)\]/g, (match, table, id) => {
        const link = (links || {})[table + ':' + id];
        return link ? link.label : '';
    });
}

function renderMyComments(bodyElement, comments, links = {}) {
    bodyElement.textContent = '';

    if (!comments.length) {
        const empty = document.createElement('p');
        empty.className = 'dc-empty';
        empty.textContent = I18n.t('header.my_comments_empty');
        bodyElement.appendChild(empty);
        return;
    }

    const list = document.createElement('ul');
    list.className = 'um-list';
    wireGroupToggles(list);

    let currentBucket = null;

    for (const comment of comments) {
        const bucket = dateBucket(comment.created_at);
        if (bucket !== currentBucket) {
            currentBucket = bucket;
            appendGroupHeader(list, bucket);
        }

        const item = document.createElement('li');
        item.className = 'um-item';

        const body = document.createElement('div');
        body.className = 'um-item-body';
        const raw = stripRecordLinks(comment.body ?? '', links);
        body.textContent = raw.length > MY_COMMENT_SNIPPET_MAX
            ? `${raw.slice(0, MY_COMMENT_SNIPPET_MAX)}…`
            : raw;
        item.appendChild(body);

        const link = document.createElement('a');
        link.className = 'um-item-link';

        link.href = 'edit.php?table=' + encodeURIComponent(comment.related_table)
            + '&id=' + encodeURIComponent(comment.related_id) + '#tab-comments';
        link.textContent = `${comment.table_display} → ${comment.record_label}`;
        item.appendChild(link);

        const meta = document.createElement('div');
        meta.className = 'um-item-meta';
        meta.textContent = formatRelativeDate(comment.created_at);
        item.appendChild(meta);

        list.appendChild(item);
    }

    bodyElement.appendChild(list);
}

async function openMyCommentsPanel() {
    if (!myCommentsPanel) {
        myCommentsPanel = new BulkPanel({
            id: 'myCommentsPanel',
            title: I18n.t('header.my_comments'),
            showApply: false,
        });
    }

    myCommentsPanel.open();
    myCommentsPanel.clearStatus();
    myCommentsPanel.setStatus(I18n.t('common.loading'));
    myCommentsPanel.bodyElement.textContent = '';

    try {
        const result = await fetch('api/comments.php?action=mine', {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });
        const data = await result.json();
        if (!result.ok || !data.success) throw new Error(data.error ?? I18n.t('common.error_generic'));

        myCommentsPanel.clearStatus();
        renderMyComments(myCommentsPanel.bodyElement, data.comments ?? [], data.links ?? {});
    } catch (error) {
        myCommentsPanel.setStatus(error.message, true);
    }
}

let myHistoryPanel = null;

function renderMyHistory(bodyElement, rows) {
    bodyElement.textContent = '';

    const linked = rows.filter(row => row.table_display && row.record_id);

    if (!linked.length) {
        const empty = document.createElement('p');
        empty.className = 'dc-empty';
        empty.textContent = I18n.t('header.my_history_empty');
        bodyElement.appendChild(empty);
        return;
    }

    const list = document.createElement('ul');
    list.className = 'um-list';

    for (const row of linked) {
        const item = document.createElement('li');
        item.className = 'um-item';

        const link = document.createElement('a');
        link.className = 'um-item-link';
        link.href = 'edit.php?table=' + encodeURIComponent(row.table_name)
            + '&id=' + encodeURIComponent(row.record_id);
        if (row.icon) {
            const icon = document.createElement('img');
            icon.className = 'um-item-icon';
            icon.src = row.icon;
            icon.alt = '';
            link.appendChild(icon);
        }
        link.appendChild(document.createTextNode(`${row.table_display} → ${row.record_label || '#' + row.record_id}`));
        item.appendChild(link);

        const meta = document.createElement('div');
        meta.className = 'um-item-meta';
        meta.textContent = formatDateTime(row.created_at);
        item.appendChild(meta);

        list.appendChild(item);
    }

    bodyElement.appendChild(list);
}

async function openMyHistoryPanel() {
    if (!myHistoryPanel) {
        myHistoryPanel = new BulkPanel({
            id: 'myHistoryPanel',
            title: I18n.t('header.my_history'),
            showApply: false,
        });
    }

    myHistoryPanel.open();
    myHistoryPanel.clearStatus();
    myHistoryPanel.setStatus(I18n.t('common.loading'));
    myHistoryPanel.bodyElement.textContent = '';

    try {
        const result = await fetch('api/clickstats_history.php', {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        });
        const data = await result.json();
        if (!result.ok || !data.success) throw new Error(data.error ?? I18n.t('common.error_generic'));

        myHistoryPanel.clearStatus();
        renderMyHistory(myHistoryPanel.bodyElement, data.rows ?? []);
    } catch (error) {
        myHistoryPanel.setStatus(error.message, true);
    }
}

function initUserMenu() {
    const button  = document.getElementById('userAvatarBtn');
    const menu = document.getElementById('userAvatarMenu');
    if (!button || !menu) return;

    const toggle = open => {
        menu.classList.toggle('open', open);
        button.setAttribute('aria-expanded', String(open));
        if (!open && menu.contains(document.activeElement)) {
            button.focus();
        }
    };

    button.addEventListener('click', event => {
        event.stopPropagation();
        toggle(!menu.classList.contains('open'));
    });

    document.addEventListener('click', event => {
        if (!button.contains(event.target) && !menu.contains(event.target)) {
            toggle(false);
        }
    });

    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && menu.classList.contains('open')) toggle(false);
    });

    document.getElementById('changeAvatarBtn')?.addEventListener('click', () => {
        toggle(false);
        const currentId = parseInt(button.dataset.avatarId ?? '', 10);
        openModal(buildAvatarModal(Number.isInteger(currentId) ? currentId : null, headerUsername()));
    });

    document.getElementById('changePasswordBtn')?.addEventListener('click', () => {
        toggle(false);
        openModal(buildPasswordModal());
    });

    const themeButton = document.getElementById('themeToggleBtn');
    const THEME_ICONS = {
        light: 'assets/icons/material/light_mode.svg',
        dark: 'assets/icons/material/dark_mode.svg',
        system: 'assets/icons/material/brightness_auto.svg',
    };
    const renderThemeLabel = () => {
        if (!themeButton) return;
        const mode = getThemeMode();
        const icon = themeButton.querySelector('.theme-toggle-icon');
        if (icon) icon.src = THEME_ICONS[mode] ?? THEME_ICONS.system;
        const label = themeButton.querySelector('.theme-toggle-label');
        if (label) label.textContent = I18n.t('header.theme_' + mode);
    };
    renderThemeLabel();
    themeButton?.addEventListener('click', () => {
        toggle(false);
        applyTheme(nextThemeMode());
        renderThemeLabel();
    });

    document.getElementById('myRecordsBtn')?.addEventListener('click', () => {
        toggle(false);
        openMyRecordsPanel();
    });

    document.getElementById('myCommentsBtn')?.addEventListener('click', () => {
        toggle(false);
        openMyCommentsPanel();
    });

    document.getElementById('myHistoryBtn')?.addEventListener('click', () => {
        toggle(false);
        openMyHistoryPanel();
    });

    document.getElementById('notesBtn')?.addEventListener('click', () => {
        toggle(false);
        openNotesPanel();
    });

    document.getElementById('chatBtn')?.addEventListener('click', () => {
        toggle(false);
        openChatPanel();
    });

    document.getElementById('logoutBtn')?.addEventListener('click', () => {
        window.location.href = 'logout.php';
    });
}

document.addEventListener('DOMContentLoaded', async () => {
    await I18n.load();
    initTheme();
    initUserMenu();
    const chatParam = new URLSearchParams(window.location.search).get('chat');
    if (chatParam !== null) {
        const threadMatch = chatParam.match(/^thread:(\d+)$/);
        openChatPanel(null, threadMatch ? parseInt(threadMatch[1], 10) : null);
    }
});
