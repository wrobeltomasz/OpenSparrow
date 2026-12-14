// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

import { formatDisplayValue } from './format-value.js';

const TOOLTIP_ID = 'record-tooltip';
const TOOLTIP_STYLE = 'position:absolute;display:none;background:var(--panel);border:1px solid var(--border);'
    + 'padding:12px;border-radius:6px;box-shadow:0 5px 15px rgba(0,0,0,0.2);font-size:13px;'
    + 'z-index:10000;pointer-events:none;min-width:220px;max-width:340px;max-height:400px;'
    + 'overflow-y:auto;color:var(--text);';

export function getRecordTooltip() {
    let element = document.getElementById(TOOLTIP_ID);
    if (!element) {
        element = document.createElement('div');
        element.id = TOOLTIP_ID;
        element.style.cssText = TOOLTIP_STYLE;
        element.addEventListener('mouseenter', () => clearTimeout(hideTimer));
        element.addEventListener('mouseleave', () => {
            clearTimeout(hideTimer);
            element.style.display = 'none';
        });
        document.body.appendChild(element);
    }
    return element;
}

export function rowsFromRecord(rowData = {}, columns = {}) {
    const rows = [];

    const seen = new Set();
    const keys = [];
    for (const k of Object.keys(columns)) { keys.push(k); seen.add(k); }
    for (const k of Object.keys(rowData)) {
        if (k.endsWith('__display')) continue;
        if (!seen.has(k)) keys.push(k);
    }
    for (const key of keys) {
        if (key === 'id') continue;
        if (key.endsWith('__display')) continue;
        const value = rowData[key + '__display'] ?? rowData[key];
        if (value === null || value === undefined || value === '') continue;
        const columnConfig = columns[key] || {};
        const label = columnConfig.display_name || key;
        const color = (columnConfig.type || '').toLowerCase() === 'enum'
            ? (columnConfig.enum_colors?.[String(value)] ?? null)
            : null;
        rows.push({ label, value: formatDisplayValue(value, columnConfig), color });
    }
    return rows;
}

let showTimer = null;
let showToken = 0;
let hideTimer = null;

export function currentShowToken() {
    return showToken;
}

function renderTooltipNow(anchor, { title, rows, chat } = {}) {
    const element = getRecordTooltip();
    clearTimeout(hideTimer);
    element.innerHTML = '';

    if (title !== undefined && title !== null && title !== '') {
        const header = document.createElement('div');
        header.style.cssText = 'font-weight:bold;font-size:14px;margin-bottom:8px;'
            + 'border-bottom:1px solid var(--border-light);padding-bottom:5px;'
            + 'display:flex;align-items:center;justify-content:space-between;gap:8px;';
        const titleSpan = document.createElement('span');
        titleSpan.textContent = String(title);
        header.appendChild(titleSpan);

        if (chat && typeof chat.onClick === 'function') {
            const chatButton = document.createElement('button');
            chatButton.type = 'button';
            chatButton.className = 'os-chat-tip-btn';
            chatButton.setAttribute('aria-label', chat.label ?? '');
            chatButton.title = chat.label ?? '';
            const chatIcon = document.createElement('img');
            chatIcon.src = 'assets/icons/material/chat.svg';
            chatIcon.alt = '';
            chatButton.appendChild(chatIcon);
            chatButton.addEventListener('click', chat.onClick);
            header.appendChild(chatButton);
        }

        element.appendChild(header);
    }

    (rows || []).forEach(row => {
        const rowDiv = document.createElement('div');
        rowDiv.style.marginBottom = '4px';

        const strong = document.createElement('strong');
        strong.style.color = 'var(--muted)';
        strong.textContent = row.label + ': ';
        rowDiv.appendChild(strong);

        if (row.color) {
            const swatch = document.createElement('span');
            swatch.style.cssText = 'display:inline-block;width:10px;height:10px;border-radius:2px;'
                + `background:${row.color};margin-right:4px;vertical-align:middle;`;
            rowDiv.appendChild(swatch);
        }

        const spanValue = document.createElement('span');
        spanValue.style.color = 'var(--text)';
        spanValue.textContent = String(row.value);
        rowDiv.appendChild(spanValue);

        element.appendChild(rowDiv);
    });

    element.style.pointerEvents = chat ? 'auto' : 'none';
    element.style.display = 'block';

    const rect = anchor.getBoundingClientRect();
    let topPosition = rect.bottom + window.scrollY + 5;
    if (topPosition + element.offsetHeight > window.innerHeight + window.scrollY) {
        topPosition = rect.top + window.scrollY - element.offsetHeight - 5;
    }
    element.style.left = (rect.left + window.scrollX) + 'px';
    element.style.top = topPosition + 'px';
}

export function showRecordTooltip(anchor, model = {}, delay = 1000) {
    anchor.classList.add('os-tip');
    clearTimeout(showTimer);
    const token = ++showToken;
    showTimer = setTimeout(() => {
        if (token !== showToken) return;
        renderTooltipNow(anchor, model);
    }, delay);
    return token;
}

export function hideRecordTooltip(unlessSupersededBy = null) {
    if (typeof unlessSupersededBy !== 'number' || unlessSupersededBy === showToken) {
        clearTimeout(showTimer);
        showTimer = null;
    }
    const element = document.getElementById(TOOLTIP_ID);
    if (!element) return;
    if (element.style.pointerEvents === 'auto') {
        clearTimeout(hideTimer);
        hideTimer = setTimeout(() => {
            element.style.display = 'none';
        }, 150);
    } else {
        element.style.display = 'none';
    }
}
