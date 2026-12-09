// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

import { apiFetch } from '../../assets/js/util/api.js';
import { showStatusPill } from './app.js';
import { createPageHeader, buildSectionCard, el, mkTable, mkThead, td } from './ui.js';

const WRITE_VERBS = ['INSERT', 'UPDATE', 'DELETE', 'MERGE', 'WITH'];
const MAX_ROWS = 500;

export async function renderSqlEditorPage(context) {
    const { workspaceEl: workspaceElement } = context;
    workspaceElement.innerHTML = '<h3>Loading SQL Editor...</h3>';

    let setting;
    try {
        const response = await apiFetch('api.php?action=sql_editor_setting');
        setting = await response.json();
    } catch (error) {
        workspaceElement.innerHTML = '<h3 style="color:var(--error);">Error loading the SQL Editor. Check server logs.</h3>';
        return;
    }

    workspaceElement.innerHTML = '';

    const wrap = el('div', 'admin-page');
    workspaceElement.appendChild(wrap);

    wrap.appendChild(createPageHeader(
        'SQL Editor',
        'Run a single SQL statement against the database. Only SELECT, WITH, INSERT, UPDATE, DELETE, MERGE, '
        + 'VALUES, TABLE, EXPLAIN and SHOW are allowed - no DDL (CREATE/ALTER/DROP). EXPLAIN ANALYZE is not allowed. '
        + 'Disabled by default.'
    ));

    const { card: settingsCard, body: settingsBody } = buildSectionCard(
        'SQL Editor Status',
        'Controlled by the SQL_EDITOR_ENABLED environment variable. Every executed statement is written to the audit log.'
    );
    wrap.appendChild(settingsCard);

    const statusRow = el('div');
    statusRow.style.cssText = 'display:flex; align-items:center; gap:10px; margin-bottom:10px;';

    const statusBadge = el('span', 'adm-badge', setting.enabled ? 'Enabled' : 'Disabled');
    statusBadge.classList.add(setting.enabled ? 'adm-badge-ok' : 'adm-badge-muted');
    statusRow.appendChild(statusBadge);

    const statusNote = el('p', 'admin-page-desc', setting.enabled
        ? 'The SQL Editor is enabled for this deployment.'
        : 'The SQL Editor is disabled. Set SQL_EDITOR_ENABLED=true to enable it, then reload this page.');

    settingsBody.appendChild(statusRow);
    settingsBody.appendChild(statusNote);

    const { card: editorCard, body: editorBody } = buildSectionCard(
        'Run Statement',
        'Write one statement. Writes (INSERT/UPDATE/DELETE/MERGE/WITH) require the confirmation checkbox below.'
    );
    wrap.appendChild(editorCard);

    const textarea = document.createElement('textarea');
    textarea.className = 'adm-input';
    textarea.rows = 6;
    textarea.style.cssText = 'width:100%; font-family:var(--font-mono); font-size:13px; resize:vertical;';
    textarea.placeholder = 'SELECT * FROM ... LIMIT 50;';
    editorBody.appendChild(textarea);

    const confirmRow = el('label');
    confirmRow.style.cssText = 'display:flex; align-items:center; gap:10px; cursor:pointer; margin:14px 0;';

    const confirmWrite = document.createElement('input');
    confirmWrite.type = 'checkbox';
    confirmWrite.style.cssText = 'width:16px; height:16px; cursor:pointer;';

    confirmRow.appendChild(confirmWrite);
    confirmRow.appendChild(document.createTextNode('I understand this is a write (INSERT/UPDATE/DELETE/MERGE/WITH).'));
    editorBody.appendChild(confirmRow);

    const actions = el('div');
    actions.style.cssText = 'display:flex; align-items:center; gap:10px;';

    const runButton = el('button', 'btn btn-primary', 'Run');
    const runPill = el('span');
    actions.appendChild(runButton);
    actions.appendChild(runPill);
    editorBody.appendChild(actions);

    const resultHost = el('div');
    editorBody.appendChild(resultHost);

    if (!setting.enabled) {
        textarea.disabled = true;
        confirmWrite.disabled = true;
        runButton.disabled = true;
    }

    runButton.addEventListener('click', async () => {
        const sql = textarea.value.trim();
        if (!sql) {
            showStatusPill(runPill, 'Enter a SQL statement.', 'error');
            return;
        }
        if (containsExplainAnalyze(sql)) {
            showStatusPill(runPill, 'EXPLAIN ANALYZE is not allowed.', 'error');
            return;
        }
        if (WRITE_VERBS.includes(firstKeyword(sql)) && !confirmWrite.checked) {
            showStatusPill(runPill, 'Tick the write confirmation checkbox to run a write statement.', 'error');
            return;
        }

        runButton.disabled = true;
        resultHost.innerHTML = '<p>Running...</p>';
        try {
            const response = await apiFetch('api.php?action=sql_run', {
                method: 'POST',
                body: JSON.stringify({ sql, confirm_write: confirmWrite.checked }),
            });
            const result = await response.json();
            if (!response.ok || result.status !== 'success') {
                resultHost.innerHTML = '';
                const errorLine = el('p', '', result.error || 'Query failed. Check server logs.');
                errorLine.style.color = 'var(--error)';
                resultHost.appendChild(errorLine);
                showStatusPill(runPill, 'Query failed', 'error');
                runButton.disabled = false;
                return;
            }
            renderResult(resultHost, result);
            showStatusPill(runPill, 'Query finished', 'success');
        } catch (error) {
            resultHost.innerHTML = '';
            const errorLine = el('p', '', 'Request failed.');
            errorLine.style.color = 'var(--error)';
            resultHost.appendChild(errorLine);
            showStatusPill(runPill, 'Request failed', 'error');
        }
        runButton.disabled = false;
    });
}

function firstKeyword(sql) {
    const cleaned = sql
        .replace(/^\s+/, '')
        .replace(/^(?:--[^\n]*(?:\n|$)\s*|\/\*[\s\S]*?\*\/\s*)*/, '');
    const match = cleaned.match(/^[A-Za-z]+/);
    return match ? match[0].toUpperCase() : '';
}

function containsExplainAnalyze(sql) {
    if (firstKeyword(sql) !== 'EXPLAIN') return false;

    const cleaned = sql
        .replace(/^\s+/, '')
        .replace(/^(?:--[^\n]*(?:\n|$)\s*|\/\*[\s\S]*?\*\/\s*)*/, '');
    const options = cleaned.match(/^EXPLAIN\s*\(([^)]*)\)/i);
    if (options) return /\bANALYZE\b/i.test(options[1]);

    return /^EXPLAIN\s+(?:(?:VERBOSE|ANALYZE)\s+)*ANALYZE\b/i.test(cleaned);
}

function renderResult(host, result) {
    host.innerHTML = '';

    if (typeof result.affected === 'number') {
        host.appendChild(el('p', 'admin-page-desc', `${result.affected} row(s) affected.`));
        return;
    }

    const columns = result.columns || [];
    const rows = result.rows || [];

    if (columns.length === 0) {
        host.appendChild(el('p', 'admin-page-desc', 'Statement completed.'));
        return;
    }

    const table = mkTable();
    mkThead(table, columns);
    const tbody = table.createTBody();
    rows.forEach(row => {
        const tr = tbody.insertRow();
        columns.forEach(column => tr.appendChild(td(cellValue(row[column]))));
    });
    host.appendChild(table);

    if (rows.length === 0) {
        host.appendChild(el('p', 'admin-page-desc', 'No rows returned.'));
    }
    if (result.truncated) {
        host.appendChild(el('p', 'admin-page-desc', `Showing the first ${MAX_ROWS} rows.`));
    }
}

function cellValue(value) {
    if (value === null || value === undefined) return null;
    if (typeof value === 'object') return JSON.stringify(value);
    return String(value);
}
