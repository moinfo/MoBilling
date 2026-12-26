<?php

use Illuminate\Support\Facades\Schedule;

// No-op on mobilling.co.tz itself — only matches is_self_hosted tenants (a self-hosted install running this same schedule).
Schedule::command('license:check')->dailyAt('05:00')->withoutOverlapping();
Schedule::command('hosting:reconcile')->dailyAt('05:30')->withoutOverlapping();
Schedule::command('domains:sync')->dailyAt('05:45')->withoutOverlapping();
// One-off promo cleanup (see command docblock) — self-limiting, safe to leave scheduled.
Schedule::command('domains:revert-tz-promo-pricing')->dailyAt('00:05')->timezone('Africa/Dar_es_Salaam')->withoutOverlapping();
Schedule::command('linode:sync-status')->everyFifteenMinutes()->withoutOverlapping();
// After hosting:reconcile has refreshed each account's status from cPanel.
Schedule::command('site-health:check')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('domains:generate-reviews')->dailyAt('06:15')->withoutOverlapping();
Schedule::command('namecom:sync-domains')->dailyAt('03:30')->withoutOverlapping();
// Wholesale TLD cost can move between the nightly sync above and the next one --
// refresh it through the day too so we never keep selling below Name.com's current cost.
Schedule::command('namecom:sync-pricing')->everyFourHours()->withoutOverlapping();
// After hosting:reconcile has refreshed disk usage into meta.
Schedule::command('hosting:review-pay-later-upgrades')->dailyAt('09:15')->withoutOverlapping();
Schedule::command('hosting:send-usage-warnings')->dailyAt('05:50')->withoutOverlapping();
Schedule::command('domains:process-renewals')->dailyAt('06:30')->withoutOverlapping();
Schedule::command('domains:send-expiry-reminders')->dailyAt('08:45')->withoutOverlapping();
Schedule::command('whatsapp:process-followup-touches')->dailyAt('09:00')->timezone('Africa/Dar_es_Salaam')->withoutOverlapping();
Schedule::command('whatsapp:waba-health-check')->hourly()->withoutOverlapping();
Schedule::command('whatsapp:purge-old-messages')->weeklyOn(1, '02:00')->withoutOverlapping();
Schedule::command('subscriptions:expire')->dailyAt('06:00')->withoutOverlapping();
Schedule::command('invoices:process-recurring')->dailyAt('07:00')->withoutOverlapping();
Schedule::command('followups:process')->dailyAt('07:30')->withoutOverlapping();
// After followups:process has created/updated the day's follow-up rows.
Schedule::command('followups:remind-staff')->dailyAt('08:05')->withoutOverlapping();
Schedule::command('bills:send-reminders')->dailyAt('08:00')->withoutOverlapping();
Schedule::command('invoices:process-overdue')->dailyAt('08:30')->withoutOverlapping();
Schedule::command('bills:generate-recurring')->dailyAt('09:00')->withoutOverlapping();
Schedule::command('subscriptions:suspend-unpaid')->dailyAt('09:30')->withoutOverlapping();
Schedule::command('whatsapp:cleanup-sessions')->dailyAt('04:15')->withoutOverlapping();
Schedule::command('whatsapp:expire-abandoned-orders')->dailyAt('10:30')->withoutOverlapping();
Schedule::command('subscriptions:terminate-abandoned')->dailyAt('10:00')->withoutOverlapping();
Schedule::command('satisfaction-calls:schedule')->dailyAt('07:15')->withoutOverlapping();
Schedule::command('staff-reports:send-reminders')->dailyAt('09:45')->withoutOverlapping();
// After deadlines pass: charge missing-report deductions (idempotent).
Schedule::command('staff-reports:apply-penalties')->dailyAt('00:30')->withoutOverlapping();
Schedule::command('attendance:apply-penalties')->dailyAt('22:30')->withoutOverlapping();
// Employee of the Month: open voting on the 1st (checked daily, gated inside the command), tally/close once the window passes.
Schedule::command('eotm:open-voting')->dailyAt('00:15')->withoutOverlapping();
Schedule::command('eotm:close-voting')->dailyAt('00:20')->withoutOverlapping();
Schedule::command('attendance:import-device-events')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('wifi:check-router-health')->everyFifteenMinutes()->withoutOverlapping();
// Explicit Africa/Dar_es_Salaam (UTC+3) so this doesn't silently mean
// 02:00 UTC (05:00 EAT) if APP_TIMEZONE ever changes — same convention as
// verifications:send-reminders below.
Schedule::command('hosting:backup-paid-accounts')->dailyAt('05:00')->timezone('Africa/Dar_es_Salaam')->withoutOverlapping();

// Daily system verification reminders. Africa/Dar_es_Salaam = UTC+3 — set
// explicitly so the schedule isn't sensitive to APP_TIMEZONE drifting.
// First reminder at 20:00 (saa mbili usiku); final at 22:00.
Schedule::command('verifications:send-reminders')->dailyAt('20:00')->timezone('Africa/Dar_es_Salaam')->withoutOverlapping();
Schedule::command('verifications:send-reminders --second-reminder')->dailyAt('22:00')->timezone('Africa/Dar_es_Salaam')->withoutOverlapping();
