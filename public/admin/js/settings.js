// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

import { apiFetch } from '../../assets/js/util/api.js';
import { showStatusPill } from './app.js';
import { createPageHeader, buildInnerTabs, buildSectionCard, el } from './ui.js';
import { renderDatabaseSection } from './database.js';
import { renderAuditEditor } from './audit.js';

function readFileAsDataUrl(file) {
    return new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload  = () => resolve(reader.result);
        reader.onerror = () => reject(reader.error);
        reader.readAsDataURL(file);
    });
}

export async function renderSettingsPage(context) {
    const { workspaceEl: workspaceElement } = context;
    workspaceElement.innerHTML = '<h3>Loading settings…</h3>';

    let data, bubbleData, logoData, twoFactorData;
    try {
        const [langResult, bubbleResult, logoResult, twoFactorResult] = await Promise.all([
            apiFetch('api.php?action=get_language_setting'),
            apiFetch('api.php?action=get_chat_bubble_setting'),
            apiFetch('api.php?action=get_logo_setting'),
            apiFetch('api.php?action=get_two_factor_setting'),
        ]);
        if (!langResult.ok) throw new Error('HTTP ' + langResult.status);
        data           = await langResult.json();
        bubbleData     = bubbleResult.ok ? await bubbleResult.json() : { chat_bubble_enabled: false };
        logoData       = logoResult.ok ? await logoResult.json() : { logo_path: null };
        twoFactorData  = twoFactorResult.ok ? await twoFactorResult.json() : { two_factor_enabled: false };
    } catch (error) {
        workspaceElement.innerHTML = '<h3 style="color:var(--error);">Error loading settings. Check server logs.</h3>';
        return;
    }

    workspaceElement.innerHTML = '';

    const wrap = document.createElement('div');
    wrap.className = 'admin-page';
    workspaceElement.appendChild(wrap);

    wrap.appendChild(createPageHeader('Application Settings'));

    const [languagePanel, chatBubblePanel, loginSecurityPanel, brandingPanel, databasePanel, auditPanel, developerPanel] = buildInnerTabs(wrap, [
        { label: 'Language', icon: 'material/translate.svg' },
        { label: 'Chat Bubble', icon: 'material/comment.svg' },
        { label: 'Login Security', icon: 'material/shield.svg' },
        { label: 'Branding', icon: 'material/image.svg' },
        { label: 'Database', icon: 'material/database.svg' },
        { label: 'Audit & Snapshots', icon: 'material/fact_check.svg' },
        { label: 'Developer', icon: 'material/bug_report.svg' },
    ], [
        'Set the site-wide default language for all users. Language files live in languages/*.json.',
        'Show a floating chat button in the bottom-right corner of every app page to open the AI assistant.',
        'Require a one-time email code (valid for 60 seconds) after the password at login, for every account with a contact email set.',
        'Replace the default OpenSparrow logo in the frontend header and set the application name shown on the login page.',
        'PostgreSQL connection settings: host, port, database name, credentials and the system schema for spw_* tables.',
        'Capture a full JSONB snapshot of every written record to spw_record_snapshots, linked to the audit log.',
        'Frontend debugging helpers that apply to the current browser only.',
    ]);

    renderDatabaseSection(databasePanel);
    renderAuditEditor({ workspaceEl: auditPanel });

    const card = document.createElement('div');
    card.style.cssText = 'padding:20px; background:white; border:1px solid var(--border); border-radius:8px; margin-bottom:24px; max-width:540px;';

    const cardTitle = document.createElement('h4');
    cardTitle.style.cssText = 'margin:0 0 4px; ';
    cardTitle.textContent = 'Language Settings';
    card.appendChild(cardTitle);

    const cardDescription = document.createElement('p');
    cardDescription.style.cssText = '  margin:0 0 20px;';
    cardDescription.textContent = 'Set the site-wide default language. Language files live in languages/*.json.';
    card.appendChild(cardDescription);

    const defRow = document.createElement('div');
    defRow.style.cssText = 'margin-bottom:20px;';

    const defLabel = document.createElement('label');
    defLabel.htmlFor = 'setting-default-lang';
    defLabel.className = 'adm-field-label';
    defLabel.textContent = 'Default language';
    defRow.appendChild(defLabel);

    const defSelect = document.createElement('select');
    defSelect.id = 'setting-default-lang';
    defSelect.className = 'adm-input w-220';
    data.all_locales.forEach(locale => {
        const option = document.createElement('option');
        option.value = locale.code;
        option.textContent = `${locale.name} (${locale.code})`;
        if (locale.code === data.default_language) option.selected = true;
        defSelect.appendChild(option);
    });
    defRow.appendChild(defSelect);
    card.appendChild(defRow);

    const saveRow = document.createElement('div');
    saveRow.style.cssText = 'display:flex; align-items:center; gap:12px;';

    const saveButton = document.createElement('button');
    saveButton.textContent = 'Save language settings';
    saveButton.className = 'btn btn-primary';

    const pillAnchor = document.createElement('span');

    saveButton.addEventListener('click', async () => {
        saveButton.disabled = true;
        try {
            const response = await apiFetch('api.php?action=set_language_setting', {
                method: 'POST',
                body: JSON.stringify({
                    default_language: defSelect.value,
                }),
            });
            const result = await response.json();
            if (result.status === 'success') {
                showStatusPill(pillAnchor, 'Language settings saved.', 'success');
            } else {
                showStatusPill(pillAnchor, result.error || 'Error saving settings.', 'error');
            }
        } catch (error) {
            showStatusPill(pillAnchor, 'Request failed.', 'error');
        }
        saveButton.disabled = false;
    });

    saveRow.appendChild(saveButton);
    saveRow.appendChild(pillAnchor);
    card.appendChild(saveRow);

    languagePanel.appendChild(card);

    const bubbleCard = document.createElement('div');
    bubbleCard.style.cssText = 'padding:20px; background:white; border:1px solid var(--border); border-radius:8px; margin-bottom:24px; max-width:540px;';

    const bubbleTitle = document.createElement('h4');
    bubbleTitle.style.cssText = 'margin:0 0 4px; ';
    bubbleTitle.textContent = 'AI Chat Bubble';
    bubbleCard.appendChild(bubbleTitle);

    const bubbleDescription = document.createElement('p');
    bubbleDescription.style.cssText = '  margin:0 0 20px;';
    bubbleDescription.textContent = 'Show a floating chat button in the bottom-right corner of every app page. Users can click it to open the AI assistant without going through the user menu.';
    bubbleCard.appendChild(bubbleDescription);

    const toggleRow = document.createElement('label');
    toggleRow.style.cssText = 'display:flex; align-items:center; gap:10px; cursor:pointer;   margin-bottom:20px;';

    const toggleCallback = document.createElement('input');
    toggleCallback.type    = 'checkbox';
    toggleCallback.id      = 'setting-chat-bubble';
    toggleCallback.checked = !!(bubbleData.chat_bubble_enabled);
    toggleCallback.style.cssText = 'width:16px; height:16px; cursor:pointer;';

    toggleRow.appendChild(toggleCallback);
    toggleRow.appendChild(document.createTextNode('Enable floating chat button'));
    bubbleCard.appendChild(toggleRow);

    const bubbleSaveRow = document.createElement('div');
    bubbleSaveRow.style.cssText = 'display:flex; align-items:center; gap:12px;';

    const bubbleSaveButton = document.createElement('button');
    bubbleSaveButton.textContent = 'Save';
    bubbleSaveButton.className = 'btn btn-primary';

    const bubblePillAnchor = document.createElement('span');

    bubbleSaveButton.addEventListener('click', async () => {
        bubbleSaveButton.disabled = true;
        try {
            const response = await apiFetch('api.php?action=set_chat_bubble_setting', {
                method: 'POST',
                body: JSON.stringify({ chat_bubble_enabled: toggleCallback.checked }),
            });
            const result = await response.json();
            if (result.status === 'success') {
                showStatusPill(bubblePillAnchor, 'Saved. Reload the app to see the change.', 'success');
            } else {
                showStatusPill(bubblePillAnchor, result.error || 'Error saving setting.', 'error');
            }
        } catch (error) {
            showStatusPill(bubblePillAnchor, 'Request failed.', 'error');
        }
        bubbleSaveButton.disabled = false;
    });

    bubbleSaveRow.appendChild(bubbleSaveButton);
    bubbleSaveRow.appendChild(bubblePillAnchor);
    bubbleCard.appendChild(bubbleSaveRow);

    chatBubblePanel.appendChild(bubbleCard);

    const { card: twoFactorCard, body: twoFactorBody } = buildSectionCard(
        'Two-Factor Authentication',
        'When enabled, every account with a contact email set (Users → Manage Users) must confirm a 6-digit code '
            + 'emailed after a correct password. The code is valid for 60 seconds and limited to 5 attempts. '
            + 'Accounts without an email address keep logging in with the password only. '
            + 'Delivery uses the same email settings as Cron & Notifications (System → Cron → Email Delivery).'
    );
    loginSecurityPanel.appendChild(twoFactorCard);

    const twoFactorToggleRow = el('label');
    twoFactorToggleRow.className = 'adm-field-label';
    twoFactorToggleRow.style.cssText = 'display:flex; align-items:center; gap:10px; cursor:pointer; margin-bottom:20px;';

    const twoFactorCheckbox = el('input');
    twoFactorCheckbox.type = 'checkbox';
    twoFactorCheckbox.id = 'setting-two-factor';
    twoFactorCheckbox.checked = !!(twoFactorData.two_factor_enabled);
    twoFactorCheckbox.style.cssText = 'width:16px; height:16px; cursor:pointer;';

    twoFactorToggleRow.appendChild(twoFactorCheckbox);
    twoFactorToggleRow.appendChild(document.createTextNode('Require an email code at login'));
    twoFactorBody.appendChild(twoFactorToggleRow);

    const twoFactorSaveRow = el('div');
    twoFactorSaveRow.style.cssText = 'display:flex; align-items:center; gap:12px;';

    const twoFactorSaveButton = el('button', 'btn btn-primary', 'Save');
    const twoFactorPillAnchor = el('span');

    twoFactorSaveButton.addEventListener('click', async () => {
        twoFactorSaveButton.disabled = true;
        try {
            const response = await apiFetch('api.php?action=set_two_factor_setting', {
                method: 'POST',
                body: JSON.stringify({ two_factor_enabled: twoFactorCheckbox.checked }),
            });
            const result = await response.json();
            if (result.status === 'success') {
                showStatusPill(twoFactorPillAnchor, 'Saved. The new setting applies to the next login.', 'success');
            } else {
                showStatusPill(twoFactorPillAnchor, result.error || 'Error saving setting.', 'error');
            }
        } catch (error) {
            showStatusPill(twoFactorPillAnchor, 'Request failed.', 'error');
        }
        twoFactorSaveButton.disabled = false;
    });

    twoFactorSaveRow.appendChild(twoFactorSaveButton);
    twoFactorSaveRow.appendChild(twoFactorPillAnchor);
    twoFactorBody.appendChild(twoFactorSaveRow);

    const logoCard = document.createElement('div');
    logoCard.style.cssText = 'padding:20px; background:white; border:1px solid var(--border); border-radius:8px; margin-bottom:24px; max-width:540px;';

    const logoTitle = document.createElement('h4');
    logoTitle.style.cssText = 'margin:0 0 4px; ';
    logoTitle.textContent = 'Custom Logo';
    logoCard.appendChild(logoTitle);

    const logoDescription = document.createElement('p');
    logoDescription.style.cssText = '  margin:0 0 16px;';
    logoDescription.textContent = 'Replace the default OpenSparrow logo shown in the frontend header with your own image. PNG, JPEG or WEBP, up to 2 MB.';
    logoCard.appendChild(logoDescription);

    const appNameRow = document.createElement('div');
    appNameRow.style.cssText = 'margin-bottom:20px;';

    const appNameLabel = document.createElement('label');
    appNameLabel.htmlFor = 'setting-app-name';
    appNameLabel.className = 'adm-field-label';
    appNameLabel.textContent = 'Application name (shown on the login page)';
    appNameRow.appendChild(appNameLabel);

    const appNameInputRow = document.createElement('div');
    appNameInputRow.style.cssText = 'display:flex; align-items:center; gap:12px;';

    const appNameInput = document.createElement('input');
    appNameInput.type = 'text';
    appNameInput.id = 'setting-app-name';
    appNameInput.maxLength = 60;
    appNameInput.value = logoData.app_name || 'OpenSparrow';
    appNameInput.className = 'adm-input w-260';
    appNameInputRow.appendChild(appNameInput);

    const appNameSaveButton = document.createElement('button');
    appNameSaveButton.textContent = 'Save';
    appNameSaveButton.className = 'btn btn-primary';
    appNameInputRow.appendChild(appNameSaveButton);

    const appNamePillAnchor = document.createElement('span');
    appNameInputRow.appendChild(appNamePillAnchor);

    appNameSaveButton.addEventListener('click', async () => {
        const chosenName = appNameInput.value.trim();
        if (!chosenName) {
            showStatusPill(appNamePillAnchor, 'App name cannot be empty.', 'error');
            return;
        }
        appNameSaveButton.disabled = true;
        try {
            const response = await apiFetch('api.php?action=set_app_name', {
                method: 'POST',
                body: JSON.stringify({ app_name: chosenName }),
            });
            const result = await response.json();
            if (result.status === 'success') {
                showStatusPill(appNamePillAnchor, 'Saved.', 'success');
            } else {
                showStatusPill(appNamePillAnchor, result.error || 'Error saving app name.', 'error');
            }
        } catch (error) {
            showStatusPill(appNamePillAnchor, 'Request failed.', 'error');
        }
        appNameSaveButton.disabled = false;
    });

    appNameRow.appendChild(appNameInputRow);
    logoCard.appendChild(appNameRow);

    const logoEnabledRow = document.createElement('label');
    logoEnabledRow.style.cssText = 'display:flex; align-items:center; gap:10px; cursor:pointer;   margin-bottom:16px;';

    const logoEnabledCallback = document.createElement('input');
    logoEnabledCallback.type = 'checkbox';
    logoEnabledCallback.id = 'setting-logo-enabled';
    logoEnabledCallback.checked = !!(logoData.logo_enabled);
    logoEnabledCallback.style.cssText = 'width:16px; height:16px; cursor:pointer;';

    logoEnabledRow.appendChild(logoEnabledCallback);
    logoEnabledRow.appendChild(document.createTextNode('Show logo in header (unchecked = no logo, as before this feature)'));
    logoCard.appendChild(logoEnabledRow);

    const logoEnabledSaveRow = document.createElement('div');
    logoEnabledSaveRow.style.cssText = 'display:flex; align-items:center; gap:12px; margin-bottom:20px;';

    const logoEnabledSaveButton = document.createElement('button');
    logoEnabledSaveButton.textContent = 'Save';
    logoEnabledSaveButton.className = 'btn btn-primary';

    const logoEnabledPillAnchor = document.createElement('span');

    logoEnabledSaveButton.addEventListener('click', async () => {
        logoEnabledSaveButton.disabled = true;
        try {
            const response = await apiFetch('api.php?action=set_logo_enabled', {
                method: 'POST',
                body: JSON.stringify({ logo_enabled: logoEnabledCallback.checked }),
            });
            const result = await response.json();
            if (result.status === 'success') {
                showStatusPill(logoEnabledPillAnchor, 'Saved. Reload the app to see the change.', 'success');
            } else {
                showStatusPill(logoEnabledPillAnchor, result.error || 'Error saving setting.', 'error');
            }
        } catch (error) {
            showStatusPill(logoEnabledPillAnchor, 'Request failed.', 'error');
        }
        logoEnabledSaveButton.disabled = false;
    });

    logoEnabledSaveRow.appendChild(logoEnabledSaveButton);
    logoEnabledSaveRow.appendChild(logoEnabledPillAnchor);
    logoCard.appendChild(logoEnabledSaveRow);

    const logoPreview = document.createElement('img');
    logoPreview.style.cssText = 'max-height:60px; max-width:220px; display:' + (logoData.logo_path ? 'block' : 'none') + '; border:1px solid var(--border); border-radius:4px; padding:6px; margin-bottom:16px;';
    if (logoData.logo_path) logoPreview.src = logoData.logo_path + '?t=' + Date.now();
    logoCard.appendChild(logoPreview);

    const logoFileInput = document.createElement('input');
    logoFileInput.type = 'file';
    logoFileInput.accept = 'image/png,image/jpeg,image/webp';
    logoFileInput.style.cssText = 'margin-bottom:16px; display:block;';
    logoCard.appendChild(logoFileInput);

    const logoButtonRow = document.createElement('div');
    logoButtonRow.style.cssText = 'display:flex; align-items:center; gap:12px;';

    const logoUploadButton = document.createElement('button');
    logoUploadButton.textContent = 'Upload logo';
    logoUploadButton.className = 'btn btn-primary';

    const logoRemoveButton = document.createElement('button');
    logoRemoveButton.textContent = 'Remove logo';
    logoRemoveButton.className = 'btn';
    logoRemoveButton.style.display = logoData.logo_path ? 'inline-block' : 'none';

    const logoPillAnchor = document.createElement('span');

    logoUploadButton.addEventListener('click', async () => {
        const chosenFile = logoFileInput.files[0];
        if (!chosenFile) {
            showStatusPill(logoPillAnchor, 'Choose a file first.', 'error');
            return;
        }

        logoUploadButton.disabled = true;
        try {
            const dataUrl  = await readFileAsDataUrl(chosenFile);
            const response = await apiFetch('api.php?action=upload_logo', {
                method: 'POST',
                body: { data_base64: dataUrl },
            });
            const result = await response.json();
            if (result.status === 'success') {
                logoPreview.src = result.logo_path + '?t=' + Date.now();
                logoPreview.style.display = 'block';
                logoRemoveButton.style.display = 'inline-block';
                logoFileInput.value = '';
                logoEnabledCallback.checked = true;
                showStatusPill(logoPillAnchor, 'Logo uploaded and enabled. Reload the app to see the change.', 'success');
            } else {
                showStatusPill(logoPillAnchor, result.error || 'Error uploading logo.', 'error');
            }
        } catch (error) {
            showStatusPill(logoPillAnchor, 'Request failed.', 'error');
        }
        logoUploadButton.disabled = false;
    });

    logoRemoveButton.addEventListener('click', async () => {
        logoRemoveButton.disabled = true;
        try {
            const response = await apiFetch('api.php?action=remove_logo', {
                method: 'POST',
                body: JSON.stringify({}),
            });
            const result = await response.json();
            if (result.status === 'success') {
                logoPreview.style.display = 'none';
                logoRemoveButton.style.display = 'none';
                logoEnabledCallback.checked = false;
                showStatusPill(logoPillAnchor, 'Logo removed. Reload the app to see the change.', 'success');
            } else {
                showStatusPill(logoPillAnchor, result.error || 'Error removing logo.', 'error');
            }
        } catch (error) {
            showStatusPill(logoPillAnchor, 'Request failed.', 'error');
        }
        logoRemoveButton.disabled = false;
    });

    logoButtonRow.appendChild(logoUploadButton);
    logoButtonRow.appendChild(logoRemoveButton);
    logoButtonRow.appendChild(logoPillAnchor);
    logoCard.appendChild(logoButtonRow);

    brandingPanel.appendChild(logoCard);

    const informationCard = document.createElement('div');
    informationCard.style.cssText = 'padding:14px 18px; background:var(--bg); border:1px solid var(--border); border-radius:8px;   max-width:540px;';
    informationCard.innerHTML = '<strong style="display:block; margin-bottom:6px; ">How language detection works</strong>'
        + '<ol style="margin:0; padding-left:18px; line-height:1.8;">'
        + '<li>User selects language via URL <code>?lang=xx</code> → stored in session</li>'
        + '<li>User\'s personal preference from <code>spw_users.locale</code> (if set)</li>'
        + '<li><strong>Default language</strong> from this settings page</li>'
        + '<li>Browser <code>Accept-Language</code> header</li>'
        + '<li>Fallback: <code>en</code></li>'
        + '</ol>'
        + '<p style="margin:10px 0 0; ">Add new language: create <code>languages/xx.json</code> — it appears here automatically.</p>';
    languagePanel.appendChild(informationCard);

    const { card: developerCard, body: developerBody } = buildSectionCard(
        'Debug FE',
        'When enabled, the frontend exposes a #debug panel with raw payloads for schema and API responses — useful when building new tables or troubleshooting grids.'
    );
    developerPanel.appendChild(developerCard);

    const debugToggleRow = el('label');
    debugToggleRow.className = 'adm-field-label';
    debugToggleRow.style.cssText = 'display:flex; align-items:center; gap:10px; cursor:pointer; margin-bottom:12px;';

    const debugToggle = el('input');
    debugToggle.type = 'checkbox';
    debugToggle.id = 'setting-debug-fe';
    debugToggle.checked = localStorage.getItem('sparrow_debug_mode') === 'true';
    debugToggle.style.cssText = 'width:16px; height:16px; cursor:pointer;';

    debugToggleRow.appendChild(debugToggle);
    debugToggleRow.appendChild(document.createTextNode('Enable Debug FE mode'));
    developerBody.appendChild(debugToggleRow);

    const debugHint = el('p', 'admin-page-desc');
    debugHint.textContent = 'Applies to this browser only and takes effect immediately on the frontend.';
    developerBody.appendChild(debugHint);

    debugToggle.addEventListener('change', () => {
        localStorage.setItem('sparrow_debug_mode', debugToggle.checked);
    });
}
