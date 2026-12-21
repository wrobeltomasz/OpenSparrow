// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

import { I18n } from './i18n.js';
import { BulkPanel } from './bulk_panel.js';
import { apiFetch } from './util/api.js';
import { escHtml } from './util/esc.js';
import { formatDateTime } from './util/format-value.js';
import { renderAvatar } from './avatar.js';
import { enableUserTooltips } from './util/user-tooltip.js';
import { buildRecordLinkPicker } from './util/record-link-picker.js';
import { buildFileLinkPicker } from './util/file-link-picker.js';
import { buildIconPicker } from './util/icon-picker.js';

let panel = null;
let pickerOverlay = null;
let pickerKind = null;

function openPicker(kind, overlay) {
    const stillOpen = pickerOverlay && pickerOverlay.isConnected;
    if (stillOpen && pickerKind === kind) {
        pickerOverlay.remove();
        pickerOverlay = null;
        pickerKind = null;
        return;
    }
    if (pickerOverlay && pickerOverlay.isConnected) {
        pickerOverlay.remove();
    }
    pickerOverlay = overlay;
    pickerKind = kind;
    document.body.appendChild(overlay);
    overlay.classList.add('open');
}

function currentUserId() {
    return parseInt(window.CURRENT_USER_ID ?? '0', 10);
}

function renderChatBody(raw, links) {
    const inline = [];
    let s = String(raw ?? '');

    s = s.replace(/\[Icon:\s*([a-z0-9_]+)\]/g, (match, name) => {
        inline.push('<img src="assets/icons/material/' + escHtml(name) + '.svg" class="chat-icon" alt="' + escHtml(name) + '" />');
        return '\x00I' + (inline.length - 1) + '\x00';
    });

    s = s.replace(/\[Record:\s*([a-zA-Z0-9_]+):(\d+)\]/g, (match, table, id) => {
        const link = (links || {})[table + ':' + id];
        if (!link) return match;
        inline.push('<a href="' + escHtml(link.url) + '" target="_blank" rel="noopener noreferrer" class="c-record-link">' + escHtml(link.label) + '</a>');
        return '\x00I' + (inline.length - 1) + '\x00';
    });

    s = s.replace(/\[File:\s*([0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12})\]/g, (match, uuid) => {
        const link = (links || {})[uuid.toLowerCase()];
        if (!link) return match;
        inline.push('<a href="' + escHtml(link.url) + '" target="_blank" rel="noopener noreferrer" class="c-file-link">' + escHtml(link.label) + '</a>');
        return '\x00I' + (inline.length - 1) + '\x00';
    });

    s = escHtml(s);

    s = s
        .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
        .replace(/\*(.+?)\*/g, '<em>$1</em>');

    return s.replace(/\x00I(\d+)\x00/g, (_, index) => inline[+index]);
}

async function fetchConversations() {
    const result = await fetch('api/chat.php?action=list', { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    const data = await result.json();
    if (!data.success) throw new Error(data.error ?? I18n.t('chat.error_load'));
    return { conversations: data.conversations ?? [], threads: data.threads ?? [] };
}

async function fetchThread(peerId) {
    const result = await fetch('api/chat.php?action=thread&peer_id=' + encodeURIComponent(peerId), {
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
    });
    const data = await result.json();
    if (!data.success) throw new Error(data.error ?? I18n.t('chat.error_load'));
    return { messages: data.messages ?? [], links: data.links ?? {} };
}

async function fetchGroupThread(threadId) {
    const result = await fetch('api/chat.php?action=thread&thread_id=' + encodeURIComponent(threadId), {
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
    });
    const data = await result.json();
    if (!data.success) throw new Error(data.error ?? I18n.t('chat.error_load'));
    return {
        messages: data.messages ?? [],
        links: data.links ?? {},
        title: data.title ?? '',
        members: data.members ?? [],
    };
}

async function fetchUsers(query) {
    const result = await fetch('api/chat.php?action=users&q=' + encodeURIComponent(query), {
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
    });
    const data = await result.json();
    if (!data.success) throw new Error(data.error ?? I18n.t('chat.error_load'));
    return data.users ?? [];
}

async function sendMessage(recipientId, body) {
    const result = await apiFetch('api/chat.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: { action: 'send', recipient_id: recipientId, body },
    });
    const data = await result.json();
    if (!data.success) throw new Error(data.error ?? I18n.t('chat.error_send'));
    return { message: data.message, links: data.links ?? {} };
}

async function sendGroupMessage(threadId, body) {
    const result = await apiFetch('api/chat.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: { action: 'send', thread_id: threadId, body },
    });
    const data = await result.json();
    if (!data.success) throw new Error(data.error ?? I18n.t('chat.error_send'));
    return { message: data.message, links: data.links ?? {} };
}

async function hideMessage(id) {
    const result = await apiFetch('api/chat.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: { action: 'hide', id },
    });
    const data = await result.json();
    if (!data.success) throw new Error(data.error ?? I18n.t('chat.error_send'));
}

async function createThread(title, memberIds) {
    const result = await apiFetch('api/chat.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: { action: 'create_thread', title, member_ids: memberIds },
    });
    const data = await result.json();
    if (!data.success) throw new Error(data.error ?? I18n.t('chat.error_create'));
    return data.thread;
}

async function addMembers(threadId, memberIds) {
    const result = await apiFetch('api/chat.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: { action: 'add_members', thread_id: threadId, member_ids: memberIds },
    });
    const data = await result.json();
    if (!data.success) throw new Error(data.error ?? I18n.t('chat.error_send'));
    return data.member_ids ?? [];
}

async function leaveThread(threadId) {
    const result = await apiFetch('api/chat.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: { action: 'leave', thread_id: threadId },
    });
    const data = await result.json();
    if (!data.success) throw new Error(data.error ?? I18n.t('chat.error_send'));
}

function buildSearchBox(onStartChat) {
    const wrap = document.createElement('div');
    wrap.className = 'chat-search';

    const input = document.createElement('input');
    input.type = 'text';
    input.className = 'chat-search-input';
    input.placeholder = I18n.t('chat.search');
    input.autocomplete = 'off';
    wrap.appendChild(input);

    const results = document.createElement('ul');
    results.className = 'chat-search-results';
    wrap.appendChild(results);

    let timer = null;
    input.addEventListener('input', () => {
        clearTimeout(timer);
        const query = input.value.trim();
        if (query.length < 2) {
            results.textContent = '';
            return;
        }
        timer = setTimeout(async () => {
            try {
                const users = await fetchUsers(query);
                results.textContent = '';
                if (!users.length) {
                    const empty = document.createElement('li');
                    empty.className = 'chat-search-empty';
                    empty.textContent = I18n.t('chat.no_users');
                    results.appendChild(empty);
                    return;
                }
                for (const user of users) {
                    const item = document.createElement('li');
                    item.className = 'chat-search-item';
                    const avatar = renderAvatar(user.avatar_id, user.username);
                    avatar.classList.add('chat-search-avatar');
                    item.appendChild(avatar);
                    const name = document.createElement('span');
                    name.textContent = user.username;
                    name.setAttribute('data-username', user.username);
                    item.appendChild(name);
                    item.addEventListener('click', () => {
                        results.textContent = '';
                        input.value = '';
                        onStartChat(user);
                    });
                    results.appendChild(item);
                }
            } catch (_) {
                results.textContent = '';
            }
        }, 200);
    });

    return wrap;
}

function messageBubble(message, onHide, links) {
    const mine = message.sender_id === currentUserId();
    const row = document.createElement('div');
    row.className = 'chat-msg' + (mine ? ' chat-msg--mine' : '');

    const author = document.createElement('div');
    author.className = 'chat-msg-author';
    author.textContent = mine ? I18n.t('chat.you') : (message.sender_username ?? I18n.t('chat.you'));
    if (!mine && message.sender_username) {
        author.setAttribute('data-username', message.sender_username);
    }
    row.appendChild(author);

    const bubble = document.createElement('div');
    bubble.className = 'chat-msg-bubble';
    bubble.innerHTML = renderChatBody(message.body, links);
    row.appendChild(bubble);

    const meta = document.createElement('div');
    meta.className = 'chat-msg-meta';
    meta.textContent = formatDateTime(message.created_at);
    row.appendChild(meta);

    const actions = document.createElement('div');
    actions.className = 'chat-msg-actions';
    const hideButton = document.createElement('button');
    hideButton.className = 'btn-icon btn-icon-danger';
    hideButton.type = 'button';
    hideButton.title = I18n.t('chat.hide');
    hideButton.setAttribute('aria-label', I18n.t('chat.hide'));
    const hideIcon = document.createElement('img');
    hideIcon.src = 'assets/icons/material/delete.svg';
    hideIcon.alt = '';
    hideButton.appendChild(hideIcon);
    hideButton.addEventListener('click', async () => {
        if (!confirm(I18n.t('chat.hide_confirm'))) return;
        try {
            await onHide(message.id);
            row.remove();
        } catch (error) {
            alert(error.message);
        }
    });
    actions.appendChild(hideButton);
    row.appendChild(actions);

    return row;
}

function buildComposer(onSend) {
    const composer = document.createElement('div');
    composer.className = 'chat-composer';

    const input = document.createElement('textarea');
    input.className = 'chat-input';
    input.rows = 2;
    input.maxLength = 4000;
    input.placeholder = I18n.t('chat.placeholder');
    composer.appendChild(input);

    function insertMarker(marker) {
        const start = input.selectionStart;
        const end = input.selectionEnd;
        input.value = input.value.slice(0, start) + marker + input.value.slice(end);
        const caret = start + marker.length;
        input.selectionStart = caret;
        input.selectionEnd = caret;
        input.focus();
    }

    function wrapSelection(before, after) {
        const start = input.selectionStart;
        const end = input.selectionEnd;
        const selected = input.value.slice(start, end);
        input.value = input.value.slice(0, start) + before + selected + after + input.value.slice(end);
        input.selectionStart = start + before.length;
        input.selectionEnd = end + before.length;
        input.focus();
    }

    const boldButton = document.createElement('button');
    boldButton.className = 'btn btn-secondary chat-toolbar-btn';
    boldButton.type = 'button';
    boldButton.textContent = 'B';
    boldButton.title = I18n.t('comments.bold_title');
    boldButton.addEventListener('click', () => wrapSelection('**', '**'));
    composer.appendChild(boldButton);

    const italicButton = document.createElement('button');
    italicButton.className = 'btn btn-secondary chat-toolbar-btn';
    italicButton.type = 'button';
    italicButton.style.fontStyle = 'italic';
    italicButton.textContent = 'I';
    italicButton.title = I18n.t('comments.italic_title');
    italicButton.addEventListener('click', () => wrapSelection('*', '*'));
    composer.appendChild(italicButton);

    const linkButton = document.createElement('button');
    linkButton.className = 'btn btn-secondary chat-link-btn';
    linkButton.type = 'button';
    linkButton.title = I18n.t('comments.insert_link');
    const linkIcon = document.createElement('img');
    linkIcon.src = 'assets/icons/material/add_link.svg';
    linkIcon.alt = '';
    linkButton.appendChild(linkIcon);
    linkButton.addEventListener('click', () => {
        openPicker('link', buildRecordLinkPicker(insertMarker));
    });
    composer.appendChild(linkButton);

    const fileButton = document.createElement('button');
    fileButton.className = 'btn btn-secondary chat-link-btn';
    fileButton.type = 'button';
    fileButton.title = I18n.t('chat.insert_file');
    const fileIcon = document.createElement('img');
    fileIcon.src = 'assets/icons/material/attach_file.svg';
    fileIcon.alt = '';
    fileButton.appendChild(fileIcon);
    fileButton.addEventListener('click', () => {
        openPicker('file', buildFileLinkPicker(insertMarker));
    });
    composer.appendChild(fileButton);

    const iconButton = document.createElement('button');
    iconButton.className = 'btn btn-secondary chat-link-btn';
    iconButton.type = 'button';
    iconButton.title = I18n.t('chat.insert_icon');
    const iconButtonIcon = document.createElement('img');
    iconButtonIcon.src = 'assets/icons/material/add_reaction.svg';
    iconButtonIcon.alt = '';
    iconButton.appendChild(iconButtonIcon);
    iconButton.addEventListener('click', () => {
        openPicker('icon', buildIconPicker(insertMarker));
    });
    composer.appendChild(iconButton);

    const sendButton = document.createElement('button');
    sendButton.className = 'btn btn-primary';
    sendButton.type = 'button';
    sendButton.textContent = I18n.t('chat.send');
    composer.appendChild(sendButton);

    async function send() {
        const body = input.value.trim();
        if (!body) return;
        sendButton.disabled = true;
        try {
            await onSend(body);
            input.value = '';
        } catch (error) {
            alert(error.message);
        } finally {
            sendButton.disabled = false;
        }
    }

    sendButton.addEventListener('click', send);
    input.addEventListener('keydown', event => {
        if (event.key === 'Enter' && !event.shiftKey) {
            event.preventDefault();
            send();
        }
    });

    return composer;
}

function buildThread(peer, onBack) {
    const thread = document.createElement('div');
    thread.className = 'chat-thread';

    const header = document.createElement('div');
    header.className = 'chat-thread-header';
    const backButton = document.createElement('button');
    backButton.className = 'btn btn-secondary';
    backButton.type = 'button';
    backButton.textContent = I18n.t('chat.back');
    backButton.addEventListener('click', onBack);
    header.appendChild(backButton);

    const title = document.createElement('span');
    title.className = 'chat-thread-title';
    title.textContent = peer.username;
    title.setAttribute('data-username', peer.username);
    header.appendChild(title);
    thread.appendChild(header);

    const messages = document.createElement('div');
    messages.className = 'chat-messages';
    thread.appendChild(messages);

    thread.appendChild(buildComposer(async body => {
        const { message, links } = await sendMessage(peer.id, body);
        messages.appendChild(messageBubble(message, hideMessage, links));
        messages.scrollTop = messages.scrollHeight;
    }));

    async function reload() {
        messages.textContent = '';
        const { messages: items, links } = await fetchThread(peer.id);
        for (const message of items) {
            messages.appendChild(messageBubble(message, hideMessage, links));
        }
        messages.scrollTop = messages.scrollHeight;
    }

    reload().catch(error => panel.setStatus(error.message, true));
    return thread;
}

function buildGroupThread(threadId, onBack) {
    const group = document.createElement('div');
    group.className = 'chat-thread';

    const header = document.createElement('div');
    header.className = 'chat-thread-header';
    const backButton = document.createElement('button');
    backButton.className = 'btn btn-secondary';
    backButton.type = 'button';
    backButton.textContent = I18n.t('chat.back');
    backButton.addEventListener('click', onBack);
    header.appendChild(backButton);

    const title = document.createElement('span');
    title.className = 'chat-thread-title';
    header.appendChild(title);
    group.appendChild(header);

    const membersWrap = document.createElement('div');
    membersWrap.className = 'chat-thread-members';
    group.appendChild(membersWrap);

    const actions = document.createElement('div');
    actions.className = 'chat-thread-actions';
    const addMembersButton = document.createElement('button');
    addMembersButton.className = 'btn btn-secondary btn-sm';
    addMembersButton.type = 'button';
    addMembersButton.textContent = I18n.t('chat.add_members');
    addMembersButton.addEventListener('click', () => {
        membersWrap.textContent = '';
        membersWrap.appendChild(buildMemberPicker({
            confirmLabel: I18n.t('chat.add_members'),
            onConfirm: async ids => {
                if (!ids.length) return;
                try {
                    await addMembers(threadId, ids);
                    membersWrap.textContent = '';
                    await reload();
                } catch (error) {
                    panel.setStatus(error.message, true);
                }
            },
            onCancel: () => {
                membersWrap.textContent = '';
                renderMembers();
            },
        }));
    });
    actions.appendChild(addMembersButton);

    const leaveButton = document.createElement('button');
    leaveButton.className = 'btn btn-cancel btn-sm';
    leaveButton.type = 'button';
    leaveButton.textContent = I18n.t('chat.leave');
    leaveButton.addEventListener('click', async () => {
        if (!confirm(I18n.t('chat.leave_confirm'))) return;
        try {
            await leaveThread(threadId);
            onBack();
        } catch (error) {
            panel.setStatus(error.message, true);
        }
    });
    actions.appendChild(leaveButton);
    group.appendChild(actions);

    const messages = document.createElement('div');
    messages.className = 'chat-messages';
    group.appendChild(messages);

    group.appendChild(buildComposer(async body => {
        const { message, links } = await sendGroupMessage(threadId, body);
        messages.appendChild(messageBubble(message, hideMessage, links));
        messages.scrollTop = messages.scrollHeight;
    }));

    function renderMembers() {
        membersWrap.textContent = '';
        for (const member of currentMembers) {
            const chip = document.createElement('span');
            chip.className = 'chat-member-chip';
            chip.textContent = member.username;
            chip.setAttribute('data-username', member.username);
            membersWrap.appendChild(chip);
        }
    }

    let currentMembers = [];

    async function reload() {
        messages.textContent = '';
        const { messages: items, links, title: threadTitle, members } = await fetchGroupThread(threadId);
        currentMembers = members;
        title.textContent = threadTitle || (members.length
            ? members.map(member => member.username).join(', ')
            : I18n.t('chat.group'));
        renderMembers();
        for (const message of items) {
            messages.appendChild(messageBubble(message, hideMessage, links));
        }
        messages.scrollTop = messages.scrollHeight;
    }

    reload().catch(error => panel.setStatus(error.message, true));
    return group;
}

function buildMemberPicker({ onConfirm, onCancel, confirmLabel }) {
    const wrap = document.createElement('div');
    wrap.className = 'chat-member-picker';

    const chips = document.createElement('div');
    chips.className = 'chat-member-chips';
    wrap.appendChild(chips);

    const selected = new Map();

    function renderChips() {
        chips.textContent = '';
        for (const [id, username] of selected) {
            const chip = document.createElement('span');
            chip.className = 'chat-member-chip';
            chip.textContent = username;
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'chat-member-chip-remove';
            remove.textContent = '\u00d7';
            remove.setAttribute('aria-label', I18n.t('chat.remove_member'));
            remove.addEventListener('click', () => {
                selected.delete(id);
                renderChips();
            });
            chip.appendChild(remove);
            chips.appendChild(chip);
        }
    }

    const search = document.createElement('div');
    search.className = 'chat-search';
    const input = document.createElement('input');
    input.type = 'text';
    input.className = 'chat-search-input';
    input.placeholder = I18n.t('chat.search');
    input.autocomplete = 'off';
    search.appendChild(input);
    const results = document.createElement('ul');
    results.className = 'chat-search-results';
    search.appendChild(results);
    wrap.appendChild(search);

    let timer = null;
    input.addEventListener('input', () => {
        clearTimeout(timer);
        const query = input.value.trim();
        if (query.length < 2) {
            results.textContent = '';
            return;
        }
        timer = setTimeout(async () => {
            try {
                const users = await fetchUsers(query);
                results.textContent = '';
                if (!users.length) {
                    const empty = document.createElement('li');
                    empty.className = 'chat-search-empty';
                    empty.textContent = I18n.t('chat.no_users');
                    results.appendChild(empty);
                    return;
                }
                for (const user of users) {
                    if (user.id === currentUserId() || selected.has(user.id)) continue;
                    const item = document.createElement('li');
                    item.className = 'chat-search-item';
                    const avatar = renderAvatar(user.avatar_id, user.username);
                    avatar.classList.add('chat-search-avatar');
                    item.appendChild(avatar);
                    const name = document.createElement('span');
                    name.textContent = user.username;
                    item.appendChild(name);
                    item.addEventListener('click', () => {
                        selected.set(user.id, user.username);
                        renderChips();
                        results.textContent = '';
                        input.value = '';
                    });
                    results.appendChild(item);
                }
            } catch (_) {
                results.textContent = '';
            }
        }, 200);
    });

    const buttons = document.createElement('div');
    buttons.className = 'chat-member-picker-actions';
    const confirmButton = document.createElement('button');
    confirmButton.type = 'button';
    confirmButton.className = 'btn btn-primary';
    confirmButton.textContent = confirmLabel ?? I18n.t('chat.create');
    confirmButton.addEventListener('click', () => onConfirm([...selected.keys()]));
    buttons.appendChild(confirmButton);
    if (onCancel) {
        const cancelButton = document.createElement('button');
        cancelButton.type = 'button';
        cancelButton.className = 'btn btn-cancel';
        cancelButton.textContent = I18n.t('chat.back');
        cancelButton.addEventListener('click', onCancel);
        buttons.appendChild(cancelButton);
    }
    wrap.appendChild(buttons);

    return wrap;
}

function buildNewGroupForm(onBack, onCreated) {
    const form = document.createElement('div');
    form.className = 'chat-new-group';

    const header = document.createElement('div');
    header.className = 'chat-thread-header';
    const backButton = document.createElement('button');
    backButton.className = 'btn btn-secondary';
    backButton.type = 'button';
    backButton.textContent = I18n.t('chat.back');
    backButton.addEventListener('click', onBack);
    header.appendChild(backButton);
    const title = document.createElement('span');
    title.className = 'chat-thread-title';
    title.textContent = I18n.t('chat.new_group');
    header.appendChild(title);
    form.appendChild(header);

    const nameInput = document.createElement('input');
    nameInput.type = 'text';
    nameInput.className = 'chat-search-input';
    nameInput.maxLength = 255;
    nameInput.placeholder = I18n.t('chat.group_name_placeholder');
    form.appendChild(nameInput);

    form.appendChild(buildMemberPicker({
        confirmLabel: I18n.t('chat.create'),
        onConfirm: async ids => {
            if (!ids.length) {
                panel.setStatus(I18n.t('chat.no_members_selected'), true);
                return;
            }
            try {
                const thread = await createThread(nameInput.value.trim(), ids);
                onCreated(thread.id);
            } catch (error) {
                panel.setStatus(error.message, true);
            }
        },
    }));

    return form;
}

function buildConversationList(bodyElement, onOpenConversation, onOpenThread) {
    const list = document.createElement('ul');
    list.className = 'chat-conversations';

    async function reload() {
        list.textContent = '';
        try {
            const { conversations, threads } = await fetchConversations();
            if (!conversations.length && !threads.length) {
                const empty = document.createElement('li');
                empty.className = 'chat-empty';
                empty.textContent = I18n.t('chat.empty');
                list.appendChild(empty);
                return;
            }
            for (const conversation of conversations) {
                const item = document.createElement('li');
                item.className = 'chat-conversation';

                const avatar = renderAvatar(conversation.peer_avatar_id, conversation.peer_username);
                avatar.classList.add('chat-conversation-avatar');
                item.appendChild(avatar);

                const info = document.createElement('div');
                info.className = 'chat-conversation-info';
                const name = document.createElement('div');
                name.className = 'chat-conversation-name';
                name.textContent = conversation.peer_username;
                name.setAttribute('data-username', conversation.peer_username);
                info.appendChild(name);

                const preview = document.createElement('div');
                preview.className = 'chat-conversation-preview';
                preview.textContent = conversation.body ?? '';
                info.appendChild(preview);

                const time = document.createElement('div');
                time.className = 'chat-conversation-time';
                time.textContent = formatDateTime(conversation.created_at);
                info.appendChild(time);

                item.appendChild(info);
                item.addEventListener('click', () => onOpenConversation({
                    id: conversation.peer_id,
                    username: conversation.peer_username,
                    avatar_id: conversation.peer_avatar_id,
                }));
                list.appendChild(item);
            }
            for (const thread of threads) {
                const item = document.createElement('li');
                item.className = 'chat-conversation chat-conversation--group';

                const icon = document.createElement('img');
                icon.src = 'assets/icons/material/groups.svg';
                icon.className = 'chat-conversation-avatar';
                icon.alt = '';
                item.appendChild(icon);

                const info = document.createElement('div');
                info.className = 'chat-conversation-info';
                const name = document.createElement('div');
                name.className = 'chat-conversation-name';
                name.textContent = thread.title || I18n.t('chat.group');
                info.appendChild(name);

                const preview = document.createElement('div');
                preview.className = 'chat-conversation-preview';
                preview.textContent = thread.body ?? '';
                info.appendChild(preview);

                const time = document.createElement('div');
                time.className = 'chat-conversation-time';
                time.textContent = formatDateTime(thread.created_at);
                info.appendChild(time);

                item.appendChild(info);
                item.addEventListener('click', () => onOpenThread(thread.id));
                list.appendChild(item);
            }
        } catch (error) {
            panel.setStatus(error.message, true);
        }
    }

    return { element: list, reload };
}

export async function openChatPanel(peer = null, threadId = null) {
    if (!panel) {
        panel = new BulkPanel({ id: 'chatPanel', title: I18n.t('chat.title'), showApply: false });
        enableUserTooltips(panel.bodyElement, {
            endpoint: 'api/chat.php?action=user_info&username=',
            titlePrefix: '@',
        });
    }

    panel.open();
    panel.clearStatus();
    panel.bodyElement.textContent = '';

    const content = document.createElement('div');
    content.className = 'chat-layout';
    panel.bodyElement.appendChild(content);

    function showConversations() {
        content.textContent = '';
        const newGroupButton = document.createElement('button');
        newGroupButton.type = 'button';
        newGroupButton.className = 'btn btn-secondary chat-new-group-btn';
        newGroupButton.textContent = I18n.t('chat.new_group');
        newGroupButton.addEventListener('click', showNewGroup);
        content.appendChild(newGroupButton);
        const search = buildSearchBox(user => showThread(user));
        content.appendChild(search);
        const { element, reload } = buildConversationList(content, showThread, showGroupThread);
        content.appendChild(element);
        reload();
    }

    function showThread(peer) {
        content.textContent = '';
        content.appendChild(buildThread(peer, showConversations));
    }

    function showGroupThread(targetThreadId) {
        content.textContent = '';
        content.appendChild(buildGroupThread(targetThreadId, showConversations));
    }

    function showNewGroup() {
        content.textContent = '';
        content.appendChild(buildNewGroupForm(showConversations, showGroupThread));
    }

    if (threadId) {
        showGroupThread(threadId);
    } else if (peer) {
        showThread({ id: peer.id, username: peer.username, avatar_id: peer.avatar_id });
    } else {
        showConversations();
    }
}
