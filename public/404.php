<?php

// This file is part of OpenSparrow - https://opensparrow.org
// SPDX-License-Identifier: LGPL-3.0-or-later
// Copyright (C) 2024-2026 OpenSparrow Contributors
// Licensed under LGPL v3. See COPYING.LESSER file for details.

require_once __DIR__ . '/../includes/page_helpers.php';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8" />
    <title>OpenSparrow | 404 - Page Not Found</title>
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <?= os_theme_init_script(os_csp_nonce()) ?>
    <link href="/assets/css/styles.css" rel="stylesheet" />
    <link rel="icon" type="image/x-icon" href="/favicon.ico">
</head>
<body>

<header class="error-page-header">
    <a href="/" class="brand-logo">
        <img src="/assets/img/logo.png" alt="OpenSparrow Logo" height="36" />
    </a>
</header>

<main>
    <div class="error-page">
        <div class="error-page-card">
            <svg class="error-page-icon" viewBox="0 0 24 24" aria-hidden="true">
                <path fill="currentColor" d="M15.5 14h-.79l-.28-.27a6.5 6.5 0 0 0 1.48-5.34
                    c-.47-2.78-2.79-5-5.59-5.34a6.505 6.505 0 0 0-7.27 7.27
                    c.34 2.8 2.56 5.12 5.34 5.59a6.5 6.5 0 0 0 5.34-1.48l.27.28v.79
                    l4.25 4.25c.41.41 1.08.41 1.49 0 .41-.41.41-1.08 0-1.49L15.5 14zm-6 0
                    C7.01 14 5 11.99 5 9.5S7.01 5 9.5 5 14 7.01 14 9.5 11.99 14 9.5 14z
                    M7 9h5v1H7V9z"/>
            </svg>
            <h1 class="error-page-code">404</h1>
            <h2 class="error-page-title">Page Not Found</h2>
            <p class="error-page-desc">
                <?php
                $message = (isset($errorMessage) && is_string($errorMessage))
                    ? $errorMessage
                    : 'The page you are looking for does not exist or has been moved.';
                echo htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
                ?>
            </p>
            <div class="error-page-actions">
                <a href="/" class="btn-home">Go Back to Home</a>
            </div>
        </div>
    </div>
</main>

<footer>
    <div class="footer-content">
        <div class="footer-text">
            <span>Copyright &copy; 2026
                <a href="https://opensparrow.org/">
                    <img src="/assets/img/logo.png" alt="OpenSparrow Logo" height="16"> OpenSparrow
                </a>
            </span>
            <span>Licensed under LGPL-3.0</span>
        </div>
        <a
            class="footer-github"
            href="https://github.com/wrobeltomasz/OpenSparrow"
            target="_blank"
            rel="noopener noreferrer"
            aria-label="OpenSparrow on GitHub"
        >
            <img src="/assets/img/GitHub_Lockup_Black.svg" alt="GitHub" height="18">
        </a>
    </div>
</footer>

</body>
</html>
