// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

import { apiFetch } from '../../assets/js/util/api.js';
import { showStatusPill } from './app.js';
import { buildSectionCard, el } from './ui.js';

export async function renderAuditEditor(context) {
    const { workspaceEl: workspaceElement } = context;
    const content = document.createElement('div');
    workspaceElement.appendChild(content);
    content.innerHTML = '<h3>Loading audit settings...</h3>';

    content._renderId = (content._renderId || 0) + 1;
    const myId = content._renderId;

    let data;
    try {
        const response = await apiFetch('api.php?action=get_snapshot_setting');
        data = await response.json();
    } catch (error) {
        if (content._renderId !== myId) return;
        content.innerHTML = '<h3 style="color:var(--error);">Error loading audit settings. Check server logs.</h3>';
        return;
    }

    if (content._renderId !== myId) return;

    const lockedByEnvironment = data.locked_by_env ?? false;
    let enabled = data.enabled ?? false;
    const tableExists = data.table_exists ?? false;
    const snapshotCount = data.snapshot_count;

    content.innerHTML = '';

    const wrap = document.createElement('div');
    wrap.className = 'admin-page';
    content.appendChild(wrap);

    const grid = document.createElement('div');
    grid.style.cssText = 'display:grid; gap:10px; margin-bottom:24px;';

    const buildCard = (borderColor, titleColor, prefix, title, message) => {
        const wrapper = document.createElement('div');
        wrapper.style.cssText = `padding:12px 16px; border-left:4px solid ${borderColor}; background:white; box-shadow:0 1px 3px rgba(0,0,0,.08); border-radius:4px;`;

        const strong = document.createElement('strong');
        strong.style.cssText = `display:block; margin-bottom:4px; color:${titleColor};`;
        strong.textContent = `${prefix} ${title}`;

        const span = document.createElement('span');
        span.style.color = 'var(--muted)';
        span.textContent = message;

        wrapper.append(strong, span);
        return wrapper;
    };

    const statusCard = (title, isOk, message) => buildCard(
        isOk ? 'var(--ok)' : 'var(--error)',
        isOk ? 'var(--ok)' : 'var(--error)',
        isOk ? '[OK]' : '[FAIL]',
        title,
        message
    );

    const informationCard = (title, message) => buildCard('var(--accent)', 'var(--text)', '[INFO]', title, message);

    grid.appendChild(statusCard(
        'spw_record_snapshots table',
        tableExists,
        tableExists
            ? `Table exists. ${snapshotCount !== null ? `Stored snapshots: <strong>${snapshotCount}</strong>.` : ''}`
            : 'Table not found. Run <strong>Initialize System Tables</strong> in System Health first.'
    ));

    if (lockedByEnvironment) {
        grid.appendChild(informationCard(
            'Controlled by environment variable',
            'The <code>RECORD_SNAPSHOTS_ENABLED</code> env var is set — the toggle below is read-only. Remove the env var to control this setting from the admin panel.'
        ));
    }

    wrap.appendChild(grid);

    const toggleSection = document.createElement('div');
    toggleSection.className = 'adm-sec-card';

    const toggleBody = document.createElement('div');
    toggleBody.className = 'adm-sec-body';
    toggleSection.appendChild(toggleBody);

    const toggleRow = document.createElement('div');
    toggleRow.style.cssText = 'display:flex; align-items:center; justify-content:space-between; gap:16px;';

    const labelGroup = document.createElement('div');
    const labelTitle = document.createElement('strong');
    labelTitle.style.cssText = 'display:block;  margin-bottom:4px;';
    labelTitle.textContent = 'Record Snapshots';
    const labelDescription = document.createElement('span');
    labelDescription.style.cssText = 'color:var(--muted); ';
    labelDescription.textContent = 'Capture full record state on every write operation and store it in spw_record_snapshots.';
    labelGroup.appendChild(labelTitle);
    labelGroup.appendChild(labelDescription);

    const switchLabel = document.createElement('label');
    switchLabel.style.cssText = 'position:relative; display:inline-block; width:48px; height:26px; flex-shrink:0;';

    const switchInput = document.createElement('input');
    switchInput.type = 'checkbox';
    switchInput.checked = enabled;
    switchInput.disabled = lockedByEnvironment || !tableExists;
    switchInput.style.cssText = 'opacity:0; width:0; height:0; position:absolute;';

    const switchSlider = document.createElement('span');
    switchSlider.style.cssText = `
        position:absolute; cursor:${lockedByEnvironment || !tableExists ? 'not-allowed' : 'pointer'};
        top:0; left:0; right:0; bottom:0;
        background:${enabled ? 'var(--accent)' : 'var(--border)'};
        border-radius:26px; transition:background .2s;
    `;
    const switchKnob = document.createElement('span');
    switchKnob.style.cssText = `
        position:absolute; height:20px; width:20px;
        left:${enabled ? '24px' : '3px'}; bottom:3px;
        background:white; border-radius:50%; transition:left .2s;
        box-shadow:0 1px 3px rgba(0,0,0,.2);
    `;
    switchSlider.appendChild(switchKnob);
    switchLabel.appendChild(switchInput);
    switchLabel.appendChild(switchSlider);

    const pillAnchor = document.createElement('span');

    switchInput.addEventListener('change', async () => {
        const newValue = switchInput.checked;
        switchInput.disabled = true;
        try {
            const response = await apiFetch('api.php?action=set_snapshot_setting', {
                method: 'POST',
                body: JSON.stringify({ enabled: newValue }),
            });
            const result = await response.json();
            if (result.status === 'success') {
                enabled = newValue;
                switchSlider.style.background = newValue ? 'var(--accent)' : 'var(--border)';
                switchKnob.style.left = newValue ? '24px' : '3px';
                showStatusPill(pillAnchor, newValue ? 'Snapshots enabled' : 'Snapshots disabled', 'success');
            } else {
                switchInput.checked = !newValue;
                showStatusPill(pillAnchor, result.error || 'Error saving setting', 'error');
            }
        } catch (error) {
            switchInput.checked = !newValue;
            showStatusPill(pillAnchor, 'Request failed', 'error');
        }
        switchInput.disabled = lockedByEnvironment || !tableExists;
    });

    toggleRow.appendChild(labelGroup);
    toggleRow.appendChild(switchLabel);
    toggleBody.appendChild(toggleRow);
    toggleBody.appendChild(pillAnchor);
    wrap.appendChild(toggleSection);

    const schemaSection = document.createElement('div');
    schemaSection.className = 'adm-sec-card';
    schemaSection.innerHTML = `
        <div class="adm-sec-hdr adm-sec-hdr--block">
            <h3>Table: spw_record_snapshots</h3>
        </div>
        <div class="adm-sec-body">
            <div style="overflow-x:auto">
            <table class="adm-tbl">
                <thead>
                    <tr>
                        <th class="adm-th">Column</th>
                        <th class="adm-th">Type</th>
                        <th class="adm-th">Description</th>
                    </tr>
                </thead>
                <tbody>
                    <tr><td class="adm-td">id</td><td class="adm-td">serial</td><td class="adm-td">Primary key</td></tr>
                    <tr><td class="adm-td">log_id</td><td class="adm-td">int4</td><td class="adm-td">FK to spw_users_log.id (CASCADE DELETE)</td></tr>
                    <tr><td class="adm-td">table_name</td><td class="adm-td">varchar(100)</td><td class="adm-td">Name of the affected table</td></tr>
                    <tr><td class="adm-td">record_id</td><td class="adm-td">int4</td><td class="adm-td">PK of the affected record</td></tr>
                    <tr><td class="adm-td">snapshot</td><td class="adm-td">jsonb</td><td class="adm-td">Full record as JSON (row_to_json)</td></tr>
                    <tr><td class="adm-td">created_at</td><td class="adm-td">timestamp</td><td class="adm-td">When the snapshot was saved</td></tr>
                </tbody>
            </table>
            </div>
        </div>
    `;
    wrap.appendChild(schemaSection);

    renderRetentionSection(wrap);
}

const MAX_RETENTION_DAYS = 3650;

async function renderRetentionSection(wrap) {
    let retention;
    try {
        const response = await apiFetch('api.php?action=get_retention_setting');
        retention = await response.json();
    } catch (error) {
        return;
    }

    const { card: settingsCard, body: settingsBody } = buildSectionCard(
        'Audit & Snapshot Retention',
        'Automatic expiry applied by the notifications cron. Set 0 to keep rows forever.'
    );
    wrap.appendChild(settingsCard);

    const buildField = (inputId, labelText, value, noteText) => {
        const row = el('div');
        row.style.cssText = 'display:flex; align-items:center; gap:8px; margin-bottom:6px; flex-wrap:wrap;';
        const label = el('label', 'adm-field-label', labelText);
        label.htmlFor = inputId;
        const input = document.createElement('input');
        input.type = 'number';
        input.id = inputId;
        input.min = '0';
        input.max = String(MAX_RETENTION_DAYS);
        input.className = 'adm-input w-80';
        input.value = String(value ?? 0);
        row.append(label, input, el('span', '', 'days'));
        const note = el('p', 'admin-page-desc', noteText);
        return { row, input, note };
    };

    const auditField = buildField(
        'auditLogRetentionDays',
        'Audit log (spw_users_log)',
        retention.audit_log_retention_days,
        'Deleting audit rows also removes the record snapshots linked to them (CASCADE).'
    );
    const snapshotField = buildField(
        'recordSnapshotRetentionDays',
        'Record snapshots (spw_record_snapshots)',
        retention.record_snapshot_retention_days,
        'Only matters when shorter than the audit retention — longer snapshots are removed with their audit row.'
    );

    settingsBody.appendChild(auditField.row);
    settingsBody.appendChild(auditField.note);
    settingsBody.appendChild(snapshotField.row);
    settingsBody.appendChild(snapshotField.note);

    const counts = el('p', 'admin-page-desc', '');
    settingsBody.appendChild(counts);
    const auditCount = Number.isInteger(retention.audit_log_count) ? retention.audit_log_count : null;
    const snapshotCount = Number.isInteger(retention.record_snapshot_count) ? retention.record_snapshot_count : null;
    counts.textContent = (auditCount === null ? '' : `Audit rows: ${auditCount}. `)
        + (snapshotCount === null ? '' : `Snapshots: ${snapshotCount}.`);

    const saveRow = el('div');
    saveRow.style.cssText = 'display:flex; align-items:center; gap:10px; margin-top:14px;';
    const saveButton = el('button', 'btn btn-primary', 'Save');
    const savePill = el('span');
    saveRow.append(saveButton, savePill);
    settingsBody.appendChild(saveRow);

    saveButton.addEventListener('click', async () => {
        const auditLog = parseInt(auditField.input.value, 10);
        const snapshots = parseInt(snapshotField.input.value, 10);
        if (!Number.isFinite(auditLog) || auditLog < 0 || auditLog > MAX_RETENTION_DAYS
            || !Number.isFinite(snapshots) || snapshots < 0 || snapshots > MAX_RETENTION_DAYS) {
            showStatusPill(savePill, `Retention must be 0-${MAX_RETENTION_DAYS} days.`, 'error');
            return;
        }
        saveButton.disabled = true;
        try {
            const response = await apiFetch('api.php?action=set_retention_setting', {
                method: 'POST',
                body: JSON.stringify({
                    audit_log_retention_days: auditLog,
                    record_snapshot_retention_days: snapshots,
                }),
            });
            const result = await response.json();
            if (result.status === 'success') {
                showStatusPill(savePill, 'Retention saved.', 'success');
            } else {
                showStatusPill(savePill, result.error || 'Error saving retention.', 'error');
            }
        } catch (error) {
            showStatusPill(savePill, 'Request failed', 'error');
        }
        saveButton.disabled = false;
    });

    const { card: purgeCard, body: purgeBody } = buildSectionCard(
        'Clean Up Now',
        'Delete rows older than the chosen number of days without waiting for the cron.'
    );
    wrap.appendChild(purgeCard);

    const buildPurge = (inputId, labelText, action) => {
        const row = el('div');
        row.style.cssText = 'display:flex; align-items:center; gap:8px; margin-bottom:12px; flex-wrap:wrap;';
        const input = document.createElement('input');
        input.type = 'number';
        input.id = inputId;
        input.min = '1';
        input.max = String(MAX_RETENTION_DAYS);
        input.value = '30';
        input.className = 'adm-input w-80';
        const inputLabel = el('label', 'adm-field-label', 'older than');
        inputLabel.htmlFor = inputId;
        const button = el('button', 'btn btn-danger', labelText);
        const pill = el('span');
        row.append(button, inputLabel, input, el('span', '', 'days'), pill);
        button.addEventListener('click', async () => {
            const days = parseInt(input.value, 10);
            if (!Number.isFinite(days) || days < 1 || days > MAX_RETENTION_DAYS) {
                showStatusPill(pill, `Enter a valid number of days (1-${MAX_RETENTION_DAYS}).`, 'error');
                return;
            }
            if (!confirm(`Delete ${labelText.toLowerCase()} older than ${days} day(s)? This cannot be undone.`)) return;
            button.disabled = true;
            try {
                const response = await apiFetch(`api.php?action=${action}`, {
                    method: 'POST',
                    body: JSON.stringify({ days }),
                });
                const result = await response.json();
                if (result.status === 'success') {
                    showStatusPill(pill, `Deleted ${result.deleted ?? 0} row(s).`, 'success');
                } else {
                    showStatusPill(pill, result.error || 'Purge failed.', 'error');
                }
            } catch (error) {
                showStatusPill(pill, 'Request failed', 'error');
            }
            button.disabled = false;
        });
        return row;
    };

    purgeBody.appendChild(buildPurge('auditPurgeDays', 'Purge audit log', 'audit_purge_log'));
    purgeBody.appendChild(buildPurge('snapshotPurgeDays', 'Purge snapshots', 'snapshot_purge_log'));
}
