<?php

/**
 * Scheduling feature gate.
 *
 * The tentative class scheduling sub-app (/scheduling/) is a large-scope feature
 * that is introduced to the affected teams gradually. It ships hidden and is
 * turned on later by flipping a single admin toggle. This file is the one place
 * that decides whether scheduling is visible.
 *
 * The toggle is stored as a plain (non-encrypted) app setting:
 *   scheduling_enabled = '1'  -> live for everyone
 *   anything else / unset     -> hidden (DEFAULT)
 *
 * While hidden, super users retain full access so they can preview and validate
 * the feature in production before opening it to everyone.
 */

require_once __DIR__ . '/app_settings.php';

const SCHEDULING_ENABLED_KEY = 'scheduling_enabled';

/**
 * Whether the scheduling sub-app is switched on for everyone.
 *
 * Defaults to false: an unset key means the feature is still hidden.
 */
function schedulingIsEnabled(): bool
{
    return getAppSetting(SCHEDULING_ENABLED_KEY) === '1';
}

/**
 * Flip the scheduling feature on or off. Super-only admin action.
 */
function schedulingSetEnabled(bool $enabled): bool
{
    return setAppSetting(SCHEDULING_ENABLED_KEY, $enabled ? '1' : '0');
}

/**
 * Whether the current viewer may see or reach scheduling right now: either the
 * feature is live, or they are a super user previewing it before launch.
 *
 * Requires auth.php to be loaded (isSuperUser) — always true at every call site.
 */
function schedulingVisibleToCurrentUser(): bool
{
    return schedulingIsEnabled() || isSuperUser();
}

/**
 * Guard for the /scheduling/ sub-app entry points. When scheduling is hidden
 * and the viewer is not a super user, render a 403 and stop. Call immediately
 * after requireAuth() in each scheduling page.
 */
function requireSchedulingEnabled(): void
{
    if (!schedulingVisibleToCurrentUser()) {
        showAccessDenied(
            'Scheduling Unavailable',
            'Class scheduling is not available yet. It will be turned on here once it is ready to launch.'
        );
        exit;
    }
}
