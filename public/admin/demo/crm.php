<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

declare(strict_types=1);

function demo_def_crm($conn): array
{
    return [
        'pg_schema'  => 'spw_crm',

        'view_names' => ['v_demo_crm_company_pipeline', 'v_demo_crm_leads_funnel', 'v_demo_crm_forecast', 'v_demo_crm_account_overview', 'v_demo_crm_pipeline_report', 'v_demo_crm_activity_agenda', 'v_demo_crm_deals_aggregate'],
        'ddl' => [
            'CREATE SCHEMA IF NOT EXISTS spw_crm',
            "CREATE TABLE IF NOT EXISTS spw_crm.companies (id SERIAL PRIMARY KEY, name VARCHAR(255) NOT NULL, industry VARCHAR(100), rating VARCHAR(20) DEFAULT 'Warm', website VARCHAR(255), phone VARCHAR(50), email VARCHAR(255), created_at TIMESTAMP DEFAULT NOW())",
            "CREATE TABLE IF NOT EXISTS spw_crm.contacts (id SERIAL PRIMARY KEY, company_id INTEGER REFERENCES spw_crm.companies(id) ON DELETE SET NULL, first_name VARCHAR(100) NOT NULL, last_name VARCHAR(100) NOT NULL, email VARCHAR(255), phone VARCHAR(50), position VARCHAR(100), lifecycle_stage VARCHAR(50) DEFAULT 'Lead', created_at TIMESTAMP DEFAULT NOW())",
            "CREATE TABLE IF NOT EXISTS spw_crm.deals (id SERIAL PRIMARY KEY, company_id INTEGER REFERENCES spw_crm.companies(id) ON DELETE SET NULL, contact_id INTEGER REFERENCES spw_crm.contacts(id) ON DELETE SET NULL, title VARCHAR(255) NOT NULL, value NUMERIC(12,2), probability INTEGER DEFAULT 50, stage VARCHAR(50) DEFAULT 'Lead', deal_type VARCHAR(50) DEFAULT 'New Business', expected_close DATE, created_at TIMESTAMP DEFAULT NOW())",
            "CREATE TABLE IF NOT EXISTS spw_crm.activities (id SERIAL PRIMARY KEY, deal_id INTEGER REFERENCES spw_crm.deals(id) ON DELETE CASCADE, contact_id INTEGER REFERENCES spw_crm.contacts(id) ON DELETE SET NULL, type VARCHAR(50) DEFAULT 'Call', notes TEXT, scheduled_at TIMESTAMP, done BOOLEAN DEFAULT FALSE, created_at TIMESTAMP DEFAULT NOW())",
            "CREATE TABLE IF NOT EXISTS spw_crm.leads (id SERIAL PRIMARY KEY, source VARCHAR(50) DEFAULT 'Web', first_name VARCHAR(100) NOT NULL, last_name VARCHAR(100) NOT NULL, email VARCHAR(255), phone VARCHAR(50), company_name VARCHAR(255), status VARCHAR(50) DEFAULT 'New', converted_contact_id INTEGER REFERENCES spw_crm.contacts(id) ON DELETE SET NULL, created_at TIMESTAMP DEFAULT NOW())",

            "CREATE TABLE IF NOT EXISTS spw_crm.projects (id SERIAL PRIMARY KEY, name VARCHAR(255) NOT NULL, category VARCHAR(50) DEFAULT 'Infrastructure', start_date DATE, end_date DATE, progress INTEGER DEFAULT 0, created_at TIMESTAMP DEFAULT NOW())",

            "CREATE TABLE IF NOT EXISTS spw_crm.deal_contacts (id SERIAL PRIMARY KEY, deal_id INTEGER REFERENCES spw_crm.deals(id) ON DELETE CASCADE, contact_id INTEGER REFERENCES spw_crm.contacts(id) ON DELETE CASCADE, role VARCHAR(100), added_at TIMESTAMP DEFAULT NOW())",

            'CREATE OR REPLACE VIEW spw_crm.v_demo_crm_company_pipeline AS '
                . 'SELECT c.name AS company_name, c.industry AS industry, d.stage AS stage, '
                . '(SELECT COUNT(*) FROM spw_crm.contacts ct WHERE ct.company_id = c.id) AS contact_count, '
                . 'COUNT(d.id) AS deal_count, '
                . 'COALESCE(SUM(d.value), 0) AS total_value, '
                . 'ROUND(SUM(d.value * COALESCE(d.probability, 0) / 100.0), 2) AS weighted_value, '
                . 'ROUND(AVG(d.value), 2) AS avg_deal, '
                . 'MAX(d.value) AS max_deal, '
                . 'MIN(d.value) AS min_deal, '
                . 'ROUND(STDDEV_SAMP(d.value), 2) AS stddev_deal, '
                . 'MIN(d.expected_close) AS first_close, '
                . 'MAX(d.expected_close) AS last_close, '
                . "COUNT(*) FILTER (WHERE d.expected_close < CURRENT_DATE "
                . "AND d.stage NOT IN ('Won', 'Lost')) AS overdue_deals, "
                . 'COALESCE(SUM(act.cnt), 0) AS activity_count, '
                . 'COALESCE(SUM(act.done_cnt), 0) AS activity_done, '
                . 'COALESCE(SUM(act.cnt) - SUM(act.done_cnt), 0) AS activity_open, '
                . 'ROUND(AVG(act.cnt), 2) AS avg_activities_per_deal '
                . 'FROM spw_crm.deals d '
                . 'JOIN spw_crm.companies c ON c.id = d.company_id '
                . 'LEFT JOIN (SELECT deal_id, COUNT(*) AS cnt, '
                . 'COUNT(*) FILTER (WHERE done) AS done_cnt '
                . 'FROM spw_crm.activities GROUP BY deal_id) act ON act.deal_id = d.id '
                . 'GROUP BY c.id, c.name, c.industry, d.stage '
                . 'ORDER BY c.name, d.stage',
            'CREATE OR REPLACE VIEW spw_crm.v_demo_crm_leads_funnel AS SELECT status, COUNT(*) AS lead_count FROM spw_crm.leads GROUP BY status ORDER BY status',

            'CREATE OR REPLACE VIEW spw_crm.v_demo_crm_forecast AS '
                . "SELECT to_char(date_trunc('month', d.expected_close), 'YYYY-MM') AS forecast_month, "
                . 'd.stage AS stage, '
                . 'd.deal_type AS deal_type, '
                . 'COUNT(*) AS open_deals, '
                . 'COALESCE(SUM(d.value), 0) AS total_value, '
                . 'ROUND(SUM(d.value * COALESCE(d.probability, 0) / 100.0), 2) AS weighted_value, '
                . 'ROUND(100.0 * SUM(d.value * COALESCE(d.probability, 0) / 100.0) '
                . '/ NULLIF(SUM(d.value), 0), 1) AS weighted_ratio_pct, '
                . 'MIN(d.expected_close) AS first_close, '
                . 'MAX(d.expected_close) AS last_close '
                . 'FROM spw_crm.deals d '
                . "WHERE d.stage NOT IN ('Won', 'Lost') "
                . 'GROUP BY 1, 2, 3 '
                . 'ORDER BY 1, 2, 3',

            'CREATE OR REPLACE VIEW spw_crm.v_demo_crm_account_overview AS '
                . 'SELECT c.name AS company_name, '
                . 'c.industry AS industry, '
                . 'c.rating AS rating, '
                . '(SELECT COUNT(*) FROM spw_crm.contacts ct WHERE ct.company_id = c.id) AS contact_count, '
                . 'COUNT(d.id) AS open_deals, '
                . 'COALESCE(SUM(d.value), 0) AS open_value, '
                . 'ROUND(SUM(d.value * COALESCE(d.probability, 0) / 100.0), 2) AS weighted_value, '
                . 'MIN(d.expected_close) AS next_close '
                . 'FROM spw_crm.companies c '
                . 'JOIN spw_crm.deals d ON d.company_id = c.id '
                . "AND d.stage NOT IN ('Won', 'Lost') "
                . 'GROUP BY c.id, c.name, c.industry, c.rating '
                . "ORDER BY CASE c.rating WHEN 'Hot' THEN 1 WHEN 'Warm' THEN 2 ELSE 3 END, "
                . 'ROUND(SUM(d.value * COALESCE(d.probability, 0) / 100.0), 2) DESC, c.name',

            'CREATE OR REPLACE VIEW spw_crm.v_demo_crm_pipeline_report AS '
                . 'SELECT d.id, d.title, d.stage, d.deal_type, d.probability, d.value, '
                . 'ROUND(d.value * COALESCE(d.probability, 0) / 100.0, 2) AS weighted_value, d.expected_close, '
                . 'c.name AS company_name, c.industry AS company_industry, '
                . "TRIM(CONCAT_WS(' ', ct.first_name, ct.last_name)) AS contact_name, "
                . 'ct.email AS contact_email '
                . 'FROM spw_crm.deals d '
                . 'LEFT JOIN spw_crm.companies c ON c.id = d.company_id '
                . 'LEFT JOIN spw_crm.contacts ct ON ct.id = d.contact_id '
                . 'ORDER BY c.name, d.expected_close',
            'CREATE OR REPLACE VIEW spw_crm.v_demo_crm_activity_agenda AS '
                . 'SELECT a.id, a.scheduled_at::date AS scheduled_on, a.type, a.notes, '
                . "CASE WHEN a.done THEN 'Yes' ELSE 'No' END AS done_label, "
                . 'd.title AS deal_title, '
                . 'c.name AS company_name, '
                . "TRIM(CONCAT_WS(' ', ct.first_name, ct.last_name)) AS contact_name "
                . 'FROM spw_crm.activities a '
                . 'LEFT JOIN spw_crm.deals d ON d.id = a.deal_id '
                . 'LEFT JOIN spw_crm.companies c ON c.id = d.company_id '
                . 'LEFT JOIN spw_crm.contacts ct ON ct.id = a.contact_id '
                . 'ORDER BY a.scheduled_at DESC',

            'CREATE OR REPLACE VIEW spw_crm.v_demo_crm_deals_aggregate AS '
                . 'SELECT '
                . 'co.name AS company_name, '
                . 'co.industry AS company_industry, '
                . 'string_agg(DISTINCT '
                . "CONCAT(ct.first_name, ' ', ct.last_name, ', email: ', ct.email, ', phone_number: ', ct.phone), "
                . "'; ') FILTER (WHERE ct.id IS NOT NULL) "
                . 'AS company_contact_person_first_name_last_name_email_phone_contact, '
                . 'de.stage, '
                . 'COUNT(*) AS total_deals_count_per_company_and_stage, '
                . 'SUM(de.value) AS sum_deal_value_per_company_and_stage, '
                . 'ROUND(AVG(de.value), 2) AS avg_deal_value_per_company_and_stage, '
                . 'ROUND(SUM(de.value * COALESCE(de.probability, 0) / 100.0), 2) '
                . 'AS weighted_pipeline_value_per_company_and_stage, '
                . 'MIN(de.expected_close) AS first_expected_close_per_company_and_stage, '
                . 'MAX(de.expected_close) AS last_expected_close_per_company_and_stage '
                . 'FROM spw_crm.deals de '
                . 'LEFT JOIN spw_crm.companies co ON co.id = de.company_id '
                . 'LEFT JOIN spw_crm.contacts ct ON ct.id = de.contact_id '
                . 'GROUP BY co.id, co.name, co.industry, de.stage '
                . 'ORDER BY co.name, de.stage',

            'CREATE OR REPLACE PROCEDURE spw_crm.validate_contact(p_email text, p_phone text) '
                . 'LANGUAGE plpgsql AS $proc$ '
                . 'DECLARE v_digits text; '
                . 'BEGIN '
                . 'IF p_email IS NULL OR p_email NOT LIKE \'%@%\' THEN '
                . 'RAISE EXCEPTION \'Invalid email: %\', COALESCE(p_email, \'(empty)\'); '
                . 'END IF; '
                . 'v_digits := regexp_replace(COALESCE(p_phone, \'\'), \'[-. ()]\', \'\', \'g\'); '
                . 'IF v_digits <> \'\' AND v_digits !~ \'^\\+?[0-9]{6,15}$\' THEN '
                . 'RAISE EXCEPTION \'Invalid phone: % - digits only, separators - . ( ) and spaces are allowed\', p_phone; '
                . 'END IF; '
                . 'END $proc$',
        ],
        'seed_data' => [
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Acme Corporation', 'Technology', 'acme.com', '+1-555-1001', 'sales@acme.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Global Solutions Ltd', 'Consulting', 'globalsol.com', '+1-555-1002', 'info@globalsol.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('TechVision Inc', 'Software', 'techvision.io', '+1-555-1003', 'contact@techvision.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Enterprise Systems', 'IT Services', 'entsys.net', '+1-555-1004', 'support@entsys.net')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Digital Innovators Co', 'Digital Agency', 'diginnovate.com', '+1-555-1005', 'hello@diginnovate.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('CloudFirst Partners', 'Cloud Services', 'cloudfirst.io', '+1-555-1006', 'team@cloudfirst.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('DataStream Analytics', 'Analytics', 'datastream.io', '+1-555-1007', 'contact@datastream.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('SecureNet Technologies', 'Cybersecurity', 'securenet.com', '+1-555-1008', 'sales@securenet.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('InnovateLabs', 'R&D', 'innovatelabs.io', '+1-555-1009', 'hello@innovatelabs.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('BrightBridge Solutions', 'Management Consulting', 'brightbridge.com', '+1-555-1010', 'info@brightbridge.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('NextGen Dynamics', 'Business Services', 'nextgendyn.com', '+1-555-1011', 'contact@nextgendyn.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Vertex Solutions', 'Enterprise Software', 'vertexsol.com', '+1-555-1012', 'sales@vertexsol.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Momentum Partners', 'Private Equity', 'momentum.io', '+1-555-1013', 'hello@momentum.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('PureScale Marketing', 'Marketing Services', 'purescale.com', '+1-555-1014', 'team@purescale.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('QuantumLeap Ventures', 'Venture Capital', 'quantumleap.io', '+1-555-1015', 'invest@quantumleap.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Zenith Technologies', 'Technology', 'zenithtech.com', '+1-555-2001', 'contact@zenithtech.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Nexus Consulting Group', 'Consulting', 'nexusgroup.io', '+1-555-2002', 'hello@nexusgroup.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('ProVision Software', 'Software', 'provision.com', '+1-555-2003', 'sales@provision.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Apex IT Solutions', 'IT Services', 'apexitsol.net', '+1-555-2004', 'support@apexitsol.net')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Creative Minds Agency', 'Digital Agency', 'creativeminds.io', '+1-555-2005', 'team@creativeminds.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('SkyCloud Infrastructure', 'Cloud Services', 'skycloud.io', '+1-555-2006', 'ops@skycloud.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('InsightData Corp', 'Analytics', 'insightdata.io', '+1-555-2007', 'info@insightdata.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('SafeGuard Security', 'Cybersecurity', 'safeguardsec.com', '+1-555-2008', 'hello@safeguardsec.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('FutureWorks R&D', 'R&D', 'futureworks.io', '+1-555-2009', 'research@futureworks.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('StrategyPoint Partners', 'Management Consulting', 'strategypoint.com', '+1-555-2010', 'contact@strategypoint.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('ProServe Business', 'Business Services', 'proserve.com', '+1-555-2011', 'sales@proserve.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('CodeFlow Systems', 'Enterprise Software', 'codeflow.io', '+1-555-2012', 'support@codeflow.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Growth Capital Fund', 'Private Equity', 'growthcapital.io', '+1-555-2013', 'invest@growthcapital.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('BrandBoost Marketing', 'Marketing Services', 'brandboost.com', '+1-555-2014', 'team@brandboost.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Venture Nexus Fund', 'Venture Capital', 'venturenexus.io', '+1-555-2015', 'hello@venturenexus.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Quantum Innovations', 'Technology', 'quantuminnovate.com', '+1-555-3001', 'info@quantuminnovate.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Elite Advisory Group', 'Consulting', 'eliteadvisory.io', '+1-555-3002', 'contact@eliteadvisory.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('CodeBase Solutions', 'Software', 'codebase.io', '+1-555-3003', 'sales@codebase.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('System Pro Services', 'IT Services', 'systempro.net', '+1-555-3004', 'support@systempro.net')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Pixel Perfect Design', 'Digital Agency', 'pixelperfect.com', '+1-555-3005', 'hello@pixelperfect.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('CloudScale Solutions', 'Cloud Services', 'cloudscale.io', '+1-555-3006', 'ops@cloudscale.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('DataVault Analytics', 'Analytics', 'datavault.io', '+1-555-3007', 'team@datavault.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('CyberDefense Plus', 'Cybersecurity', 'cyberdefense.com', '+1-555-3008', 'sales@cyberdefense.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('NextGen Labs', 'R&D', 'nextgenlabs.io', '+1-555-3009', 'research@nextgenlabs.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('ConsultPro Advisors', 'Management Consulting', 'consultpro.com', '+1-555-3010', 'info@consultpro.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Enterprise Plus Group', 'Business Services', 'enterpriseplus.io', '+1-555-3011', 'contact@enterpriseplus.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('SoftwarePro Enterprise', 'Enterprise Software', 'softwarepro.com', '+1-555-3012', 'support@softwarepro.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Capital Growth Partners', 'Private Equity', 'capitalgrowth.io', '+1-555-3013', 'hello@capitalgrowth.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('MarketPro Services', 'Marketing Services', 'marketpro.com', '+1-555-3014', 'team@marketpro.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Innovation Ventures Inc', 'Venture Capital', 'innovventures.io', '+1-555-3015', 'invest@innovventures.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Digital Transformation Ltd', 'Technology', 'digittrans.com', '+1-555-4001', 'sales@digittrans.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Global Strategy Partners', 'Consulting', 'globalstrat.io', '+1-555-4002', 'info@globalstrat.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Advanced Software Group', 'Software', 'advsoft.io', '+1-555-4003', 'contact@advsoft.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Complete IT Solutions', 'IT Services', 'completeit.net', '+1-555-4004', 'support@completeit.net')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Digital Studio Pro', 'Digital Agency', 'digitalstudio.com', '+1-555-4005', 'hello@digitalstudio.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Hybrid Cloud Services', 'Cloud Services', 'hybridcloud.io', '+1-555-4006', 'ops@hybridcloud.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Precision Analytics', 'Analytics', 'precisionanalytics.io', '+1-555-4007', 'team@precisionanalytics.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('ForceShield Security', 'Cybersecurity', 'forceshield.com', '+1-555-4008', 'sales@forceshield.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Innovation Station', 'R&D', 'innovationstation.io', '+1-555-4009', 'research@innovationstation.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Executive Counsel Group', 'Management Consulting', 'execounsel.com', '+1-555-4010', 'contact@execounsel.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Total Solutions Group', 'Business Services', 'totalsol.io', '+1-555-4011', 'info@totalsol.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Premier Software Systems', 'Enterprise Software', 'premiersoftware.com', '+1-555-4012', 'support@premiersoftware.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Equity Partners LLC', 'Private Equity', 'equitypartners.io', '+1-555-4013', 'hello@equitypartners.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Momentum Marketing', 'Marketing Services', 'momentummarket.com', '+1-555-4014', 'team@momentummarket.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('VenturePath Capital', 'Venture Capital', 'venturepath.io', '+1-555-4015', 'invest@venturepath.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('TechCore Innovations', 'Technology', 'techcore.com', '+1-555-5001', 'sales@techcore.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Advisory Solutions Plus', 'Consulting', 'advisoryplus.io', '+1-555-5002', 'info@advisoryplus.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('SoftHub Technologies', 'Software', 'softhub.io', '+1-555-5003', 'contact@softhub.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Infrastructure Pro', 'IT Services', 'infrastructpro.net', '+1-555-5004', 'support@infrastructpro.net')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Spectrum Digital Agency', 'Digital Agency', 'spectrumdigital.com', '+1-555-5005', 'hello@spectrumdigital.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('CloudEdge Services', 'Cloud Services', 'cloudedge.io', '+1-555-5006', 'ops@cloudedge.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('ByteInsights Analytics', 'Analytics', 'byteinsights.io', '+1-555-5007', 'team@byteinsights.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('ShieldForce Security', 'Cybersecurity', 'shieldforce.com', '+1-555-5008', 'sales@shieldforce.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Breakthrough Research', 'R&D', 'breakthroughresearch.io', '+1-555-5009', 'research@breakthroughresearch.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Premier Advisory Group', 'Management Consulting', 'premieradvisory.com', '+1-555-5010', 'contact@premieradvisory.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Integrated Services Corp', 'Business Services', 'integratedservices.io', '+1-555-5011', 'info@integratedservices.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Elite Software Partners', 'Enterprise Software', 'elitesoftware.com', '+1-555-5012', 'support@elitesoftware.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Strategic Equity Fund', 'Private Equity', 'strategicequity.io', '+1-555-5013', 'hello@strategicequity.io')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('DigitalEdge Marketing', 'Marketing Services', 'digitaledge.com', '+1-555-5014', 'team@digitaledge.com')",
            "INSERT INTO spw_crm.companies (name, industry, website, phone, email) VALUES ('Prospect Ventures Inc', 'Venture Capital', 'prospectventures.io', '+1-555-5015', 'invest@prospectventures.io')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (1, 'John', 'Smith', 'john.smith@acme.com', '+1-555-2001', 'Sales Director')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (1, 'Sarah', 'Johnson', 'sarah.j@acme.com', '+1-555-2002', 'Product Manager')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (2, 'Michael', 'Brown', 'mbrown@globalsol.com', '+1-555-2003', 'Chief Strategy Officer')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (3, 'Emma', 'Wilson', 'emma.w@techvision.io', '+1-555-2004', 'Head of Sales')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (4, 'David', 'Miller', 'david.m@entsys.net', '+1-555-2005', 'IT Director')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (5, 'Lisa', 'Garcia', 'lisa.g@diginnovate.com', '+1-555-2006', 'Creative Director')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (1, 'Robert', 'Taylor', 'robert.t@acme.com', '+1-555-2007', 'Operations Manager')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (2, 'Jennifer', 'Martinez', 'jennifer.m@globalsol.com', '+1-555-2008', 'Senior Consultant')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (3, 'Christopher', 'Anderson', 'chris.a@techvision.io', '+1-555-2009', 'VP Engineering')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (4, 'Michelle', 'Thompson', 'michelle.t@entsys.net', '+1-555-2010', 'Business Analyst')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (5, 'James', 'White', 'james.w@diginnovate.com', '+1-555-2011', 'Account Executive')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (6, 'Patricia', 'Harris', 'patricia.h@cloudfirst.io', '+1-555-2012', 'Solutions Architect')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (7, 'Andrew', 'Clark', 'andrew.c@datastream.io', '+1-555-2013', 'Data Engineer')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (8, 'Karen', 'Lewis', 'karen.l@securenet.com', '+1-555-2014', 'Chief Security Officer')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (9, 'Daniel', 'Walker', 'daniel.w@innovatelabs.io', '+1-555-2015', 'R&D Lead')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (10, 'Nancy', 'Hall', 'nancy.h@brightbridge.com', '+1-555-2016', 'Managing Principal')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (11, 'Mark', 'Young', 'mark.y@nextgendyn.com', '+1-555-2017', 'Client Director')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (12, 'Susan', 'King', 'susan.k@vertexsol.com', '+1-555-2018', 'Sales Manager')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (13, 'Paul', 'Scott', 'paul.s@momentum.io', '+1-555-2019', 'Investment Manager')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (14, 'Rebecca', 'Green', 'rebecca.g@purescale.com', '+1-555-2020', 'Campaign Director')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (15, 'Thomas', 'Adams', 'thomas.a@quantumleap.io', '+1-555-2021', 'Investment Partner')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (16, 'Angela', 'Nelson', 'angela.n@zenithtech.com', '+1-555-2022', 'Platform Manager')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (17, 'Kevin', 'Carter', 'kevin.c@nexusgroup.io', '+1-555-2023', 'Engagement Manager')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (18, 'Lisa', 'Mitchell', 'lisa.m@provision.com', '+1-555-2024', 'Product Lead')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (19, 'George', 'Roberts', 'george.r@apexitsol.net', '+1-555-2025', 'Infrastructure Manager')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (20, 'Maria', 'Phillips', 'maria.p@creativeminds.io', '+1-555-2026', 'Creative Lead')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (21, 'Steven', 'Campbell', 'steven.c@skycloud.io', '+1-555-2027', 'Cloud Operations Director')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (22, 'Dorothy', 'Parker', 'dorothy.p@insightdata.io', '+1-555-2028', 'Analytics Head')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (23, 'Edward', 'Evans', 'edward.e@safeguardsec.com', '+1-555-2029', 'Security Director')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (24, 'Barbara', 'Edwards', 'barbara.e@futureworks.io', '+1-555-2030', 'Research Manager')",

            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (6, 'Laura', 'Turner', 'laura.t@cloudfirst.io', '+1-555-2031', 'Procurement Lead')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (7, 'Peter', 'Baker', 'peter.b@datastream.io', '+1-555-2032', 'Head of Platform')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (8, 'Alice', 'Hughes', 'alice.h@securenet.com', '+1-555-2033', 'Compliance Manager')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (9, 'Victor', 'Foster', 'victor.f@innovatelabs.io', '+1-555-2034', 'Finance Director')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (10, 'Grace', 'Bennett', 'grace.b@brightbridge.com', '+1-555-2035', 'Engagement Manager')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (11, 'Simon', 'Reed', 'simon.r@nextgendyn.com', '+1-555-2036', 'Procurement Lead')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (12, 'Nina', 'Murphy', 'nina.m@vertexsol.com', '+1-555-2037', 'Head of IT')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (13, 'Oscar', 'Cooper', 'oscar.c@momentum.io', '+1-555-2038', 'Legal Counsel')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (14, 'Julia', 'Rivera', 'julia.r@purescale.com', '+1-555-2039', 'Brand Manager')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (15, 'Martin', 'Sanders', 'martin.s@quantumleap.io', '+1-555-2040', 'Investment Partner')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (16, 'Clara', 'Powell', 'clara.p@zenithtech.com', '+1-555-2041', 'CTO')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (17, 'Felix', 'Bryant', 'felix.b@nexusgroup.io', '+1-555-2042', 'Practice Lead')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (18, 'Diana', 'Coleman', 'diana.c@provision.com', '+1-555-2043', 'Product Owner')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (19, 'Henry', 'Perry', 'henry.p@apexitsol.net', '+1-555-2044', 'Service Delivery Manager')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (20, 'Sofia', 'Long', 'sofia.l@creativeminds.io', '+1-555-2045', 'Account Director')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (21, 'Adrian', 'Hayes', 'adrian.h@skycloud.io', '+1-555-2046', 'Infrastructure Lead')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (22, 'Maya', 'Ross', 'maya.r@insightdata.io', '+1-555-2047', 'Data Governance Lead')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (23, 'Leon', 'Barnes', 'leon.b@safeguardsec.com', '+1-555-2048', 'Risk Manager')",
            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) VALUES (24, 'Elena', 'Ward', 'elena.w@futureworks.io', '+1-555-2049', 'Programme Manager')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (1, 1, 'Enterprise License Q2', 45000.00, 'Proposal', CURRENT_DATE + INTERVAL '5 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (2, 3, 'Digital Transformation Project', 120000.00, 'Negotiation', CURRENT_DATE + INTERVAL '6 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (3, 4, 'Cloud Migration Services', 85000.00, 'Qualified', CURRENT_DATE + INTERVAL '4 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (4, 5, 'Support & Maintenance', 35000.00, 'Won', CURRENT_DATE - INTERVAL '3 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (5, 6, 'Marketing Campaign Development', 55000.00, 'Lead', CURRENT_DATE + INTERVAL '7 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (1, 2, 'Integration Consulting', 25000.00, 'Proposal', CURRENT_DATE + INTERVAL '6 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (6, 12, 'Cloud Infrastructure Buildout', 95000.00, 'Qualified', CURRENT_DATE + INTERVAL '5 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (7, 13, 'Data Analytics Platform', 150000.00, 'Negotiation', CURRENT_DATE + INTERVAL '7 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (8, 14, 'Security Audit & Remediation', 65000.00, 'Proposal', CURRENT_DATE + INTERVAL '7 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (9, 15, 'Innovation Research Program', 75000.00, 'Lead', CURRENT_DATE + INTERVAL '8 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (10, 16, 'Strategic Business Review', 40000.00, 'Won', CURRENT_DATE - INTERVAL '4 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (11, 17, 'Enterprise Services Package', 110000.00, 'Negotiation', CURRENT_DATE + INTERVAL '8 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (12, 18, 'Software Platform Implementation', 180000.00, 'Qualified', CURRENT_DATE + INTERVAL '6 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (13, 19, 'Growth Fund Round A', 500000.00, 'Negotiation', CURRENT_DATE + INTERVAL '9 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (14, 20, 'Brand Strategy & Marketing', 85000.00, 'Proposal', CURRENT_DATE + INTERVAL '8 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (15, 21, 'Seed Investment Series', 250000.00, 'Lead', CURRENT_DATE + INTERVAL '9 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (16, 22, 'Technology Stack Modernization', 95000.00, 'Qualified', CURRENT_DATE + INTERVAL '7 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (17, 23, 'Business Process Consulting', 65000.00, 'Proposal', CURRENT_DATE + INTERVAL '9 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (18, 24, 'Application Development', 120000.00, 'Lead', CURRENT_DATE + INTERVAL '10 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (19, 25, 'System Integration & APIs', 78000.00, 'Won', CURRENT_DATE - INTERVAL '5 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (20, 26, 'Digital Marketing Campaign', 55000.00, 'Proposal', CURRENT_DATE + INTERVAL '10 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (21, 27, 'Cloud Architecture Redesign', 105000.00, 'Negotiation', CURRENT_DATE + INTERVAL '10 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (22, 28, 'Business Intelligence Suite', 145000.00, 'Qualified', CURRENT_DATE + INTERVAL '8 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (23, 29, 'Threat Assessment & Response', 68000.00, 'Lead', CURRENT_DATE + INTERVAL '11 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (24, 30, 'Product Innovation Initiative', 95000.00, 'Proposal', CURRENT_DATE + INTERVAL '11 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (3, 9, 'Infrastructure Expansion Phase 2', 125000.00, 'Negotiation', CURRENT_DATE + INTERVAL '11 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (6, 12, 'Premium Support Contract', 42000.00, 'Won', CURRENT_DATE - INTERVAL '6 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (8, 14, 'Security Operations Center', 160000.00, 'Qualified', CURRENT_DATE + INTERVAL '9 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (10, 16, 'Executive Coaching Program', 38000.00, 'Lead', CURRENT_DATE + INTERVAL '12 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (12, 18, 'Data Platform Extension', 92000.00, 'Proposal', CURRENT_DATE + INTERVAL '12 weeks')",

            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (1, 7, 'Managed Services Retainer', 88000.00, 'Proposal', CURRENT_DATE + INTERVAL '13 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (2, 8, 'Change Management Programme', 210000.00, 'Negotiation', CURRENT_DATE + INTERVAL '12 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (3, 9, 'Developer Training Package', 32000.00, 'Qualified', CURRENT_DATE + INTERVAL '10 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (4, 10, 'Hardware Refresh Phase 1', 61000.00, 'Won', CURRENT_DATE - INTERVAL '7 weeks')",
            "INSERT INTO spw_crm.deals (company_id, contact_id, title, value, stage, expected_close) VALUES (5, 11, 'Social Campaign Retainer', 47000.00, 'Lead', CURRENT_DATE + INTERVAL '13 weeks')",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (1, 1, 'Call', 'Discussed budget and timeline', NOW() - INTERVAL '2 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (2, 3, 'Meeting', 'Presentation to stakeholders', NOW() + INTERVAL '3 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (3, 4, 'Email', 'Sent proposal document', NOW() - INTERVAL '5 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (4, 5, 'Task', 'Follow-up on implementation', NOW() + INTERVAL '4 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (5, 6, 'Note', 'Initial contact qualifies as lead', NOW() - INTERVAL '1 day', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (1, 2, 'Email', 'Sent revised pricing sheet', NOW() - INTERVAL '12 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (2, 8, 'Call', 'Quarterly check-in call', NOW() + INTERVAL '7 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (3, 9, 'Meeting', 'Architecture walkthrough on-site', NOW() + INTERVAL '10 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (4, 10, 'Task', 'Prepare renewal contract draft', NOW() - INTERVAL '8 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (5, 11, 'Email', 'Introductory product overview', NOW() + INTERVAL '14 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (6, 2, 'Call', 'Discovery call with procurement', NOW() + INTERVAL '2 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (1, 7, 'Meeting', 'Demo of new reporting features', NOW() + INTERVAL '17 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (2, 3, 'Note', 'Stakeholder map updated', NOW() - INTERVAL '15 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (3, 4, 'Task', 'Send SOC2 documentation pack', NOW() + INTERVAL '5 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (4, 5, 'Email', 'Confirm onboarding schedule', NOW() + INTERVAL '21 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (7, 12, 'Call', 'Infrastructure planning discussion', NOW() - INTERVAL '3 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (8, 13, 'Meeting', 'Data platform requirements workshop', NOW() + INTERVAL '5 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (9, 14, 'Email', 'Security assessment questionnaire sent', NOW() - INTERVAL '4 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (10, 15, 'Task', 'Schedule research kickoff meeting', NOW() + INTERVAL '6 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (11, 16, 'Call', 'Strategic planning session', NOW() - INTERVAL '1 day', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (12, 17, 'Meeting', 'Enterprise platform demo', NOW() + INTERVAL '8 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (13, 18, 'Note', 'Fund allocation criteria reviewed', NOW() - INTERVAL '2 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (14, 19, 'Email', 'Marketing deck sent for review', NOW() + INTERVAL '4 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (15, 20, 'Call', 'Seed round discussion with founders', NOW() - INTERVAL '6 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (16, 21, 'Task', 'Tech stack assessment complete', NOW() + INTERVAL '3 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (17, 22, 'Meeting', 'Process mapping and analysis', NOW() - INTERVAL '7 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (18, 23, 'Email', 'Development proposal sent', NOW() + INTERVAL '9 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (19, 24, 'Call', 'API integration design review', NOW() - INTERVAL '4 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (20, 25, 'Note', 'Digital strategy defined', NOW() + INTERVAL '2 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (21, 26, 'Task', 'Cloud migration planning', NOW() - INTERVAL '5 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (22, 27, 'Meeting', 'BI dashboarding requirements', NOW() + INTERVAL '7 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (23, 28, 'Call', 'Security threat modeling session', NOW() - INTERVAL '3 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (24, 29, 'Email', 'R&D roadmap shared', NOW() + INTERVAL '6 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (1, 1, 'Task', 'Budget approval from finance', NOW() - INTERVAL '10 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (2, 8, 'Call', 'Executive steering committee prep', NOW() + INTERVAL '11 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (3, 9, 'Meeting', 'Technical architecture review', NOW() - INTERVAL '6 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (4, 10, 'Email', 'Support SLA document finalized', NOW() + INTERVAL '5 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (5, 6, 'Note', 'Campaign metrics baseline set', NOW() - INTERVAL '9 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (6, 7, 'Task', 'Vendor evaluation criteria', NOW() + INTERVAL '10 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (7, 31, 'Call', 'Stakeholder interviews completed', NOW() - INTERVAL '8 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (8, 32, 'Meeting', 'Data science team alignment', NOW() + INTERVAL '12 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (9, 33, 'Email', 'Remediation plan draft', NOW() - INTERVAL '2 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (10, 34, 'Task', 'Lab resource allocation', NOW() + INTERVAL '8 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (11, 35, 'Call', 'Strategic roadmap alignment', NOW() - INTERVAL '11 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (12, 36, 'Note', 'Contract legal review passed', NOW() + INTERVAL '9 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (13, 37, 'Email', 'LP commitment letters received', NOW() - INTERVAL '13 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (14, 38, 'Task', 'Brand audit and positioning', NOW() + INTERVAL '7 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (15, 39, 'Meeting', 'Due diligence kick-off', NOW() - INTERVAL '14 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (16, 40, 'Call', 'Legacy system migration planning', NOW() + INTERVAL '13 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (17, 41, 'Email', 'Consulting scope statement', NOW() - INTERVAL '7 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (18, 42, 'Task', 'Development environment setup', NOW() + INTERVAL '11 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (19, 43, 'Note', 'Integration test results reviewed', NOW() - INTERVAL '5 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (20, 44, 'Call', 'Digital channel strategy', NOW() + INTERVAL '6 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (21, 45, 'Meeting', 'Cloud capacity planning', NOW() - INTERVAL '9 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (22, 46, 'Email', 'Analytics engine configuration', NOW() + INTERVAL '4 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (23, 47, 'Task', 'Penetration testing approved', NOW() - INTERVAL '6 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (24, 48, 'Call', 'Coaching engagement initiated', NOW() + INTERVAL '10 days', false)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (6, 1, 'Note', 'Payment terms finalized', NOW() - INTERVAL '4 days', true)",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) VALUES (12, 17, 'Email', 'SOC alignment meeting scheduled', NOW() + INTERVAL '3 days', false)",

            "INSERT INTO spw_crm.contacts (company_id, first_name, last_name, email, phone, position) "
                . "SELECT c.id, "
                . "(ARRAY['Adam','Bella','Carlos','Diana','Elias','Farah','Grace','Hugo','Iris','Jonas','Klara','Liam'])[1 + (c.id + g) % 12], "
                . "(ARRAY['Bauer','Novak','Silva','Okafor','Dubois','Rossi','Hansen','Marek','Ferrara','Larsen','Costa','Weber'])[1 + (c.id * 3 + g) % 12], "
                . "'contact' || c.id || '-' || g || '@' || COALESCE(NULLIF(c.website, ''), 'example.com'), "
                . "'+1-555-' || LPAD((((c.id * 7 + g * 13) % 9000) + 1000)::text, 4, '0'), "
                . "(ARRAY['Account Manager','Procurement Lead','CTO','Operations Manager','Finance Director','Project Manager','Head of IT','Commercial Director'])[1 + (c.id + g * 2) % 8] "
                . "FROM spw_crm.companies c CROSS JOIN generate_series(1, 2) g",
            "INSERT INTO spw_crm.activities (deal_id, contact_id, type, notes, scheduled_at, done) "
                . "SELECT d.id, d.contact_id, "
                . "(ARRAY['Call','Meeting','Email','Task','Note'])[1 + (d.id + g) % 5], "
                . "(ARRAY['Discovery call','Requirements workshop','Proposal sent','Pricing follow-up','Reference check','Contract review'])[1 + (d.id * 3 + g) % 6], "
                . "date_trunc('day', NOW()) "
                . "+ ((((d.id * 17 + g * 29) % 91) - 45)::text || ' days')::interval "
                . "+ ((8 + (d.id * 3 + g * 7) % 9)::text || ' hours')::interval, "
                . "((d.id + g) % 3 <> 0) "
                . "FROM spw_crm.deals d CROSS JOIN generate_series(1, 1 + (d.id % 3)) g",
            "INSERT INTO spw_crm.leads (source, first_name, last_name, email, phone, company_name, status, converted_contact_id) VALUES ('Web', 'Olivia', 'Hayes', 'olivia.h@northwind.io', '+1-555-3001', 'Northwind Traders', 'New', NULL)",
            "INSERT INTO spw_crm.leads (source, first_name, last_name, email, phone, company_name, status, converted_contact_id) VALUES ('Referral', 'Marcus', 'Bennett', 'marcus.b@apexlogi.com', '+1-555-3002', 'Apex Logistics', 'Contacted', NULL)",
            "INSERT INTO spw_crm.leads (source, first_name, last_name, email, phone, company_name, status, converted_contact_id) VALUES ('Event', 'Sofia', 'Kowalski', 'sofia.k@brightsoft.eu', '+44-20-555-0103', 'BrightSoft EU', 'Qualified', 1)",
            "INSERT INTO spw_crm.leads (source, first_name, last_name, email, phone, company_name, status, converted_contact_id) VALUES ('Cold Call', 'Ethan', 'Park', 'ethan.p@nextstride.io', '+1-555-3004', 'NextStride', 'New', NULL)",
            "INSERT INTO spw_crm.leads (source, first_name, last_name, email, phone, company_name, status, converted_contact_id) VALUES ('Ads', 'Aisha', 'Khan', 'aisha.k@summitcloud.com', '+1-555-3005', 'Summit Cloud', 'Contacted', NULL)",
            "INSERT INTO spw_crm.leads (source, first_name, last_name, email, phone, company_name, status, converted_contact_id) VALUES ('Web', 'Lucas', 'Müller', 'lucas.m@helixdata.de', '+49-30-555-0106', 'Helix Data GmbH', 'Lost', NULL)",
            "INSERT INTO spw_crm.leads (source, first_name, last_name, email, phone, company_name, status, converted_contact_id) VALUES ('Referral', 'Maya', 'Patel', 'maya.p@kinetic-labs.com', '+1-555-3007', 'Kinetic Labs', 'Qualified', 2)",
            "INSERT INTO spw_crm.leads (source, first_name, last_name, email, phone, company_name, status, converted_contact_id) VALUES ('Event', 'Noah', 'Andersson', 'noah.a@fjordtech.no', '+47-22-555-0108', 'Fjord Tech', 'New', NULL)",
            "INSERT INTO spw_crm.leads (source, first_name, last_name, email, phone, company_name, status, converted_contact_id) VALUES ('Other', 'Chloe', 'Dubois', 'chloe.d@parisretail.fr', '+33-1-5555-0109', 'Paris Retail SA', 'Contacted', NULL)",
            "INSERT INTO spw_crm.leads (source, first_name, last_name, email, phone, company_name, status, converted_contact_id) VALUES ('Web', 'Hiroshi', 'Tanaka', 'h.tanaka@sakuranet.jp', '+81-3-5555-0110', 'SakuraNet KK', 'New', NULL)",
            "INSERT INTO spw_crm.leads (source, first_name, last_name, email, phone, company_name, status, converted_contact_id) VALUES ('Ads', 'Isabella', 'Romano', 'i.romano@milanodigital.it', '+39-02-555-0111', 'Milano Digital', 'Qualified', 3)",
            "INSERT INTO spw_crm.leads (source, first_name, last_name, email, phone, company_name, status, converted_contact_id) VALUES ('Cold Call', 'Daniel', 'Wright', 'daniel.w@blackpine.co', '+1-555-3012', 'Black Pine Holdings', 'Lost', NULL)",

            "INSERT INTO spw_crm.leads (source, first_name, last_name, email, phone, company_name, status, converted_contact_id, created_at) VALUES ('Web', 'Victor', 'Lindqvist', 'victor.l@oldnordic.se', '+46-8-555-0161', 'Old Nordic AB', 'Lost', NULL, NOW() - INTERVAL '18 months')",
            "INSERT INTO spw_crm.leads (source, first_name, last_name, email, phone, company_name, status, converted_contact_id, created_at) VALUES ('Event', 'Helena', 'Novak', 'helena.n@pragueretail.cz', '+420-2-555-0162', 'Prague Retail sro', 'Lost', NULL, NOW() - INTERVAL '2 years')",
            "INSERT INTO spw_crm.leads (source, first_name, last_name, email, phone, company_name, status, converted_contact_id, created_at) VALUES ('Cold Call', 'Bruno', 'Ferreira', 'bruno.f@lisboatech.pt', '+351-21-555-0163', 'Lisboa Tech Lda', 'Lost', NULL, NOW() - INTERVAL '14 months')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (1, 2, 'Technical Evaluator')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (1, 7, 'Procurement')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (2, 8, 'Legal Reviewer')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (3, 9, 'Technical Evaluator')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (4, 10, 'Economic Buyer')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (7, 31, 'Technical Evaluator')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (8, 32, 'Economic Buyer')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (12, 36, 'Legal Reviewer')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (5, 11, 'Champion')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (6, 1, 'Executive Sponsor')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (6, 7, 'Procurement')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (9, 33, 'Legal Reviewer')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (10, 34, 'Technical Evaluator')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (11, 35, 'Procurement')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (13, 37, 'Economic Buyer')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (14, 38, 'Executive Sponsor')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (15, 39, 'Champion')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (16, 40, 'Legal Reviewer')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (17, 41, 'Technical Evaluator')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (18, 42, 'Procurement')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (19, 43, 'Economic Buyer')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (20, 44, 'Technical Evaluator')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (21, 45, 'Champion')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (22, 46, 'Legal Reviewer')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (23, 47, 'Executive Sponsor')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (24, 48, 'Procurement')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (25, 49, 'Technical Evaluator')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (26, 4, 'Champion')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (27, 31, 'Technical Evaluator')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (28, 33, 'Legal Reviewer')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (29, 35, 'Executive Sponsor')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (30, 37, 'Champion')",

            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (31, 1, 'Economic Buyer')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (31, 2, 'Technical Evaluator')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (32, 3, 'Executive Sponsor')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (33, 4, 'Champion')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (34, 5, 'Economic Buyer')",
            "INSERT INTO spw_crm.deal_contacts (deal_id, contact_id, role) VALUES (35, 6, 'Champion')",

            "UPDATE spw_crm.companies SET created_at = NOW() - (id % 180) * INTERVAL '1 day'",
            "UPDATE spw_crm.contacts  SET created_at = NOW() - (id % 120) * INTERVAL '1 day'",

            "UPDATE spw_crm.deals     SET created_at = NOW() - ((id * 3) % 90) * INTERVAL '1 day'",
            "UPDATE spw_crm.leads     SET created_at = NOW() - (id % 60)  * INTERVAL '1 day' WHERE created_at >= NOW() - INTERVAL '7 days'",

            "UPDATE spw_crm.activities SET created_at = NOW() - (id % 75) * INTERVAL '1 day'",

            "UPDATE spw_crm.companies SET rating = CASE WHEN id % 7 = 0 THEN 'Hot' WHEN id % 3 = 0 THEN 'Cold' ELSE 'Warm' END",

            "UPDATE spw_crm.contacts ct SET lifecycle_stage = CASE "
                . "WHEN EXISTS (SELECT 1 FROM spw_crm.deals d WHERE d.contact_id = ct.id AND d.stage = 'Won') THEN 'Customer' "
                . "WHEN EXISTS (SELECT 1 FROM spw_crm.deals d WHERE d.contact_id = ct.id AND d.stage IN ('Proposal', 'Negotiation')) THEN 'Opportunity' "
                . "WHEN EXISTS (SELECT 1 FROM spw_crm.deals d WHERE d.contact_id = ct.id AND d.stage = 'Qualified') THEN 'SQL' "
                . "WHEN EXISTS (SELECT 1 FROM spw_crm.deals d WHERE d.contact_id = ct.id AND d.stage = 'Lead') THEN 'MQL' "
                . "ELSE (ARRAY['Lead', 'MQL', 'Subscriber', 'SQL'])[1 + (ct.id % 4)] END",

            "UPDATE spw_crm.contacts SET lifecycle_stage = 'Evangelist' WHERE id IN (5, 25)",

            "UPDATE spw_crm.deals SET probability = CASE stage "
                . "WHEN 'Won' THEN 100 "
                . "WHEN 'Negotiation' THEN 75 + (id * 7) % 16 "
                . "WHEN 'Proposal' THEN 55 + (id * 5) % 16 "
                . "WHEN 'Qualified' THEN 30 + (id * 3) % 16 "
                . "WHEN 'Lead' THEN 10 + (id * 3) % 16 "
                . "ELSE 0 END",

            "UPDATE spw_crm.deals SET deal_type = CASE "
                . "WHEN title ILIKE '%support%' OR title ILIKE '%retainer%' THEN 'Renewal' "
                . "WHEN title ILIKE '%phase 2%' OR title ILIKE '%extension%' OR title ILIKE '%expansion%' THEN 'Expansion' "
                . "ELSE 'New Business' END",

            "INSERT INTO spw_crm.projects (name, category, start_date, end_date, progress) VALUES ('CRM Platform Rollout', 'Infrastructure', CURRENT_DATE - INTERVAL '60 days', CURRENT_DATE + INTERVAL '30 days', 65)",
            "INSERT INTO spw_crm.projects (name, category, start_date, end_date, progress) VALUES ('Sales Dashboard Redesign', 'Product', CURRENT_DATE - INTERVAL '20 days', CURRENT_DATE + INTERVAL '70 days', 25)",
            "INSERT INTO spw_crm.projects (name, category, start_date, end_date, progress) VALUES ('Lead Scoring Engine', 'Product', CURRENT_DATE + INTERVAL '15 days', CURRENT_DATE + INTERVAL '105 days', 0)",
            "INSERT INTO spw_crm.projects (name, category, start_date, end_date, progress) VALUES ('GDPR Compliance Audit', 'Compliance', CURRENT_DATE - INTERVAL '10 days', CURRENT_DATE + INTERVAL '50 days', 40)",
            "INSERT INTO spw_crm.projects (name, category, start_date, end_date, progress) VALUES ('Data Warehouse Migration', 'Infrastructure', CURRENT_DATE + INTERVAL '30 days', CURRENT_DATE + INTERVAL '150 days', 0)",
            "INSERT INTO spw_crm.projects (name, category, start_date, end_date, progress) VALUES ('Customer Portal v2', 'Product', CURRENT_DATE - INTERVAL '45 days', CURRENT_DATE + INTERVAL '15 days', 80)",
            "INSERT INTO spw_crm.projects (name, category, start_date, end_date, progress) VALUES ('Email Campaign Automation', 'Marketing', CURRENT_DATE - INTERVAL '5 days', CURRENT_DATE + INTERVAL '55 days', 15)",
            "INSERT INTO spw_crm.projects (name, category, start_date, end_date, progress) VALUES ('SSO & MFA Rollout', 'Infrastructure', CURRENT_DATE - INTERVAL '90 days', CURRENT_DATE - INTERVAL '10 days', 100)",
            "INSERT INTO spw_crm.projects (name, category, start_date, end_date, progress) VALUES ('Partner Onboarding Kit', 'Marketing', CURRENT_DATE + INTERVAL '20 days', CURRENT_DATE + INTERVAL '80 days', 0)",
            "INSERT INTO spw_crm.projects (name, category, start_date, end_date, progress) VALUES ('Mobile App Beta', 'Product', CURRENT_DATE - INTERVAL '30 days', CURRENT_DATE + INTERVAL '90 days', 35)",
            "INSERT INTO spw_crm.projects (name, category, start_date, end_date, progress) VALUES ('Quarterly Sales Kickoff', 'Marketing', CURRENT_DATE + INTERVAL '40 days', CURRENT_DATE + INTERVAL '40 days', 0)",
            "INSERT INTO spw_crm.projects (name, category, start_date, end_date, progress) VALUES ('Security Penetration Test', 'Compliance', CURRENT_DATE + INTERVAL '10 days', CURRENT_DATE + INTERVAL '10 days', 0)",
            "INSERT INTO spw_crm.projects (name, category, start_date, end_date, progress) VALUES ('Legacy CRM Sunset', 'Infrastructure', CURRENT_DATE + INTERVAL '60 days', CURRENT_DATE + INTERVAL '180 days', 0)",
            "INSERT INTO spw_crm.projects (name, category, start_date, end_date, progress) VALUES ('Pricing Model Update', 'Product', CURRENT_DATE - INTERVAL '15 days', CURRENT_DATE + INTERVAL '20 days', 50)",
            "INSERT INTO spw_crm.projects (name, category, start_date, end_date, progress) VALUES ('ISO 27001 Certification', 'Compliance', CURRENT_DATE - INTERVAL '75 days', CURRENT_DATE + INTERVAL '45 days', 55)",
        ],
        'schema_tables' => [
            'companies' => ['display_name' => 'Companies', 'schema' => 'spw_crm', 'icon' => 'assets/icons/material/apartment.svg', 'columns' => [
                'id'         => ['type' => 'number', 'show_in_grid' => false, 'display_name' => 'ID', 'description' => 'Unique company identifier'],
                'name'       => ['type' => 'text',   'show_in_grid' => true,  'display_name' => 'Company Name', 'not_null' => true, 'description' => 'Official company name'],
                'industry'   => ['type' => 'text',   'show_in_grid' => true, 'display_name' => 'Industry', 'description' => 'Industry or sector the company operates in'],
                'rating'     => ['type' => 'enum',   'show_in_grid' => true, 'options' => ['Hot', 'Warm', 'Cold'], 'enum_colors' => ['Hot' => '#f87171', 'Warm' => '#fcd34d', 'Cold' => '#93c5fd'], 'display_name' => 'Rating', 'description' => 'Account priority rating based on engagement and deal potential'],
                'website'    => ['type' => 'text',   'show_in_grid' => true, 'display_name' => 'Website', 'description' => 'Company website URL'],
                'phone'      => ['type' => 'text',   'show_in_grid' => true, 'display_name' => 'Phone', 'description' => 'Main company phone number'],
                'email'      => ['type' => 'text',   'show_in_grid' => true, 'display_name' => 'Email', 'description' => 'Company email address'],
                'created_at' => ['type' => 'timestamp', 'show_in_grid' => false, 'show_in_edit' => false, 'readonly' => true, 'display_name' => 'Created At', 'description' => 'Date when company record was created'],
            ], 'subtables' => [
                ['table' => 'contacts', 'foreign_key' => 'company_id', 'label' => 'Contacts', 'columns_to_show' => ['first_name', 'last_name', 'email', 'position']],
                ['table' => 'deals',    'foreign_key' => 'company_id', 'label' => 'Deals',    'columns_to_show' => ['title', 'stage', 'value', 'expected_close']],
            ]],
            'contacts' => ['display_name' => 'Contacts', 'schema' => 'spw_crm', 'icon' => 'assets/icons/material/person.svg', 'columns' => [
                'id'         => ['type' => 'number', 'display_name' => 'ID', 'description' => 'Unique contact identifier'],
                'company_id' => ['type' => 'number', 'show_in_grid' => true, 'display_name' => 'Company', 'description' => 'Company this contact belongs to'],
                'first_name' => ['type' => 'text', 'show_in_grid' => true, 'display_name' => 'First Name', 'not_null' => true, 'description' => 'Contact first name'],
                'last_name'  => ['type' => 'text', 'show_in_grid' => true, 'display_name' => 'Last Name',  'not_null' => true, 'description' => 'Contact last name'],
                'email'      => ['type' => 'text', 'show_in_grid' => true, 'display_name' => 'Email', 'validation_regexp' => '^[^@\\s]+@[^@\\s]+\\.[^@\\s]+$', 'validation_message' => 'Enter a valid email address.', 'description' => 'Contact email address'],
                'phone'      => ['type' => 'text', 'show_in_grid' => true, 'display_name' => 'Phone', 'mask_for_viewer' => true, 'description' => 'Contact phone number'],
                'position'   => ['type' => 'text', 'show_in_grid' => true, 'display_name' => 'Position', 'description' => 'Job title or position at company'],
                'lifecycle_stage' => ['type' => 'enum', 'show_in_grid' => true, 'options' => ['Subscriber', 'Lead', 'MQL', 'SQL', 'Opportunity', 'Customer', 'Evangelist'], 'enum_colors' => ['Subscriber' => '#d1d5db', 'Lead' => '#93c5fd', 'MQL' => '#fcd34d', 'SQL' => '#c4b5fd', 'Opportunity' => '#fdba74', 'Customer' => '#6ee7b7', 'Evangelist' => '#003366'], 'display_name' => 'Lifecycle Stage', 'description' => 'Buying stage of the contact, from subscriber to evangelist'],
                'created_at' => ['type' => 'timestamp', 'show_in_grid' => false, 'show_in_edit' => false, 'readonly' => true, 'display_name' => 'Created At', 'description' => 'Date when contact record was created'],
            ], 'foreign_keys' => [
                'company_id' => ['reference_table' => 'companies', 'reference_column' => 'id', 'display_column' => 'name'],
            ], 'subtables' => [
                ['table' => 'activities', 'foreign_key' => 'contact_id', 'label' => 'Activities', 'columns_to_show' => ['type', 'scheduled_at', 'done']],
            ]],
            'deals' => ['display_name' => 'Deals', 'schema' => 'spw_crm', 'icon' => 'assets/icons/material/point_of_sale.svg', 'columns' => [
                'id'             => ['type' => 'number', 'display_name' => 'ID', 'description' => 'Unique deal identifier'],
                'company_id'     => ['type' => 'number', 'show_in_grid' => true, 'display_name' => 'Company', 'description' => 'Company associated with this deal'],
                'contact_id'     => ['type' => 'number', 'show_in_grid' => true, 'display_name' => 'Primary Contact', 'description' => 'Primary contact for this deal'],
                'title'          => ['type' => 'text',   'show_in_grid' => true, 'not_null' => true, 'display_name' => 'Title', 'description' => 'Deal name or description'],
                'value'          => ['type' => 'number', 'show_in_grid' => true, 'display_name' => 'Value', 'description' => 'Estimated deal value in currency units'],
                'probability'    => ['type' => 'number', 'show_in_grid' => true, 'validation_regexp' => '^(100|[1-9]?[0-9])$', 'validation_message' => 'Probability must be a whole number from 0 to 100.', 'display_name' => 'Probability (%)', 'description' => 'Estimated chance of winning the deal, from 0 to 100 percent'],
                'stage'          => ['type' => 'enum',   'show_in_grid' => true, 'options' => ['Lead', 'Qualified', 'Proposal', 'Negotiation', 'Won', 'Lost'], 'enum_colors' => ['Lead' => '#d1d5db', 'Qualified' => '#93c5fd', 'Proposal' => '#fcd34d', 'Negotiation' => '#fcd34d', 'Won' => '#6ee7b7', 'Lost' => '#f87171'], 'display_name' => 'Stage', 'description' => 'Current stage in sales pipeline'],
                'deal_type'      => ['type' => 'enum',   'show_in_grid' => true, 'options' => ['New Business', 'Renewal', 'Expansion'], 'enum_colors' => ['New Business' => '#93c5fd', 'Renewal' => '#6ee7b7', 'Expansion' => '#fcd34d'], 'display_name' => 'Deal Type', 'description' => 'Nature of the opportunity: new business, renewal or expansion'],
                'expected_close' => ['type' => 'date',   'show_in_grid' => true, 'display_name' => 'Expected Close', 'description' => 'Projected closing date'],
                'deal_size'      => ['type' => 'virtual', 'show_in_grid' => true, 'show_in_edit' => false, 'display_name' => 'Size', 'description' => 'Computed deal size with conditional icons', 'formula' => ['op' => 'sum', 'cols' => ['value']], 'icon_rules' => [
                    ['op' => '>=', 'value' => '150000', 'icon' => 'assets/icons/material/trending_up.svg'],
                    ['op' => '<',  'value' => '40000',  'icon' => 'assets/icons/material/trending_down.svg'],
                ]],
                'created_at'     => ['type' => 'timestamp', 'show_in_grid' => false, 'show_in_edit' => false, 'readonly' => true, 'display_name' => 'Created At', 'description' => 'Date when deal record was created'],
            ], 'foreign_keys' => [

                'company_id' => ['reference_table' => 'companies', 'reference_column' => 'id', 'display_column' => 'name'],
                'contact_id' => ['reference_table' => 'contacts',  'reference_column' => 'id', 'display_column' => ['first_name', 'last_name']],
            ], 'subtables' => [
                ['table' => 'activities', 'foreign_key' => 'deal_id', 'label' => 'Activities', 'columns_to_show' => ['type', 'scheduled_at', 'done', 'notes']],
            ], 'many_to_many' => [

                ['label' => 'Other Stakeholders', 'junction_table' => 'deal_contacts', 'self_fk' => 'deal_id', 'other_fk' => 'contact_id', 'other_table' => 'contacts', 'display_column' => 'last_name'],
            ], 'highlight_rules' => [

                ['column' => 'value', 'op' => '>=', 'value' => '150000', 'color' => '#dcfce7'],
                ['column' => 'value', 'op' => '<',  'value' => '40000',  'color' => '#fee2e2'],
            ], 'images' => ['enabled' => true, 'label' => 'Attachments', 'max_per_record' => 5, 'show_in_grid' => true]],
            'activities' => ['display_name' => 'Activities', 'schema' => 'spw_crm', 'icon' => 'assets/icons/material/calendar_month.svg', 'columns' => [
                'id'           => ['type' => 'number', 'display_name' => 'ID', 'description' => 'Unique activity identifier'],
                'deal_id'      => ['type' => 'number', 'show_in_grid' => true, 'display_name' => 'Deal', 'description' => 'Deal this activity is associated with'],
                'contact_id'   => ['type' => 'number', 'show_in_grid' => true, 'display_name' => 'Contact', 'description' => 'Contact involved in this activity'],
                'type'         => ['type' => 'enum',    'show_in_grid' => true, 'options' => ['Call', 'Email', 'Meeting', 'Task', 'Note'], 'enum_colors' => ['Call' => '#93c5fd', 'Email' => '#6ee7b7', 'Meeting' => '#fcd34d', 'Task' => '#c4b5fd', 'Note' => '#d1d5db'], 'display_name' => 'Type', 'description' => 'Type of activity performed'],
                'notes'        => ['type' => 'text',    'show_in_grid' => false, 'display_name' => 'Notes', 'description' => 'Detailed notes or comments about the activity'],
                'scheduled_at' => ['type' => 'timestamp', 'show_in_grid' => true, 'display_name' => 'Scheduled At', 'description' => 'Date and time activity is scheduled or occurred'],
                'done'         => ['type' => 'boolean', 'show_in_grid' => true, 'enum_colors' => ['true' => '#6ee7b7', 'false' => '#f87171'], 'display_name' => 'Done', 'description' => 'Whether activity is completed'],
                'activity_kind' => ['type' => 'virtual', 'show_in_grid' => true, 'show_in_edit' => false, 'display_name' => 'Kind', 'description' => 'Activity type with a matching icon', 'formula' => ['op' => 'concat', 'cols' => ['type']], 'icon_rules' => [
                    ['op' => 'contains', 'value' => 'Call',    'icon' => 'assets/icons/material/call.svg'],
                    ['op' => 'contains', 'value' => 'Email',   'icon' => 'assets/icons/material/mail.svg'],
                    ['op' => 'contains', 'value' => 'Meeting', 'icon' => 'assets/icons/material/groups.svg'],
                    ['op' => 'contains', 'value' => 'Task',    'icon' => 'assets/icons/material/task_alt.svg'],
                    ['op' => 'contains', 'value' => 'Note',    'icon' => 'assets/icons/material/sticky_note_2.svg'],
                ]],
                'created_at'   => ['type' => 'timestamp', 'show_in_grid' => false, 'show_in_edit' => false, 'readonly' => true, 'display_name' => 'Created At', 'description' => 'Date when activity record was created'],
            ], 'foreign_keys' => [
                'deal_id'    => ['reference_table' => 'deals',    'reference_column' => 'id', 'display_column' => 'title'],
                'contact_id' => ['reference_table' => 'contacts', 'reference_column' => 'id', 'display_column' => ['first_name', 'last_name']],
            ]],
            'leads' => ['display_name' => 'Leads', 'schema' => 'spw_crm', 'icon' => 'assets/icons/material/person_text.svg', 'hidden' => true, 'columns' => [
                'id'                   => ['type' => 'number', 'display_name' => 'ID', 'description' => 'Unique lead identifier'],
                'source'               => ['type' => 'enum',    'show_in_grid' => true, 'options' => ['Web', 'Referral', 'Cold Call', 'Event', 'Ads', 'Other'], 'enum_colors' => ['Web' => '#93c5fd', 'Referral' => '#6ee7b7', 'Cold Call' => '#d1d5db', 'Event' => '#fcd34d', 'Ads' => '#c4b5fd', 'Other' => '#d1d5db'], 'display_name' => 'Source', 'description' => 'How this lead was acquired'],
                'first_name'           => ['type' => 'text',    'show_in_grid' => true, 'display_name' => 'First Name', 'not_null' => true, 'description' => 'Lead first name'],
                'last_name'            => ['type' => 'text',    'show_in_grid' => true, 'display_name' => 'Last Name',  'not_null' => true, 'description' => 'Lead last name'],
                'email'                => ['type' => 'text',    'show_in_grid' => true, 'display_name' => 'Email', 'validation_regexp' => '^[^@\\s]+@[^@\\s]+\\.[^@\\s]+$', 'validation_message' => 'Enter a valid email address.', 'description' => 'Lead email address'],
                'phone'                => ['type' => 'text',    'show_in_grid' => true, 'display_name' => 'Phone', 'description' => 'Lead phone number'],
                'company_name'         => ['type' => 'text',    'show_in_grid' => true, 'display_name' => 'Company',    'description' => 'Free-text company name (not yet linked to companies table)'],
                'status'               => ['type' => 'enum',    'show_in_grid' => true, 'options' => ['New', 'Contacted', 'Qualified', 'Lost'], 'enum_colors' => ['New' => '#93c5fd', 'Contacted' => '#fcd34d', 'Qualified' => '#6ee7b7', 'Lost' => '#f87171'], 'display_name' => 'Status', 'description' => 'Lead qualification status'],
                'converted_contact_id' => ['type' => 'number',  'show_in_grid' => false, 'display_name' => 'Converted To', 'description' => 'Contact record created when lead was converted'],
                'created_at'           => ['type' => 'timestamp', 'show_in_grid' => false, 'show_in_edit' => false, 'readonly' => true, 'display_name' => 'Created At', 'description' => 'Date when lead record was created'],
            ], 'foreign_keys' => [
                'converted_contact_id' => ['reference_table' => 'contacts', 'reference_column' => 'id', 'display_column' => ['first_name', 'last_name']],
            ]],
            'projects' => ['display_name' => 'Projects', 'schema' => 'spw_crm', 'icon' => 'assets/icons/material/timeline.svg', 'columns' => [
                'id'         => ['type' => 'number', 'display_name' => 'ID', 'description' => 'Unique project identifier'],
                'name'       => ['type' => 'text', 'show_in_grid' => true, 'not_null' => true, 'display_name' => 'Project Name', 'description' => 'Project or initiative name'],
                'category'   => ['type' => 'enum', 'show_in_grid' => true, 'options' => ['Infrastructure', 'Product', 'Marketing', 'Compliance'], 'enum_colors' => ['Infrastructure' => '#003366', 'Product' => '#0E7E4F', 'Marketing' => '#C77D0A', 'Compliance' => '#AB0000'], 'display_name' => 'Category', 'description' => 'Project category driving roadmap colors'],
                'start_date' => ['type' => 'date', 'show_in_grid' => true, 'display_name' => 'Start Date', 'description' => 'Project start date'],
                'end_date'   => ['type' => 'date', 'show_in_grid' => true, 'display_name' => 'End Date', 'description' => 'Project end date (equal to start date for milestones)'],
                'progress'   => ['type' => 'number', 'show_in_grid' => true, 'display_name' => 'Progress', 'description' => 'Completion percentage (0-100)'],
                'created_at' => ['type' => 'timestamp', 'show_in_grid' => false, 'show_in_edit' => false, 'readonly' => true, 'display_name' => 'Created At', 'description' => 'Date when project record was created'],
            ]],
            'deal_contacts' => ['display_name' => 'Deal-Contacts', 'schema' => 'spw_crm', 'hidden' => true, 'columns' => [
                'id'         => ['display_name' => 'ID',      'type' => 'number', 'not_null' => true, 'readonly' => true,  'show_in_grid' => true, 'show_in_edit' => true, 'description' => 'Unique deal-contact link identifier'],
                'deal_id'    => ['display_name' => 'Deal',    'type' => 'number', 'not_null' => true, 'readonly' => false, 'show_in_grid' => true, 'show_in_edit' => true, 'description' => 'Deal in the relationship'],
                'contact_id' => ['display_name' => 'Contact', 'type' => 'number', 'not_null' => true, 'readonly' => false, 'show_in_grid' => true, 'show_in_edit' => true, 'description' => 'Contact linked to the deal'],
                'role'       => ['display_name' => 'Role',    'type' => 'text',   'show_in_grid' => true, 'show_in_edit' => true, 'description' => 'Role the contact plays in the deal'],
            ], 'foreign_keys' => [
                'deal_id'    => ['reference_table' => 'deals',    'reference_column' => 'id', 'display_column' => 'title'],
                'contact_id' => ['reference_table' => 'contacts', 'reference_column' => 'id', 'display_column' => ['first_name', 'last_name']],
            ], 'subtables' => []],
        ],
        'dashboard_widgets' => [
            ['id' => 'demo_crm_001', 'type' => 'stat_card', 'title' => 'Companies',           'table' => 'companies',  'width' => 1, 'height' => 1, 'query' => ['type' => 'count', 'column' => 'id', 'conditions' => []], 'color' => '#553eb1', 'display_columns' => []],
            ['id' => 'demo_crm_002', 'type' => 'stat_card', 'title' => 'Contacts',            'table' => 'contacts',   'width' => 1, 'height' => 1, 'query' => ['type' => 'count', 'column' => 'id', 'conditions' => []], 'color' => '#289f6f', 'display_columns' => []],
            ['id' => 'demo_crm_004', 'type' => 'stat_card', 'title' => 'Pipeline Value',       'table' => 'deals',      'width' => 1, 'height' => 1, 'query' => ['type' => 'sum', 'column' => 'value', 'conditions' => [['col' => 'stage', 'op' => '!=', 'val' => 'Won'], ['col' => 'stage', 'op' => '!=', 'val' => 'Lost']]], 'color' => '#e2b932', 'display_columns' => []],
            ['id' => 'demo_crm_003', 'type' => 'bar_chart', 'title' => 'Deals by Stage',       'table' => 'deals',      'width' => 1, 'height' => 2, 'query' => ['type' => 'group_by', 'group_column' => 'stage',  'conditions' => []], 'color' => '#fcd34d', 'display_columns' => []],
            ['id' => 'demo_crm_005', 'type' => 'pie_chart', 'title' => 'Activities Status',    'table' => 'activities', 'width' => 2, 'height' => 2, 'query' => ['type' => 'group_by', 'group_column' => 'done',   'conditions' => []], 'color' => '#c4b5fd', 'display_columns' => []],

            ['id' => 'demo_crm_011', 'type' => 'line_chart', 'title' => 'Deals Value Over Time', 'table' => 'deals',      'width' => 1, 'height' => 2, 'query' => ['type' => 'time_series', 'x_column' => 'created_at', 'granularity' => 'month', 'agg_column' => 'value', 'agg_type' => 'sum',   'area' => true, 'conditions' => []], 'color' => '#289f6f', 'display_columns' => []],
            ['id' => 'demo_crm_012', 'type' => 'line_chart', 'title' => 'Activities Over Time',  'table' => 'activities', 'width' => 2, 'height' => 2, 'query' => ['type' => 'time_series', 'x_column' => 'created_at', 'granularity' => 'week',  'agg_column' => 'id',    'agg_type' => 'count', 'area' => true, 'conditions' => []], 'color' => '#553eb1', 'display_columns' => []],
        ],
        'calendar_sources' => [
            ['table' => 'activities', 'date_column' => 'scheduled_at', 'title_column' => 'type', 'subtitle_column' => 'notes', 'color' => '#93c5fd', 'notify_before_days' => 1, 'url_template' => 'edit.php?table=activities&id={id}', 'icon' => 'assets/icons/material/calendar_month.svg', 'notified_users' => []],
            ['table' => 'deals', 'date_column' => 'expected_close', 'title_column' => 'title', 'color' => '#fcd34d', 'notify_before_days' => 3, 'url_template' => 'edit.php?table=deals&id={id}', 'icon' => 'assets/icons/material/point_of_sale.svg', 'notified_users' => []],
        ],

        'board' => [
            'boards' => [
                [
                    'id'             => 'demo_crm_deals_board',
                    'menu_name'     => 'Deals Board',
                    'menu_icon'     => 'assets/icons/material/account_tree.svg',
                    'hidden'        => false,
                    'table'         => 'deals',
                    'status_column' => 'stage',
                    'title_column'  => 'title',
                    'card_columns'  => ['company_id', 'value', 'expected_close'],
                    'color'         => '#005A9E',
                ],
                [
                    'id'             => 'demo_crm_leads_board',
                    'menu_name'     => 'Leads Board',
                    'menu_icon'     => 'assets/icons/material/person_text.svg',
                    'hidden'        => false,
                    'table'         => 'leads',
                    'status_column' => 'status',
                    'title_column'  => 'company_name',
                    'card_columns'  => ['source', 'email', 'phone'],
                    'color'         => '#7C3AED',
                ],
            ],
        ],
        'roadmap' => [
            'roadmaps' => [
                [
                    'id'               => 'demo_crm_projects_roadmap',
                    'menu_name'        => 'Projects Roadmap',
                    'menu_icon'        => 'assets/icons/material/timeline.svg',
                    'hidden'           => false,
                    'table'            => 'projects',
                    'title_column'     => 'name',
                    'start_column'     => 'start_date',
                    'end_column'       => 'end_date',
                    'category_column'  => 'category',
                    'progress_column'  => 'progress',
                    'card_columns'     => ['category'],
                    'color'            => '#003366',
                ],
            ],
        ],
        'workflows' => [
            ['id' => 'wf_demo_crm_001', 'title' => 'New CRM Deal', 'icon' => 'assets/icons/material/apartment.svg', 'description' => 'CRM: add company → contact → deal → activity.', 'steps' => [
                ['title' => 'Add Company',  'table' => 'companies',  'foreign_key' => '',           'link_to_step' => 0, 'allow_multiple' => false, 'description' => 'Register the customer company you are about to work with. Name and industry are enough to start, the rest can be filled in later.'],
                ['title' => 'Add Contact',  'table' => 'contacts',   'foreign_key' => 'company_id', 'link_to_step' => 0, 'allow_multiple' => true,  'description' => 'Record the people working at the company, starting with the main decision maker. You can add several contacts without leaving this step.'],
                ['title' => 'Create Deal',  'table' => 'deals',      'foreign_key' => 'company_id', 'link_to_step' => 0, 'allow_multiple' => false, 'description' => 'Open the sales opportunity that ties the company and its contact together. Set the value and the expected close date so the pipeline stays accurate.'],
                ['title' => 'Log Activity', 'table' => 'activities', 'foreign_key' => 'deal_id',    'link_to_step' => 2, 'allow_multiple' => true,  'description' => 'Capture the calls, meetings and follow-up tasks for this deal. Each activity lands on the calendar and keeps the deal history complete.'],
            ]],
            ['id' => 'wf_demo_crm_002', 'title' => 'Convert Lead', 'icon' => 'assets/icons/material/person_text.svg', 'description' => 'CRM: lead → company → contact → deal.', 'steps' => [
                ['title' => 'Capture Lead',  'table' => 'leads',     'foreign_key' => '',           'link_to_step' => 0, 'allow_multiple' => false, 'description' => 'Record an inbound prospect together with its source and contact details. The lead stays in the funnel until it is qualified.'],
                ['title' => 'Add Company',   'table' => 'companies', 'foreign_key' => '',           'link_to_step' => 0, 'allow_multiple' => false, 'description' => 'Create the company that the qualified lead belongs to. It becomes the anchor record for the contact and the deal.'],
                ['title' => 'Add Contact',   'table' => 'contacts',  'foreign_key' => 'company_id', 'link_to_step' => 1, 'allow_multiple' => false, 'description' => 'Turn the lead into a contact linked to the new company. This is the person you will follow up with.'],
                ['title' => 'Create Deal',   'table' => 'deals',     'foreign_key' => 'company_id', 'link_to_step' => 1, 'allow_multiple' => false, 'description' => 'Open the first opportunity for the converted lead. Value and close date feed straight into the pipeline report.'],
            ]],

            ['id' => 'wf_demo_crm_003', 'title' => 'Add Contact', 'icon' => 'assets/icons/material/person_text.svg', 'description' => 'CRM: add a single contact, validated by a PostgreSQL procedure.', 'steps' => [
                ['title' => 'Add Contact', 'table' => 'contacts', 'foreign_key' => '', 'link_to_step' => 0, 'allow_multiple' => false, 'description' => 'Store a single contact, for example from an event or a referral. The PostgreSQL procedure validate_contact checks the e-mail and phone before the record is saved and shows a clear message when validation fails.', 'procedure' => [
                    'enabled' => true,
                    'schema'  => 'spw_crm',
                    'name'    => 'validate_contact',
                    'params'  => [
                        ['source' => 'field', 'step' => 0, 'field' => 'email'],
                        ['source' => 'field', 'step' => 0, 'field' => 'phone'],
                    ],
                ]],
            ]],
        ],
        'views' => [

            'v_demo_crm_company_pipeline' => ['schema' => 'spw_crm', 'source' => 'postgres', 'display_name' => 'CRM Pipeline', 'menu_name' => 'Pipeline Summary', 'icon' => 'assets/icons/material/point_of_sale.svg', 'hidden' => false, 'description' => 'Deal and activity measures per company and sales stage, with subtotals and drill-down by stage and industry.', 'group_rows' => 'stage', 'columns' => [
                'company_name'   => ['display_name' => 'Company',        'aggregate' => 'count'],
                'industry'       => ['display_name' => 'Industry',       'aggregate' => ''],
                'stage'          => ['display_name' => 'Stage',          'aggregate' => ''],
                'contact_count'  => ['display_name' => 'Contacts',       'aggregate' => 'sum', 'color_rules' => [
                    ['op' => '>', 'value' => 3, 'color' => '#d00000'],
                ]],
                'deal_count'     => ['display_name' => 'Deals',          'aggregate' => 'sum'],
                'total_value'    => ['display_name' => 'Total Value',    'aggregate' => 'sum', 'color_rules' => [
                    ['op' => '>', 'value' => 300000, 'color' => '#2b9348'],
                ]],
                'weighted_value' => ['display_name' => 'Weighted Value', 'aggregate' => 'sum', 'color_rules' => [
                    ['op' => '>', 'value' => 200000, 'color' => '#2b9348'],
                ]],
                'avg_deal'       => ['display_name' => 'Avg Deal',       'aggregate' => 'avg'],
                'max_deal'       => ['display_name' => 'Max Deal',       'aggregate' => 'max'],
                'min_deal'       => ['display_name' => 'Min Deal',       'aggregate' => 'min'],
                'stddev_deal'    => ['display_name' => 'Deal Std Dev',   'aggregate' => 'avg'],
                'first_close'    => ['display_name' => 'First Close',    'aggregate' => 'min'],
                'last_close'     => ['display_name' => 'Last Close',     'aggregate' => 'max'],
                'overdue_deals'  => ['display_name' => 'Overdue',        'aggregate' => 'sum', 'color_rules' => [
                    ['op' => '>', 'value' => 1, 'color' => '#d00000'],
                ]],
                'activity_count' => ['display_name' => 'Activities',     'aggregate' => 'sum'],
                'activity_done'  => ['display_name' => 'Done',           'aggregate' => 'sum'],
                'activity_open'  => ['display_name' => 'Open',           'aggregate' => 'sum'],
                'avg_activities_per_deal' => ['display_name' => 'Avg Activities / Deal', 'aggregate' => 'avg'],
            ], 'drill_down' => ['enabled' => true, 'levels' => [
                ['group_by' => 'stage',        'label' => 'Stage'],
                ['group_by' => 'company_name', 'label' => 'Company'],
            ]]],
            'v_demo_crm_leads_funnel' => ['schema' => 'spw_crm', 'source' => 'postgres', 'display_name' => 'CRM Leads Funnel', 'menu_name' => 'Leads Funnel', 'icon' => 'assets/icons/material/account_tree.svg', 'hidden' => true, 'description' => 'Lead count by qualification status.', 'columns' => [
                'status'     => ['display_name' => 'Status'],
                'lead_count' => ['display_name' => 'Leads', 'summary' => 'sum'],
            ], 'drill_down' => ['enabled' => false]],
            'v_demo_crm_forecast' => ['schema' => 'spw_crm', 'source' => 'postgres', 'display_name' => 'Sales Forecast', 'menu_name' => 'Sales Forecast', 'icon' => 'assets/icons/material/query_stats.svg', 'hidden' => false, 'description' => 'Open pipeline by expected close month, stage and deal type, with weighted forecast value.', 'group_rows' => 'forecast_month', 'columns' => [
                'forecast_month'    => ['display_name' => 'Month'],
                'stage'             => ['display_name' => 'Stage'],
                'deal_type'         => ['display_name' => 'Deal Type'],
                'open_deals'        => ['display_name' => 'Open Deals',   'summary' => 'sum'],
                'total_value'       => ['display_name' => 'Total Value',  'summary' => 'sum', 'color_rules' => [
                    ['op' => '>', 'value' => 300000, 'color' => '#2b9348'],
                ]],
                'weighted_value'    => ['display_name' => 'Weighted Value', 'summary' => 'sum', 'color_rules' => [
                    ['op' => '>', 'value' => 200000, 'color' => '#2b9348'],
                ]],
                'weighted_ratio_pct' => ['display_name' => 'Weighted %'],
                'first_close'       => ['display_name' => 'First Close'],
                'last_close'        => ['display_name' => 'Last Close'],
            ], 'drill_down' => ['enabled' => false, 'levels' => []]],
            'v_demo_crm_account_overview' => ['schema' => 'spw_crm', 'source' => 'postgres', 'display_name' => 'Account Overview', 'menu_name' => 'Account Overview', 'icon' => 'assets/icons/material/domain.svg', 'hidden' => false, 'description' => 'One row per account with open pipeline, grouped by account rating and sorted by weighted value.', 'group_rows' => 'rating', 'columns' => [
                'company_name'   => ['display_name' => 'Company'],
                'industry'       => ['display_name' => 'Industry'],
                'rating'         => ['display_name' => 'Rating'],
                'contact_count'  => ['display_name' => 'Contacts',     'summary' => 'sum'],
                'open_deals'     => ['display_name' => 'Open Deals',   'summary' => 'sum', 'color_rules' => [
                    ['op' => '>=', 'value' => 3, 'color' => '#fcd34d'],
                ]],
                'open_value'     => ['display_name' => 'Open Value',   'summary' => 'sum'],
                'weighted_value' => ['display_name' => 'Weighted Value', 'summary' => 'sum', 'color_rules' => [
                    ['op' => '>', 'value' => 200000, 'color' => '#2b9348'],
                ]],
                'next_close'     => ['display_name' => 'Next Close'],
            ], 'drill_down' => ['enabled' => false, 'levels' => []]],

            'v_demo_crm_pipeline_report' => ['schema' => 'spw_crm', 'source' => 'postgres', 'display_name' => 'Pipeline Report Source', 'menu_name' => 'Pipeline Report Source', 'icon' => 'assets/icons/material/point_of_sale.svg', 'hidden' => true, 'description' => 'One row per deal with joined company and contact fields for the Sales Pipeline Report print template.', 'columns' => [
                'title'          => ['display_name' => 'Deal'],
                'company_name'   => ['display_name' => 'Company'],
                'contact_name'   => ['display_name' => 'Contact'],
                'stage'          => ['display_name' => 'Stage'],
                'deal_type'      => ['display_name' => 'Deal Type'],
                'probability'    => ['display_name' => 'Probability (%)'],
                'value'          => ['display_name' => 'Value'],
                'weighted_value' => ['display_name' => 'Weighted Value'],
                'expected_close' => ['display_name' => 'Expected Close'],
            ], 'drill_down' => ['enabled' => false]],
            'v_demo_crm_activity_agenda' => ['schema' => 'spw_crm', 'source' => 'postgres', 'display_name' => 'Activity Agenda Source', 'menu_name' => 'Activity Agenda Source', 'icon' => 'assets/icons/material/account_tree.svg', 'hidden' => true, 'description' => 'One row per activity with joined deal and contact fields for the Activity Agenda print template.', 'columns' => [
                'scheduled_on' => ['display_name' => 'Scheduled'],
                'type'         => ['display_name' => 'Type'],
                'deal_title'   => ['display_name' => 'Deal'],
                'contact_name' => ['display_name' => 'Contact'],
                'done_label'   => ['display_name' => 'Completed'],
                'notes'        => ['display_name' => 'Notes'],
            ], 'drill_down' => ['enabled' => false]],
        ],
        'prints' => [
            'crm_pipeline_report' => [
                'display_name' => 'Sales Pipeline Report',
                'menu_name'    => 'Pipeline Report',
                'description'  => 'Open and closed deals with company, contact, deal type, value, weighted value and expected close date. Filter by stage, company or deal type.',
                'icon'         => 'assets/icons/material/point_of_sale.svg',
                'hidden'       => false,
                'view'         => 'v_demo_crm_pipeline_report',
                'blocks'       => [
                    ['type' => 'header', 'level' => 1, 'text' => 'Sales Pipeline Report'],
                    ['type' => 'text', 'text' => 'Deals by stage, with the owning company and primary contact. Weighted value = deal value x probability.'],
                    ['type' => 'table', 'columns' => [
                        ['name' => 'title',          'align' => 'left',   'width' => 20],
                        ['name' => 'company_name',   'align' => 'left',   'width' => 16],
                        ['name' => 'contact_name',   'align' => 'left',   'width' => 13],
                        ['name' => 'stage',          'align' => 'left',   'width' => 9],
                        ['name' => 'deal_type',      'align' => 'left',   'width' => 11],
                        ['name' => 'value',          'align' => 'right',  'width' => 9],
                        ['name' => 'weighted_value', 'align' => 'right',  'width' => 10],
                        ['name' => 'expected_close', 'align' => 'center', 'width' => 12],
                    ]],
                ],
                'params' => [
                    ['key' => 'stage', 'label' => 'Stage', 'type' => 'select', 'column' => 'stage', 'required' => false, 'source_view' => 'v_demo_crm_pipeline_report', 'value_column' => 'stage', 'label_column' => 'stage'],
                    ['key' => 'company', 'label' => 'Company', 'type' => 'select', 'column' => 'company_name', 'required' => false, 'source_view' => 'v_demo_crm_pipeline_report', 'value_column' => 'company_name', 'label_column' => 'company_name'],
                    ['key' => 'deal_type', 'label' => 'Deal Type', 'type' => 'select', 'column' => 'deal_type', 'required' => false, 'source_view' => 'v_demo_crm_pipeline_report', 'value_column' => 'deal_type', 'label_column' => 'deal_type'],
                ],
            ],
            'crm_activity_agenda' => [
                'display_name' => 'Activity Agenda',
                'menu_name'    => 'Activity Agenda',
                'description'  => 'Scheduled calls, meetings and tasks with the related deal and contact. Filter by type or completion.',
                'icon'         => 'assets/icons/material/account_tree.svg',
                'hidden'       => false,
                'view'         => 'v_demo_crm_activity_agenda',
                'blocks'       => [
                    ['type' => 'header', 'level' => 1, 'text' => 'Activity Agenda'],
                    ['type' => 'text', 'text' => 'Activities in reverse chronological order, newest first.'],
                    ['type' => 'table', 'columns' => [
                        ['name' => 'scheduled_on', 'align' => 'center', 'width' => 12],
                        ['name' => 'type',         'align' => 'left',   'width' => 10],
                        ['name' => 'deal_title',   'align' => 'left',   'width' => 24],
                        ['name' => 'contact_name', 'align' => 'left',   'width' => 18],
                        ['name' => 'done_label',   'align' => 'center', 'width' => 8],
                        ['name' => 'notes',        'align' => 'left',   'width' => 28],
                    ]],
                ],
                'params' => [
                    ['key' => 'type', 'label' => 'Type', 'type' => 'select', 'column' => 'type', 'required' => false, 'source_view' => 'v_demo_crm_activity_agenda', 'value_column' => 'type', 'label_column' => 'type'],
                    ['key' => 'done', 'label' => 'Completed', 'type' => 'select', 'column' => 'done_label', 'required' => false, 'source_view' => 'v_demo_crm_activity_agenda', 'value_column' => 'done_label', 'label_column' => 'done_label'],
                ],
            ],
            'crm_sales_forecast' => [
                'display_name' => 'Sales Forecast',
                'menu_name'    => 'Sales Forecast',
                'description'  => 'Open pipeline by expected close month, stage and deal type, with weighted forecast value.',
                'icon'         => 'assets/icons/material/query_stats.svg',
                'hidden'       => false,
                'view'         => 'v_demo_crm_forecast',
                'blocks'       => [
                    ['type' => 'header', 'level' => 1, 'text' => 'Sales Forecast'],
                    ['type' => 'text', 'text' => 'Open pipeline with Won and Lost deals excluded. Weighted value = deal value x probability.'],
                    ['type' => 'table', 'columns' => [
                        ['name' => 'forecast_month',     'align' => 'left',   'width' => 11],
                        ['name' => 'stage',              'align' => 'left',   'width' => 12],
                        ['name' => 'deal_type',          'align' => 'left',   'width' => 14],
                        ['name' => 'open_deals',         'align' => 'right',  'width' => 9],
                        ['name' => 'total_value',        'align' => 'right',  'width' => 20],
                        ['name' => 'weighted_value',     'align' => 'right',  'width' => 22],
                        ['name' => 'weighted_ratio_pct', 'align' => 'right',  'width' => 12],
                    ]],
                ],
                'params' => [
                    ['key' => 'forecast_month', 'label' => 'Month', 'type' => 'select', 'column' => 'forecast_month', 'required' => false, 'source_view' => 'v_demo_crm_forecast', 'value_column' => 'forecast_month', 'label_column' => 'forecast_month'],
                    ['key' => 'stage', 'label' => 'Stage', 'type' => 'select', 'column' => 'stage', 'required' => false, 'source_view' => 'v_demo_crm_forecast', 'value_column' => 'stage', 'label_column' => 'stage'],
                    ['key' => 'deal_type', 'label' => 'Deal Type', 'type' => 'select', 'column' => 'deal_type', 'required' => false, 'source_view' => 'v_demo_crm_forecast', 'value_column' => 'deal_type', 'label_column' => 'deal_type'],
                ],
            ],
            'crm_account_overview' => [
                'display_name' => 'Account Overview',
                'menu_name'    => 'Account Overview',
                'description'  => 'Accounts with open pipeline, grouped by rating, with open and weighted value.',
                'icon'         => 'assets/icons/material/domain.svg',
                'hidden'       => false,
                'view'         => 'v_demo_crm_account_overview',
                'blocks'       => [
                    ['type' => 'header', 'level' => 1, 'text' => 'Account Overview'],
                    ['type' => 'text', 'text' => 'Accounts with at least one open deal, sorted by weighted pipeline value. Weighted value = open value x probability.'],
                    ['type' => 'table', 'columns' => [
                        ['name' => 'company_name',   'align' => 'left',   'width' => 24],
                        ['name' => 'industry',       'align' => 'left',   'width' => 17],
                        ['name' => 'rating',         'align' => 'left',   'width' => 8],
                        ['name' => 'contact_count',  'align' => 'right',  'width' => 7],
                        ['name' => 'open_deals',     'align' => 'right',  'width' => 8],
                        ['name' => 'open_value',     'align' => 'right',  'width' => 13],
                        ['name' => 'weighted_value', 'align' => 'right',  'width' => 14],
                        ['name' => 'next_close',     'align' => 'center', 'width' => 9],
                    ]],
                ],
                'params' => [
                    ['key' => 'rating', 'label' => 'Rating', 'type' => 'select', 'column' => 'rating', 'required' => false, 'source_view' => 'v_demo_crm_account_overview', 'value_column' => 'rating', 'label_column' => 'rating'],
                ],
            ],
        ],

        'user_records' => [
            'companies' => ['name'],
            'contacts'  => ['first_name', 'last_name'],
            'deals'     => ['title'],
            'activities' => ['type'],
            'leads'     => ['first_name', 'last_name'],
            'projects'  => ['name'],
        ],

        'demo_user_access' => [
            [
                'user_index' => 1,
                'tables' => ['companies', 'contacts', 'deals', 'activities', 'leads', 'projects'],
                'perms' => ['deals' => []],
            ],
        ],

        'user_custom_fields' => [
            'fields' => [
                ['key' => 'department',      'label' => 'Department',      'type' => 'text'],
                ['key' => 'region',          'label' => 'Region',          'type' => 'text'],
                ['key' => 'onboarding_date', 'label' => 'Onboarding date', 'type' => 'date'],
            ],
        ],

        'demo_users' => [
            ['username' => 'demo.anna',  'role' => 'editor', 'avatar_id' => 3,  'first_name' => 'Anna',  'last_name' => 'Kowalska',   'email' => 'anna.kowalska@demo.opensparrow.org',   'phone' => '+48 600 100 100', 'custom_fields' => ['department' => 'Sales',      'region' => 'EU North',  'onboarding_date' => '2024-03-11']],
            ['username' => 'demo.marek', 'role' => 'editor', 'avatar_id' => 9,  'first_name' => 'Marek', 'last_name' => 'Nowak',      'email' => 'marek.nowak@demo.opensparrow.org',     'phone' => '+48 600 200 200', 'custom_fields' => ['department' => 'Delivery',   'region' => 'EU Central', 'onboarding_date' => '2023-11-02']],
            ['username' => 'demo.julia', 'role' => 'viewer', 'avatar_id' => 15, 'first_name' => 'Julia', 'last_name' => 'Wiśniewska', 'email' => 'julia.wisniewska@demo.opensparrow.org', 'phone' => '+48 600 300 300', 'custom_fields' => ['department' => 'Support',    'region' => 'EU South',  'onboarding_date' => '2025-01-20']],
        ],

        'demo_comments' => [
            ['related_table' => 'deals', 'related_id' => 1, 'author' => 0, 'body' => "Talked to John Smith today, he's leaning towards the annual plan. Sending updated pricing tomorrow."],
            ['related_table' => 'deals', 'related_id' => 1, 'author' => 1, 'body' => 'Good - flag me before you send it, I want to double check the discount tier.'],
            ['related_table' => 'deals', 'related_id' => 1, 'author' => 0, 'body' => 'Will do. Also added the renewal clause they asked for.'],
            ['related_table' => 'deals', 'related_id' => 2, 'author' => 1, 'body' => "Negotiation is dragging - legal on their side wants another round of redlines."],
            ['related_table' => 'deals', 'related_id' => 2, 'author' => 2, 'body' => 'Noted, I will hold off scheduling the kickoff call until this closes.'],
            ['related_table' => 'deals', 'related_id' => 4, 'author' => 0, 'body' => 'Marked as Won - kickoff scheduled with the client.'],
            ['related_table' => 'companies', 'related_id' => 1, 'author' => 1, 'body' => 'Acme is a strategic account this quarter, prioritize their support tickets.'],
            ['related_table' => 'companies', 'related_id' => 1, 'author' => 2, 'body' => 'Got it, tagging their tickets as high priority.'],
            ['related_table' => 'contacts', 'related_id' => 1, 'author' => 0, 'body' => 'John prefers email over calls - keep that in mind for follow-ups.'],
            ['related_table' => 'deals', 'related_id' => 7, 'author' => 2, 'body' => 'Infrastructure buildout timeline looks tight, worth a check-in call this week.'],
            ['related_table' => 'deals', 'related_id' => 3, 'author' => 1, 'body' => 'Emma Wilson confirmed the migration window - first weekend of June works for their ops team.'],
            ['related_table' => 'deals', 'related_id' => 3, 'author' => 0, 'body' => 'That only leaves two weeks for the dry run. Can we move the qualification call up?'],
            ['related_table' => 'deals', 'related_id' => 3, 'author' => 1, 'body' => 'Moved it to Thursday. Emma is fine with it, invite is out.'],
            ['related_table' => 'deals', 'related_id' => 8, 'author' => 2, 'body' => 'DataStream asked for a reference customer of similar size before they sign off.'],
            ['related_table' => 'deals', 'related_id' => 8, 'author' => 0, 'body' => 'I can ask Enterprise Systems - they went live last quarter and were happy with the rollout.'],
            ['related_table' => 'deals', 'related_id' => 8, 'author' => 2, 'body' => 'Perfect, that should unblock the last approval step on their side.'],
            ['related_table' => 'deals', 'related_id' => 14, 'author' => 1, 'body' => 'Round A terms sheet received. Valuation is lower than we modelled, but the tranche schedule is favourable.'],
            ['related_table' => 'deals', 'related_id' => 14, 'author' => 0, 'body' => 'Do we push back on valuation or take the faster close? My vote is the faster close.'],
            ['related_table' => 'deals', 'related_id' => 14, 'author' => 1, 'body' => 'Agreed - closing speed matters more here. Drafting the counter now.'],
            ['related_table' => 'deals', 'related_id' => 20, 'author' => 0, 'body' => 'Closed Won. Integration scope signed off, handing over to delivery on Monday.'],
            ['related_table' => 'deals', 'related_id' => 20, 'author' => 2, 'body' => 'Handover received, kickoff scheduled. Nice one.'],
            ['related_table' => 'deals', 'related_id' => 26, 'author' => 1, 'body' => 'Phase 2 depends on Phase 1 sign-off - do not send the proposal until the migration deal is Won.'],
            ['related_table' => 'deals', 'related_id' => 26, 'author' => 0, 'body' => 'Understood, holding the proposal until then.'],
            ['related_table' => 'companies', 'related_id' => 7, 'author' => 2, 'body' => 'DataStream reorganised their procurement team - new contact is coming through next week.'],
            ['related_table' => 'companies', 'related_id' => 7, 'author' => 0, 'body' => 'Thanks, I will update the contact list once we have the name.'],
            ['related_table' => 'companies', 'related_id' => 2, 'author' => 1, 'body' => 'Global Solutions is up for renewal in Q4 - start the account review early this time.'],
            ['related_table' => 'contacts', 'related_id' => 4, 'author' => 1, 'body' => 'Emma is our main sponsor at TechVision, loop her in on anything touching the migration.'],
            ['related_table' => 'contacts', 'related_id' => 3, 'author' => 0, 'body' => 'Michael is only reachable on Tuesdays and Thursdays - avoid Monday calls.'],
            ['related_table' => 'leads', 'related_id' => 2, 'author' => 2, 'body' => 'Marcus from Apex Logistics asked for pricing on the mid-tier package. Passing to sales.'],
            ['related_table' => 'leads', 'related_id' => 6, 'author' => 0, 'body' => 'Marked as Lost - they went with an in-house solution. Worth re-approaching in six months.'],
            ['related_table' => 'deals', 'related_id' => 4, 'author' => 1, 'body' => 'Main sponsor is [Record: contacts:5] - include him on the renewal reminder.'],
            ['related_table' => 'deals', 'related_id' => 3, 'author' => 2, 'body' => 'Their ops contact [Record: contacts:4] confirmed the window fits their team.'],
            ['related_table' => 'companies', 'related_id' => 7, 'author' => 0, 'body' => 'Biggest open opportunity here is [Record: deals:8] - keep the momentum going.'],
            ['related_table' => 'contacts', 'related_id' => 1, 'author' => 2, 'body' => 'John is the decision maker on [Record: deals:1], loop him in early.'],
            ['related_table' => 'leads', 'related_id' => 2, 'author' => 1, 'body' => 'Promising inbound - worth a compare against [Record: companies:19] when we quote the mid tier.'],
            ['related_table' => 'companies', 'related_id' => 2, 'author' => 2, 'body' => 'Related deal [Record: deals:2] is still in negotiation - the account review can wait.'],
            ['related_table' => 'deals', 'related_id' => 26, 'author' => 0, 'body' => 'Phase 2 is gated by [Record: deals:3]; once that is Won, involve [Record: contacts:9].'],
            ['related_table' => 'projects', 'related_id' => 1, 'author' => 1, 'body' => 'Rollout is at **65%**. Cutover rehearsal is booked for Tuesday; finance still has to sign off the migration checklist. @demo.anna can you chase them?'],
            ['related_table' => 'projects', 'related_id' => 1, 'author' => 0, 'body' => 'Chasing today. If finance confirms by Thursday we stay on the original cutover date.'],
            ['related_table' => 'projects', 'related_id' => 12, 'author' => 2, 'body' => 'Vendor confirmed the test window. Reminder: deployment freeze on [Record: companies:8] starts Thursday.'],
            ['related_table' => 'projects', 'related_id' => 7, 'author' => 0, 'body' => 'Holding the launch until the new lead-scoring rules are live. Pilot account is [Record: deals:23].'],
            ['related_table' => 'companies', 'related_id' => 12, 'author' => 1, 'body' => 'New procurement contact starts next week. Update the account map and introduce her to the [Record: deals:13] team.'],
            ['related_table' => 'companies', 'related_id' => 12, 'author' => 2, 'body' => 'Will do. I also added the support history to the account notes.'],
            ['related_table' => 'companies', 'related_id' => 21, 'author' => 2, 'body' => 'Support queue is stable after the last escalation. Keep the renewal on the Q4 radar.'],
            ['related_table' => 'companies', 'related_id' => 5, 'author' => 0, 'body' => 'Creative team wants a joint case study after the campaign launch. **Worth doing while the numbers are fresh.**'],
            ['related_table' => 'contacts', 'related_id' => 5, 'author' => 0, 'body' => 'David is the economic buyer on [Record: deals:4]. Include him on the renewal reminder.'],
            ['related_table' => 'contacts', 'related_id' => 9, 'author' => 1, 'body' => 'Chris prefers technical detail first - send the architecture diagram before the commercial proposal.'],
            ['related_table' => 'contacts', 'related_id' => 25, 'author' => 2, 'body' => 'George mentioned a possible role change. Verify before the Q1 check-in.'],
            ['related_table' => 'deals', 'related_id' => 9, 'author' => 0, 'body' => 'Scope includes a remediation workshop. Keep it out of the fixed-price line.'],
            ['related_table' => 'deals', 'related_id' => 12, 'author' => 1, 'body' => 'Legal wants a mutual DPA before signature. I added it to the redlines thread.'],
            ['related_table' => 'deals', 'related_id' => 18, 'author' => 0, 'body' => 'Discovery workshop moved to Thursday; invite [Record: contacts:23].'],
            ['related_table' => 'deals', 'related_id' => 23, 'author' => 1, 'body' => 'Data volume estimate doubled. Revise the implementation plan before sending.'],
            ['related_table' => 'deals', 'related_id' => 25, 'author' => 2, 'body' => 'Research team asked for a two-week extension on the pilot.'],
            ['related_table' => 'leads', 'related_id' => 3, 'author' => 1, 'body' => 'Qualified. Converting to a contact next week - @demo.anna please prepare the welcome sequence.'],
            ['related_table' => 'leads', 'related_id' => 5, 'author' => 2, 'body' => 'Asked for a comparison against [Record: companies:19]. Send the mid-tier one-pager.'],
        ],

        'demo_notes' => [
            ['author' => 0, 'related_table' => 'deals', 'related_id' => 1, 'body' => 'Follow up with John Smith about the annual plan pricing.', 'reminder_date' => date('Y-m-d', strtotime('+1 day'))],
            ['author' => 0, 'related_table' => 'deals', 'related_id' => 4, 'body' => 'Send the Support & Maintenance renewal confirmation.', 'reminder_date' => null],
            ['author' => 0, 'related_table' => null, 'related_id' => null, 'body' => 'Prepare Q3 pipeline summary for the team meeting.', 'reminder_date' => null],
            ['author' => 1, 'related_table' => 'deals', 'related_id' => 2, 'body' => 'Check discount tier before Anna sends updated pricing.', 'reminder_date' => date('Y-m-d')],
            ['author' => 1, 'related_table' => 'companies', 'related_id' => 1, 'body' => 'Acme renewal is coming up - review their support history first.', 'reminder_date' => null],
            ['author' => 1, 'related_table' => null, 'related_id' => null, 'body' => "Review this month's Won deals for commission calculation.", 'reminder_date' => null],
            ['author' => 2, 'related_table' => 'companies', 'related_id' => 1, 'body' => 'Acme tickets are high priority - check queue every morning.', 'reminder_date' => null],
            ['author' => 2, 'related_table' => 'deals', 'related_id' => 7, 'body' => 'Schedule a check-in call about the infrastructure buildout timeline.', 'reminder_date' => null],
            ['author' => 0, 'related_table' => 'deals', 'related_id' => 3, 'body' => 'Confirm the dry-run date with Emma before the qualification call.', 'reminder_date' => date('Y-m-d', strtotime('+2 days'))],
            ['author' => 0, 'related_table' => 'companies', 'related_id' => 2, 'body' => 'Start the Global Solutions Q4 renewal review and pull the support history.', 'reminder_date' => date('Y-m-d', strtotime('+7 days'))],
            ['author' => 0, 'related_table' => 'projects', 'related_id' => 1, 'body' => 'Prepare the cutover checklist for the CRM Platform Rollout steering meeting.', 'reminder_date' => null],
            ['author' => 1, 'related_table' => 'deals', 'related_id' => 12, 'body' => 'Chase the mutual DPA - legal is the only blocker.', 'reminder_date' => date('Y-m-d')],
            ['author' => 1, 'related_table' => 'contacts', 'related_id' => 9, 'body' => 'Send Chris the updated architecture diagram before the proposal.', 'reminder_date' => date('Y-m-d', strtotime('+1 day'))],
            ['author' => 1, 'related_table' => 'projects', 'related_id' => 12, 'body' => 'Book the penetration test kickoff and confirm the deployment freeze.', 'reminder_date' => date('Y-m-d', strtotime('+3 days'))],
            ['author' => 2, 'related_table' => 'companies', 'related_id' => 5, 'body' => 'Check the campaign handover notes and schedule the case-study interview.', 'reminder_date' => date('Y-m-d', strtotime('+4 days'))],
            ['author' => 2, 'related_table' => 'deals', 'related_id' => 9, 'body' => 'Track the remediation workshop follow-up and update the ticket queue.', 'reminder_date' => null],
            ['author' => 2, 'related_table' => null, 'related_id' => null, 'body' => 'Review open support tickets tagged high priority for Acme this week.', 'reminder_date' => date('Y-m-d')],
        ],

        'demo_chat' => [
            ['sender' => 1, 'recipient' => 0, 'hours_ago' => 96, 'body' => 'Hey Anna, did you get the updated numbers for the [Record: companies:1] renewal?'],
            ['sender' => 0, 'recipient' => 1, 'hours_ago' => 94, 'body' => 'Just got them this morning. Value went up to *45k* — they added the onboarding package. See [Record: deals:1].'],
            ['sender' => 1, 'recipient' => 0, 'hours_ago' => 91, 'body' => 'Nice. Can you send me the final scope before I flag it to the client?'],
            ['sender' => 0, 'recipient' => 1, 'hours_ago' => 90, 'body' => 'Sent. Also added the renewal clause they asked for. **Please review before the sync.**'],
            ['sender' => 1, 'recipient' => 0, 'hours_ago' => 50, 'body' => 'Perfect. I will schedule the kickoff once legal signs off.'],
            ['sender' => 0, 'recipient' => 1, 'hours_ago' => 48, 'body' => 'Great, I will hold the proposal until then. [Icon: point_of_sale]'],
            ['sender' => 0, 'recipient' => 2, 'hours_ago' => 26, 'body' => 'Julia, please tag all [Record: companies:1] support tickets as high priority this week.'],
            ['sender' => 0, 'recipient' => 2, 'hours_ago' => 25, 'body' => 'Also keep an eye on the DataStream account — they reorganized their procurement team.'],
            ['sender' => 1, 'recipient' => 0, 'hours_ago' => 5, 'body' => 'Quick heads-up: Global Solutions is up for renewal in Q4. Want to start the account review early?'],
            ['sender' => 0, 'recipient' => 1, 'hours_ago' => 4, 'body' => 'Agreed. Let us put it on the agenda for the Monday sync. *No blockers so far.*'],
            ['sender' => 1, 'recipient' => 2, 'hours_ago' => 70, 'body' => 'Julia, can you check the support queue for [Record: companies:8]? The security audit starts next week.'],
            ['sender' => 2, 'recipient' => 1, 'hours_ago' => 68, 'body' => 'Queue is clear. Two open tickets, both low priority. I will keep them on the radar. [Icon: support_agent]'],
            ['sender' => 1, 'recipient' => 2, 'hours_ago' => 44, 'body' => 'Thanks. Please confirm the deployment freeze window with [Record: contacts:14].'],
            ['sender' => 2, 'recipient' => 1, 'hours_ago' => 42, 'body' => 'Confirmed for Thursday. I added it to the [Record: projects:12] notes.'],
            ['sender' => 2, 'recipient' => 1, 'hours_ago' => 30, 'body' => 'I closed the stale tickets on [Record: companies:5]; the account is clean for the case study.'],
            ['sender' => 1, 'recipient' => 2, 'hours_ago' => 29, 'body' => 'Nice. Please add that to [Record: projects:14] so we remember it in the pricing review.'],
            ['sender' => 1, 'recipient' => 2, 'hours_ago' => 3, 'body' => 'Perfect. Let us review the remediation plan tomorrow morning. [Icon: security]'],
            ['sender' => 2, 'recipient' => 0, 'hours_ago' => 23, 'body' => 'Will do. I also flagged the DataStream tickets so they show up in the account overview.'],
            ['sender' => 0, 'recipient' => 2, 'hours_ago' => 22, 'body' => 'Great. Can you prepare a short summary for the Monday sync? **One slide is enough.**'],
            ['sender' => 2, 'recipient' => 0, 'hours_ago' => 20, 'body' => 'Sure - I will pull the numbers from [Record: companies:7] and [Record: deals:8].'],
            ['sender' => 1, 'recipient' => 0, 'hours_ago' => 8, 'body' => 'The DPA for [Record: deals:12] is with legal. I will ping you when it clears.'],
            ['sender' => 0, 'recipient' => 1, 'hours_ago' => 7, 'body' => 'Thanks. I moved the forecast review to Thursday so we have the final numbers.'],
            ['sender' => 1, 'recipient' => 0, 'hours_ago' => 2, 'body' => 'Works for me. See you then. [Icon: calendar_month]'],
        ],

        'demo_group_chats' => [
            [
                'title' => 'Q4 Account Review',
                'members' => [0, 1, 2],
                'created_by' => 1,
                'messages' => [
                    ['sender' => 0, 'hours_ago' => 168, 'body' => 'Starting the Q4 account review group — renewals, support escalations and the Acme plan all live here.'],
                    ['sender' => 1, 'hours_ago' => 166, 'body' => 'Works for me. I will keep delivery updates in this thread instead of DMs.'],
                    ['sender' => 2, 'hours_ago' => 150, 'body' => 'Support queue is clean for [Record: companies:1] — three open tickets, all low priority.'],
                    ['sender' => 1, 'hours_ago' => 120, 'body' => 'Renewal numbers for [Record: companies:2] are in. Both are up on last quarter. **Worth an early conversation.**'],
                    ['sender' => 0, 'hours_ago' => 96, 'body' => 'Agreed. I will pull the pipeline from [Record: deals:2] before the steering call.'],
                    ['sender' => 2, 'hours_ago' => 72, 'body' => 'Escalation on [Record: companies:8] is closed; the security audit window is confirmed for Thursday.'],
                    ['sender' => 1, 'hours_ago' => 48, 'body' => 'Cutover rehearsal for [Record: projects:1] is booked. Still waiting on the finance sign-off.'],
                    ['sender' => 0, 'hours_ago' => 24, 'body' => 'Global Solutions renewal is moving forward. [Icon: trending_up]'],
                    ['sender' => 0, 'hours_ago' => 8, 'body' => 'Reminder: the forecast review moved to Thursday so we have the final numbers.'],
                    ['sender' => 1, 'hours_ago' => 6, 'body' => 'Great. Let us set the cutover date and flag any blockers before Friday.'],
                ],
            ],
            [
                'title' => 'Implementation & Delivery Sync',
                'members' => [0, 1],
                'created_by' => 1,
                'messages' => [
                    ['sender' => 1, 'hours_ago' => 140, 'body' => 'Delivery sync group — implementation milestones, blockers and staffing only.'],
                    ['sender' => 0, 'hours_ago' => 138, 'body' => 'Perfect. First item: [Record: projects:12] needs the test window confirmed before we commit the date.'],
                    ['sender' => 1, 'hours_ago' => 116, 'body' => 'Vendor confirmed the window. The deployment freeze on [Record: companies:7] starts Thursday, so the migration must finish Wednesday.'],
                    ['sender' => 0, 'hours_ago' => 90, 'body' => 'Noted. I moved the [Record: deals:3] dry run earlier to keep the two apart.'],
                    ['sender' => 1, 'hours_ago' => 64, 'body' => 'Phase 2 scope for [Record: deals:9] includes a remediation workshop — keep it out of the fixed-price line.'],
                    ['sender' => 0, 'hours_ago' => 40, 'body' => 'Understood. Legal also wants the mutual DPA on [Record: deals:12] before signature.'],
                    ['sender' => 1, 'hours_ago' => 18, 'body' => 'Data volume estimate for [Record: deals:23] doubled. I am revising the implementation plan tonight.'],
                    ['sender' => 0, 'hours_ago' => 2, 'body' => 'Thanks. Send it over when ready and I will review it before the Monday sync. [Icon: calendar_month]'],
                ],
            ],
        ],

        'demo_files' => [
            [
                'related_table' => 'deals', 'related_id' => 1, 'author' => 0,
                'filename' => 'enterprise-license-pricing.csv',
                'description' => 'Pricing breakdown for the Enterprise License Q2 deal.',
                'content' => "Item,Qty,Unit Price,Total\nEnterprise License (Annual),1,45000.00,45000.00\nOnboarding Package,1,0.00,0.00\n",
            ],
            [
                'related_table' => 'deals', 'related_id' => 2, 'author' => 1,
                'filename' => 'digital-transformation-scope.csv',
                'description' => 'Scope items discussed during negotiation.',
                'content' => "Phase,Description,Est. Hours\nDiscovery,Stakeholder interviews and audit,80\nImplementation,Core platform rollout,320\nTraining,End-user onboarding,40\n",
            ],
            [
                'related_table' => 'companies', 'related_id' => 1, 'author' => 1,
                'filename' => 'acme-account-summary.csv',
                'description' => 'Quarterly account summary for Acme Corporation.',

                'content' => "Metric,Value\nOpen Deals,3\nTotal Pipeline Value,158000\nSupport Tickets (Open),3\n",
            ],
            [
                'related_table' => 'contacts', 'related_id' => 1, 'author' => 0,
                'filename' => 'john-smith-notes.csv',
                'description' => 'Call log summary for John Smith.',
                'content' => "Date,Channel,Summary\n2026-06-01,Email,Sent updated proposal\n2026-06-05,Call,Discussed contract terms\n",
            ],
        ],

        'demo_images' => [
            ['related_table' => 'deals', 'related_id' => 1, 'author' => 0, 'source_file' => 'docs.png',           'display_name' => 'Signed Contract Scan'],
            ['related_table' => 'deals', 'related_id' => 1, 'author' => 1, 'source_file' => 'fact_check.png',     'display_name' => 'Approved Terms Sheet'],
            ['related_table' => 'deals', 'related_id' => 2, 'author' => 1, 'source_file' => 'account_tree.png',   'display_name' => 'Solution Architecture'],
            ['related_table' => 'deals', 'related_id' => 2, 'author' => 0, 'source_file' => 'calendar_check.png', 'display_name' => 'Rollout Plan'],
            ['related_table' => 'deals', 'related_id' => 3, 'author' => 1, 'source_file' => 'database.png',       'display_name' => 'Source System Inventory'],
            ['related_table' => 'deals', 'related_id' => 4, 'author' => 0, 'source_file' => 'order_approve.png',  'display_name' => 'Signed Order Form'],
            ['related_table' => 'deals', 'related_id' => 7, 'author' => 2, 'source_file' => 'warehouse.png',      'display_name' => 'Data Centre Site Photo'],
        ],

        'demo_record_owners' => [
            ['related_table' => 'deals',      'related_id' => 1, 'author' => 0],
            ['related_table' => 'deals',      'related_id' => 4, 'author' => 0],
            ['related_table' => 'contacts',   'related_id' => 1, 'author' => 0],
            ['related_table' => 'deals',      'related_id' => 2, 'author' => 1],
            ['related_table' => 'companies',  'related_id' => 1, 'author' => 1],
            ['related_table' => 'deals',      'related_id' => 7, 'author' => 2],
        ],

        'demo_notifications' => [
            ['author' => 0, 'title' => 'New comment on deal: Enterprise License Q2', 'related_table' => 'deals', 'related_id' => 1, 'is_read' => false],
            ['author' => 1, 'title' => 'New comment on deal: Digital Transformation Project', 'related_table' => 'deals', 'related_id' => 2, 'is_read' => false],
            ['author' => 2, 'title' => 'New comment on deal: Cloud Infrastructure Buildout', 'related_table' => 'deals', 'related_id' => 7, 'is_read' => false],
            ['author' => 0, 'title' => 'You were assigned as owner of: Support & Maintenance', 'related_table' => 'deals', 'related_id' => 4, 'is_read' => true],
            ['author' => 1, 'title' => 'You were assigned as owner of: Acme Corporation', 'related_table' => 'companies', 'related_id' => 1, 'is_read' => true],

            ['author' => 0, 'title' => 'New comment on deal: Cloud Migration Services', 'related_table' => 'deals', 'related_id' => 3, 'is_read' => false],
            ['author' => 0, 'title' => 'New comment on deal: Data Analytics Platform', 'related_table' => 'deals', 'related_id' => 8, 'is_read' => false],
            ['author' => 0, 'title' => 'New comment on deal: Growth Fund Round A', 'related_table' => 'deals', 'related_id' => 14, 'is_read' => false],
            ['author' => 1, 'title' => 'New comment on deal: System Integration & APIs', 'related_table' => 'deals', 'related_id' => 20, 'is_read' => true],
            ['author' => 1, 'title' => 'New comment on deal: Infrastructure Expansion Phase 2', 'related_table' => 'deals', 'related_id' => 26, 'is_read' => false],
            ['author' => 2, 'title' => 'New comment on company: DataStream Analytics', 'related_table' => 'companies', 'related_id' => 7, 'is_read' => false],
            ['author' => 0, 'title' => 'New comment on company: Global Solutions Ltd', 'related_table' => 'companies', 'related_id' => 2, 'is_read' => true],
            ['author' => 2, 'title' => 'New comment on contact: Emma Wilson', 'related_table' => 'contacts', 'related_id' => 4, 'is_read' => false],
            ['author' => 1, 'title' => 'New comment on contact: Michael Brown', 'related_table' => 'contacts', 'related_id' => 3, 'is_read' => true],
            ['author' => 0, 'title' => 'New comment on lead: Marcus Bennett', 'related_table' => 'leads', 'related_id' => 2, 'is_read' => false],
            ['author' => 2, 'title' => 'New comment on lead: Lucas Müller', 'related_table' => 'leads', 'related_id' => 6, 'is_read' => true],
        ],

        'demo_audit' => [

            ['author' => 0, 'table' => 'deals', 'record_id' => 1, 'action' => 'create', 'days_ago' => 48, 'changes' => ['stage' => 'Lead',      'value' => 30000.00]],
            ['author' => 0, 'table' => 'deals', 'record_id' => 1, 'action' => 'update', 'days_ago' => 35, 'changes' => ['stage' => 'Qualified', 'value' => 30000.00]],
            ['author' => 1, 'table' => 'deals', 'record_id' => 1, 'action' => 'update', 'days_ago' => 21, 'changes' => ['stage' => 'Qualified', 'value' => 45000.00]],
            ['author' => 0, 'table' => 'deals', 'record_id' => 1, 'action' => 'update', 'days_ago' => 9,  'changes' => []],

            ['author' => 1, 'table' => 'deals', 'record_id' => 2, 'action' => 'create', 'days_ago' => 62, 'changes' => ['stage' => 'Qualified',   'expected_close' => '2026-06-15']],
            ['author' => 1, 'table' => 'deals', 'record_id' => 2, 'action' => 'update', 'days_ago' => 30, 'changes' => ['stage' => 'Proposal',    'expected_close' => '2026-06-15']],
            ['author' => 1, 'table' => 'deals', 'record_id' => 2, 'action' => 'update', 'days_ago' => 11, 'changes' => []],

            ['author' => 1, 'table' => 'deals', 'record_id' => 3, 'action' => 'create', 'days_ago' => 40, 'changes' => ['stage' => 'Lead', 'expected_close' => '2026-05-15']],
            ['author' => 0, 'table' => 'deals', 'record_id' => 3, 'action' => 'update', 'days_ago' => 14, 'changes' => []],

            ['author' => 0, 'table' => 'deals', 'record_id' => 4, 'action' => 'create', 'days_ago' => 75, 'changes' => ['stage' => 'Lead']],
            ['author' => 0, 'table' => 'deals', 'record_id' => 4, 'action' => 'update', 'days_ago' => 52, 'changes' => ['stage' => 'Proposal']],
            ['author' => 0, 'table' => 'deals', 'record_id' => 4, 'action' => 'update', 'days_ago' => 33, 'changes' => ['stage' => 'Negotiation']],
            ['author' => 0, 'table' => 'deals', 'record_id' => 4, 'action' => 'update', 'days_ago' => 18, 'changes' => []],

            ['author' => 2, 'table' => 'deals', 'record_id' => 8, 'action' => 'create', 'days_ago' => 44, 'changes' => ['stage' => 'Qualified', 'value' => 120000.00]],
            ['author' => 2, 'table' => 'deals', 'record_id' => 8, 'action' => 'update', 'days_ago' => 16, 'changes' => ['stage' => 'Proposal',  'value' => 150000.00]],
            ['author' => 0, 'table' => 'deals', 'record_id' => 8, 'action' => 'update', 'days_ago' => 5,  'changes' => []],

            ['author' => 0, 'table' => 'contacts',  'record_id' => 1, 'action' => 'create', 'days_ago' => 90, 'changes' => ['position' => 'Sales Manager', 'phone' => null]],
            ['author' => 0, 'table' => 'contacts',  'record_id' => 1, 'action' => 'update', 'days_ago' => 27, 'changes' => []],
            ['author' => 1, 'table' => 'companies', 'record_id' => 1, 'action' => 'create', 'days_ago' => 96, 'changes' => ['industry' => 'IT', 'website' => null]],
            ['author' => 1, 'table' => 'companies', 'record_id' => 1, 'action' => 'update', 'days_ago' => 60, 'changes' => []],

            ['author' => 2, 'table' => 'leads', 'record_id' => 2, 'action' => 'create', 'days_ago' => 22, 'changes' => ['status' => 'New']],
            ['author' => 2, 'table' => 'leads', 'record_id' => 2, 'action' => 'update', 'days_ago' => 8,  'changes' => []],
        ],
        'menu_items' => [
            ['key' => 'dashboard'],
            ['key' => 'calendar'],
            ['key' => 'companies', 'children' => [
                ['key' => 'contacts'],
                ['key' => 'deals'],
                ['key' => 'activities'],
                ['key' => 'projects'],
            ]],
            ['key' => 'board'],
            ['key' => 'roadmap'],
            ['key' => 'files'],
            ['key' => 'workflows'],
            ['key' => 'views'],
            ['key' => 'print'],
        ],
        'files_relations' => [
            ['table' => 'companies', 'col1' => 'name',       'col2' => ''],
            ['table' => 'deals',     'col1' => 'title',      'col2' => ''],
            ['table' => 'contacts',  'col1' => 'first_name', 'col2' => 'last_name'],
        ],
        'automations' => [
            [
                'id'            => 'auto_demo_crm_001',
                'name'          => 'Deal Won - Close Notification',
                'enabled'       => true,
                'trigger_table' => 'deals',
                'trigger_event' => 'update',
                'conditions'    => [
                    'type'  => 'AND',
                    'rules' => [
                        ['field' => 'stage', 'operator' => '=', 'value' => 'Won'],
                    ],
                ],
                'actions' => [
                    [
                        'type'     => 'notify',
                        'user_ids' => ['{{ current_user.id }}'],
                        'title'    => 'Deal won: {{ record.title }}',
                        'link'     => 'edit.php?table=deals&id={{ record.id }}',
                    ],
                ],
            ],
            [
                'id'            => 'auto_demo_crm_002',
                'name'          => 'New Web Lead - Auto Contact',
                'enabled'       => true,
                'trigger_table' => 'leads',
                'trigger_event' => 'create',
                'conditions'    => [
                    'type'  => 'AND',
                    'rules' => [
                        ['field' => 'source', 'operator' => '=', 'value' => 'Web'],
                    ],
                ],
                'actions' => [
                    [
                        'type' => 'update',
                        'set'  => ['status' => 'Contacted'],
                    ],
                ],
            ],
            [
                'id'            => 'auto_demo_crm_004',
                'name'          => 'New Lead - Welcome Email',
                'enabled'       => true,
                'trigger_table' => 'leads',
                'trigger_event' => 'create',
                'conditions'    => [
                    'type'  => 'AND',
                    'rules' => [
                        ['field' => 'email', 'operator' => 'is_not_empty', 'value' => ''],
                    ],
                ],

                'actions' => [
                    [
                        'type'       => 'email',
                        'recipients' => ['{{ record.email }}'],
                        'subject'    => 'Thank you for your interest, {{ record.first_name }}',
                        'body'       => "Hello {{ record.first_name }} {{ record.last_name }},\n\nThank you for reaching out to us. One of our sales representatives will contact you shortly.\n\nBest regards,\nThe Sales Team",
                    ],
                ],
            ],
        ],

        'anonymization' => [
            'enabled'    => true,
            'frequency'  => 'manual',
            'rules'      => [
                ['table' => 'leads', 'date_column' => 'created_at', 'days' => 365, 'column' => 'email',      'replacement' => 'anonymized@example.com'],
                ['table' => 'leads', 'date_column' => 'created_at', 'days' => 365, 'column' => 'phone',      'replacement' => '[REDACTED]'],
                ['table' => 'leads', 'date_column' => 'created_at', 'days' => 365, 'column' => 'first_name', 'replacement' => '[REDACTED]'],
                ['table' => 'leads', 'date_column' => 'created_at', 'days' => 365, 'column' => 'last_name',  'replacement' => '[REDACTED]'],
            ],
        ],

        'rag_docs' => [
            ['file' => 'crm_overview.txt',           'tag' => 'crm'],
            ['file' => 'crm_companies_contacts.txt', 'tag' => 'companies'],
            ['file' => 'crm_deals.txt',              'tag' => 'deals'],
            ['file' => 'crm_activities.txt',         'tag' => 'activities'],
            ['file' => 'crm_leads.txt',              'tag' => 'leads'],
            ['file' => 'crm_workflows.txt',          'tag' => 'workflows'],
            ['file' => 'crm_dashboard_calendar.txt', 'tag' => 'dashboard'],
            ['file' => 'crm_reports_print.txt',      'tag' => 'reports'],
            ['file' => 'crm_collaboration.txt',      'tag' => 'collaboration'],
        ],

        'rag_aggregate_views' => [
            'deals' => 'spw_crm.v_demo_crm_deals_aggregate',
        ],

        'demo_clickstats' => [
            ['user_index' => 0, 'element' => 'index.php',        'page' => 'index.php',        'table' => 'deals',    'record_id' => 1, 'days_ago' => 0],
            ['user_index' => 0, 'element' => 'edit.php',         'page' => 'edit.php',         'table' => 'deals',    'record_id' => 1, 'days_ago' => 0],
            ['user_index' => 0, 'element' => 'index.php',        'page' => 'index.php',        'table' => 'companies', 'record_id' => 1, 'days_ago' => 1],
            ['user_index' => 1, 'element' => 'index.php',        'page' => 'index.php',        'table' => 'deals',    'record_id' => 2, 'days_ago' => 1],
            ['user_index' => 1, 'element' => 'edit.php',         'page' => 'edit.php',         'table' => 'deals',    'record_id' => 2, 'days_ago' => 1],
            ['user_index' => 1, 'element' => 'index.php',        'page' => 'index.php',        'table' => 'contacts', 'record_id' => 1, 'days_ago' => 2],
            ['user_index' => 2, 'element' => 'index.php',        'page' => 'index.php',        'table' => 'deals',    'record_id' => 7, 'days_ago' => 2],
            ['user_index' => 2, 'element' => 'views.php',        'page' => 'views.php',        'table' => null,       'record_id' => null, 'days_ago' => 3],
            ['user_index' => 0, 'element' => 'index.php',        'page' => 'index.php',        'table' => 'deals',    'record_id' => 3, 'days_ago' => 3],
            ['user_index' => 0, 'element' => 'edit.php',         'page' => 'edit.php',         'table' => 'deals',    'record_id' => 3, 'days_ago' => 4],
            ['user_index' => 1, 'element' => 'index.php',        'page' => 'index.php',        'table' => 'deals',    'record_id' => 4, 'days_ago' => 4],
            ['user_index' => 1, 'element' => 'edit.php',         'page' => 'edit.php',         'table' => 'companies', 'record_id' => 1, 'days_ago' => 5],
            ['user_index' => 2, 'element' => 'index.php',        'page' => 'index.php',        'table' => 'deals',    'record_id' => 8, 'days_ago' => 5],
            ['user_index' => 2, 'element' => 'views.php',        'page' => 'views.php',        'table' => null,       'record_id' => null, 'days_ago' => 6],
            ['user_index' => 0, 'element' => 'index.php',        'page' => 'index.php',        'table' => 'deals',    'record_id' => 14, 'days_ago' => 6],
            ['user_index' => 0, 'element' => 'edit.php',         'page' => 'edit.php',         'table' => 'deals',    'record_id' => 14, 'days_ago' => 7],
            ['user_index' => 1, 'element' => 'index.php',        'page' => 'index.php',        'table' => 'deals',    'record_id' => 20, 'days_ago' => 7],
            ['user_index' => 1, 'element' => 'index.php',        'page' => 'index.php',        'table' => 'companies', 'record_id' => 7, 'days_ago' => 8],
            ['user_index' => 2, 'element' => 'index.php',        'page' => 'index.php',        'table' => 'deals',    'record_id' => 26, 'days_ago' => 8],
            ['user_index' => 2, 'element' => 'views.php',        'page' => 'views.php',        'table' => null,       'record_id' => null, 'days_ago' => 9],
            ['user_index' => 0, 'element' => 'index.php',        'page' => 'index.php',        'table' => 'deals',    'record_id' => 1, 'days_ago' => 10],
            ['user_index' => 0, 'element' => 'edit.php',         'page' => 'edit.php',         'table' => 'contacts', 'record_id' => 4, 'days_ago' => 10],
            ['user_index' => 1, 'element' => 'index.php',        'page' => 'index.php',        'table' => 'deals',    'record_id' => 2, 'days_ago' => 12],
            ['user_index' => 1, 'element' => 'views.php',        'page' => 'views.php',        'table' => null,       'record_id' => null, 'days_ago' => 14],
            ['user_index' => 2, 'element' => 'index.php',        'page' => 'index.php',        'table' => 'deals',    'record_id' => 3, 'days_ago' => 16],
            ['user_index' => 2, 'element' => 'edit.php',         'page' => 'edit.php',         'table' => 'deals',    'record_id' => 3, 'days_ago' => 18],
            ['user_index' => 0, 'element' => 'index.php',        'page' => 'index.php',        'table' => 'deals',    'record_id' => 4, 'days_ago' => 20],
            ['user_index' => 1, 'element' => 'index.php',        'page' => 'index.php',        'table' => 'deals',    'record_id' => 7, 'days_ago' => 22],
            ['user_index' => 1, 'element' => 'edit.php',         'page' => 'edit.php',         'table' => 'deals',    'record_id' => 7, 'days_ago' => 24],
            ['user_index' => 2, 'element' => 'index.php',        'page' => 'index.php',        'table' => 'deals',    'record_id' => 8, 'days_ago' => 26],
        ],

        'external_api' => [
            [
                'id'      => 'api_demo_crm_companies',
                'name'    => 'CRM Companies',
                'key'     => 'demo-crm-companies-key',
                'type'    => 'table',
                'table'   => 'companies',
                'columns' => ['name', 'industry', 'website', 'email'],
                'filters' => [],
                'limit'   => 50,
            ],
            [
                'id'      => 'api_demo_crm_pipeline',
                'name'    => 'CRM Pipeline Summary',
                'key'     => 'demo-crm-pipeline-key',
                'type'    => 'view',
                'table'   => 'v_demo_crm_company_pipeline',
                'columns' => ['company_name', 'stage', 'deal_count', 'total_value'],
                'filters' => [],
                'limit'   => 50,
            ],
        ],

        'etl' => [
            'enabled'   => false,
            'frequency' => 'manual',
            'sources'   => [
                [
                    'id'             => 'src_demo_crm',
                    'name'           => 'OpenSparrow demo database',
                    'driver'         => 'pgsql',
                    'host'           => 'localhost',
                    'port'           => 5432,
                    'database'       => 'postgres',
                    'user'           => 'postgres',
                    'password'       => '',
                    'protocol'       => 'ftp',
                    'remote_dir'     => '',
                    'file_name'      => '',
                    'csv_delimiter'  => ',',
                    'csv_has_header' => true,
                    'passive_mode'   => true,
                ],
            ],
            'jobs' => [
                [
                    'id'                        => 'job_demo_crm_leads_to_contacts',
                    'name'                      => 'Leads → Contacts',
                    'source_id'                 => 'src_demo_crm',
                    'source_query'              => 'SELECT first_name, last_name, email, phone FROM spw_crm.leads',
                    'target_schema'             => 'spw_crm',
                    'target_table'              => 'contacts',
                    'load_mode'                 => 'upsert',
                    'upsert_key'                => ['email'],
                    'enabled'                   => false,
                    'batch_size'                => 500,
                    'incremental_column'        => '',
                    'incremental_initial_value' => '',
                    'column_map'                => [
                        ['source' => 'first_name', 'target' => 'first_name'],
                        ['source' => 'last_name',  'target' => 'last_name'],
                        ['source' => 'email',      'target' => 'email'],
                        ['source' => 'phone',      'target' => 'phone'],
                    ],
                ],
            ],
        ],

        'etl_flows' => [
            'enabled'   => false,
            'frequency' => 'manual',
            'flows'     => [
                [
                    'id'      => 'flow_demo_crm_leads',
                    'name'    => 'Sync new leads',
                    'enabled' => false,
                    'steps'   => ['job_demo_crm_leads_to_contacts'],
                ],
            ],
        ],
    ];
}
