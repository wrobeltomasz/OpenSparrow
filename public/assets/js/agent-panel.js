// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

import { I18n } from './i18n.js';
import { renderAnswer } from './rag-render.js';
import { apiFetch } from './util/api.js';
import { createDrawerToggle } from './util/drawer-toggle.js';
import { downloadBlob } from './export_xlsx.js';

const RAG_API_URL  = 'api/rag.php';
const translate    = (translationKey, translationVariables) => I18n.t(translationKey, translationVariables);

const MAX_CONTEXT_ROWS = 50;
const MAX_CONTEXT_COLS = 12;

function formatTime() {
    return new Date().toTimeString().slice(0, 8);
}

let panelElement, overlayElement, tagsElement, convElement, queryElement, sendButton, stopButton, clearButton;
let contextBarElement, gridOptionElement, fabElement;
let tagsHeaderElement, tagsListElement, tagsLabelElement, tagsChevronElement;
let tagsLoaded = false;
let currentAbortController = null;
let abortedByUser = false;

let lastTurn = null;
let transcript = [];

function buildPanel() {
    overlayElement           = document.createElement('div');
    overlayElement.className = 'ag-overlay';
    overlayElement.id        = 'agOverlay';
    document.body.appendChild(overlayElement);

    panelElement = document.createElement('div');
    panelElement.className = 'ag-panel';
    panelElement.id        = 'agPanel';
    panelElement.setAttribute('role', 'dialog');
    panelElement.setAttribute('aria-label', translate('agent.title'));
    panelElement.setAttribute('aria-modal', 'true');

    const header  = document.createElement('div');
    header.className = 'ag-header';
    const titleElement = document.createElement('span');
    titleElement.className   = 'ag-title';
    titleElement.textContent = translate('agent.title');
    const closeButton  = document.createElement('button');
    closeButton.className  = 'ag-close';
    closeButton.setAttribute('aria-label', translate('agent.close'));
    closeButton.textContent = '×';
    header.appendChild(titleElement);
    header.appendChild(createDrawerToggle(panelElement));
    header.appendChild(closeButton);

    contextBarElement           = document.createElement('div');
    contextBarElement.className = 'ag-context-bar';
    contextBarElement.id        = 'agContextBar';
    contextBarElement.hidden    = true;

    gridOptionElement           = document.createElement('div');
    gridOptionElement.className = 'ag-grid-opt';
    gridOptionElement.id        = 'agGridOpt';
    gridOptionElement.hidden    = true;

    tagsElement           = document.createElement('div');
    tagsElement.className = 'ag-tags collapsed';
    tagsElement.id        = 'agTags';

    tagsHeaderElement = document.createElement('button');
    tagsHeaderElement.type = 'button';
    tagsHeaderElement.className = 'ag-tags-header';

    tagsLabelElement = document.createElement('span');
    tagsLabelElement.className = 'ag-tags-label';

    tagsChevronElement = document.createElement('img');
    tagsChevronElement.className = 'ag-tags-chevron';
    tagsChevronElement.alt = '';

    tagsHeaderElement.appendChild(tagsLabelElement);
    tagsHeaderElement.appendChild(tagsChevronElement);
    tagsHeaderElement.addEventListener('click', toggleTags);

    tagsListElement = document.createElement('div');
    tagsListElement.className = 'ag-tags-list';

    tagsElement.appendChild(tagsHeaderElement);
    tagsElement.appendChild(tagsListElement);
    renderTagsChevron();

    convElement = document.createElement('div');
    convElement.className = 'ag-conversation';
    convElement.id        = 'agConv';
    convElement.setAttribute('role', 'log');
    convElement.setAttribute('aria-live', 'polite');

    const inputArea      = document.createElement('div');
    inputArea.className  = 'ag-input-area';
    queryElement              = document.createElement('textarea');
    queryElement.className    = 'ag-textarea';
    queryElement.id           = 'agQuery';
    queryElement.rows         = 2;
    queryElement.maxLength    = 2000;
    queryElement.placeholder  = translate('agent.placeholder');
    queryElement.setAttribute('aria-label', translate('agent.title'));
    const actions       = document.createElement('div');
    actions.className   = 'ag-actions';
    clearButton            = document.createElement('button');
    clearButton.className  = 'btn btn-secondary ag-clear-btn';
    clearButton.type       = 'button';
    clearButton.textContent = translate('agent.clear');
    sendButton             = document.createElement('button');
    sendButton.className   = 'btn btn-primary ag-send-btn';
    sendButton.type        = 'button';
    sendButton.textContent = translate('agent.send');
    stopButton             = document.createElement('button');
    stopButton.className   = 'btn btn-danger';
    stopButton.type        = 'button';
    stopButton.disabled    = true;
    stopButton.textContent = translate('agent.stop');
    const exportButton = document.createElement('button');
    exportButton.className   = 'btn btn-secondary';
    exportButton.type        = 'button';
    exportButton.textContent = translate('agent.export');
    actions.appendChild(exportButton);
    actions.appendChild(clearButton);
    actions.appendChild(stopButton);
    actions.appendChild(sendButton);
    inputArea.appendChild(queryElement);
    inputArea.appendChild(actions);

    panelElement.appendChild(header);
    panelElement.appendChild(contextBarElement);
    panelElement.appendChild(gridOptionElement);
    panelElement.appendChild(tagsElement);
    panelElement.appendChild(convElement);
    panelElement.appendChild(inputArea);
    document.body.appendChild(panelElement);

    closeButton.addEventListener('click', closePanel);
    overlayElement.addEventListener('click', closePanel);
    sendButton.addEventListener('click', sendQuery);
    stopButton.addEventListener('click', () => { abortedByUser = true; currentAbortController?.abort(); });
    clearButton.addEventListener('click', () => { convElement.innerHTML = ''; lastTurn = null; transcript = []; });
    exportButton.addEventListener('click', exportChat);
    queryElement.addEventListener('keydown', event => {
        if (event.key === 'Enter' && !event.shiftKey) {
            event.preventDefault();
            sendQuery();
        }
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && panelElement.classList.contains('active')) closePanel();
    });
}

function openPanel() {
    panelElement.classList.add('active');
    overlayElement.classList.add('active');
    if (fabElement) fabElement.hidden = true;
    updateContextBar();
    renderGridDataOption();
    if (!tagsLoaded) loadTags();
    queryElement.focus();
}

function closePanel() {
    panelElement.classList.remove('active');
    overlayElement.classList.remove('active');
    if (fabElement) fabElement.hidden = false;
}

function pageTableName() {
    if (typeof window.CURRENT_GRID_TABLE === 'function') {
        const live = window.CURRENT_GRID_TABLE();
        if (live) return live;
    }
    const fromUrl = new URLSearchParams(window.location.search).get('table');
    if (fromUrl) return fromUrl;

    return window.CURRENT_VIEW?.name ?? '';
}

function pageTableDisplayName() {
    const currentTable = pageTableName();
    if (currentTable) {
        const activeLink = document.querySelector('.custom-nav-link.active[data-table]');
        return activeLink?.querySelector('.menu-text')?.textContent.trim() || currentTable;
    }
    return window.CURRENT_VIEW?.display ?? '';
}

function updateContextBar() {
    const displayName = pageTableDisplayName();
    if (!displayName) {
        contextBarElement.hidden = true;
        return;
    }
    contextBarElement.hidden = false;
    contextBarElement.innerHTML = '';
    const icon = document.createElement('img');
    icon.src    = 'assets/icons/grid_on.png';
    icon.alt    = '';
    icon.width  = 14;
    icon.height = 14;
    icon.style.cssText = 'vertical-align:middle; opacity:0.7; flex-shrink:0;';
    const label = document.createElement('span');
    label.textContent = translate('agent.context_table', { table: displayName });
    contextBarElement.appendChild(icon);
    contextBarElement.appendChild(label);
}

function buildFab() {
    if (!window.CHAT_BUBBLE_ENABLED || window.CHAT_ENABLED === false) return;
    fabElement           = document.createElement('button');
    fabElement.id        = 'agFab';
    fabElement.className = 'ag-fab';
    fabElement.type      = 'button';
    fabElement.setAttribute('aria-label', translate('agent.title'));
    const image   = document.createElement('img');
    image.src     = 'assets/icons/material/comment.svg';
    image.alt     = '';
    image.width   = 24;
    image.height  = 24;
    fabElement.appendChild(image);
    fabElement.addEventListener('click', openPanel);
    document.body.appendChild(fabElement);
}

function readGridContext() {
    if (typeof window.CURRENT_GRID_CONTEXT === 'function') {
        try {
            const text = window.CURRENT_GRID_CONTEXT();
            if (text) return text;
        } catch (error) {
            console.error('Grid context provider failed, falling back to DOM:', error);
        }
    }
    return readGridContextFromDom();
}

function readGridContextFromDom() {
    const table = document.querySelector('#grid table, #viewContainer table');
    if (!table) return '';
    const tableName = pageTableName();

    const allThs       = Array.from(table.querySelectorAll('thead th'));
    let   headerElements    = allThs.filter(th => th.dataset.col);
    if (headerElements.length === 0) return '';

    const totalColumns = headerElements.length;
    if (headerElements.length > MAX_CONTEXT_COLS) {
        const idElements   = headerElements.filter(th => th.dataset.col.toLowerCase() === 'id');
        const restElements = headerElements.filter(th => th.dataset.col.toLowerCase() !== 'id');
        headerElements     = idElements.concat(restElements).slice(0, MAX_CONTEXT_COLS);

        headerElements.sort((left, right) => allThs.indexOf(left) - allThs.indexOf(right));
    }

    const headers    = headerElements.map(th => th.dataset.col);
    const columnIndexes = headerElements.map(th => allThs.indexOf(th));

    const allRows = [];

    table.querySelectorAll('tbody tr:not(.vw-group-header):not(.vw-group-subtotal)').forEach(tr => {
        const allTds  = Array.from(tr.querySelectorAll('td'));
        const cells   = columnIndexes.map(columnIndex => (allTds[columnIndex]?.textContent.trim() ?? '').replace(/\s+/g, ' '));
        if (cells.some(cellText => cellText !== '')) allRows.push(cells);
    });

    if (allRows.length === 0) return '';

    const rows        = allRows.slice(0, MAX_CONTEXT_ROWS);
    const hiddenRows  = allRows.length - rows.length;
    const hiddenColumns  = totalColumns - headers.length;

    let text = hiddenRows === 0
        ? `table: ${tableName} — COMPLETE SET: all ${allRows.length} row(s) of this report are`
          + ' included below. No rows are missing, so you MAY count, sum and average over these rows.\n'
        : `table: ${tableName} — CURRENT PAGE ONLY: ${rows.length} of ${allRows.length} row(s) shown.\n`;
    text += headers.join(' | ') + '\n';
    rows.forEach(rowCells => { text += rowCells.join(' | ') + '\n'; });
    if (hiddenRows > 0) {
        text += `...(${hiddenRows} more rows not shown — do not compute totals or counts over the whole set)\n`;
    }
    if (hiddenColumns > 0) text += `...(${hiddenColumns} more columns not shown)\n`;
    return text;
}

async function loadTags() {
    try {
        const result  = await fetch(RAG_API_URL + '?action=tags');
        const data = await result.json();
        renderTags(data.tags ?? []);
        tagsLoaded = true;
    } catch {
        const messageElement        = document.createElement('span');
        messageElement.className    = 'ag-tag-empty';
        messageElement.textContent  = translate('agent.tags_error');
        tagsListElement.innerHTML = '';
        tagsListElement.appendChild(messageElement);
        updateTagsHeader();
    }
}

function renderTags(tags) {
    tagsListElement.innerHTML = '';
    if (tags.length === 0) {
        const messageElement       = document.createElement('span');
        messageElement.className   = 'ag-tag-empty';
        messageElement.textContent = translate('agent.no_tags');
        tagsListElement.appendChild(messageElement);
        updateTagsHeader();
        return;
    }

    tags.forEach(tag => {
        const label     = document.createElement('label');
        label.className = 'ag-tag-item';
        const callback        = document.createElement('input');
        callback.type         = 'checkbox';
        callback.value        = tag;
        callback.addEventListener('change', updateTagsHeader);
        label.appendChild(callback);
        label.appendChild(document.createTextNode(' ' + tag));
        tagsListElement.appendChild(label);
    });
    updateTagsHeader();
}

function selectedTags() {
    return Array.from(tagsElement.querySelectorAll('input[type=checkbox]:checked')).map(callback => callback.value);
}

function updateTagsHeader() {
    const selected = selectedTags().length;
    tagsLabelElement.textContent = selected > 0
        ? translate('agent.tags_selected', { count: selected })
        : translate('agent.tags_label');
}

function renderTagsChevron() {
    const collapsed = tagsElement.classList.contains('collapsed');
    tagsChevronElement.src = collapsed
        ? 'assets/icons/material/unfold_more.svg'
        : 'assets/icons/material/unfold_less.svg';
    tagsHeaderElement.title = collapsed
        ? translate('common.expand')
        : translate('common.collapse');
    tagsHeaderElement.setAttribute('aria-label', tagsHeaderElement.title);
    tagsHeaderElement.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
}

function toggleTags() {
    tagsElement.classList.toggle('collapsed');
    renderTagsChevron();
}

function renderGridDataOption() {
    if (readGridContext() === '') {
        gridOptionElement.hidden    = true;
        gridOptionElement.innerHTML = '';
        return;
    }
    const previousChecked = gridOptionElement.querySelector('#agGridDataCb')?.checked ?? false;
    gridOptionElement.innerHTML = '';
    gridOptionElement.hidden    = false;

    const label     = document.createElement('label');
    label.className = 'ag-tag-item';
    const callback        = document.createElement('input');
    callback.type         = 'checkbox';
    callback.id           = 'agGridDataCb';
    callback.checked      = previousChecked;
    label.appendChild(callback);
    label.appendChild(document.createTextNode(' ' + translate('agent.use_grid_data')));
    gridOptionElement.appendChild(label);
}

function gridDataSelected() {
    return gridOptionElement.querySelector('#agGridDataCb')?.checked ?? false;
}

function appendUserMessage(text) {
    const wrap      = document.createElement('div');
    wrap.className  = 'ag-msg ag-msg-user';
    const bubble    = document.createElement('div');
    bubble.className   = 'ag-msg-bubble';
    bubble.textContent = text;
    const timestamp           = document.createElement('div');
    timestamp.className       = 'ag-msg-time';
    timestamp.textContent     = formatTime();
    wrap.appendChild(bubble);
    wrap.appendChild(timestamp);
    convElement.appendChild(wrap);
    transcript.push({ role: 'user', text, time: timestamp.textContent });
    scrollDown();
    return wrap;
}

function appendThinking() {
    const wrap         = document.createElement('div');
    wrap.className     = 'ag-msg ag-msg-assistant';
    const thinking     = document.createElement('div');
    thinking.className   = 'ag-msg-thinking';
    thinking.textContent = translate('agent.thinking');
    wrap.appendChild(thinking);
    convElement.appendChild(wrap);
    scrollDown();
    return wrap;
}

function appendNotice(text) {
    const wrap     = document.createElement('div');
    wrap.className = 'ag-msg ag-msg-assistant';
    const element       = document.createElement('div');
    element.className   = 'ag-msg-warning';
    element.textContent = text;
    wrap.appendChild(element);
    convElement.appendChild(wrap);
    scrollDown();
}

function replaceWithAnswer(wrap, answer, sources, tagFallback, suggestions) {
    wrap.innerHTML = '';

    if (tagFallback) {
        const warn       = document.createElement('div');
        warn.className   = 'ag-msg-warning';
        warn.textContent = translate('agent.tag_fallback');
        wrap.appendChild(warn);
    }

    const bubble     = document.createElement('div');
    bubble.className = 'ag-msg-bubble';
    bubble.innerHTML = renderAnswer(answer, {
        allowedTables: window.SCHEMA_TABLES,
        linkClass:     'ag-record-link',
        markdown:      true,
    });
    wrap.appendChild(bubble);

    if (sources && sources.length > 0) {
        const sourceRow     = document.createElement('div');
        sourceRow.className = 'ag-msg-sources';
        sources.forEach(source => {
            const chip       = document.createElement('span');
            chip.className   = 'ag-source-chip';
            chip.textContent = source.filename;
            sourceRow.appendChild(chip);
        });
        wrap.appendChild(sourceRow);
    }

    if (suggestions && suggestions.length > 0) {
        const suggRow     = document.createElement('div');
        suggRow.className = 'ag-msg-suggestions';
        suggestions.forEach(suggestion => {
            const chip       = document.createElement('button');
            chip.type        = 'button';
            chip.className   = 'ag-suggestion-chip';
            chip.textContent = suggestion;
            chip.addEventListener('click', () => {
                queryElement.value = suggestion;
                sendQuery();
            });
            suggRow.appendChild(chip);
        });
        wrap.appendChild(suggRow);
    }

    const footer     = document.createElement('div');
    footer.className = 'ag-msg-footer';
    const timestamp       = document.createElement('div');
    timestamp.className   = 'ag-msg-time';
    timestamp.textContent = formatTime();
    const copyButton = document.createElement('button');
    copyButton.className   = 'btn btn-xs btn-secondary';
    copyButton.type        = 'button';
    copyButton.textContent = translate('agent.copy');
    copyButton.addEventListener('click', () => {
        navigator.clipboard.writeText(answer).catch(() => {});
    });
    footer.appendChild(timestamp);
    footer.appendChild(copyButton);
    wrap.appendChild(footer);

    transcript.push({ role: 'assistant', text: answer, time: timestamp.textContent });

    scrollDown();
}

function replaceWithError(wrap, message) {
    wrap.innerHTML = '';
    const element       = document.createElement('div');
    element.className   = 'ag-msg-error';
    element.textContent = I18n.t('agent.error_prefix', { msg: message });
    wrap.appendChild(element);
    scrollDown();
}

function scrollDown() {
    convElement.scrollTop = convElement.scrollHeight;
}

function exportChat() {
    if (transcript.length === 0) return;

    const now = new Date();
    const pad = number => String(number).padStart(2, '0');
    const stamp = now.getFullYear() + '-' + pad(now.getMonth() + 1) + '-' + pad(now.getDate())
        + '_' + pad(now.getHours()) + '-' + pad(now.getMinutes());

    const lines = ['OpenSparrow AI chat — exported ' + now.toLocaleString(), '='.repeat(40), ''];
    transcript.forEach(entry => {
        const role = entry.role === 'user' ? 'You' : 'Assistant';
        lines.push('[' + entry.time + '] ' + role + ':');
        lines.push(entry.text);
        lines.push('');
    });

    downloadBlob(new Blob([lines.join('\n')], { type: 'text/plain;charset=utf-8' }), 'ai-chat-' + stamp + '.txt');
}

async function consumeStream(body, handlers) {
    const reader    = body.getReader();
    const decoder   = new TextDecoder();
    let lineBuffer = '';

    for (;;) {
        const { done, value } = await reader.read();
        if (done) break;
        lineBuffer += decoder.decode(value, { stream: true });

        let newlineIndex;
        while ((newlineIndex = lineBuffer.indexOf('\n')) !== -1) {
            const line = lineBuffer.slice(0, newlineIndex).trim();
            lineBuffer = lineBuffer.slice(newlineIndex + 1);
            if (line === '') continue;
            let event;
            try {
                event = JSON.parse(line);
            } catch {
                continue;
            }
            if (event.t === 'delta') {
                handlers.onDelta(event.v ?? '');
            } else if (event.t === 'meta') {
                if (handlers.onMeta) handlers.onMeta(event);
            } else if (event.t === 'done') {
                handlers.onDone(event);
            } else if (event.t === 'error') {
                handlers.onError(event.message ?? 'The assistant failed to answer. Please try again.');
            }
        }
    }
}

async function sendQuery() {
    const query = queryElement.value.trim();
    if (!query) return;

    const tags        = selectedTags();
    const includeGrid = gridDataSelected();

    if (tags.length === 0 && !includeGrid
        && !window.RAG_CHAT_CONTEXT_ENABLED && !window.RAG_COMMENTS_CONTEXT_ENABLED
        && !window.RAG_GROUP_CHAT_CONTEXT_ENABLED) {
        appendNotice(translate('agent.select_one'));
        return;
    }

    currentAbortController = new AbortController();
    abortedByUser          = false;
    sendButton.disabled       = true;
    stopButton.disabled       = false;
    queryElement.disabled       = true;
    appendUserMessage(query);
    queryElement.value = '';
    const thinkWrap = appendThinking();

    try {
        const result  = await apiFetch(RAG_API_URL + '?action=query', {
            method:  'POST',
            body: {
                query, tags,
                stream: true,
                page_context: includeGrid ? readGridContext() : '',
                table: includeGrid ? pageTableName() : '',
                language: document.documentElement.lang || '',
                history: lastTurn
                    ? [
                        { role: 'user',      content: lastTurn.query },
                        { role: 'assistant', content: lastTurn.answer },
                    ]
                    : [],
            },
            signal: currentAbortController.signal,
        });

        const contentType = result.headers.get('Content-Type') ?? '';
        if (!result.body || !contentType.includes('ndjson')) {
            const data = await result.json().catch(() => null);
            if (result.ok && data && !data.error) {
                replaceWithAnswer(thinkWrap, data.answer, data.sources ?? [], data.tag_fallback ?? false, data.suggestions ?? []);

                const answer = String(data.answer ?? '').trim();
                lastTurn = (answer === '' || data.no_answer) ? null : { query, answer };
            } else {
                replaceWithError(thinkWrap, data?.error ?? 'Request failed.');
            }
            return;
        }

        const streamMeta = { sources: [], tagFallback: false };

        await consumeStream(result.body, {
            onMeta: event => {
                streamMeta.sources     = event.sources ?? [];
                streamMeta.tagFallback = event.tag_fallback ?? false;
            },
            onDelta: deltaText => {
                const bubble = thinkWrap.querySelector('.ag-msg-thinking');
                if (bubble) {
                    bubble.classList.remove('ag-msg-thinking');
                    bubble.classList.add('ag-msg-bubble');
                    bubble.textContent = '';
                }
                const target = thinkWrap.querySelector('.ag-msg-bubble');
                if (target) target.textContent += deltaText;
                scrollDown();
            },
            onDone: data => {
                replaceWithAnswer(thinkWrap, data.answer, streamMeta.sources, streamMeta.tagFallback, data.suggestions ?? []);

                const answer = String(data.answer ?? '').trim();
                lastTurn = (answer === '' || data.no_answer) ? null : { query, answer };
            },
            onError: message => replaceWithError(thinkWrap, message),
        });
    } catch (error) {
        if (error.name === 'AbortError') {
            if (abortedByUser) {
                replaceWithError(thinkWrap, 'Query cancelled.');
            } else {
                replaceWithError(thinkWrap, 'The request timed out. The AI model may be busy — please try again.');
            }
        } else {
            replaceWithError(thinkWrap, error.message || 'Network error.');
        }
    } finally {
        currentAbortController = null;
        sendButton.disabled       = false;
        stopButton.disabled       = true;
        queryElement.disabled       = false;
        queryElement.focus();
    }
}

document.addEventListener('DOMContentLoaded', async () => {
    await I18n.load();
    buildPanel();
    buildFab();
    document.getElementById('openAgentBtn')?.addEventListener('click', () => {
        document.getElementById('userAvatarMenu')?.classList.remove('open');
        document.getElementById('userAvatarBtn')?.setAttribute('aria-expanded', 'false');
        openPanel();
    });
});
