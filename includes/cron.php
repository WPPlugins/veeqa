<?php
defined('ABSPATH') || exit;

const VEEQA_REFRESH_EVENT      = 'veeqa_refresh_event';
const VEEQA_SEND_CHANGED_EVENT = 'veeqa_send_changed_event';

/** Activation: pull the blocks hourly, but only for a site that is still connected (a reactivation). */
function veeqa_activate(): void {
	veeqa_ensure_schedule();
}

/**
 * On `admin_init` and after a connect: schedule the hourly pull if it is missing (e.g. a migrated site or a cleared
 * cron option) and the site is connected. A site that never connected has no event, so the plugin never runs a job
 * that could contact veeqa. Only admin requests run the check, so front-end, REST and cron requests of a site that is
 * not connected never read the (not autoloaded) settings.
 */
function veeqa_ensure_schedule(): void {
	if (wp_next_scheduled(VEEQA_REFRESH_EVENT)) return;
	if (!veeqa_settings()['connected']) return;
	wp_schedule_event(time(), 'hourly', VEEQA_REFRESH_EVENT);
}

/** Deactivation: stop the hourly pull (the connection and the copy stay until uninstall or disconnect). */
function veeqa_deactivate(): void {
	// wp_unschedule_hook() removes the events of every argument list (the hint events carry their URLs).
	wp_unschedule_hook(VEEQA_REFRESH_EVENT);
	wp_unschedule_hook(VEEQA_SEND_CHANGED_EVENT);
}
