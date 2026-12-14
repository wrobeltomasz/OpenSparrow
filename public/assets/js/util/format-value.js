// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

import { I18n } from '../i18n.js';

export function isBooleanColumnType(columnType) {
    return String(columnType ?? '').toLowerCase().includes('bool');
}

function isTruthyBool(value) {
    return value === true || value === 1 || value === 't' || value === 'true';
}

export function formatBoolean(value) {
    if (value === null || value === undefined || value === '') return '';
    return isTruthyBool(value)
        ? I18n.t('common.boolean.true', {}, null) || 'Yes'
        : I18n.t('common.boolean.false', {}, null) || 'No';
}

export function formatCellValue(value, columnType) {
    if (isBooleanColumnType(columnType)) {
        return formatBoolean(value);
    }
    return String(value);
}

export function formatDisplayValue(value, columnConfig = {}) {
    if (isBooleanColumnType(columnConfig.type ?? columnConfig.data_type)) {
        return formatBoolean(value);
    }
    return String(value ?? '');
}

export function formatDateTime(iso) {
    if (!iso) return '';
    return new Date(iso).toLocaleString(undefined, { dateStyle: 'short', timeStyle: 'short' });
}

const DATE_BUCKET_KEYS = {
    today: 'header.date_today',
    month: 'header.date_this_month',
    older: 'header.date_older',
};

export function dateBucket(iso) {
    const date = new Date(String(iso ?? '').replace(' ', 'T'));
    if (!iso || Number.isNaN(date.getTime())) return 'older';
    const now = new Date();
    const startOfToday = new Date(now.getFullYear(), now.getMonth(), now.getDate());
    if (date >= startOfToday) return 'today';
    if (date.getFullYear() === now.getFullYear() && date.getMonth() === now.getMonth()) return 'month';
    return 'older';
}

export function dateBucketLabel(bucket) {
    return I18n.t(DATE_BUCKET_KEYS[bucket] ?? DATE_BUCKET_KEYS.older);
}

export function formatRelativeDate(iso) {
    if (!iso) return '';
    const date = new Date(String(iso).replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) return '';
    const bucket = dateBucket(iso);
    const time = date.toLocaleString(undefined, { timeStyle: 'short' });
    if (bucket === 'today') return dateBucketLabel('today') + ', ' + time;
    if (bucket === 'month') {
        return date.toLocaleString(undefined, { day: 'numeric', month: 'short' }) + ', ' + time;
    }
    return date.toLocaleString(undefined, { dateStyle: 'short', timeStyle: 'short' });
}
